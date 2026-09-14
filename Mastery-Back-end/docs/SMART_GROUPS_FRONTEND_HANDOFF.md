# Smart Groups — Frontend Integration Contract & Handoff Specification

**Document Version:** 1.0.0  
**Target Audience:** Frontend Engineering Team (SPA / Web UI)  
**Backend Framework:** Laravel 11.x on PHP 8.3 / PostgreSQL 17  
**Contract Authority:** Verified live against backend implementation, automated feature tests, and Postman suite.

---

## 1. Executive Summary & Purpose

This specification defines the complete, implementation-ready contract for integrating the **Smart Groups** feature into the frontend application. 

Smart Groups provide dynamic, targeted student cohort management to support focused practice, targeted remediation, and collaborative mastery improvement. Groups can be formed:
1. **Manually**: Instructors select specific students from their authorized teaching scope.
2. **Automatically (Rule-Based)**: Instructors define deterministic criteria based on topic mastery thresholds (e.g. `topic_mastery < 60`), which automatically match students within their scope.

---

## 2. Authentication & Authorization Model

All Smart Group API routes require token-based authentication via **Laravel Sanctum**.

### 2.1 Request Headers
Every protected API request must send:
```http
Authorization: Bearer <SANCTUM_BEARER_TOKEN>
Accept: application/json
Content-Type: application/json
```

### 2.2 Roles & Capabilities
| Role Name (Database / Token) | User Category | Permitted Smart Group Operations |
|---|---|---|
| `instructor` | Teaching Staff | View own groups, preview rules, create manual/automatic groups, trigger group evaluation, view scoped students. |
| `Academic Administrator` | Academic Leadership | View all smart groups system-wide, review/approve/reject/archive pending smart groups. |
| `students` | Learner | View own assigned active smart groups, view own topic mastery, view revision plan. |

> [!IMPORTANT]
> **Academic Administrator MFA Requirement**:
> Users with the `Academic Administrator` role require Multi-Factor Authentication (TOTP). Upon calling `POST /api/auth/login`, they receive HTTP `202 Accepted` with a `challenge_id`. They must complete verification via `POST /api/auth/mfa/verify` to obtain their Sanctum bearer token. Instructors and Students receive their bearer token directly upon `POST /api/auth/login` (HTTP 200).

---

## 3. Critical Domain Rules & Architectural Invariants

### 3.1 Topic vs. Module Distinction
* **Topic (`topic_id: UUID`)**: The atomic learning concept. Student mastery scores (`mastery_scores`) are calculated strictly per **Topic**. Smart Group rules evaluate topic mastery. The frontend must always send `topic_id` as a UUID.
* **Module (`module_id: INT`)**: A curricular organizational container. Daily plan items track curricular progress by Module ID.
* **Invariant**: Do **NOT** pass `module_id` to Smart Group rule criteria. Smart Groups only evaluate `topic_id`.

### 3.2 Strict Absence of `course_id`
* Smart Groups are scoped by **Instructor Delivery Scope** (`InstructorScopeGuard`) and **Academic Node Assignment**, **NOT** by a `course_id` column.
* Neither forms nor API request bodies for Smart Groups accept `course_id`. Do not add `course_id` to UI payloads.

### 3.3 The Minimum 2-Student Rule (Non-Negotiable)
* A Smart Group represents a cohort; individual assignments or 1-student tutoring groups are forbidden.
* **Manual Smart Groups**: The instructor must select **at least 2 students** (`students.length >= 2`).
* **Automatic Smart Groups**: The rule evaluation must match **at least 2 students** (`matched_count >= 2`).
* **Frontend UX**:
  - The "Create Group" button **must be disabled** if fewer than 2 students are selected (manual) or fewer than 2 students match the preview (automatic).
  - An inline alert must explicitly state: *"At least 2 students are required to create a Smart Group."*
  - The backend authoritatively enforces this constraint with HTTP 422 if bypassed.

### 3.4 Preview Non-Persistence Guarantee
* Calling `POST /api/instructor/smart-groups/preview` is idempotent and completely read-only.
* It evaluates matching students in real-time within the calling instructor's cohort and returns `{ count, matched_count, student_ids, matching_students }`.
* It writes **zero** records to `mastery_groups` or `smart_group_memberships`.

### 3.5 Membership Immutability for Manual Members
* In manual groups or groups with manual additions (`source = 'manual'`), members remain **static**.
* Automated re-evaluations (scheduled cron or real-time score updates) **only mutate AI-derived members** (`source = 'ai'`). Manual members are never removed by automated rule evaluation.

### 3.6 Non-Destructive Under-Flow Rule
* If an active automatic Smart Group's matching count drops below 2 members due to student mastery improvement (e.g. 3 students improve, leaving only 1 weak student), the backend **does NOT delete or cancel the group**. It remains active with the remaining member until updated or archived by staff.

---

## 4. Smart Group Status Lifecycle

```mermaid
stateDiagram-v2
    [*] --> pending_approval: Instructor creates group (Manual or Automatic)
    pending_approval --> active: Academic Admin approves (POST /api/academic/smart-groups/{id}/review)
    pending_approval --> rejected: Academic Admin rejects
    active --> archived: Academic Admin archives
    active --> [*]
    rejected --> [*]
    archived --> [*]
```

* **Instructor Visibility**: Instructors see all groups they created (`created_by === instructor.id`), including those in `pending_approval`.
* **Student Visibility**: Students **only** see groups with `status === 'active'` in which they are enrolled. Pending, rejected, or archived groups are hidden from students.

---

## 5. API Endpoints Registry & Request/Response Contracts

### 5.1 POST `/api/auth/login`
**Purpose**: Authenticate user and issue initial credentials or MFA challenge.  
**Role**: Public / All Users.  
**Headers**: `Accept: application/json`, `Content-Type: application/json`

#### Request Body
```json
{
  "email": "instructor01@amit.learning",
  "password": "Password123!"
}
```

#### Response 200 OK (Instructor / Student)
```json
{
  "message": "Login successful",
  "token": "10|WBRreKI7kPNyQABxG1dczdFOjTU1bdkAq1ARDfzi2485776a",
  "user": {
    "id": 15,
    "name": "Instructor 01",
    "email": "instructor01@amit.learning",
    "status": "active",
    "role": "instructor",
    "roles": ["instructor"]
  },
  "roles": ["instructor"],
  "role": "instructor"
}
```

#### Response 202 Accepted (Academic Administrator — MFA Required)
```json
{
  "message": "Multi-factor authentication is required.",
  "mfa_required": true,
  "challenge_id": "01a0a032-a183-7190-b45f-8e2057f7d090",
  "setup_required": false,
  "secret": null,
  "otpauth_url": null,
  "demo_mode": true,
  "demo_code": "123456"
}
```

---

### 5.2 POST `/api/auth/mfa/verify`
**Purpose**: Complete TOTP challenge for Academic Administrators.  
**Role**: Academic Administrator.  
**Headers**: `Accept: application/json`, `Content-Type: application/json`

#### Request Body
```json
{
  "challenge_id": "01a0a032-a183-7190-b45f-8e2057f7d090",
  "code": "123456"
}
```

#### Response 200 OK
```json
{
  "message": "MFA verification successful",
  "token": "15|hVRW7EZV97z93DqGv03pIJZ9wC9rAlR2v6dit5Lk86d92cbb",
  "user": {
    "id": 5,
    "name": "Academic Administrator",
    "email": "academic.admin@amit.learning",
    "role": "Academic Administrator",
    "roles": ["Academic Administrator"]
  },
  "roles": ["Academic Administrator"],
  "role": "Academic Administrator"
}
```

---

### 5.3 GET `/api/instructor/smart-groups`
**Purpose**: List smart groups created by the authenticated instructor (paginated).  
**Role**: `instructor`  
**Query Parameters**:
- `page` (integer, optional, default: 1)
- `per_page` (integer, optional, default: 15)

#### Response 200 OK
```json
{
  "success": true,
  "message": "Smart groups retrieved successfully",
  "data": {
    "items": [
      {
        "id": "01a0a035-9230-730f-a8c1-0290b08ee384",
        "name": "Targeted Remediation - Algebra",
        "type": "smart",
        "purpose": "Focus on algebraic expressions",
        "status": "pending_approval",
        "source": "instructor",
        "focus_topic": {
          "id": "01a09f68-d3f8-72dc-8ab3-9a3f98ef6a36",
          "name": "Algebra Basics"
        },
        "created_by": {
          "id": 15,
          "name": "Instructor 01",
          "email": "instructor01@amit.learning"
        },
        "review": {
          "note": null,
          "reviewed_at": null
        },
        "members_count": 4
      }
    ],
    "pagination": {
      "current_page": 1,
      "last_page": 1,
      "per_page": 15,
      "total": 1
    }
  }
}
```

---

### 5.4 GET `/api/instructor/smart-groups/students`
**Purpose**: Retrieve all students enrolled within the calling instructor's delivery scope. Used to populate the student multi-select dropdown for manual group creation.  
**Role**: `instructor`

#### Response 200 OK
```json
{
  "success": true,
  "message": "Scoped students retrieved successfully",
  "data": {
    "items": [
      {
        "id": "01a0a029-73e9-7375-b4ed-9b9b91b48a87",
        "full_name": "Student 01",
        "external_id": "STD-DEMO-01"
      },
      {
        "id": "01a0a029-74b3-7262-9fc0-fe16568e57be",
        "full_name": "Student 02",
        "external_id": "STD-DEMO-02"
      }
    ]
  }
}
```

---

### 5.5 GET `/api/topics`
**Purpose**: List all active curriculum topics. Used for topic selection in both manual and automatic groups.  
**Role**: `instructor`, `Academic Administrator`

#### Response 200 OK
```json
{
  "success": true,
  "message": "Active topics retrieved successfully",
  "data": [
    {
      "id": "01a09f68-d3f8-72dc-8ab3-9a3f98ef6a36",
      "name": "Algebra Basics",
      "status": "active",
      "display_order": 0
    },
    {
      "id": "01a09f68-d3fa-701c-ab20-b401a696c680",
      "name": "Linear Equations",
      "status": "active",
      "display_order": 1
    }
  ]
}
```

---

### 5.6 POST `/api/instructor/smart-groups/preview`
**Purpose**: Pre-evaluate automatic rule conditions against the instructor's student scope. Completely non-persistent.  
**Role**: `instructor`

#### Supported Fields & Operators
- **`operator`**: `"AND"` or `"OR"` (case-insensitive in request).
- **`conditions[].field`**: Must be one of:
  - `"mastery"` or `"topic_mastery"` (0–100 integer)
  - `"mastery_band"` (`"weak"`, `"developing"`, `"strong"`)
  - `"attempt_count"` (integer >= 0)
  - `"last_score"` (0–100 integer)
  - `"last_activity_at"` (date string)
- **`conditions[].operator`**: `"<"`, `"<="`, `">"`, `">="`, `"="`, `"!="`
- **`conditions[].value`**: Numeric or string threshold.
- **`conditions[].topic_id`**: Topic UUID.

#### Request Body
```json
{
  "operator": "AND",
  "conditions": [
    {
      "field": "mastery",
      "operator": "<",
      "value": 60,
      "topic_id": "01a09f68-d3f8-72dc-8ab3-9a3f98ef6a36"
    }
  ]
}
```

#### Response 200 OK
```json
{
  "success": true,
  "message": "Smart group preview generated successfully",
  "data": {
    "count": 4,
    "matched_count": 4,
    "student_ids": [
      "01a0a029-73e9-7375-b4ed-9b9b91b48a87",
      "01a0a029-74b3-7262-9fc0-fe16568e57be",
      "01a0a029-7571-71e1-8758-2d8ad7b4eeb8",
      "01a0a029-762e-7150-b609-fbfd1d16e4b7"
    ],
    "matching_students": [
      {
        "id": "01a0a029-73e9-7375-b4ed-9b9b91b48a87",
        "full_name": "Student 01",
        "external_id": "STD-DEMO-01"
      },
      {
        "id": "01a0a029-74b3-7262-9fc0-fe16568e57be",
        "full_name": "Student 02",
        "external_id": "STD-DEMO-02"
      }
    ]
  }
}
```

#### Response 422 Unprocessable Content (Invalid Field / Operator)
```json
{
  "message": "The selected conditions.0.field is invalid.",
  "errors": {
    "conditions.0.field": [
      "The selected conditions.0.field is invalid."
    ]
  }
}
```

---

### 5.7 POST `/api/instructor/smart-groups` (Creation)
**Purpose**: Create either a Manual or Automatic Smart Group.  
**Role**: `instructor`

#### Mode A: Manual Creation Payload
Must contain `students` (minimum 2 student UUIDs).
```json
{
  "name": "Algebra Study Group Alpha",
  "purpose": "Targeted remediation for struggling students",
  "topic_id": "01a09f68-d3f8-72dc-8ab3-9a3f98ef6a36",
  "students": [
    "01a0a029-73e9-7375-b4ed-9b9b91b48a87",
    "01a0a029-74b3-7262-9fc0-fe16568e57be"
  ]
}
```

#### Mode B: Automatic Creation Payload
Must contain `operator` and `conditions` (evaluating to at least 2 matching students).
```json
{
  "name": "Auto Remediation - Algebra",
  "purpose": "Automated cohort for mastery score below 60%",
  "topic_id": "01a09f68-d3f8-72dc-8ab3-9a3f98ef6a36",
  "operator": "AND",
  "conditions": [
    {
      "field": "mastery",
      "operator": "<",
      "value": 60,
      "topic_id": "01a09f68-d3f8-72dc-8ab3-9a3f98ef6a36"
    }
  ]
}
```

#### Response 201 Created
```json
{
  "success": true,
  "message": "Smart Group submitted for Academic Administrator approval",
  "data": {
    "id": "01a0a035-9230-730f-a8c1-0290b08ee384",
    "name": "Auto Remediation - Algebra",
    "type": "smart",
    "purpose": "Automated cohort for mastery score below 60%",
    "status": "pending_approval",
    "source": "instructor",
    "focus_topic": {
      "id": "01a09f68-d3f8-72dc-8ab3-9a3f98ef6a36",
      "name": "Algebra Basics"
    },
    "created_by": {
      "id": 15,
      "name": "Instructor 01",
      "email": "instructor01@amit.learning"
    },
    "review": {
      "note": null,
      "reviewed_at": null
    },
    "members_count": 4,
    "rules": [
      {
        "id": "01a0a035-9233-722a-9e12-4211119c8322",
        "version": 1,
        "rule_definition": {
          "operator": "AND",
          "conditions": [
            {
              "field": "mastery",
              "value": 60,
              "operator": "<",
              "topic_id": "01a09f68-d3f8-72dc-8ab3-9a3f98ef6a36"
            }
          ]
        },
        "is_active": true
      }
    ],
    "memberships": [
      {
        "id": "01a0a035-9236-701a-8e2b-1192039ab384",
        "student_id": "01a0a029-73e9-7375-b4ed-9b9b91b48a87",
        "student_name": "Student 01",
        "source": "ai",
        "added_by": null,
        "evaluation_id": null,
        "matched_at": "2026-09-14T13:57:38.000000Z"
      },
      {
        "id": "01a0a035-9237-701a-8e2b-1192039ab385",
        "student_id": "01a0a029-74b3-7262-9fc0-fe16568e57be",
        "student_name": "Student 02",
        "source": "ai",
        "added_by": null,
        "evaluation_id": null,
        "matched_at": "2026-09-14T13:57:38.000000Z"
      }
    ]
  }
}
```

#### Rejection 422 (Manual: Fewer than 2 students)
```json
{
  "message": "The students field must have at least 2 items.",
  "errors": {
    "students": [
      "The students field must have at least 2 items."
    ]
  }
}
```

#### Rejection 422 (Automatic: Fewer than 2 matching students)
```json
{
  "success": false,
  "message": "Automatic smart group requires at least 2 matching students."
}
```

---

### 5.8 GET `/api/instructor/smart-groups/{group}`
**Purpose**: Retrieve full details, rules, evaluations, and current student memberships of a specific group.  
**Role**: `instructor` (must be creator or scoped), `Academic Administrator`

#### Response 200 OK
```json
{
  "success": true,
  "message": "Smart group retrieved successfully",
  "data": {
    "id": "01a0a035-9230-730f-a8c1-0290b08ee384",
    "name": "Auto Remediation - Algebra",
    "type": "smart",
    "purpose": "Automated cohort for mastery score below 60%",
    "status": "active",
    "source": "instructor",
    "review": {
      "note": "Approved by academic leadership",
      "reviewed_at": "2026-09-14T13:57:42.000000Z"
    },
    "rules": [
      {
        "id": "01a0a035-9233-722a-9e12-4211119c8322",
        "version": 1,
        "rule_definition": {
          "operator": "AND",
          "conditions": [
            {
              "field": "mastery",
              "operator": "<",
              "value": 60,
              "topic_id": "01a09f68-d3f8-72dc-8ab3-9a3f98ef6a36"
            }
          ]
        },
        "is_active": true
      }
    ],
    "evaluations": [
      {
        "id": "01a0a035-a102-71c4-92ea-2009218bc19a",
        "rule_version": 1,
        "trigger": "approval",
        "status": "completed",
        "matched_count": 4
      }
    ],
    "memberships": [
      {
        "id": "01a0a035-a103-71c4-92ea-2009218bc19b",
        "student_id": "01a0a029-73e9-7375-b4ed-9b9b91b48a87",
        "student_name": "Student 01",
        "source": "ai",
        "added_by": null,
        "evaluation_id": "01a0a035-a102-71c4-92ea-2009218bc19a",
        "matched_at": "2026-09-14T13:57:42.000000Z"
      }
    ]
  }
}
```

#### Response 403 Forbidden (IDOR Protection)
Occurs when an instructor attempts to view a group belonging to another instructor without shared delivery scope.
```json
{
  "message": "This action is unauthorized."
}
```

---

### 5.9 POST `/api/instructor/smart-groups/{group}/evaluate`
**Purpose**: Manually re-evaluate an active Smart Group's rule definition against current student mastery scores.  
**Role**: `instructor` (must be creator or scoped)  
**Constraint**: Group must be in `active` status. If in `pending_approval`, returns HTTP 409 Conflict (`"Only approved Smart Groups can be evaluated."`).

#### Response 200 OK
```json
{
  "success": true,
  "message": "Smart group evaluated successfully",
  "data": {
    "id": "01a0a035-9230-730f-a8c1-0290b08ee384",
    "matched_count": 4
  }
}
```

---

### 5.10 POST `/api/academic/smart-groups/{group}/review`
**Purpose**: Approve, reject, or archive a Smart Group.  
**Role**: `Academic Administrator`  
**Headers**: Bearer token of user with `Academic Administrator` role.

#### Request Body
```json
{
  "decision": "approve",
  "note": "Approved for targeted cohort intervention"
}
```
*Allowed values for `decision`*: `"approve"`, `"reject"`, `"archive"`

#### Response 200 OK
```json
{
  "success": true,
  "message": "Smart Group lifecycle updated successfully",
  "data": {
    "id": "01a0a035-9230-730f-a8c1-0290b08ee384",
    "name": "Auto Remediation - Algebra",
    "status": "active",
    "review": {
      "note": "Approved for targeted cohort intervention",
      "reviewed_at": "2026-09-14T13:57:42.000000Z"
    },
    "members_count": 4
  }
}
```

---

### 5.11 GET `/api/student/smart-groups`
**Purpose**: Return active Smart Groups where the authenticated student is currently enrolled.  
**Role**: `students`

#### Response 200 OK
```json
{
  "success": true,
  "message": "Your active Smart Groups retrieved successfully",
  "data": {
    "items": [
      {
        "id": "01a0a035-a103-71c4-92ea-2009218bc19b",
        "joined_at": "2026-09-14T13:57:42.000000Z",
        "source": "ai",
        "group": {
          "id": "01a0a035-9230-730f-a8c1-0290b08ee384",
          "name": "Auto Remediation - Algebra",
          "purpose": "Automated cohort for mastery score below 60%",
          "source": "instructor",
          "topic": "Algebra Basics"
        }
      }
    ]
  }
}
```

---

### 5.12 GET `/api/student/mastery`
**Purpose**: List the student's mastery score and performance band across topics.  
**Role**: `students`

#### Response 200 OK
```json
{
  "data": [
    {
      "id": "01a0a029-73f1-7299-bb01-0988019ab384",
      "topic_id": "01a09f68-d3f8-72dc-8ab3-9a3f98ef6a36",
      "score": 45,
      "band": "weak",
      "confidence": 0.8,
      "evidence_count": 4,
      "calculated_at": "2026-09-14T13:44:24.000000Z"
    }
  ]
}
```

---

### 5.13 GET `/api/student/revision-plan`
**Purpose**: Retrieve current personalized study plan for the student.  
**Role**: `students`

#### Response 200 OK
```json
{
  "success": true,
  "message": "Revision plan retrieved successfully",
  "data": {
    "id": "01a0a029-73f5-701a-8e2b-1192039ab384",
    "student_id": "01a0a029-73e9-7375-b4ed-9b9b91b48a87",
    "status": "active",
    "items": []
  }
}
```

---

## 6. Frontend Screen Architecture & User Flows

```
┌─────────────────────────────────────────────────────────────┐
│                    INSTRUCTOR PORTAL                        │
├──────────────────────────────┬──────────────────────────────┤
│ Screen 1: Smart Groups List  │ Screen 2: Group Details View │
│ - Paginated list of groups   │ - Name, topic, status badge  │
│ - Filter by status           │ - Rule criteria summary      │
│ - "Create Smart Group" CTA   │ - Member table (manual vs ai)│
│                              │ - "Re-evaluate" CTA button   │
├──────────────────────────────┴──────────────────────────────┤
│ Screen 3: Create Smart Group (Modal / Stepper)               │
│ - Step 1: Basic Info (Name, Purpose, Topic Selector)        │
│ - Step 2: Mode Toggle (Manual vs. Automatic)                │
│   ├── Manual: Scoped Student Multi-Select (Min 2)           │
│   └── Automatic: Rule Builder + "Preview Matches" Button    │
│ - Step 3: Match Validation & Submission Confirmation        │
└─────────────────────────────────────────────────────────────┘

┌─────────────────────────────────────────────────────────────┐
│                 ACADEMIC ADMINISTRATOR                      │
├─────────────────────────────────────────────────────────────┤
│ Screen 4: Pending Approval Queue                            │
│ - List of pending groups across all instructors             │
│ - Action buttons: "Approve", "Reject", "Archive"            │
│ - Review modal with optional feedback note                  │
└─────────────────────────────────────────────────────────────┘

┌─────────────────────────────────────────────────────────────┐
│                       STUDENT PORTAL                        │
├──────────────────────────────┬──────────────────────────────┤
│ Screen 5: My Smart Groups    │ Screen 6: My Topic Mastery   │
│ - Cards of active groups     │ - Topic list with scores     │
│ - Topic and joined date      │ - Mastery bands (Weak/Strong)│
└──────────────────────────────┴──────────────────────────────┘
```

---

## 7. Step-by-Step UI Workflows

### 7.1 Manual Group Creation Flow
```mermaid
sequenceDiagram
    autonumber
    actor Instructor
    participant UI as Frontend UI
    participant API as Laravel API

    Instructor->>UI: Click "Create Smart Group"
    UI->>Instructor: Render form (Name, Purpose, Topic)
    Instructor->>UI: Select "Manual Mode"
    UI->>API: GET /api/instructor/smart-groups/students
    API-->>UI: Return scoped students [{ id, full_name }]
    UI->>Instructor: Render multi-select student picker
    Instructor->>UI: Selects students
    alt Selected count < 2
        UI->>UI: Disable "Create Group" button, show inline alert: "Minimum 2 students required"
    else Selected count >= 2
        UI->>UI: Enable "Create Group" button
        Instructor->>UI: Click "Create Group"
        UI->>API: POST /api/instructor/smart-groups with { name, topic_id, students: [...] }
        API-->>UI: HTTP 201 Created (status: pending_approval)
        UI->>Instructor: Show success toast: "Group submitted for Academic Administrator approval"
        UI->>UI: Navigate to Smart Groups List
    end
```

---

### 7.2 Automatic Group Creation Flow
```mermaid
sequenceDiagram
    autonumber
    actor Instructor
    participant UI as Frontend UI
    participant API as Laravel API

    Instructor->>UI: Select "Automatic Mode"
    Instructor->>UI: Select Topic (e.g. "Algebra Basics")
    Instructor->>UI: Configure Rule: Field="mastery", Operator="<", Value=60
    Instructor->>UI: Click "Preview Matches"
    UI->>API: POST /api/instructor/smart-groups/preview with { operator: "AND", conditions: [...] }
    API-->>UI: Return { count: 4, matched_count: 4, matching_students: [...] }
    UI->>Instructor: Display matching student chips & count (4 matched)
    alt Matched count < 2
        UI->>UI: Disable "Create Group" button, show warning: "Rule must match at least 2 students"
    else Matched count >= 2
        UI->>UI: Enable "Create Group" button
        Instructor->>UI: Click "Create Group"
        UI->>API: POST /api/instructor/smart-groups with { name, topic_id, operator: "AND", conditions: [...] }
        API-->>UI: HTTP 201 Created (status: pending_approval, members_count: 4)
        UI->>Instructor: Toast: "Smart Group created and queued for approval"
        UI->>UI: Navigate to Group Details
    end
```

---

### 7.3 Automated Re-Evaluation Flow (Dynamic Threshold Crossing)
```mermaid
sequenceDiagram
    autonumber
    participant Student as Student Activity
    participant API as Backend (Events/Jobs)
    participant Group as Smart Group Memberships
    participant UI as Frontend UI

    Student->>API: Submits quiz / assessment
    API->>API: Recalculates Topic Mastery (e.g. Student 01 score: 55 -> 72)
    API->>API: Fires MasteryScoreChanged Event
    API->>Group: Re-evaluates active smart groups
    Note over Group: Student 01 (score 72) leaves "< 60" group<br/>Student 08 (score 58) joins "< 60" group<br/>Manual members remain static!
    UI->>API: GET /api/instructor/smart-groups/{id}
    API-->>UI: Returns updated memberships list
    UI->>UI: Re-renders members table reflecting latest additions/departures
```

---

## 8. UI State Requirements Matrix

| Screen / Component | Loading State | Empty State | Error State | Disabled Conditions | Confirmation Required? |
|---|---|---|---|---|---|
| **Smart Groups List** | Skeleton cards or table loader | "No Smart Groups created yet. Create one to begin targeted cohort learning." | Banner alert with "Retry" button | Pagination buttons when on first/last page | No |
| **Student Multi-Select** | Spinner inside dropdown | "No students found in your assigned delivery scope." | "Unable to load student roster." | Disabled if topics failed to load | No |
| **Rule Preview Button** | Button spinner + text "Analyzing cohort..." | "0 students match this criterion." | Inline error message from API (e.g. invalid threshold) | Disabled until Topic and Operator are selected | No |
| **Create Group Button** | Button spinner + "Submitting..." | N/A | Alert showing API rejection reason (e.g. 422 message) | **Disabled when: selected students < 2 (manual) OR preview count < 2 (auto)** | No |
| **Re-evaluate Action** | Spinner on button + "Evaluating..." | N/A | Toast: "Evaluation failed. Group must be in active status." | **Disabled if `group.status !== 'active'`** | Yes: "Re-evaluate this group now against current student scores?" |
| **Academic Admin Review** | Overlay spinner | "No groups currently awaiting review." | Toast: "Decision could not be recorded." | Disabled while decision request is pending | Yes: "Approve this group and enroll initial matching students?" |

---

## 9. Global Error Contract

The backend uses standard Laravel API error conventions:

| HTTP Code | Scenario | Backend Response Format | Recommended Frontend Action |
|---|---|---|---|
| `401 Unauthorized` | Missing or expired token | `{"message": "Unauthenticated."}` | Clear local token and redirect to `/login`. |
| `403 Forbidden` | Accessing another instructor's group (IDOR) or student calling instructor route | `{"message": "This action is unauthorized."}` | Display 403 Forbidden page or error toast: "You do not have permission to view or modify this group." |
| `404 Not Found` | Invalid or deleted Group UUID | `{"message": "The route ... could not be found."}` | Render standard 404 page: "Smart Group does not exist." |
| `409 Conflict` | Attempting to evaluate a group in `pending_approval` status | `{"success": false, "message": "Only approved Smart Groups can be evaluated."}` | Show warning toast and disable the "Evaluate" action until approved. |
| `422 Unprocessable` | Validation error (e.g. < 2 students, invalid operator) | `{"message": "The given data was invalid.", "errors": {"students": ["The students field must have at least 2 items."]}}` | Highlight offending input field in red with backend error message displayed below it. |
| `500 Server Error` | Unexpected backend failure | `{"message": "Server Error"}` | Display generic error modal with "Contact Support" link. |

---

## 10. Database-to-Frontend Entity Mapping

### 10.1 Active Frontend Entities
| Database Table | Model | Frontend Interface Name | Key Attributes for UI |
|---|---|---|---|
| `mastery_groups` | `MasteryGroup` | `SmartGroup` | `id`, `name`, `type` (`'smart'`), `purpose`, `status`, `source`, `created_by`, `review` |
| `smart_group_rules` | `SmartGroupRule` | `SmartGroupRule` | `id`, `version`, `rule_definition` (`{ operator, conditions }`), `is_active` |
| `smart_group_memberships` | `SmartGroupMembership` | `SmartGroupMembership` | `id`, `student_id`, `student_name`, `source` (`'manual'` vs `'ai'`), `matched_at` |
| `smart_group_evaluations` | `SmartGroupEvaluation` | `SmartGroupEvaluation` | `id`, `rule_version`, `trigger` (`'manual'`, `'approval'`, etc.), `status`, `matched_count` |
| `topics` | `Topic` | `TopicOption` | `id`, `name` |

### 10.2 Supporting Integration Tables (Backend Only)
The four newly created tables supporting the AI Roadmap are currently internal backend schemas:
- `daily_plans`
- `daily_plan_items`
- `smart_group_practice_exams`
- `assessment_embeddings`

> [!NOTE]
> **Integration Status**: **Backend-only for now — no frontend integration required.**  
> Do not attempt to query or build screens for these four tables directly. Practice exams and AI daily plans will be linked through subsequent endpoint iterations.

---

## 11. Postman Verification & Testing Guide

A dedicated Postman collection and environment file are maintained in the repository:
- **Collection**: [`postman/Mastery_Smart_Groups.postman_collection.json`](file:///d:/Amit-Camb-LMS/ahmed/AMIT-LMS-Mastery/Mastery-Back-end/postman/Mastery_Smart_Groups.postman_collection.json)
- **Environment**: [`postman/Mastery_Environment.postman_environment.json`](file:///d:/Amit-Camb-LMS/ahmed/AMIT-LMS-Mastery/Mastery-Back-end/postman/Mastery_Environment.postman_environment.json)

### Running Automated Newman Verification
Frontend engineers can run the entire automated API suite locally with:
```powershell
npx --yes newman run postman/Mastery_Smart_Groups.postman_collection.json -e postman/Mastery_Environment.postman_environment.json
```
**Current Verification Baseline**: 38 requests, 38 assertions, **100% Pass Rate**.

### Available Test Credentials (Seeded Database)
- **Instructor**: `instructor01@amit.learning` / `12345678`
- **Student**: `student01@amit.learning` / `12345678`
- **Academic Administrator**: `academic.admin@amit.learning` / `12345678` (TOTP MFA demo code: `123456`)
- **Other Instructor (for IDOR testing)**: `instructor02@amit.learning` / `12345678`

---

## 12. Frontend Implementation Checklist

Use this checklist to track frontend integration progress:

- [ ] **Authentication & Roles**
  - [ ] Sanctum token stored securely (session / secure cookie / memory)
  - [ ] Role check utility (`user.roles.includes('instructor')`, etc.)
  - [ ] Academic Admin TOTP MFA step implemented
- [ ] **Instructor Smart Groups Dashboard**
  - [ ] Paginated list view (`GET /api/instructor/smart-groups`)
  - [ ] Status badge tags (`pending_approval`: yellow, `active`: green, `rejected`: red, `archived`: gray)
  - [ ] Search / filter controls
- [ ] **Group Details Screen**
  - [ ] Group summary (Name, purpose, focus topic, review note)
  - [ ] Rule criteria summary card (Operator, field, threshold)
  - [ ] Memberships data table with `source` column badge (`manual`: blue, `ai`: purple)
  - [ ] "Re-evaluate Group" button with confirmation modal (disabled unless `status === 'active'`)
- [ ] **Manual Group Creation Modal**
  - [ ] Name & Purpose input fields
  - [ ] Topic dropdown selector (`GET /api/topics`)
  - [ ] Scoped student multi-select picker (`GET /api/instructor/smart-groups/students`)
  - [ ] Validation: Button disabled if selected students < 2
- [ ] **Automatic Group Creation & Preview**
  - [ ] Logical Operator selector (`AND` / `OR`)
  - [ ] Field selector (`mastery`, `mastery_band`, `attempt_count`, etc.)
  - [ ] Comparison operator selector (`<`, `<=`, `>`, `>=`, `=`)
  - [ ] Threshold value input (e.g. `60`)
  - [ ] "Preview Matches" button (`POST /api/instructor/smart-groups/preview`)
  - [ ] Matching students chips/list rendered in preview drawer
  - [ ] Validation: Button disabled if matched count < 2
- [ ] **Academic Administrator Review Screen**
  - [ ] Review pending queue (`GET /api/academic/smart-groups`)
  - [ ] "Approve" / "Reject" / "Archive" modal actions (`POST /api/academic/smart-groups/{group}/review`)
- [ ] **Student Views**
  - [ ] Student active smart groups list (`GET /api/student/smart-groups`)
  - [ ] Student topic mastery cards (`GET /api/student/mastery`)
- [ ] **Resilience & UX States**
  - [ ] Loading spinners on all asynchronous queries
  - [ ] Friendly empty state illustrations
  - [ ] Field-level 422 error display
  - [ ] 403 Forbidden interceptor for IDOR prevention
