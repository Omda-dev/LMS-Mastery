# AMIT Mastery AI Services Integration Specification
## Feature 1: Daily Plan AI Generator | Feature 2: Smart Group AI Engine

This document defines the exact data contracts, input schemas, output schemas, operational workflows, and security guardrails between the **Laravel Backend** and the **Python AI Services** for:
1. **Student Daily Plan Generation (`MST-E11`)**
2. **Smart Group Proposal & Evaluation Engine**

---

# PART 1: DAILY PLAN AI SERVICE (`MST-E11`)

## 1.1 Architecture & Responsibility Separation

The Daily Plan is strictly a **one-day study plan** generated for a single target date (`plan_date`).

```mermaid
sequenceDiagram
    autonumber
    actor Student
    participant Backend as Laravel Backend
    participant AI as Python AI Service (Port 8003 or Configured)
    participant DB as PostgreSQL (Mastery DB)

    Student->>Backend: POST /api/student/daily-plan/generate { "date": "2026-09-15" }
    Backend->>DB: Fetch student profile, capacity, enrollments, sessions, mastery, exams, backlog
    Backend->>Backend: DailyPlanContextBuilder::buildContext()
    
    alt AI Service Enabled & Responsive
        Backend->>AI: POST /api/v1/planning/generate (Context Payload)
        Note over AI: Analyzes study patterns,<br/>optimizes session selection,<br/>allocates minutes within capacity
        AI-->>Backend: 200 OK (JSON Plan Items)
        Backend->>Backend: DailyPlanValidator::validate()
        Note over Backend: Validates session IDs exist in scope,<br/>enforces capacity cap, ensures pinned items survive
    else AI Disabled, Timeout (8s), or Invalid JSON
        Backend->>Backend: Fallback to Deterministic Greedy Scheduler
    end

    Backend->>DB: Save DailyPlan & DailyPlanItems in DB Transaction
    Backend-->>Student: 201 Created (DailyPlanResource)
```

### Critical Boundaries:
- **Backend owns**: Student identity, accessible curriculum, candidate eligibility, authoritative priority calculations, daily capacity ceiling, and pinned items.
- **AI owns**: Intelligent ranking and duration allocation within the provided candidate items and capacity ceiling.
- **AI must NEVER**:
  - Invent fictional `session_id`s or UUIDs not present in the input.
  - Return items that exceed the student's `capacity_minutes`.
  - Delete, omit, or modify instructor-pinned items (`is_pinned: true`).
  - Pre-generate multi-day or weekly calendars.

---

## 1.2 Backend to AI: Input Payload Specification

When the backend calls the AI service, it sends a `POST` request to `config('daily_plan.base_url') . '/api/v1/planning/generate'` with the following JSON body:

### Endpoint:
- **Method**: `POST`
- **Path**: `/api/v1/planning/generate`
- **Headers**:
  - `Content-Type: application/json`
  - `Accept: application/json`
  - `X-Mastery-Service: DailyPlanner`

### Full Input JSON Schema:
```json
{
  "target_date": "2026-09-15",
  "student": {
    "id": "9d9014ab-5b23-4df4-8d48-8dfca381014a",
    "name": "Ahmed Hesham",
    "available_minutes_per_day": 120,
    "available_study_days": ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"],
    "current_group_id": "8c3045ab-1234-4bc1-9000-7dfca381001b",
    "current_course_id": "7b2034cd-5678-4ef2-8000-6efba271002c"
  },
  "capacity_minutes": 120,
  "accessible_sessions": [
    {
      "session_id": "11111111-2222-3333-4444-555555555555",
      "module_id": 3,
      "title": "React Component Lifecycle & Hooks",
      "sequence": 4,
      "estimated_minutes": 45,
      "content_status": "published",
      "is_unlocked": true,
      "progress": {
        "is_completed": false,
        "watch_percentage": 25.5,
        "last_accessed_at": "2026-09-14T18:30:00Z"
      },
      "topics": [
        {
          "id": "aaaa1111-bb22-cc33-dd44-eeee55556666",
          "name": "useEffect & Dependency Arrays",
          "weight": 0.8
        }
      ]
    },
    {
      "session_id": "22222222-3333-4444-5555-666666666666",
      "module_id": 3,
      "title": "State Management with Zustand",
      "sequence": 5,
      "estimated_minutes": 60,
      "content_status": "published",
      "is_unlocked": true,
      "progress": {
        "is_completed": false,
        "watch_percentage": 0,
        "last_accessed_at": null
      },
      "topics": [
        {
          "id": "bbbb2222-cc33-dd44-ee55-ffff66667777",
          "name": "Global State Management",
          "weight": 1.0
        }
      ]
    }
  ],
  "upcoming_exams": [
    {
      "assessment_id": "33333333-4444-5555-6666-777777777777",
      "title": "Frontend Core Midterm Exam",
      "type": "exam",
      "scheduled_date": "2026-09-20",
      "days_until_exam": 5,
      "topics": ["aaaa1111-bb22-cc33-dd44-eeee55556666"]
    }
  ],
  "weak_topics": [
    {
      "topic_id": "aaaa1111-bb22-cc33-dd44-eeee55556666",
      "topic_name": "useEffect & Dependency Arrays",
      "mastery_score": 48.5,
      "mastery_band": "needs_revision"
    }
  ],
  "carried_over_items": [
    {
      "item_id": "99999999-aaaa-bbbb-cccc-dddddddddddd",
      "session_id": "11111111-2222-3333-4444-555555555555",
      "module_id": 3,
      "title": "React Component Lifecycle & Hooks",
      "activity_type": "study_session",
      "estimated_minutes": 45,
      "priority": 0,
      "status": "pending",
      "scheduled_date": "2026-09-14"
    }
  ],
  "pinned_items": [
    {
      "item_id": "88888888-bbbb-cccc-dddd-eeeeeeeeeeee",
      "session_id": "11111111-2222-3333-4444-555555555555",
      "module_id": 3,
      "title": "Mandatory Lab Review: Hooks",
      "activity_type": "practice",
      "estimated_minutes": 30,
      "priority": 0,
      "is_pinned": true,
      "pinned_by": "instructor-user-uuid"
    }
  ],
  "candidate_items": [
    {
      "session_id": "11111111-2222-3333-4444-555555555555",
      "module_id": 3,
      "title": "React Component Lifecycle & Hooks",
      "activity_type": "study_session",
      "estimated_minutes": 45,
      "priority": 0,
      "priority_reason": "Exam within 5 days (<= 7 days)",
      "is_pinned": true
    },
    {
      "session_id": "11111111-2222-3333-4444-555555555555",
      "module_id": 3,
      "title": "Practice Quiz: useEffect & Lifecycle",
      "activity_type": "practice",
      "estimated_minutes": 30,
      "priority": 0,
      "priority_reason": "Exam within 5 days (<= 7 days)",
      "is_pinned": false
    },
    {
      "session_id": "22222222-3333-4444-5555-666666666666",
      "module_id": 3,
      "title": "State Management with Zustand",
      "activity_type": "study_session",
      "estimated_minutes": 60,
      "priority": 1,
      "priority_reason": "Upcoming sequential session",
      "is_pinned": false
    }
  ]
}
```

---

## 1.3 AI to Backend: Output Payload Specification

The AI service must respond with `200 OK` and a structured JSON body matching either `{ "plan_items": [ ... ] }` or a direct array `[ ... ]`.

### Required Output Schema:
```json
{
  "plan_items": [
    {
      "session_id": "11111111-2222-3333-4444-555555555555",
      "module_id": 3,
      "title": "React Component Lifecycle & Hooks",
      "activity_type": "study_session",
      "estimated_minutes": 45,
      "priority": 0,
      "is_pinned": true,
      "notes": "Mandatory instructor item. Critical review for exam in 5 days."
    },
    {
      "session_id": "11111111-2222-3333-4444-555555555555",
      "module_id": 3,
      "title": "Practice Quiz: useEffect & Lifecycle",
      "activity_type": "practice",
      "estimated_minutes": 30,
      "priority": 0,
      "is_pinned": false,
      "notes": "Reinforces weak topic (48.5% mastery) before upcoming exam."
    },
    {
      "session_id": "22222222-3333-4444-5555-666666666666",
      "module_id": 3,
      "title": "State Management with Zustand",
      "activity_type": "study_session",
      "estimated_minutes": 45,
      "priority": 1,
      "is_pinned": false,
      "notes": "Next sequential topic. Fitted within remaining daily capacity."
    }
  ],
  "reasoning_summary": "Prioritized mandatory lab and exam preparation for the midterm in 5 days, followed by introducing Zustand within the 120-minute daily budget."
}
```

### Output Field Validation Rules:
| Field | Type | Required | Description & Constraints |
| :--- | :--- | :---: | :--- |
| `session_id` | `UUID` | **Yes** | **Must** match an existing `session_id` from `candidate_items`. Any unseen UUID is discarded. |
| `module_id` | `Integer` | No | Integer ID representing curriculum module (or `null`). String IDs fail validation. |
| `title` | `String` | **Yes** | Human-readable title of the learning activity (max 255 chars). |
| `activity_type` | `String` | **Yes** | Allowed: `study_session`, `practice`, `exam_prep`, `revision`. |
| `estimated_minutes` | `Integer` | **Yes** | Duration in minutes ($1 \le \text{minutes} \le \text{capacity}$). Sum of all items must not exceed `capacity_minutes`. |
| `priority` | `Integer` \| `null` | **Yes** | Must be strictly `0`, `1`, `2`, or `null`. Backend enforces authoritative value if divergent. |
| `is_pinned` | `Boolean` | No | Must preserve `true` if item was in `pinned_items`. AI cannot create new pinned items. |
| `notes` | `String` | No | Short AI explanation for student motivation and pedagogical clarity. |

---

# PART 2: SMART GROUP AI ENGINE

## 2.1 Architecture & Responsibility Separation

A **Smart Group** is a dynamic student cohort defined by boolean rules (e.g. topic mastery $< 70\%$, inactive for $> 7$ days).

The AI service can analyze cross-cohort learning analytics, identify struggling or high-performing cohorts, and submit Smart Group proposals to the backend via the inbound AI API.

```mermaid
sequenceDiagram
    autonumber
    participant AI as Python AI Engine (QB / ChatBot / Analytics)
    participant Backend as Laravel Backend (/api/ai/smart-groups)
    participant DB as PostgreSQL DB
    actor Admin as Academic Administrator

    AI->>DB: Read topic_mastery, student_session_progress, assessment_attempts
    Note over AI: Detects 15 students failing<br/>Topic "React Hooks" (score < 60%)
    AI->>Backend: POST /api/ai/smart-groups (Rule Definition Proposal)
    
    Backend->>Backend: StoreAiSmartGroupRequest::validate()
    Backend->>Backend: SmartGroupSignature::for() (Duplicate check)
    Backend->>Backend: SmartGroupRuleEvaluator::evaluateDefinition()
    
    alt Matched Students >= 2
        Backend->>DB: Insert mastery_groups (source='ai', status='pending_approval')
        Backend->>DB: Create initial memberships (source='ai')
        Backend->>Admin: Send InAppNotification ("Smart Group needs review")
        Backend-->>AI: 201 Created (SmartGroupResource)
    else Matched Students < 2
        Backend-->>AI: 422 Unprocessable Entity ("Automatic smart group requires at least 2 matching students.")
    end

    Admin->>Backend: POST /api/academic/smart-groups/{id}/approve
    Backend->>DB: status = 'active'
```

---

## 2.2 Inbound API for AI to Propose a Smart Group

### Endpoint:
- **Method**: `POST`
- **Path**: `/api/ai/smart-groups` (also available as `/api/chatbot/ai/smart-groups`)
- **Headers**:
  - `Authorization: Bearer <API_OR_SERVICE_SANCTUM_TOKEN>`
  - `Content-Type: application/json`
  - `Accept: application/json`

### Request Body Schema:
```json
{
  "name": "Struggling Students: Async JavaScript & Promises",
  "purpose": "Automated cohort of students scoring below 60% on asynchronous programming for targeted remedial labs.",
  "operator": "AND",
  "focus_topic_id": "aaaa1111-bb22-cc33-dd44-eeee55556666",
  "delivery_scope_id": null,
  "conditions": [
    {
      "field": "topic_mastery",
      "operator": "<",
      "value": 60,
      "topic_id": "aaaa1111-bb22-cc33-dd44-eeee55556666"
    },
    {
      "field": "attempt_count",
      "operator": ">=",
      "value": 2,
      "topic_id": null
    }
  ]
}
```

### Supported Fields & Operators:

| Condition Field (`field`) | Allowed Operators (`operator`) | Value Type (`value`) | Requires `topic_id`? | Description |
| :--- | :---: | :---: | :---: | :--- |
| `topic_mastery` | `<`, `<=`, `>`, `>=`, `==` | Float / Int ($0 - 100$) | **Yes** | Evaluates student mastery in a specific topic. |
| `mastery` | `<`, `<=`, `>`, `>=`, `==` | Float / Int ($0 - 100$) | No | Evaluates student aggregate course mastery score. |
| `mastery_band` | `==`, `!=` | String (`struggling`, `needs_revision`, `proficient`, `mastered`) | Optional | Evaluates categorical mastery band. |
| `last_activity_at` | `<`, `>` | ISO 8601 String or days integer | No | Days since student last viewed a session or took a quiz. |
| `attempt_count` | `<`, `<=`, `>`, `>=`, `==` | Integer | Optional | Number of attempts taken by the student. |
| `last_score` | `<`, `<=`, `>`, `>=`, `==` | Float / Int ($0 - 100$) | Optional | Score on the most recent assessment attempt. |

### Logical Operators:
- `operator`: `"AND"` or `"OR"` (Enum: `SmartGroupLogicalOperatorEnum`)

---

## 2.3 Backend Responses to AI

### Success Response (`201 Created`):
```json
{
  "success": true,
  "message": "Smart Group proposal received and queued for Academic Administrator approval",
  "data": {
    "id": "77777777-8888-9999-0000-111122223333",
    "name": "Struggling Students: Async JavaScript & Promises",
    "purpose": "Automated cohort of students scoring below 60% on asynchronous programming for targeted remedial labs.",
    "type": "smart",
    "status": "pending_approval",
    "source": "ai",
    "focus_topic_id": "aaaa1111-bb22-cc33-dd44-eeee55556666",
    "rules": [
      {
        "id": "rule-uuid-1",
        "operator": "AND",
        "rule_definition": {
          "operator": "AND",
          "conditions": [
            {
              "field": "topic_mastery",
              "operator": "<",
              "value": 60,
              "topic_id": "aaaa1111-bb22-cc33-dd44-eeee55556666"
            }
          ]
        }
      }
    ],
    "members_count": 14,
    "created_at": "2026-09-15T14:30:00Z"
  }
}
```

### Duplicate Proposal (`409 Conflict`):
If a Smart Group with identical condition signatures already exists:
```json
{
  "success": false,
  "message": "A matching Smart Group proposal already exists.",
  "meta": {
    "group_id": "77777777-8888-9999-0000-111122223333",
    "status": "pending_approval"
  }
}
```

### Insufficient Matching Students (`422 Unprocessable Entity`):
If evaluating the rule matches 0 or 1 student:
```json
{
  "success": false,
  "message": "Automatic smart group requires at least 2 matching students."
}
```

---

# PART 3: IMPLEMENTATION CHECKLIST FOR AI ENGINEERS

When deploying the AI services:

- [ ] **Daily Plan Endpoint**: Expose `POST /api/v1/planning/generate` in your FastAPI / Python runner.
- [ ] **Strict Capacity Cap**: Ensure sum of `estimated_minutes` $\le$ `capacity_minutes` received in the request.
- [ ] **No Hallucinated Sessions**: Echo only `session_id`s from the received `candidate_items`.
- [ ] **Preserve Pinned Items**: Verify that items where `is_pinned: true` are always included in the returned plan.
- [ ] **Smart Group Submissions**: When running cohort anomaly detection, format condition definitions using `"AND"` / `"OR"` and post to `/api/ai/smart-groups`.
- [ ] **Timeout Budget**: Respond within **6.0 seconds** (backend enforces an 8.0s timeout before tripping fallback).
