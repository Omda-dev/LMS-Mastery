import re
import logging
from typing import Dict, List, Any, Optional
import httpx
from bs4 import BeautifulSoup
from sqlalchemy.orm import Session

from app.models.coding_cache import CodingTopicCache

logger = logging.getLogger(__name__)

HEADERS = {
    "User-Agent": (
        "Mozilla/5.0 (Windows NT 10.0; Win64; x64) "
        "AppleWebKit/537.36 (KHTML, like Gecko) "
        "Chrome/124.0.0.0 Safari/537.36"
    ),
    "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
    "Accept-Language": "en-US,en;q=0.5",
}

# Comprehensive mapping of keywords / module concepts to canonical W3Schools URL slugs
TOPIC_SLUG_MAP: Dict[str, Dict[str, str]] = {
    # Python Data Structures
    "list": {"slug": "python_lists", "category": "python", "title": "Python Lists"},
    "lists": {"slug": "python_lists", "category": "python", "title": "Python Lists"},
    "list comprehension": {"slug": "python_lists_comprehension", "category": "python", "title": "Python List Comprehension"},
    "dict": {"slug": "python_dictionaries", "category": "python", "title": "Python Dictionaries"},
    "dictionary": {"slug": "python_dictionaries", "category": "python", "title": "Python Dictionaries"},
    "dictionaries": {"slug": "python_dictionaries", "category": "python", "title": "Python Dictionaries"},
    "tuple": {"slug": "python_tuples", "category": "python", "title": "Python Tuples"},
    "tuples": {"slug": "python_tuples", "category": "python", "title": "Python Tuples"},
    "set": {"slug": "python_sets", "category": "python", "title": "Python Sets"},
    "sets": {"slug": "python_sets", "category": "python", "title": "Python Sets"},
    "array": {"slug": "python_arrays", "category": "python", "title": "Python Arrays"},
    "arrays": {"slug": "python_arrays", "category": "python", "title": "Python Arrays"},

    # Python Control Flow & Functions
    "loop": {"slug": "python_for_loops", "category": "python", "title": "Python For Loops"},
    "loops": {"slug": "python_for_loops", "category": "python", "title": "Python For Loops"},
    "for loop": {"slug": "python_for_loops", "category": "python", "title": "Python For Loops"},
    "while loop": {"slug": "python_while_loops", "category": "python", "title": "Python While Loops"},
    "while": {"slug": "python_while_loops", "category": "python", "title": "Python While Loops"},
    "condition": {"slug": "python_conditions", "category": "python", "title": "Python If...Else"},
    "if else": {"slug": "python_conditions", "category": "python", "title": "Python If...Else"},
    "function": {"slug": "python_functions", "category": "python", "title": "Python Functions"},
    "functions": {"slug": "python_functions", "category": "python", "title": "Python Functions"},
    "lambda": {"slug": "python_lambda", "category": "python", "title": "Python Lambda"},
    "recursion": {"slug": "python_functions", "category": "python", "title": "Python Recursion / Functions"},

    # Python OOP
    "oop": {"slug": "python_classes", "category": "python", "title": "Python Classes and Objects"},
    "class": {"slug": "python_classes", "category": "python", "title": "Python Classes and Objects"},
    "classes": {"slug": "python_classes", "category": "python", "title": "Python Classes and Objects"},
    "inheritance": {"slug": "python_inheritance", "category": "python", "title": "Python Inheritance"},
    "polymorphism": {"slug": "python_polymorphism", "category": "python", "title": "Python Polymorphism"},
    "iterator": {"slug": "python_iterators", "category": "python", "title": "Python Iterators"},
    "iterators": {"slug": "python_iterators", "category": "python", "title": "Python Iterators"},
    "scope": {"slug": "python_scope", "category": "python", "title": "Python Scope"},

    # Strings, Math & Utilities
    "string": {"slug": "python_strings", "category": "python", "title": "Python Strings"},
    "strings": {"slug": "python_strings", "category": "python", "title": "Python Strings"},
    "regex": {"slug": "python_regex", "category": "python", "title": "Python RegEx"},
    "json": {"slug": "python_json", "category": "python", "title": "Python JSON"},
    "math": {"slug": "python_math", "category": "python", "title": "Python Math"},
    "datetime": {"slug": "python_datetime", "category": "python", "title": "Python Datetime"},
    "file": {"slug": "python_file_handling", "category": "python", "title": "Python File Handling"},
    "files": {"slug": "python_file_handling", "category": "python", "title": "Python File Handling"},
    "exception": {"slug": "python_try_except", "category": "python", "title": "Python Try...Except"},
    "try except": {"slug": "python_try_except", "category": "python", "title": "Python Try...Except"},

    # SQL Basics
    "sql": {"slug": "sql_select", "category": "sql", "title": "SQL SELECT"},
    "select": {"slug": "sql_select", "category": "sql", "title": "SQL SELECT"},
    "where": {"slug": "sql_where", "category": "sql", "title": "SQL WHERE"},
    "join": {"slug": "sql_join", "category": "sql", "title": "SQL JOIN"},
    "joins": {"slug": "sql_join", "category": "sql", "title": "SQL JOIN"},
    "groupby": {"slug": "sql_groupby", "category": "sql", "title": "SQL GROUP BY"},
    "group by": {"slug": "sql_groupby", "category": "sql", "title": "SQL GROUP BY"},
}

FALLBACK_EXAMPLES: Dict[str, List[Dict[str, str]]] = {
    "python_lists": [
        {"title": "List Comprehension", "code": "numbers = [1, 2, 3, 4, 5]\nsquares = [n ** 2 for n in numbers if n % 2 == 0]\nprint(squares)"},
        {"title": "List Mutation", "code": "fruits = ['apple', 'banana', 'cherry']\nfruits.append('orange')\nfruits.remove('banana')\nprint(fruits)"}
    ],
    "python_dictionaries": [
        {"title": "Dictionary Iteration", "code": "counts = {'a': 1, 'b': 2, 'c': 3}\nfor key, val in counts.items():\n    print(f'{key}: {val}')"},
        {"title": "Dictionary Comprehension", "code": "squares = {x: x*x for x in range(6)}\nprint(squares)"}
    ],
    "python_functions": [
        {"title": "Function with Default Args", "code": "def greet(name, msg='Hello'):\n    return f'{msg}, {name}!'\nprint(greet('Alice'))"},
        {"title": "Recursive Function", "code": "def factorial(n):\n    return 1 if n <= 1 else n * factorial(n - 1)\nprint(factorial(5))"}
    ],
    "python_inheritance": [
        {"title": "Class Inheritance", "code": "class Animal:\n    def speak(self):\n        return 'Generic sound'\n\nclass Dog(Animal):\n    def speak(self):\n        return 'Bark!'\n\nd = Dog()\nprint(d.speak())"}
    ]
}

def resolve_topic_slug(query: str) -> Dict[str, str]:
    """
    Resolves an instructor / module search string into a canonical W3Schools slug.
    """
    clean = re.sub(r'[^a-zA-Z0-9\s_-]', '', query).lower().strip()
    
    # 1. Exact match in dictionary
    if clean in TOPIC_SLUG_MAP:
        return TOPIC_SLUG_MAP[clean]

    # 2. Match longest/most-specific keyword in query first
    for key in sorted(TOPIC_SLUG_MAP.keys(), key=len, reverse=True):
        if key in clean:
            return TOPIC_SLUG_MAP[key]

    words = clean.split()
    for w in words:
        if w in TOPIC_SLUG_MAP:
            return TOPIC_SLUG_MAP[w]

    # 3. Default fallback
    normalized_slug = f"python_{clean.replace(' ', '_')}"
    return {"slug": normalized_slug, "category": "python", "title": f"Python {clean.title()}"}

def fetch_w3schools_page(slug: str, category: str = "python") -> Dict[str, Any]:
    """
    Directly scrapes W3Schools HTML with zero third-party API dependencies.
    Extracts canonical code blocks, headings, and explanations.
    """
    url = f"https://www.w3schools.com/{category}/{slug}.asp"
    logger.info("Scraping W3Schools direct URL: %s", url)

    try:
        with httpx.Client(timeout=10.0, headers=HEADERS, follow_redirects=True) as client:
            resp = client.get(url)
            if resp.status_code != 200:
                logger.warning("W3Schools returned status %d for %s", resp.status_code, url)
                return {"error": f"HTTP {resp.status_code}", "url": url, "examples": []}

        soup = BeautifulSoup(resp.text, "html.parser")
        examples: List[Dict[str, str]] = []

        for ex_div in soup.select("div.w3-example"):
            heading = ex_div.select_one("h3") or ex_div.select_one("h4")
            code_el = ex_div.select_one("div.w3-code")
            p_desc = ex_div.select_one("p")

            if code_el:
                code_text = code_el.get_text(separator="\n", strip=True)
                title_text = heading.get_text(strip=True) if heading else "Example"
                desc_text = p_desc.get_text(strip=True) if p_desc else ""

                if code_text and len(code_text) > 10:
                    examples.append({
                        "title": title_text,
                        "description": desc_text,
                        "code": code_text
                    })

        # Return top 5 clean examples
        return {
            "success": True,
            "url": url,
            "examples": examples[:5]
        }
    except Exception as e:
        logger.error("Error scraping W3Schools URL %s: %s", url, e)
        return {"error": str(e), "url": url, "examples": []}

_MEM_CODING_CACHE: Dict[str, Dict[str, Any]] = {
    slug_key: {
        "source": "curated_cache",
        "topic_slug": slug_key,
        "title": slug_key.replace("_", " ").title(),
        "source_url": f"https://www.w3schools.com/python/{slug_key}.asp",
        "examples": ex_list
    }
    for slug_key, ex_list in FALLBACK_EXAMPLES.items()
}

def get_or_scrape_coding_reference(
    topic: str,
    db: Optional[Session] = None
) -> Dict[str, Any]:
    """
    Retrieves canonical coding examples and reference patterns for a topic:
    1. First checks in-memory cache (0ms).
    2. Then checks local database cache table (if db is provided).
    3. If cache miss, scrapes the canonical tutorial page directly from W3Schools via httpx + BeautifulSoup.
    4. Caches the result in-memory and in DB.
    """
    resolved = resolve_topic_slug(topic)
    slug = resolved["slug"]
    category = resolved["category"]
    title = resolved["title"]

    # 1. In-memory cache
    if slug in _MEM_CODING_CACHE:
        return _MEM_CODING_CACHE[slug]

    # 2. Check local DB cache
    if db:
        try:
            cached = db.query(CodingTopicCache).filter(CodingTopicCache.topic_slug == slug).first()
            if cached and cached.examples:
                logger.info("Retrieved coding reference for '%s' from local DB cache.", slug)
                result = {
                    "source": "cache",
                    "topic_slug": slug,
                    "title": cached.title,
                    "source_url": cached.source_url,
                    "examples": cached.examples
                }
                _MEM_CODING_CACHE[slug] = result
                return result
        except Exception as e:
            try:
                db.rollback()
            except Exception:
                pass
            logger.warning("Cache lookup notice: %s", e)

    # 3. Scrape from W3Schools directly
    scrape_res = fetch_w3schools_page(slug, category)
    examples = scrape_res.get("examples", [])
    source_url = scrape_res.get("url", f"https://www.w3schools.com/{category}/{slug}.asp")

    # 4. Fallback to curated examples if scraping was empty
    if not examples:
        for fallback_key, fb_examples in FALLBACK_EXAMPLES.items():
            if fallback_key in slug or slug in fallback_key:
                examples = fb_examples
                break
        if not examples:
            examples = FALLBACK_EXAMPLES.get("python_functions", [])

    # 5. Save to cache in DB
    if db and examples:
        try:
            new_cache = CodingTopicCache(
                topic_slug=slug,
                category=category,
                source_url=source_url,
                title=title,
                examples=examples
            )
            db.merge(new_cache)
            db.flush()
            logger.info("Saved coding reference for '%s' to local DB cache.", slug)
        except Exception as e:
            logger.warning("Could not persist to coding cache: %s", e)
            try:
                db.rollback()
            except Exception:
                pass

    result = {
        "source": "w3schools_scraped",
        "topic_slug": slug,
        "title": title,
        "source_url": source_url,
        "examples": examples
    }
    _MEM_CODING_CACHE[slug] = result
    return result
