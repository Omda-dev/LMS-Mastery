# Daily Plan & Smart Group — Integration Notes

What was built, how the three services talk to each other, what to run after
pulling, and what is still missing.

Branch: `Ahmed-FullStack`. Verified against the working tree on 2026-09-21.

---

## 1. The three pieces

| Service | Where | Port | Owner |
| --- | --- | --- | --- |
| Laravel API | `Mastery-Back-end/` | 8000 | backend |
| React SPA | `mastery-front-end/` | 3000 | frontend |
| Smart Group & Daily Plan studio | `AI/SmartG_DailyP/` | **8003** | AI team |

Ports 8001 and 8002 belong to the chatbot and the Question Bank. The planner is
8003 — pointing the backend at 8001 is the most common setup mistake.

Auth between the SPA and the API is **Sanctum SPA cookie auth**, not tokens.
The frontend sends `withCredentials: true` and no `Authorization` header
anywhere. `EnsureFrontendRequestsAreStateful` decides whether a request is
stateful by reading `Referer`/`Origin`, so any link or fetch that strips the
referrer (`rel="noreferrer"`, `Referrer-Policy: no-referrer`) arrives
unauthenticated. Material links use `rel="noopener"` for exactly this reason —
see `mastery-front-end/src/api/materialLinks.js`.

---

## 2. Daily Plan — the full chain

This is the only direction where the **backend calls the AI**.

```
DailyPlanContextBuilder   build the day's eligible work from the DB
        |
        v
DailyPlanAiClient         POST {base_url}/api/daily-plan/generate
        |                 header: X-Mastery-Service: DailyPlanner
        v
DailyPlanValidator        reject anything the AI invented
        |
        v
DailyPlanGenerationService  persist, or fall back to a deterministic plan
        |
        v
GET /api/student/daily-plan  ->  DailyPlanResource  ->  Dashboard.jsx
```

### 2.1 The validator is the trust boundary

The AI proposes; it does not decide. `DailyPlanValidator` enforces:

- the returned `date` must equal the requested date;
- every `session_id` must already exist in the context the backend built — the
  AI cannot invent a session or reach one the student cannot access;
- no duplicate sessions;
- `estimated_minutes` in `1..480`, and the day's total must fit the student's
  capacity (`students.available_minutes_per_day`, default `120`);
- `priority` and `is_pinned` are taken from the backend's context, never from
  the AI response;
- **`topic_id` is taken from the context, never from the response.** The planner
  may name a session, but which topic that session teaches is not its call.

If any rule fails, the whole payload is dropped and
`generateDeterministicPlanItems()` builds the day instead. A student always gets
a plan; a bad AI response degrades quality, never availability.

### 2.2 What the AI returns and what is kept

The service returns ~18 fields; three of them are now kept instead of discarded:

| AI field | Stored as | Shown |
| --- | --- | --- |
| `ai_planning_rationale` (or `reasoning_summary`) | `daily_plans.ai_rationale` | panel above the plan |
| `priority_time_budgets` | `daily_plans.priority_budgets` (json) | same panel |
| `items[].notes` (or `reason`) | `daily_plan_items.notes` | under each item |
| `items[].title` | `daily_plan_items.title` | item heading |

The rationale is stored **only when the plan validated**. Reasoning that
explains a discarded plan would describe work the student never sees.

### 2.3 API shape the SPA reads

`DailyPlanResource` adds `ai_rationale`, `priority_budgets` and
`completed_items_count` (counted server side so every caller agrees).
`DailyPlanItemResource` adds `topic_id`, `title` and `notes`.

### 2.4 Frontend behaviour (`src/pages/Dashboard.jsx`)

- Regenerate asks for confirmation first. The wording was checked against actual
  behaviour: completed items and skip reasons **survive** a regenerate, so the
  dialog reassures rather than warns.
- Items whose `scheduled_date` is in the future are **locked** — no done, skip,
  shift or delete until their day arrives. This is what a shifted item should
  look like on its target day.
- "Practice" on an item navigates with its topic:
  `onNavigate('practice', item.topic_id ? { topic_id: item.topic_id } : {})`.
- The rationale and priority-budget panel renders only when the backend sent one.

### 2.5 Practice filtering

`PracticeQuestionController::index()` previously accepted **no `Request` at
all**, so `?topic_id=` was silently ignored and every student got the same 30
questions. It now filters:

```php
$topicId = $request->query('topic_id');
$questions = $this->practiceQuery()
    ->when($topicId, fn (Builder $q) => $q->where('topic_id', $topicId))
    ->latest()->limit(30)->get();
```

---

## 3. Smart Group — the chain

Smart Groups are **inbound only**: the AI pushes proposals in, the backend never
calls out. There is no outbound Smart Group client and no config for one
(`config/` has `daily_plan.php` and nothing equivalent).

```
AI  --POST /api/ai/smart-groups-->  AiSmartGroupController
                                        |  source=ai, status=pending_approval
                                        v
                            Academic Administrator approval
                                        |
                                        v
                              EvaluateSmartGroup  ->  memberships
```

A proposal lands in the same review -> evaluate -> membership pipeline as an
instructor-authored group, and duplicates (same rule signature + focus topic +
delivery scope) come back as `409`.

### 3.1 The scope bug that was fixed

`EvaluateSmartGroup` evaluated the rule against **every** student in the system
while `PreviewSmartGroup` evaluated it within the creator's teaching scope. An
instructor saw "2 students match" and enrolled 8.

The fix adds `InstructorScopeGuard` and narrows the candidate set **only** when
the creator `hasRole(INSTRUCTOR)` and is not a privileged admin. That condition
matters: the AI service account and admins have no teaching scope, so scoping
them unconditionally empties every group they create.

### 3.2 Instructor frontend

New: `src/components/smart-groups/` — `smartGroupRules.js` (the rule vocabulary,
mirroring the backend enums), `RuleBuilder.jsx`, `MatchPreview.jsx`.

Things worth knowing about the vocabulary:

- only `mastery`, `topic_mastery` and `mastery_band` are topic-scoped;
- band comparisons allow `=` and `!=` only;
- a group needs at least 2 students (`MIN_GROUP_STUDENTS`);
- `buildRulePayload` backfills the group's focus topic, because `preview`
  (unlike `store`) does not do it server side.

`src/pages/SmartGroups.jsx` gained mode tabs, a preview that marks itself stale
when the rule changes under it, a re-evaluate modal and run history. "Load more"
stops at `MAX_PAGE_SIZE = 100` — the API refuses larger pages, so the button used
to be dead above that point.

### 3.3 Student side

`StudentSmartGroupController` now returns `focus_topic_id`, and
`MySmartGroups.jsx` uses it for a "Start targeted practice" button that lands the
student on their group's own topic.

---

## 4. Errors that swallowed themselves

`src/pages/InstructorShared.js` had `setError = () => {}` — a literal no-op, so
five pages failed silently. It now holds real state, plus `meta` for pagination
and `keepPreviousData`, and a shape-aware `setItems` that handles both a bare
array and `{ items: [...] }`:

```js
const setItems = (updater) => mutate((current) => {
  const rows = Array.isArray(current) ? current : current?.items || []
  const next = typeof updater === 'function' ? updater(rows) : updater
  return Array.isArray(current) || current == null ? next : { ...current, items: next }
}, false)
```

---

## 5. After you pull

```bash
cd Mastery-Back-end
php artisan migrate
```

Migrations added by this work:

| Migration | Does |
| --- | --- |
| `2026_09_20_000001_link_course_sessions_to_academic_nodes` | adds `course_sessions.academic_node_id` **and backfills it positionally** |
| `2026_09_21_000001_add_title_to_daily_plan_items` | `title` |
| `2026_09_21_000002_add_topic_id_to_daily_plan_items` | `topic_id` |
| `2026_09_21_000003_store_ai_planning_rationale` | item `notes`, plan `ai_rationale` + `priority_budgets` |

The backfill matters: the lazy sync in `SyncAcademicStructureSessions` only fires
for a course with **no** sessions, so without it existing rows would have stayed
`null` forever. 20 of 23 sessions link from `migrate` alone.

`php artisan db:seed` now includes `SmartGroupDemoSeeder`, which was written but
never wired into `DatabaseSeeder`.

### 5.1 Turning the AI on locally

Not committed — this is per-developer, in `Mastery-Back-end/.env`:

```
DAILY_PLAN_AI_ENABLED=true
DAILY_PLAN_AI_BASE_URL=http://127.0.0.1:8003
```

Default is **off** (`config/daily_plan.php`), so a fresh checkout uses the
deterministic planner and needs no AI service running.

---

## 6. Tests

```
php artisan test --filter "DailyPlan|SmartGroup|Practice|LearningPath"
-> 64 tests, 63 passed, 251 assertions
```

`phpunit.xml` pins `DAILY_PLAN_AI_ENABLED=false`. Without it the suite picks up
whatever is in the developer's `.env` and, if the studio is running on 8003,
calls the live AI mid-test — which is exactly how three Daily Plan tests failed
for reasons that looked like code and were not.

### The one failure — not from this work

`AiIntegrationTest::test_ai_can_store_practice_exam_with_questions` expects 201
and gets 500:

```
PDOException: SQLSTATE[22P02]: invalid input syntax for type uuid: "1"
  at AiPracticeExamController.php:45
```

`app/Http/Controllers/Api/AI/AiPracticeExamController.php:43`

```php
$rawTopicId = $q['topic_id'] ?? $q['module_id'] ?? null;
if ($rawTopicId && Topic::where('id', $rawTopicId)->exists()) {
```

When `topic_id` is absent it falls back to `module_id`, which is an integer
(`"1"`), while `topics.id` is a **uuid** column. PostgreSQL rejects the query
itself rather than returning false, so the whole request 500s instead of just
leaving the topic null. Guarding the shape first fixes it:

```php
if ($rawTopicId && Str::isUuid($rawTopicId) && Topic::where('id', $rawTopicId)->exists()) {
```

`Str` is already imported. If the intent was to translate a `module_id` into a
topic, that needs a lookup against `modules`, not a direct comparison with
`topics.id`.

---

## 7. Known gaps

| Gap | Where it hurts |
| --- | --- |
| **No session carries a topic.** `course_sessions` has no `topic_id` column; the topic comes from a `session->topics` relation, and **0 of 23 sessions have one attached**. So `daily_plan_items.topic_id` is null for all 11 rows and Practice falls back to unfiltered. The chain is complete; the data is empty. | plan item -> Practice |
| A shifted item does not appear on its target day. The shift returns 200 and the source row is marked `shifted`, but the target day's plan does not contain it. | shift |
| No endpoint lists a given student's plan for an instructor, so `pin`/`unpin` (routes 226-227) have no possible UI. | instructor pin |
| `explanation` is missing from the practice reveal endpoint. | practice |
| `priority_practice_sets` from the AI is not consumed — its questions carry synthetic ids (`p1_q1`) with no counterpart in the DB. Needs a design decision before it can be wired. | daily plan |
| Smart Group has no outbound direction: the backend never asks the AI to propose a group. | smart groups |

### Security

`AI/SmartG_DailyP/.env.example` contains what looks like a **real Groq API key**,
committed. The studio logs show both `429` (quota exhausted, 199,292 / 200,000)
and `401` (invalid key) against it. It should be revoked and replaced with a
placeholder.

---

## 8. Commits

Already on `origin/Ahmed-FullStack`:

| Commit | Subject |
| --- | --- |
| `1b75ad1` | feat(smart-groups): let instructors build and preview an automatic rule |
| `5f7ae67` | fix(smart-groups): evaluate a rule within the creator's student scope |
| `2ff59db` | fix(instructor): actually surface errors raised by list actions |
| `c69af80` | feat(smart-groups): page through a list longer than one request returns |
| `bf397df` | fix(seeders): include the Smart Group demo data in a normal seed |
| `0f0eb44` | feat(smart-groups): add search filters and academic cohort student scoping |
| `f396b18` | feat(academic): build a diploma's course and sessions from its structure |
| `6aec4bb` | feat(session-release): show each session's video and materials |
| `591478e` | feat(learning): give students the session's materials next to its video |
| `389800d` | fix(materials): keep the Referer so a material link stays authenticated |
| `fdcacf4` | fix(migration): backfill the session link so a pull needs only migrate |
| `524e5f7` | feat(daily-plan): let a student remove an item from their plan |

Local, not yet pushed:

| Commit | Subject |
| --- | --- |
| `5318475` | feat(daily-plan): confirm before rebuilding a plan |
| `74f993b` | fix(smart-groups): stop Load more at the page size the API allows |
| `2ea283c` | fix(daily-plan): lock work that is not today's to do |
| `c772d8b` | feat(practice): send a Smart Group student into practice on its own topic |
| `eb69e3c` | fix(daily-plan): carry a plan item's topic so Practice lands on it |
| `62dee11` | feat(daily-plan): keep the planner's reasoning and show it to the student |
| `3267f18` | test: pin the Daily Plan AI off so the suite does not depend on a local flag |

`af969fa` (academic group lifecycle, materials by topic, chat) sits in the same
range but belongs to separate work, not to this integration.
