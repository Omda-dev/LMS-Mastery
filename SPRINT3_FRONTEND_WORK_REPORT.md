# Sprint 3 — Frontend Work Report

Branch: Ahmed-FullStack
Scope: MST-72, MST-29, MST-46, MST-47, MST-48, MST-49, MST-50
Audience: the frontend developer implementing this sprint.

All findings below were verified against the code on this branch, not against
the Jira text alone. File references are `path:line`.


## 1. Executive summary

Of the seven stories, the frontend share is very unevenly distributed:

| Story | Frontend share | Can start now? |
|---|---|---|
| MST-29 Smart Groups | ~90% | Yes — largest single piece of work |
| MST-72 Academic placement | ~30% | Yes — small, self-contained |
| MST-49 Deterministic mastery | ~20% | Yes — one real defect to fix |
| MST-46 Objective/short-answer grading | ~30% | Partly — context fields missing |
| MST-48 Grade audit + release | ~40% | Partly — correction UI has no data |
| MST-50 Mastery recompute + views | ~35% | Partly — weakness map incomplete |
| MST-47 AI proposals + rubric | ~25% | No — backend feature does not exist |

Two stories are effectively blocked (MST-47 entirely, MST-46 partly) because the
backend either does not implement the feature or does not expose the fields the
screen needs. Those blockers are listed in the companion backend report and
should be sent to that team before implementation starts, not at review time.


## 2. Work that can start immediately

### 2.1 MST-29 — Smart Group rule builder (largest item, ~90% of the story)

The backend is complete. `pages/SmartGroups.jsx` is manual student picking only
and never sends `operator` or `conditions`. `api/instructor.js:63` and `:69`
define `previewSmartGroup` and `evaluateSmartGroup` — neither is called anywhere
in the project.

Build:

1. A rule builder: condition rows of field / operator / value, with `topic_id`
   shown only when the field is `topic_mastery`. AND/OR selector. Add and remove
   rows. Supported values come straight from the backend enums:
   - fields: `topic_mastery`, `mastery_band`, `last_activity_at`,
     `attempt_count`, `last_score`
   - operators: `=`, `!=`, `<`, `<=`, `>`, `>=`
   - logical: `AND`, `OR`
2. A debounced live preview calling `previewSmartGroup({operator, conditions})`.
   Render `count`, and resolve `student_ids` to names using the list already
   loaded by `listScopeStudents()`.
3. Send `operator` and `conditions` from `createSmartGroup`.
4. A Manual / Rule-based mode switch. `SmartGroups.jsx:58` currently hard-requires
   `picked.length >= 2`, which would block rule mode. The backend requires
   `students` (min 2) only when `conditions` is absent.
5. Render `group.rules[0].rule_definition` on each group card — it is already
   returned by the API and never displayed.
6. Render `group.evaluations[]` (`trigger`, `matched_count`) and add a
   "Re-evaluate now" button wired to `evaluateSmartGroup`. Enable it only when
   `status === 'active'`; the backend returns 409 otherwise.
7. Extract the rule builder into its own component. The page is already 280
   lines and this roughly doubles it.

Note the product rule stated in the prototype brief: Smart Groups target
practice and revision only, and must never be selectable as the audience of a
graded Session Quiz, Course Exam or Diploma Final. If the audience picker is
touched in this sprint, that exclusion belongs there.

### 2.2 MST-72 — Student assignment list must show its parent

`pages/Assignments.jsx:72-78` renders the assignment list as a `<select>`
showing `item.title` only. `academic_parent` is used once, in the eyebrow of the
currently selected item (`:63`). The `<select>` only renders when
`assignments.length > 1`, so a student with a single assignment sees no parent
at all.

The page's own empty state already promises what the list does not deliver:
"will appear here automatically with their parent level and status".

Replace the `<select>` with a real list: a level Pill (Diploma / Course /
Session), `academic_parent.path`, status, and due date. The backend already
returns `academic_parent: { id, level, title, path }` from `AssignmentResource`.
No backend change required.

### 2.3 MST-72 — Make the one-quiz-per-session rule visible

`pages/WorkPlacement.jsx` lets the user select a diploma or course node together
with "Session Quiz"; the server then rejects it with 422. Disable the quiz
option unless the selected node is a session, and disable it again when that
session already has a quiz, with a short explanatory hint. The rule becomes
visible in the UI instead of being discovered through an error.

While in the file: replace `window.prompt` and `window.confirm` (used for rename
and delete) with the project's `components/ui/Modal.jsx`, and break up the very
long lines — the file does not match the formatting of the rest of the codebase.

### 2.4 MST-49 — Remove the locally derived mastery band (defect)

`domain/mastery.js:30-36` defines `bandFromScore()`, used at
`pages/Mastery.jsx:19` whenever the API sends no band:

```js
band: rawBand ? String(rawBand)... : bandFromScore(score)
```

`bandFromScore` duplicates the backend thresholds (60 and 80) and ignores the
minimum observation count entirely. A topic resting on one answered item will be
labelled "Strong" in the UI. That is precisely the false precision MST-49
forbids, and it is the only place in the frontend that invents a band.

Fix: when the API sends no band, render Insufficient Data. Never derive a band
client-side. Keep `bandFromScore` only if something still needs it after the
change; otherwise delete it along with its test.

### 2.5 MST-47 and MST-46 — Grade proposals page reads fields that do not exist

`pages/GradeProposals.jsx:48-50` reads `item.assessment?.title`,
`item.student?.name` and `item.reason`. None of the three exist in
`GradeProposalResource`, so every row falls back to the literal string
"Proposal" plus a status.

Meanwhile the resource does return `proposed_marks`, `confidence`,
`justification` and `model_version` — and the page renders none of them.
`confidence` and `justification` are the only two fields that let a human judge
a proposal, which is the entire point of the story.

Fix the field mapping now. The page will stay empty until the backend actually
produces proposals (see the backend report), but it will be correct when data
arrives.

### 2.6 MST-46 — Wrong identifier fallback (latent defect)

`pages/GradingQueue.jsx:31`:

```js
await gradeAttempt(selected.id || selected.attempt_id, form)
```

The route is `/instructor/attempt-answers/{answer}/grade` and needs the answer
id. `selected.id` is correct; the `|| selected.attempt_id` fallback would POST
an attempt id to an attempt-answer route. It is currently unreachable because
`id` is always present, but it should be removed rather than left as a trap.

### 2.7 MST-46 — Separate the grading queue by review reason

The queue mixes `PENDING` and `REVIEW_REQUIRED`, and renders one identical Pill
for every case: a short answer below the similarity threshold, an
`open_response` that always needs a human, and a code item whose execution
failed. These need different actions from the instructor and should be
filterable. Partially doable now from `grading_status`; doing it properly needs
the backend to expose the reason.


## 3. Work blocked on the backend

Do not start these until the corresponding backend item lands. Each is listed in
the backend report under the same number.

| # | Frontend work | Blocked on |
|---|---|---|
| B1 | Question context in the grading queue: question text, model answer, similarity score | `AttemptAnswerResource` returns none of them |
| B2 | Cap the marks input at the question maximum | No max marks in the resource; backend validates `min:0` with no max |
| B3 | Rubric grading UI (mark and comment per criterion, overall feedback) | No rubric routes exist at all; no resource exposes `criteria` |
| B4 | Student view of criterion comments | `AttemptAnswerResource` has no `criteria` |
| B5 | AI proposal display, confidence, flagged-for-manual state | No proposal is ever created — see backend report section 1 |
| B6 | Model quality report (acceptance rate, mean adjustment per model version) | No aggregation endpoint |
| B7 | Grade correction UI with mandatory written reason plus audit history | `/instructor/attempt-answers/{answer}/correct` has no frontend and no history endpoint |
| B8 | Grading source badge for staff (Automatic / AI+Human / Adjusted / Manual) | `grading_source` is not returned by `AttemptAnswerResource` |
| B9 | Session page showing its quiz and assignments | No link between `course_sessions` and `academic_nodes` |
| B10 | Below-threshold student list in the weakness map | Endpoint returns topic aggregates only, no student list |


## 4. Screen-by-screen summary

| Screen | State | Action |
|---|---|---|
| `pages/SmartGroups.jsx` | Manual only | Add rule builder, preview, evaluation display |
| `pages/Assignments.jsx` | List hides the parent | Replace `<select>` with a real list |
| `pages/WorkPlacement.jsx` | Functional, rough UX | Make the quiz rule visible; use Modal; reformat |
| `pages/Mastery.jsx` | Good, one defect | Stop deriving the band locally |
| `pages/GradeProposals.jsx` | Reads non-existent fields | Remap to confidence, justification, model_version |
| `pages/GradingQueue.jsx` | No question context, no rubric, no max | Fix id fallback and filters now; rest blocked |
| `pages/WeaknessMap.jsx` | Topic aggregates only | Needs student list — blocked |
| `pages/AssessmentBuilder.jsx` | Release policy UI complete | No work needed |


## 5. Already done — do not rebuild

- Release-mode configuration (Immediate / Scheduled / Manual) with conditional
  datetime input and validation: `pages/AssessmentBuilder.jsx:329-336`.
- Student mastery map with band, confidence and evidence count:
  `pages/Mastery.jsx`, apart from the band defect in section 2.4.
- Work placement authoring, level pills, path and the full review workflow:
  `pages/WorkPlacement.jsx`.
- Student awaiting-results behaviour: the backend gates score, feedback and
  breakdown behind `released_at` in `AttemptResource:17-46`, and
  `pages/Results.jsx` renders released results only. No frontend work is needed
  for that part of MST-48.


## 6. Suggested order

1. MST-29 rule builder — largest, fully unblocked, highest story-point value.
2. MST-72 assignment list — small, closes an acceptance criterion outright.
3. MST-49 band defect — small, and it is a correctness bug in a story whose
   stated quality focus is deterministic correctness.
4. GradeProposals field mapping and the GradingQueue id fallback — small cleanups.
5. MST-72 quiz-rule UX and WorkPlacement formatting.
6. Everything in section 3, once the backend items land.
