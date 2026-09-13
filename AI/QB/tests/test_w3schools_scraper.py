import pytest
from app.services.w3schools_scraper import resolve_topic_slug, get_or_scrape_coding_reference

def test_resolve_topic_slug_mappings():
    # Test common topic variations
    res_dict = resolve_topic_slug("dictionaries")
    assert res_dict["slug"] == "python_dictionaries"

    res_oop = resolve_topic_slug("OOP inheritance")
    assert res_oop["slug"] == "python_inheritance"

    res_list = resolve_topic_slug("list comprehension")
    assert res_list["slug"] == "python_lists_comprehension"

    res_loop = resolve_topic_slug("for loops")
    assert res_loop["slug"] == "python_for_loops"

    res_func = resolve_topic_slug("functions")
    assert res_func["slug"] == "python_functions"

def test_get_or_scrape_coding_reference_fallback():
    # Calling with a topic returns valid structure and non-empty examples
    ref = get_or_scrape_coding_reference("dictionaries")
    assert "topic_slug" in ref
    assert "examples" in ref
    assert len(ref["examples"]) > 0
    assert "code" in ref["examples"][0]
