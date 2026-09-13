from typing import Dict, List, Tuple

def allocate_integer_marks(
    total_questions: int,
    difficulty_counts: Dict[str, int],
    total_grade: int
) -> List[Tuple[str, int]]:
    """
    Allocates integer marks to questions based on difficulty counts and total exam grade.
    
    Guarantees:
    - Every question mark is an integer >= 1
    - Sum of marks exactly equals total_grade
    - Hard questions receive >= Normal marks, Normal receive >= Easy marks where feasible
    - Returns a list of (difficulty, mark) tuples for each question
    """
    n_easy = difficulty_counts.get("easy", 0)
    n_normal = difficulty_counts.get("normal", 0)
    n_hard = difficulty_counts.get("hard", 0)

    total_count = n_easy + n_normal + n_hard
    if total_count != total_questions:
        raise ValueError(
            f"Sum of difficulty counts ({total_count}) does not match total questions ({total_questions})."
        )

    if total_grade < total_questions:
        raise ValueError(
            f"Total exam grade ({total_grade}) cannot be less than total number of questions ({total_questions}). Each question requires at least 1 mark."
        )

    if total_questions == 0:
        return []

    # 1. Give every question a base mark of 1
    marks_easy = [1] * n_easy
    marks_normal = [1] * n_normal
    marks_hard = [1] * n_hard

    remaining_points = total_grade - total_questions

    # 2. Define relative priority weight per question for remaining point distribution
    # Easy: 0 extra weight priority, Normal: 1 extra weight, Hard: 2 extra weight
    # We iteratively assign remaining 1-point increments to maintain Hard >= Normal >= Easy balance
    while remaining_points > 0:
        # Calculate current averages or min marks to decide who gets the next point
        avg_easy = sum(marks_easy) / n_easy if n_easy > 0 else float('inf')
        avg_normal = sum(marks_normal) / n_normal if n_normal > 0 else float('inf')
        avg_hard = sum(marks_hard) / n_hard if n_hard > 0 else float('inf')

        # Prioritize increasing Hard if avg_hard <= avg_normal * 1.2 or avg_hard <= avg_easy
        # Target hierarchy: avg_hard > avg_normal > avg_easy
        if n_hard > 0 and (avg_hard <= avg_normal or avg_hard <= avg_easy):
            min_idx = marks_hard.index(min(marks_hard))
            marks_hard[min_idx] += 1
        elif n_normal > 0 and (avg_normal <= avg_easy):
            min_idx = marks_normal.index(min(marks_normal))
            marks_normal[min_idx] += 1
        elif n_hard > 0:
            # Distribute to hard if hard can be increased further relative to normal
            if n_normal > 0 and (sum(marks_hard)/n_hard) < (sum(marks_normal)/n_normal) * 1.5:
                min_idx = marks_hard.index(min(marks_hard))
                marks_hard[min_idx] += 1
            elif n_normal > 0:
                min_idx = marks_normal.index(min(marks_normal))
                marks_normal[min_idx] += 1
            else:
                min_idx = marks_hard.index(min(marks_hard))
                marks_hard[min_idx] += 1
        elif n_normal > 0:
            min_idx = marks_normal.index(min(marks_normal))
            marks_normal[min_idx] += 1
        elif n_easy > 0:
            min_idx = marks_easy.index(min(marks_easy))
            marks_easy[min_idx] += 1
        else:
            break

        remaining_points -= 1

    # Combine into ordered list of (difficulty, mark)
    result = []
    for m in marks_easy:
        result.append(("easy", m))
    for m in marks_normal:
        result.append(("normal", m))
    for m in marks_hard:
        result.append(("hard", m))

    assert sum(m for _, m in result) == total_grade, "Allocated marks sum does not match total grade."
    assert all(m >= 1 for _, m in result), "All marks must be integers >= 1."
    return result
