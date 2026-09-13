import pytest
from app.services.difficulty_resolver import resolve_difficulty_distribution

def test_resolve_exact_counts():
    dist = {"easy": 5, "normal": 3, "hard": 2}
    res = resolve_difficulty_distribution(10, dist)
    assert res == {"easy": 5, "normal": 3, "hard": 2}
    assert sum(res.values()) == 10

def test_resolve_percentage_distribution():
    # 20 questions: 50% Easy, 20% Normal, 30% Hard
    dist = {"easy": "50%", "normal": "20%", "hard": "30%"}
    res = resolve_difficulty_distribution(20, dist)
    assert res["easy"] == 10
    assert res["normal"] == 4
    assert res["hard"] == 6
    assert sum(res.values()) == 20

def test_resolve_percentage_rounding_edge_case():
    # 7 questions: 50% Easy (3.5), 20% Normal (1.4), 30% Hard (2.1)
    dist = {"easy": 50, "normal": 20, "hard": 30}
    res = resolve_difficulty_distribution(7, dist)
    assert sum(res.values()) == 7
    assert res["easy"] + res["normal"] + res["hard"] == 7
    # Easy has largest remainder 0.5 -> gets 4
    assert res["easy"] == 4
    assert res["normal"] == 1
    assert res["hard"] == 2

def test_resolve_invalid_total():
    with pytest.raises(ValueError):
        resolve_difficulty_distribution(0, {"easy": 5})
