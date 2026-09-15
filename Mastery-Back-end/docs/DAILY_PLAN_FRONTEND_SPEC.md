# AMIT Mastery — Frontend Integration Guide: Daily Plan (`MST-E11`)

This document is the authoritative integration manual for frontend developers implementing the **Student Daily Plan** UI in `mastery-front-end`.

---

## 1. Core Architecture & Mental Model

1. **Strictly Daily, Never Weekly**:
   - The Daily Plan is generated for **one single target date** (`plan_date`).
   - The UI should present a clean day view (e.g. "Today's Study Plan") with date navigation or a date picker.
   - Do **NOT** render or expect a 7-day grid or weekly bucket of tasks.
2. **Deterministic Priority**:
   - Every item has a priority level:
     - `0`: **Urgent / Critical** (Exam in $\le 7$ days, or next curriculum session).
     - `1`: **High** (Exam in $8-14$ days, or weak topic $< 70\%$ mastery).
     - `2`: **Medium** (Exam in $15-21$ days, or review of last active session).
     - `null`: **Standard** (General practice / non-urgent).
3. **Item Lifecycle**:
   - An item starts as `pending`.
   - **Done**: Student finishes task $\rightarrow$ status becomes `completed`.
   - **Skip**: Student chooses to skip $\rightarrow$ frontend must prompt for a **mandatory reason** $\rightarrow$ status becomes `skipped`.
   - **Shift**: Student reschedules task $\rightarrow$ frontend prompts for a **future date** $\rightarrow$ status becomes `shifted`. The item will appear on that date's plan.
4. **Instructor Pinned Items (`is_pinned: true`)**:
   - Instructors can pin mandatory sessions or labs.
   - **Rule**: Students **cannot skip or delete** pinned items. The "Skip" action must be disabled in the UI for pinned items with a padlock or pin badge.
   - Pinned items survive plan regenerations.

---

## 2. API Endpoints Quick Reference

Base URL: `/api`  
Required Headers:
```http
Authorization: Bearer <STUDENT_OR_INSTRUCTOR_TOKEN>
Accept: application/json
Content-Type: application/json
```

### Student Endpoints
| Method | Route | Description |
| :--- | :--- | :--- |
| `GET` | `/api/student/daily-plan` | Retrieve plan for **today** (automatically creates one if missing). |
| `POST` | `/api/student/daily-plan/generate` | Generate or regenerate plan for a specified `date`. |
| `GET` | `/api/student/daily-plan/availability` | Retrieve student's daily study capacity and preferred days. |
| `PUT` | `/api/student/daily-plan/availability` | Update student's daily study capacity and preferred days. |
| `PATCH` | `/api/student/daily-plan/items/{itemId}/done` | Mark an item as completed. |
| `PATCH` | `/api/student/daily-plan/items/{itemId}/skip` | Skip an item (**requires reason**). |
| `PATCH` | `/api/student/daily-plan/items/{itemId}/shift` | Shift an item to a future target date. |

### Instructor Endpoints
| Method | Route | Description |
| :--- | :--- | :--- |
| `POST` | `/api/instructor/daily-plan/items/{itemId}/pin` | Pin an item (prevents student skipping/deletion). |
| `POST` | `/api/instructor/daily-plan/items/{itemId}/unpin` | Unpin an item (returns to normal lifecycle). |

---

## 3. Detailed Endpoint Payloads & Examples

### 3.1 Get Today's Daily Plan
Retrieves today's plan. If no plan exists for today, the backend automatically generates one based on the student's study capacity.

```http
GET /api/student/daily-plan
```

#### Success Response (`200 OK`):
```json
{
  "success": true,
  "message": "Daily plan retrieved successfully",
  "data": {
    "id": "3fa85f64-5717-4562-b3fc-2c963f66afa6",
    "student_id": "9d9014ab-5b23-4df4-8d48-8dfca381014a",
    "date": "2026-09-15",
    "capacity_minutes": 120,
    "total_minutes": 105,
    "status": "active",
    "items_count": 3,
    "completed_items_count": 1,
    "items": [
      {
        "id": "e1f1c2b3-0001-4000-8000-000000000001",
        "plan_id": "3fa85f64-5717-4562-b3fc-2c963f66afa6",
        "session_id": "11111111-2222-3333-4444-555555555555",
        "session_title": "React Component Lifecycle & Hooks",
        "module_id": 3,
        "activity_type": "study_session",
        "priority": 0,
        "priority_label": "urgent",
        "estimated_minutes": 45,
        "duration_minutes": 45,
        "status": "completed",
        "skip_reason": null,
        "shifted_to_date": null,
        "is_pinned": true,
        "pinned_at": "2026-09-15T08:00:00Z",
        "completed_at": "2026-09-15T10:15:00Z"
      },
      {
        "id": "e1f1c2b3-0002-4000-8000-000000000002",
        "plan_id": "3fa85f64-5717-4562-b3fc-2c963f66afa6",
        "session_id": "11111111-2222-3333-4444-555555555555",
        "session_title": "React Component Lifecycle & Hooks",
        "module_id": 3,
        "activity_type": "practice",
        "priority": 0,
        "priority_label": "urgent",
        "estimated_minutes": 30,
        "duration_minutes": 30,
        "status": "pending",
        "skip_reason": null,
        "shifted_to_date": null,
        "is_pinned": false,
        "pinned_at": null,
        "completed_at": null
      },
      {
        "id": "e1f1c2b3-0003-4000-8000-000000000003",
        "plan_id": "3fa85f64-5717-4562-b3fc-2c963f66afa6",
        "session_id": "22222222-3333-4444-5555-666666666666",
        "session_title": "State Management with Zustand",
        "module_id": 3,
        "activity_type": "study_session",
        "priority": 1,
        "priority_label": "high",
        "estimated_minutes": 30,
        "duration_minutes": 30,
        "status": "pending",
        "skip_reason": null,
        "shifted_to_date": null,
        "is_pinned": false,
        "pinned_at": null,
        "completed_at": null
      }
    ]
  }
}
```

---

### 3.2 Generate / Regenerate Daily Plan for a Date
Use this when the student changes the date in the date picker, or clicks the **"Regenerate Plan"** button.

```http
POST /api/student/daily-plan/generate
```

#### Request Body:
```json
{
  "date": "2026-09-16"
}
```

#### Success Response (`201 Created`):
Returns the created/regenerated `DailyPlan` object matching the schema above.

---

### 3.3 Get Study Availability
Retrieves the student's study capacity configuration.

```http
GET /api/student/daily-plan/availability
```

#### Success Response (`200 OK`):
```json
{
  "success": true,
  "data": {
    "available_minutes_per_day": 120,
    "available_study_days": [
      "monday",
      "tuesday",
      "wednesday",
      "thursday",
      "friday",
      "saturday",
      "sunday"
    ]
  }
}
```

---

### 3.4 Update Study Availability
Allows the student to update their daily study capacity and preferred days.

```http
PUT /api/student/daily-plan/availability
```

#### Request Body:
```json
{
  "available_minutes_per_day": 90,
  "available_study_days": ["monday", "wednesday", "friday", "saturday"]
}
```

#### Validation Rules:
- `available_minutes_per_day`: Integer, required, min `15`, max `720` (12 hours).
- `available_study_days`: Array of strings, optional. Allowed values: `["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"]`.

#### Success Response (`200 OK`):
Returns updated availability.

---

### 3.5 Mark Item as Done
Triggered when the student completes the study session or practice item.

```http
PATCH /api/student/daily-plan/items/e1f1c2b3-0002-4000-8000-000000000002/done
```

#### Success Response (`200 OK`):
```json
{
  "success": true,
  "message": "Daily plan item marked as completed",
  "data": {
    "id": "e1f1c2b3-0002-4000-8000-000000000002",
    "status": "completed",
    "completed_at": "2026-09-15T14:45:00Z"
  }
}
```

---

### 3.6 Skip Item (Requires Reason)
Opens a modal asking the student why they are skipping this task.

```http
PATCH /api/student/daily-plan/items/e1f1c2b3-0002-4000-8000-000000000002/skip
```

#### Request Body:
```json
{
  "reason": "Doctor appointment in the afternoon"
}
```

#### Error Response if Item is Pinned (`403 Forbidden`):
```json
{
  "message": "Pinned items cannot be skipped."
}
```

#### Success Response (`200 OK`):
```json
{
  "success": true,
  "message": "Daily plan item skipped",
  "data": {
    "id": "e1f1c2b3-0002-4000-8000-000000000002",
    "status": "skipped",
    "skip_reason": "Doctor appointment in the afternoon"
  }
}
```

---

### 3.7 Shift Item to Another Date
Opens a modal with a date picker allowing the student to push the task to a future date.

```http
PATCH /api/student/daily-plan/items/e1f1c2b3-0002-4000-8000-000000000002/shift
```

#### Request Body:
```json
{
  "target_date": "2026-09-17"
}
```

#### Validation:
- `target_date`: Date string (`YYYY-MM-DD`), required, must be tomorrow or later (`after:today`).

#### Success Response (`200 OK`):
```json
{
  "success": true,
  "message": "Daily plan item shifted to 2026-09-17",
  "data": {
    "id": "e1f1c2b3-0002-4000-8000-000000000002",
    "status": "shifted",
    "shifted_to_date": "2026-09-17"
  }
}
```

---

### 3.8 Instructor Pin & Unpin Actions
Used in Instructor portals or grading views.

#### Pin Item:
```http
POST /api/instructor/daily-plan/items/{itemId}/pin
```
- Sets `is_pinned: true`.
- Students cannot skip or delete this item.

#### Unpin Item:
```http
POST /api/instructor/daily-plan/items/{itemId}/unpin
```
- Sets `is_pinned: false`.

---

## 4. TypeScript Interfaces for Frontend Codebase

Copy and paste these definitions into your `src/types/dailyPlan.ts` or `src/domain/dailyPlan/types.ts`:

```typescript
export type DailyPlanItemStatus = 'pending' | 'completed' | 'skipped' | 'shifted';

export type DailyPlanPriorityLevel = 0 | 1 | 2 | null;

export type DailyPlanPriorityLabel = 'urgent' | 'high' | 'medium' | 'normal';

export type ActivityType = 'study_session' | 'practice' | 'exam_prep' | 'revision';

export interface DailyPlanItem {
  id: string;
  plan_id: string;
  session_id: string;
  session_title?: string;
  module_id: number | null;
  activity_type: ActivityType;
  priority: DailyPlanPriorityLevel;
  priority_label: DailyPlanPriorityLabel;
  estimated_minutes: number;
  duration_minutes: number;
  status: DailyPlanItemStatus;
  skip_reason: string | null;
  shifted_to_date: string | null;
  is_pinned: boolean;
  pinned_at: string | null;
  completed_at: string | null;
}

export interface DailyPlan {
  id: string;
  student_id: string;
  date: string; // YYYY-MM-DD
  capacity_minutes: number;
  total_minutes: number;
  status: 'active' | 'archived';
  items_count: number;
  completed_items_count: number;
  items: DailyPlanItem[];
}

export interface StudyAvailability {
  available_minutes_per_day: number;
  available_study_days: string[];
}

export interface ApiResponse<T> {
  success: boolean;
  message?: string;
  data: T;
}
```

---

## 5. UI/UX Implementation Best Practices

### 5.1 Study Capacity Progress Bar
Show how much of the student's daily study budget has been planned:
```jsx
const percentage = Math.min(100, Math.round((plan.total_minutes / plan.capacity_minutes) * 100));

<div className="capacity-bar-container">
  <div className="flex justify-between text-sm mb-1">
    <span>Planned Study Time</span>
    <span className="font-semibold">{plan.total_minutes} / {plan.capacity_minutes} mins</span>
  </div>
  <div className="w-full bg-gray-200 rounded-full h-2.5">
    <div 
      className={`h-2.5 rounded-full ${percentage > 90 ? 'bg-amber-500' : 'bg-indigo-600'}`} 
      style={{ width: `${percentage}%` }}
    />
  </div>
</div>
```

### 5.2 Priority Badges & Styling
```jsx
export function PriorityBadge({ priority }: { priority: DailyPlanPriorityLevel }) {
  switch (priority) {
    case 0:
      return <span className="px-2 py-0.5 text-xs font-bold bg-red-100 text-red-700 rounded-full">Urgent (Exam Soon)</span>;
    case 1:
      return <span className="px-2 py-0.5 text-xs font-bold bg-amber-100 text-amber-700 rounded-full">High Priority</span>;
    case 2:
      return <span className="px-2 py-0.5 text-xs font-semibold bg-blue-100 text-blue-700 rounded-full">Medium Priority</span>;
    default:
      return <span className="px-2 py-0.5 text-xs font-medium bg-gray-100 text-gray-600 rounded-full">Standard</span>;
  }
}
```

### 5.3 Pinned Item Handling
```jsx
<div className="plan-item-actions flex gap-2">
  <button 
    onClick={() => handleDone(item.id)}
    disabled={item.status === 'completed'}
    className="btn-done"
  >
    {item.status === 'completed' ? 'Completed' : 'Mark Done'}
  </button>

  {item.is_pinned ? (
    <span 
      title="Instructor pinned: this mandatory session cannot be skipped" 
      className="text-xs text-indigo-600 flex items-center gap-1 font-medium bg-indigo-50 px-2 py-1 rounded"
    >
      🔒 Mandatory (Pinned)
    </span>
  ) : (
    <>
      <button 
        onClick={() => openSkipModal(item)}
        disabled={item.status !== 'pending'}
        className="btn-skip"
      >
        Skip
      </button>
      <button 
        onClick={() => openShiftModal(item)}
        disabled={item.status !== 'pending'}
        className="btn-shift"
      >
        Shift
      </button>
    </>
  )}
</div>
```

---

## 6. Frontend Testing & Verification Checklist

- [ ] Fetching `/api/student/daily-plan` on load renders today's date and items.
- [ ] Changing study minutes in `/api/student/daily-plan/availability` updates the capacity meter.
- [ ] Clicking "Mark Done" changes the item state to `completed` and updates `completed_items_count`.
- [ ] Clicking "Skip" prompts for a non-empty text reason before calling `/skip`.
- [ ] Pinned items show the lock icon and disable the "Skip" action.
- [ ] Clicking "Shift" allows selecting a tomorrow or future date and removes the item from today's active pending list.
- [ ] Regenerating the plan prompts for confirmation and repopulates the list seamlessly.
