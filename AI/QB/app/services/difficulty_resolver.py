import math
from typing import Dict, Union

def resolve_difficulty_distribution(
    total_questions: int,
    distribution: Dict[str, Union[int, float, str]]
) -> Dict[str, int]:
    """
    Converts absolute counts or percentage strings/floats into exact integer counts.
    Guarantees easy_count + normal_count + hard_count == total_questions.
    Uses largest-remainder method (Hamilton method) for deterministic rounding.
    """
    if total_questions <= 0:
        raise ValueError("total_questions must be a positive integer.")

    norm_dist = {}
    for k, v in distribution.items():
        k_clean = str(k).strip().lower()
        if k_clean == "medium":
            k_clean = "normal"
        norm_dist[k_clean] = v
    distribution = norm_dist

    keys = ["easy", "normal", "hard"]
    raw_inputs = {}
    is_percentage = False

    for k in keys:
        val = distribution.get(k, 0)
        if isinstance(val, str):
            val_str = val.strip().rstrip("%")
            val = float(val_str)
            if "%" in str(distribution.get(k, "")):
                is_percentage = True
        elif isinstance(val, (float, int)):
            pass
        else:
            raise ValueError(f"Invalid distribution value for {k}: {val}")
        raw_inputs[k] = float(val)

    # Check if inputs are already exact integer counts whose sum equals total_questions
    all_integers = all(raw_inputs[k].is_integer() for k in keys)
    sum_raw = sum(raw_inputs[k] for k in keys)

    if all_integers and int(sum_raw) == total_questions and not is_percentage:
        return {k: int(raw_inputs[k]) for k in keys}

    # Normalize to targets (whether percentages or proportions)
    if sum_raw == 0:
        raise ValueError("Sum of difficulty distribution values cannot be zero.")

    # Target question count for each difficulty
    targets = {k: (raw_inputs[k] / sum_raw) * total_questions for k in keys}

    # Integer floors and remainders
    floors = {k: math.floor(targets[k]) for k in keys}
    remainders = {k: targets[k] - floors[k] for k in keys}

    current_sum = sum(floors.values())
    shortfall = total_questions - current_sum

    # Distribute the shortfall to keys with the largest remainders
    # Break ties deterministically by key order (easy, normal, hard)
    sorted_keys_by_remainder = sorted(keys, key=lambda k: (-remainders[k], keys.index(k)))

    resolved = floors.copy()
    for i in range(shortfall):
        k_to_increment = sorted_keys_by_remainder[i]
        resolved[k_to_increment] += 1

    assert sum(resolved.values()) == total_questions, "Resolved sum does not match total questions."
    return resolved
