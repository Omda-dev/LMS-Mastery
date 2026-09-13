import requests
import json

BASE_URL = "http://127.0.0.1:8000/api"

def print_step(title):
    print(f"\n=======================================================")
    print(f" {title}")
    print(f"=======================================================")

def main():
    # Headers
    instructor_headers = {"X-User-Id": "instructor-1"}
    student_headers = {"X-User-Id": "student-a"} # Student in group-a

    # Step 1: Instructor Creates Exam
    print_step("STEP 1: Instructor Creates AI Exam Configuration")
    exam_payload = {
        "title": "Software Engineering Midterm Exam",
        "description": "Covering Python loops, OOP concepts, and programming fundamentals.",
        "assigned_group_ids": ["group-a"],
        "selected_module_ids": ["mod-1"],
        "selected_session_ids": ["sess-1"],
        "question_types": ["mcq", "true_false", "essay", "coding"],
        "total_questions": 4,
        "total_grade": 10,
        "difficulty_distribution": {"easy": 2, "normal": 1, "hard": 1}
    }
    res = requests.post(f"{BASE_URL}/exams", json=exam_payload, headers=instructor_headers)
    print(f"Status: {res.status_code}")
    exam_data = res.json()
    print(json.dumps(exam_data, indent=2))
    exam_id = exam_data["exam_id"]

    # Step 2: Trigger AI Question Generation
    print_step("STEP 2: Trigger Grounded AI Question Generation")
    res = requests.post(f"{BASE_URL}/exams/{exam_id}/generate-questions", headers=instructor_headers)
    print(f"Status: {res.status_code}")
    gen_data = res.json()
    print(json.dumps(gen_data, indent=2))

    # Step 3: Instructor Reviews Draft Questions
    print_step("STEP 3: Instructor Reviews Draft Questions")
    res = requests.get(f"{BASE_URL}/questions/drafts/{exam_id}", headers=instructor_headers)
    draft_data = res.json()
    print(f"Total Drafts: {draft_data['total_drafts']}")
    for q in draft_data["questions"]:
        print(f"  - [{q['type'].upper()} | {q['difficulty'].upper()} | {q['mark']} Marks] {q['question_text']}")

    # Step 4: Instructor Approves All Draft Questions into Question Bank
    print_step("STEP 4: Instructor Approves Draft Questions -> Question Bank")
    res = requests.post(f"{BASE_URL}/questions/exams/{exam_id}/approve-all-valid", headers=instructor_headers)
    print(json.dumps(res.json(), indent=2))

    # Step 5: Student (Alice, group-a) Starts Exam
    print_step("STEP 5: Student Accesses & Starts Authorized Exam")
    res = requests.post(f"{BASE_URL}/submissions/exams/{exam_id}/start", headers=student_headers)
    print(f"Status: {res.status_code}")
    start_data = res.json()
    print(f"Exam: {start_data['exam_title']} | Questions: {len(start_data['questions'])}")
    questions = start_data["questions"]

    # Step 6: Student Submits Answers
    print_step("STEP 6: Student Submits Answers")
    answers = []
    for q in questions:
        q_type = q["type"]
        if q_type == "mcq":
            answers.append({"question_id": q["id"], "student_answer": "Option A"})
        elif q_type == "true_false":
            answers.append({"question_id": q["id"], "student_answer": "True"})
        elif q_type == "essay":
            answers.append({"question_id": q["id"], "student_answer": "Loops iterate over collections in Python, providing modular structure and execution control."})
        elif q_type == "coding":
            answers.append({"question_id": q["id"], "student_answer": "def process_numbers(n):\n    for i in range(1, n + 1):\n        print(i)"})

    res = requests.post(f"{BASE_URL}/submissions/exams/{exam_id}/submit", json={"answers": answers}, headers=student_headers)
    print(f"Status: {res.status_code}")
    result_data = res.json()
    print(json.dumps(result_data, indent=2))

    print_step("DEMO COMPLETED SUCCESSFULLY!")

if __name__ == "__main__":
    main()
