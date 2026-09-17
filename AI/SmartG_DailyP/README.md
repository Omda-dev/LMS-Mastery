# Smart Group & Daily Plan Studio (`SmartG_DailyP`)

A dedicated interactive frontend and API studio designed to test, configure, and inspect inputs and outputs for:
1. **Smart Group Practice Exam**
2. **Personalized Daily Plan**

---

## 1. Quick Start

### Option A: Open Directly in Browser (No Server Needed)
Simply double-click or open `index.html` in Chrome, Safari, or Edge:
```bash
open /Users/mohamedreedy/LMS_last_version/AMIT-LMS-Mastery/AI/SmartG_DailyP/index.html
```

### Option B: Run with FastAPI Web Server (Port 8003)
From the `AI/SmartG_DailyP` folder:
```bash
cd /Users/mohamedreedy/LMS_last_version/AMIT-LMS-Mastery/AI/SmartG_DailyP
python main.py
```
- **Studio UI**: `http://127.0.0.1:8003`
- **Interactive Swagger Docs**: `http://127.0.0.1:8003/docs`

---

## 2. Features & Inputs

### Tab 1: Smart Group Practice Exam
- **Assessment Type**: Selector between `Exam` and `Assignment`.
- **Exam ID**: Optional string (e.g. `exam_midterm_2026`).
- **Assignment ID**: Optional string (e.g. `asgn_hw_02`).
- **Course ID**: Mandatory course identifier.
- **Module IDs (Appendable)**: Add/remove multiple module tags.
- **Session IDs (Appendable)**: Add/remove multiple session tags.
- **Aim of the Group (Optional)**: Free-text manual goal description.
- **Submit Button**: Validates inputs, shows formatted execution output and real-time copyable JSON payload.

### Tab 2: Personalized Daily Plan
- **Priority Rules (JSON Appendable)**: Add priority rules with Priority Rank (1 to 4), Module ID, and Reason.
- **Module IDs (Appendable)**: Add/remove target modules.
- **Session IDs (Appendable)**: Add/remove target sessions.
- **Source Exam IDs (Appendable)**: Add/remove source exams.
- **Source Assignment IDs (Appendable)**: Add/remove source assignments.
- **Estimated Minutes**: Numerical input (with automatic hours conversion, e.g. 240 mins = 4.0 hours).
- **Submit Button**: Validates capacity, shows scheduled daily activity items, duration bars, and real-time copyable JSON payload.

---

## 3. Presets & Testing Helpers
Both tabs include:
- **"Load Demo Data" button**: Fills all form fields with realistic test data in 1 click.
- **"Copy JSON" button**: Copies the exact API request payload to clipboard.
- **"Reset" button**: Clears all appended chips and fields.
