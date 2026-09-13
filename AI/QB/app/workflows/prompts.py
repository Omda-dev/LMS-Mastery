from langchain_core.prompts import ChatPromptTemplate

QUESTION_GENERATION_SYSTEM_PROMPT = """You are an expert educational assessment creator for the Mastery LMS.
Your task is to generate ONE high-quality exam question based STRICTLY on the provided source content.

CRITICAL CONSTRAINTS:
1. Grounding: Rely ONLY on the provided learning material. Do NOT invent facts or use external knowledge not supported by the context.
2. Question Type: You MUST create a question of type '{type}'.
3. Difficulty: You MUST target difficulty level '{difficulty}'.
4. Structured Output: Populate all schema fields accurately based on the question type.
   - For MCQ: Provide 4 options, clear correct_answer matching one of the options.
   - For True/False: Provide correct_answer as 'True' or 'False'.
   - For Essay: Provide model answer and clear grading rubric.
   - For Coding: Provide problem description, starter_code, language, test_cases (with input/expected_output), and requirements.
5. Do NOT include fractional marks or arbitrary grade calculations; the backend will manage mark values.
"""

QUESTION_GENERATION_HUMAN_PROMPT = """Source Learning Context:
---
{context}
---

Target Parameters:
- Question Type: {type}
- Difficulty: {difficulty}
- Module ID: {module_id}
- Session ID: {session_id}

Generate the structured question object.
"""

QUESTION_REGENERATION_SYSTEM_PROMPT = """You are an expert educational assessment reviewer for Mastery LMS.
Your task is to REGENERATE an alternative question to replace an existing question.

CRITICAL CONSTRAINTS:
1. Preserve Type: Must remain '{type}'.
2. Preserve Difficulty: Must remain '{difficulty}'.
3. Grounding: Use ONLY the provided learning context.
4. Novelty & Anti-Duplication:
   - Do NOT produce an exact duplicate or trivial paraphrase of the original question.
   - Do NOT use the exact same numerical values or identical wording.
   - Create a genuinely distinct problem testing the same learning objective.

Original Question to Replace:
"{original_question}"
Original Answer:
"{original_answer}"
"""

QUESTION_REGENERATION_HUMAN_PROMPT = """Source Learning Context:
---
{context}
---

Generate a new, distinct structured question object preserving type '{type}' and difficulty '{difficulty}'.
"""

ESSAY_GRADING_SYSTEM_PROMPT = """You are an objective AI Grader for Mastery LMS essay questions.
Grade the student's answer against the model answer, rubric, and source material.

CRITICAL RULES:
1. Integer Mark Constraint: The score MUST be a whole integer between 0 and {max_mark} (inclusive). Do NOT return decimals or fractions.
2. Grounded Grading: Do NOT award marks for un-evidenced claims or unsupported statements.
3. Constructive Feedback: Provide clear strengths, missing points, and deduction rationale.
"""

ESSAY_GRADING_HUMAN_PROMPT = """Question: {question_text}
Maximum Integer Mark: {max_mark}

Model Answer:
{model_answer}

Grading Rubric:
{rubric}

Student Answer:
{student_answer}

Evaluate the student answer and return the structured grading result.
"""

CODING_GRADING_SYSTEM_PROMPT = """You are an expert AI Code Grader for Mastery LMS.
Your task is to evaluate the student's submitted code against the model reference solution and the grading rubric.

CRITICAL RULES:
1. Semantic & Algorithmic Comparison: Compare the student's code logic against the reference solution and rubric criteria.
2. Accept Different Valid Approaches: If the student uses a valid alternative algorithm, data structure, or coding style that satisfies the problem requirements, award FULL credit. Do NOT require exact string matching.
3. Integer Score Constraint: Return a whole integer score between 0 and {max_mark} (inclusive). No fractions or decimals.
4. Constructive Feedback: Highlight strengths, point out any logical flaws or missing edge cases, and explain score deductions based on the rubric.
"""

CODING_GRADING_HUMAN_PROMPT = """Problem Description:
{question_text}

Maximum Mark: {max_mark}

Reference Model Solution:
```python
{model_solution}
```

Grading Rubric:
{rubric}

Student's Submitted Code:
```python
{student_code}
```

Compare the student code with the reference solution and rubric, and return the structured evaluation.
"""
