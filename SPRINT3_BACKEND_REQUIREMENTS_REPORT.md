# Sprint 3 — Backend Requirements and Findings

Branch: Ahmed-FullStack
Scope: MST-72, MST-29, MST-46, MST-47, MST-48, MST-49, MST-50
Audience: the backend team.

Everything below was found while planning the Sprint 3 frontend against the code
on this branch. Nothing in `Mastery-Back-end/` or `AI/` was modified. File
references are `path:line`.

Items are grouped by urgency. The B-numbers match the blocked-work table in the
companion frontend report.


## 1. Blocking — a story cannot be built at all

### 1.1 MST-47: no AI grade proposal is ever created

Two independent reasons, either one sufficient:

1. `app/Providers/AppServiceProvider.php:28-31` binds
   `AiGradingClientInterface` to `NullAiGradingClient` unconditionally, and
   `NullAiGradingClient::proposeGrade()` always returns `null`.
   For contrast, the binding immediately below it is config-driven:

   ```php
   $this->app->bind(ChatbotClientInterface::class,
       config('chatbot.enabled', false) ? LocalChatbotClient::class : NullChatbotClient::class);
   ```

2. `app/Actions/Grading/CreateGradeProposal.php` is never called from anywhere
   in `app/`.

Consequence: `grade_proposals` is never written to, so the Grade Proposals screen
is permanently empty and MST-47 AC1 is unimplemented.

Note for the AC2 reviewer: AC2 ("no setting exists that releases an AI mark
without a human action") currently passes only because no AI mark exists. The
human-gated path itself is sound — `AcceptGradeProposal` is the only code that
writes marks from a proposal, and it sets
`grading_source = AI_PROPOSED_HUMAN_ACCEPTED`. Please record the real reason in
the code-review evidence rather than a bare pass.

Needed: a real `AiGradingClientInterface` implementation, a config-driven
binding, and a call site for `CreateGradeProposal` after an eligible response.

### 1.2 MST-47: rubric grading has no API surface (B3, B4)

`app/Actions/Grading/GradeWithRubric.php` and
`app/Services/Grading/RubricCalculationService.php` are well built — per-criterion
`max_marks` validation, mark and comment per criterion, total as the sum, overall
feedback. But:

- `routes/api.php` contains no rubric route at all.
- No resource exists for rubrics, and no resource returns `criteria`.

Consequence: the instructor cannot discover which criteria exist or their
`max_marks`, so the rubric grading UI cannot be built; and the student never sees
criterion comments, which is the second half of FR-GRD-07.

Needed: an endpoint returning the rubric and its criteria for a gradable answer,
and `criteria` (mark + comment per criterion) on `AttemptAnswerResource` for the
student once the result is released.

### 1.3 MST-72: no link between a course session and its academic node (B9)

There are two parallel definitions of "session" with no foreign key between them:

| Concept | Table | Created by | Rendered in |
|---|---|---|---|
| Work placement tree | `academic_nodes` (`level='session'`) | `POST /work-placements/nodes` | Quiz and Assignments screen |
| Learning path | `course_sessions` | CRM sync (`crm_external_id`) | Session Release, My Learning |

`courses.academic_node_id` exists (added in `add_admin_portal_bridges`), but
`course_sessions` has no equivalent column. `LearningPathService.php:197-204`
returns `checkpoint` only — no `quiz`, no `assignments`.

Consequence: FR-SYL-09 ("the session page shows its quiz and assignments with
their status") cannot be implemented on the frontend.

Needed: either an `academic_node_id` column on `course_sessions`, or resolution
through `courses.academic_node_id` to its session-level children, plus `quiz` and
`assignments` in the learning-path session payload.


## 2. Acceptance criteria that the current code does not meet

### 2.1 MST-46: the short-answer similarity threshold is hardcoded

`app/Services/Grading/GradingService.php:265` is `if ($similarity >= 90)`.
FR-GRD-02 requires a *configurable* fuzzy match. Please move it to config with an
env override.

### 2.2 MST-47: the AI confidence threshold is not configurable either

`CreateGradeProposal.php:29` reads
`config('mastery.ai_grading_confidence_threshold', 0.80)`, but that key does not
exist in `config/mastery.php` and there is no env variable for it. The fallback
`0.80` is therefore always used. AC3 says "below the *configured* threshold".

### 2.3 MST-49: mastery band thresholds are not configurable per diploma

`MasteryCalculationService::resolveBand()` hardcodes both the minimum observation
count (`$minimumObservations = 3`) and the band thresholds (`< 60`, `< 80`).
FR-MST-04 requires thresholds configurable *per diploma*. They are not
configurable at all, not even globally.

Additionally, FR-MST-04's test is "changing a threshold reclassifies existing
scores *without recomputing them*". `band` is a stored column on `mastery_scores`,
written only during calculation, so a threshold change today would require a full
recomputation. Deriving the band at read time, or providing a re-band operation,
would satisfy this.

### 2.4 MST-49: recomputation is not reproducible over time

FR-MST-02's test is "recomputing from the same answer history yields an identical
score". `MasteryCalculationService::recencyMultiplier()` uses `now()`, so the same
evidence recomputed on a different day returns a different score.

This may well be intended — recency decay is in the formula by design — but as
written the acceptance criterion cannot pass. Please either reword the criterion
to fix the evaluation instant, or pass an explicit "as of" timestamp so a
recomputation can be reproduced exactly.

### 2.5 MST-48: grade corrections do not set the grading source

`app/Actions/Grading/CorrectGrade.php` writes the audit row correctly (old value,
new value, actor, timestamp, reason, and reason is mandatory), but it never sets
`grading_source`. FR-GRD-09 requires every mark to record whether it was
Automatic, AI Proposed + Human Accepted, **Human Adjusted**, or Manual. A
correction should set `HUMAN_ADJUSTED`.

### 2.6 MST-48: released-result corrections send no notification

`CorrectGrade` sends no notification. `app/Actions/Grading/CorrectReleasedGrade.php`
exists but is never called from anywhere, and the route
`attempt-answers/{answer}/correct` uses `CorrectGrade`. FR-GRD-08 requires the
student to be notified when a released result changes.

### 2.7 MST-47: no model-quality reporting (B6)

`grade_proposal_decisions` stores everything needed (`decision`, `final_marks`,
`adjustment`, `decided_by`, `decided_at`, `reason`), but nothing aggregates it. A
search for acceptance rate or mean adjustment across `app/` returns nothing.
FR-GRD-06's test ("an acceptance rate and a mean adjustment can be reported per
model version") is not satisfiable without an endpoint.

### 2.8 MST-50: diagnostic mastery seeding is not wired

`app/Actions/Mastery/SeedDiagnosticMastery.php` is never called from anywhere.
FR-MST-06 (diagnostic placement seeds initial mastery for covered topics) has no
live path.


## 3. Security and correctness

### 3.1 Smart Group rule preview ignores instructor scope — please treat as urgent

`app/Services/SmartGroupRuleEvaluator.php::evaluateDefinition()` starts from
`Student::query()` with no scope filter. The word "scope" does not appear
anywhere in that file. By contrast, the manual student picker
(`SmartGroupController::scopeStudents`) filters through
`InstructorScopeGuard::studentIdsInScope()`.

Today this is invisible because no UI calls the preview endpoint. The Sprint 3
frontend adds exactly that UI, so the first rule preview an instructor runs will
return students outside their authorised scope. This also contradicts MST-50's
own boundary: "an Instructor cannot view weakness data outside MST-21 authorised
scope."

Please add scope filtering to `evaluateDefinition`, and decide whether
`EvaluateSmartGroup` should also be scope-bound at membership time.

### 3.2 MST-46: automatic grading is labelled as manual

`GradingService.php:267-269`, on a similarity match, sets:

```php
'grading_status' => GradingStatus::MANUALLY_GRADED,
'grading_source' => GradingSource::MANUAL,
```

for an answer that no human touched. This corrupts the automatic-versus-manual
audit trail that MST-48 FR-GRD-09 depends on.

### 3.3 MST-46: no upper bound on awarded marks (B2)

`GradeAttemptAnswerRequest` validates `marks_awarded` as `numeric, min:0` with no
maximum, and `AttemptAnswerResource` does not return the question maximum, so the
frontend cannot cap the input either. An instructor can currently award 999 marks
on a 2-mark question. Rubric grading already validates against
`criterion->max_marks`; direct grading has no equivalent.


## 4. Fields the frontend needs on existing endpoints

| # | Resource | Missing field | Needed for |
|---|---|---|---|
| B1 | `AttemptAnswerResource` | question text, answer key, similarity score | The reviewer currently sees only the student's raw answer and cannot judge a borderline short answer — FR-GRD-02 |
| B2 | `AttemptAnswerResource` | question max marks | Capping the marks input |
| B4 | `AttemptAnswerResource` | `criteria` (mark + comment per criterion) | FR-GRD-07 student view |
| B8 | `AttemptAnswerResource` | `grading_source` | FR-GRD-09 "visible to authorised staff" |
| — | `AssessmentResource` | `academic_parent` | A published session quiz reaches the student with no parent information; `AssignmentResource` already has this field |
| — | `SmartGroupResource` | timestamp on `evaluations[]` | Showing "last evaluated at", the only user-visible proof of FR-GRP-05 |
| B10 | `GET /instructor/mastery/weakness-map` | students below threshold | FR-MST-08 asks for a below-threshold student list; the endpoint returns topic aggregates only |
| B7 | new | grade change audit history | FR-GRD-08 "the audit history remains available" |


## 5. Dead and duplicated code

These are not blocking, but several are actively dangerous because they look
authoritative while being unreachable.

| File | Issue |
|---|---|
| `app/Actions/Grading/GradeShortAnswer.php` | Never called, **and implements a different algorithm** from the live one: below `threshold - 10` it awards a silent zero, which is exactly what FR-GRD-02 forbids. The live `GradingService` sends everything below 90 to review. Please delete or unify before someone wires it up. |
| `app/Actions/Grading/CorrectReleasedGrade.php` | Never called — see 2.6 |
| `app/Actions/Grading/CreateGradeProposal.php` | Never called — see 1.1 |
| `app/Actions/Mastery/SeedDiagnosticMastery.php` | Never called — see 2.8 |
| `app/Actions/Mastery/ExplainMastery.php`, `GetStudentMastery.php`, `GetInstructorWeaknessMap.php` | Unused duplicates of the actions the controllers do call |
| `app/Enums/GradeSourceEnum.php`, `app/Enums/GradingSourceEnum.php` | Byte-identical duplicates of `GradingSource`, both completely unused. Three enums for one concept invites divergence. |
| `assessments` table | Has both `release_mode` (nullable, cast to `ReleaseMode`) and `result_release_mode` (default `manual`). Only `result_release_mode` is read. Please confirm which is authoritative and drop the other. |
| `app/Enums/Enums/MasteryBandEnum.php` | Double `Enums` namespace segment — cosmetic, but it is the only enum nested that way. |


## 6. Verified as correct — no action needed

Recording these so they are not re-investigated:

- **MST-46 AC1**: `GradingService.php:41-72` auto-grades single choice, multiple
  response, true/false and numeric, with per-question numeric tolerance.
- **NFR-PERF-03**: `Listeners/GradeSubmittedAttempt` is not `ShouldQueue`, so
  grading runs synchronously inside the submit request. The score exists before
  the response returns.
- **MST-48 AC3**: the release policy is honoured properly.
  `GradeAttempt.php:35-57` releases immediately only when
  `result_release_mode === 'immediate'`, and creates a pending scheduled release
  otherwise; `ReleaseScheduledResults` runs every minute against server time.
  `AttemptResource:17-46` gates score, feedback, topic scores and the question
  breakdown behind `released_at` for students. Graded and Released are genuinely
  separate states.
- **MST-48 AC1 (partly)**: `CorrectGrade` requires a non-empty written reason and
  retains old value, new value, actor, timestamp and reason in
  `grade_change_audits`.
- **MST-29 AC2**: the condition enums match the acceptance criteria exactly —
  `topic_mastery`, `mastery_band`, `last_activity_at`, `attempt_count`,
  `last_score`, with AND/OR and six comparison operators.
- **MST-29 AC3**: `Schedule::job(new EvaluateSmartGroupsDaily)->daily()` in
  `routes/console.php:13`, plus `ReevaluateSmartGroupsAfterMasteryChanged` on the
  `MasteryScoreChanged` event.
- **MST-29 AC4 determinism**: preview and evaluation both run through
  `SmartGroupRuleEvaluator::evaluateDefinition`, so the preview count and the
  post-save count cannot disagree for unchanged data.
- **MST-72 AC1/AC2**: `WorkPlacementController.php:51` restricts quizzes to
  session level and `:54` enforces at most one quiz per session; assignments are
  unrestricted across diploma, course and session.
- **MST-49 AC3**: the band is withheld below three observations and
  `INSUFFICIENT_DATA` is returned instead, which satisfies the two-item example.


## 7. Open question for the product owner

A rule-based Smart Group is created with status `pending_approval`
(`CreateSmartGroup.php:43`), but `SmartGroupController::evaluate` requires
`status === 'active'` and returns 409 otherwise. A rule-based group therefore
does not populate itself until an Academic Administrator approves it.

FR-GRP-05 says a student crossing the threshold joins or leaves "without manual
action". Please confirm whether the approval gate is intended to apply before the
first evaluation, or only to the group's visibility to students.
