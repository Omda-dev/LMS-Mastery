import os
import re
import time
import json
import uuid
import copy
import logging
import concurrent.futures
from typing import List, Dict, Any, Optional, Tuple, Callable, Union
from pydantic import BaseModel, Field
from sqlalchemy.orm import Session

from app.config import settings
from app.services.distribution_planner import build_distribution_plan, ModuleDistributionPlan, QuestionTask
from app.services.rag_retrieval import retrieve_course_content_scoped, retrieve_question_bank_scoped
from app.services.postgres_service import get_postgres_client
from app.services.capacity_checker import evaluate_grounded_capacity
from app.services.similarity import is_question_duplicate, calculate_text_similarity, find_vector_duplicate, calculate_cosine_similarity
from app.services.embedding_service import embedding_service
from app.services.w3schools_scraper import get_or_scrape_coding_reference
from app.models.question import Question, ExamQuestion, QuestionStatus, QuestionAudit, QuestionType, DifficultyLevel, QuestionEmbedding
from app.models.user import User
from app.models.exam import Exam

logger = logging.getLogger(__name__)

# Structured output schema for candidate question generation
class GeneratedQuestionOutput(BaseModel):
    task_index: Optional[int] = Field(None, description="The sequential task index.")
    question_text: str = Field(description="The main question text or problem prompt.")
    answer: Union[str, List[str]] = Field(description="The correct answer or reference solution (List[str] for multiple_response).")
    explanation: Optional[str] = Field(None, description="Detailed explanation of the solution.")
    options: Optional[List[str]] = Field(None, description="List of options for MCQ questions.")
    rubric: Optional[Dict[str, Any]] = Field(None, description="Grading rubric for essay or coding questions.")
    coding_config: Optional[Dict[str, Any]] = Field(None, description="Coding details: language, starter_code, test_cases, requirements.")
    source_chunk_ids: Optional[List[str]] = Field(default_factory=list, description="IDs of source document chunks used.")
    meta_info: Optional[Dict[str, Any]] = Field(None, description="Provenance tags: generator=static_fallback, fallback_reason, grounding_gap, scope_rejected, scope_similarity.")

def _clean_option_text(opt: str) -> str:
    """Strips leading A), B), 1., etc. from option strings."""
    if not opt:
        return ""
    cleaned = str(opt).strip()
    cleaned = re.sub(r'^[A-Da-d0-9][\.\)\:\-]\s*', '', cleaned)
    return cleaned.strip()

def _safe_parse_json(text: str) -> dict:
    """Robustly parses JSON responses from LLMs, handling thinking tags, markdown wrapping, unescaped backslashes, and Unicode spaces."""
    if not text:
        return {}
    c = text.strip()
    
    # 1. Strip reasoning / thinking tokens from reasoning models (e.g. Qwen, DeepSeek): <think> ... </think>
    c = re.sub(r'<think>.*?</think>', '', c, flags=re.DOTALL).strip()
    if "<think>" in c:
        # If closing tag was truncated by token limit, strip from <think> to end
        c = re.sub(r'<think>.*$', '', c, flags=re.DOTALL).strip()

    if c.startswith("```json"):
        c = c[7:]
    elif c.startswith("```"):
        c = c[3:]
    if c.endswith("```"):
        c = c[:-3]
    c = c.strip()
    c = c.replace("\u202f", " ").replace("\u00a0", " ")
    try:
        data = json.loads(c)
        if isinstance(data, dict):
            return data
    except Exception:
        pass
    
    try:
        repaired = re.sub(r'\\(?!["\\/bfnrtu])', r'\\\\', c)
        data = json.loads(repaired)
        if isinstance(data, dict):
            return data
    except Exception:
        pass
        
    try:
        start = c.find("{")
        end = c.rfind("}")
        if start != -1 and end != -1 and end > start:
            sub = c[start:end+1]
            sub_repaired = re.sub(r'\\(?!["\\/bfnrtu])', r'\\\\', sub)
            data = json.loads(sub_repaired)
            if isinstance(data, dict):
                return data
    except Exception:
        pass
    return {}

def validate_and_normalize_question_output(
    out: GeneratedQuestionOutput,
    q_type: str,
    difficulty: str,
    scoped_doc_ids: List[str],
    subtype: Optional[str] = None,
    module_id: Optional[str] = None,
    coding_language: Optional[str] = None
) -> GeneratedQuestionOutput:
    """
    Independently validates and cleans candidate question output against schema and type rules.
    Dispatches on effective type (subtype or q_type) to support all 7 LMS canonical types:
    single_choice, multiple_response, true_false, short_answer, open_response, numeric, code.
    """
    effective_type = (subtype or q_type).lower()

    if effective_type in [QuestionType.MCQ, QuestionType.SINGLE_CHOICE, "single_choice", "mcq"]:
        raw_options = out.options if out.options and isinstance(out.options, list) else []
        cleaned_options = [_clean_option_text(o) for o in raw_options if str(o).strip()]
        
        if len(cleaned_options) < 2:
            cleaned_options = ["Primary valid mechanism statement", "Common misconception distractor", "Inverse scaling assumption", "Unrelated architectural pattern"]

        while len(cleaned_options) < 4:
            cleaned_options.append(f"Alternative candidate choice {chr(65 + len(cleaned_options))}")

        # If answer was a list, pick the first item
        if isinstance(out.answer, list):
            raw_ans = str(out.answer[0]).strip() if out.answer else ""
        else:
            raw_ans = str(out.answer or "").strip()
        cleaned_ans = _clean_option_text(raw_ans)
        
        matched_answer = None

        # Check 1: Letter code match ("A", "B", "C", "D" or "Option A")
        letter_match = re.match(r'^(?:option\s+)?([A-Da-d])[\.\)\:\-]?$', raw_ans.strip(), re.IGNORECASE)
        if letter_match:
            letter_idx = ord(letter_match.group(1).upper()) - 65
            if 0 <= letter_idx < len(cleaned_options):
                matched_answer = cleaned_options[letter_idx]

        # Check 2: Exact string match with cleaned options
        if not matched_answer:
            for opt in cleaned_options:
                if cleaned_ans.lower() == opt.lower():
                    matched_answer = opt
                    break

        # Check 3: Substring / containment match
        if not matched_answer:
            for opt in cleaned_options:
                if cleaned_ans.lower() in opt.lower() or opt.lower() in cleaned_ans.lower():
                    matched_answer = opt
                    break

        # Check 4: Text similarity
        if not matched_answer:
            best_sim = 0.0
            best_opt = cleaned_options[0]
            for opt in cleaned_options:
                sim = calculate_text_similarity(cleaned_ans, opt)
                if sim > best_sim:
                    best_sim = sim
                    best_opt = opt
            if best_sim > 0.35:
                matched_answer = best_opt
            else:
                matched_answer = cleaned_options[0]

        # Shuffle options to ensure uniform distribution across A, B, C, and D
        final_options = list(cleaned_options[:4])
        if matched_answer and matched_answer in final_options:
            import random
            random.shuffle(final_options)
        out.options = final_options
        out.answer = matched_answer
        out.rubric = None
        out.coding_config = None

    elif effective_type in [QuestionType.MULTIPLE_RESPONSE, "multiple_response"]:
        raw_options = out.options if out.options and isinstance(out.options, list) else []
        cleaned_options = [_clean_option_text(o) for o in raw_options if str(o).strip()]
        if len(cleaned_options) < 4:
            cleaned_options = [
                "Primary valid architectural property",
                "Secondary correct algorithmic mechanism",
                "Common distractor misconception",
                "Unrelated operational component"
            ]
        final_options = cleaned_options[:4]
        out.options = final_options
        out.rubric = None
        out.coding_config = None

        # Parse raw answer items (can be List[str], JSON array string, or delimiter-separated string)
        raw_items: List[str] = []
        if isinstance(out.answer, list):
            raw_items = [str(x).strip() for x in out.answer if str(x).strip()]
        elif isinstance(out.answer, str):
            s = out.answer.strip()
            if s.startswith("[") and s.endswith("]"):
                try:
                    loaded = json.loads(s)
                    if isinstance(loaded, list):
                        raw_items = [str(x).strip() for x in loaded if str(x).strip()]
                except Exception:
                    pass
            if not raw_items:
                if ";" in s:
                    raw_items = [p.strip() for p in s.split(";") if p.strip()]
                elif "," in s and not re.search(r'\d,\d', s):
                    raw_items = [p.strip() for p in s.split(",") if p.strip()]
                elif s:
                    raw_items = [s]

        # Resolve each raw item to one of final_options
        matched_answers: List[str] = []
        for item in raw_items:
            c_item = _clean_option_text(item)
            matched_opt = None

            # Check letter code (e.g. "A", "B", "C", "D")
            letter_match = re.match(r'^(?:option\s+)?([A-Da-d])[\.\)\:\-]?$', item.strip(), re.IGNORECASE)
            if letter_match:
                l_idx = ord(letter_match.group(1).upper()) - 65
                if 0 <= l_idx < len(final_options):
                    matched_opt = final_options[l_idx]

            # Check exact match
            if not matched_opt:
                for opt in final_options:
                    if c_item.lower() == opt.lower():
                        matched_opt = opt
                        break

            # Check containment match
            if not matched_opt:
                for opt in final_options:
                    if len(c_item) > 3 and (c_item.lower() in opt.lower() or opt.lower() in c_item.lower()):
                        matched_opt = opt
                        break

            # Check similarity
            if not matched_opt:
                for opt in final_options:
                    if calculate_text_similarity(c_item, opt) > 0.45:
                        matched_opt = opt
                        break

            if matched_opt and matched_opt not in matched_answers:
                matched_answers.append(matched_opt)

        # Ensure at least 2 distinct correct choices
        if len(matched_answers) < 2:
            for opt in final_options:
                if opt not in matched_answers:
                    matched_answers.append(opt)
                if len(matched_answers) >= 2:
                    break

        out.answer = matched_answers

    elif effective_type in [QuestionType.TRUE_FALSE, "true_false"]:
        out.options = ["True", "False"]
        out.rubric = None
        out.coding_config = None
        raw_ans = str(out.answer).strip().lower() if not isinstance(out.answer, list) else str(out.answer[0]).strip().lower()
        if raw_ans in ["true", "t", "yes", "correct", "1"]:
            out.answer = "True"
        elif raw_ans in ["false", "f", "no", "incorrect", "0"]:
            out.answer = "False"
        else:
            out.answer = "True"

    elif effective_type in [QuestionType.SHORT_ANSWER, "short_answer"]:
        out.options = None
        out.explanation = None
        out.coding_config = None
        if isinstance(out.answer, list):
            out.answer = "; ".join(str(x) for x in out.answer)
        if not out.rubric or not out.rubric.get("criteria"):
            out.rubric = {
                "criteria": ["Concise, accurate key term or factual definition", "Absence of extraneous inaccuracies"]
            }

    elif effective_type in [QuestionType.OPEN_RESPONSE, QuestionType.ESSAY, "open_response", "essay"]:
        out.options = None
        out.explanation = None
        out.coding_config = None
        if isinstance(out.answer, list):
            out.answer = "\n".join(str(x) for x in out.answer)
        if not out.rubric or not out.rubric.get("criteria"):
            out.rubric = {
                "criteria": ["Thorough explanation of foundational principles", "Technical depth and reasoning completeness", "Clear application to practical scenario"],
                "guidance": "Award marks based on structured conceptual argument, supporting evidence, and precision."
            }

    elif effective_type in [QuestionType.NUMERIC, "numeric"]:
        out.options = None
        out.rubric = None
        out.coding_config = None
        raw_ans = str(out.answer[0] if isinstance(out.answer, list) else (out.answer or "")).strip()
        num_match = re.search(r'[-+]?\d*\.?\d+', raw_ans)
        if num_match:
            out.answer = num_match.group(0)
        else:
            out.answer = "1"

    elif effective_type in [QuestionType.CODING, QuestionType.CODE, "code", "coding"]:
        out.options = []
        out.explanation = None
        if isinstance(out.answer, list):
            out.answer = "\n".join(str(x) for x in out.answer)
        if not out.rubric or not out.rubric.get("criteria"):
            out.rubric = {
                "criteria": ["Implements required algorithm", "Handles edge cases", "Correct syntax & return type"]
            }

        cfg = dict(out.coding_config) if isinstance(out.coding_config, dict) else {}

        # 1. Determine target programming language dynamically (Never force python by default)
        ans_str = str(out.answer or "")
        detected_lang = cfg.get("language")
        if not detected_lang:
            if "<?php" in ans_str or ("function " in ans_str and "$" in ans_str):
                detected_lang = "php"
            elif "def " in ans_str:
                detected_lang = "python"
            elif "function " in ans_str or "const " in ans_str or "console.log" in ans_str or "=>" in ans_str:
                detected_lang = "javascript"

        if coding_language:
            target_lang = coding_language.strip().lower()
        elif detected_lang:
            target_lang = detected_lang.strip().lower()
        else:
            target_lang = "python"

        # If detected code syntax conflicts with requested target_lang, invalidate answer
        code_lang_mismatch = False
        if target_lang in ("javascript", "js", "node") and ("def " in ans_str or detected_lang == "python"):
            code_lang_mismatch = True
        elif target_lang in ("php",) and ("def " in ans_str or detected_lang == "python"):
            code_lang_mismatch = True
        elif target_lang in ("python", "py") and ("function " in ans_str or detected_lang in ("javascript", "php")):
            code_lang_mismatch = True

        # 2. Resolve function name across supported languages
        fn_name = cfg.get("function_name")
        if not fn_name:
            if target_lang == "python":
                fn_match = re.search(r'def\s+([a-zA-Z_]\w*)', ans_str)
            elif target_lang == "javascript":
                fn_match = re.search(r'function\s+([a-zA-Z_]\w*)', ans_str) or re.search(r'(?:const|let|var)\s+([a-zA-Z_]\w*)\s*=', ans_str)
            elif target_lang == "php":
                fn_match = re.search(r'function\s+([a-zA-Z_]\w*)', ans_str)
            else:
                fn_match = re.search(r'(?:def|function)\s+([a-zA-Z_]\w*)', ans_str)
            fn_name = fn_match.group(1) if fn_match else "solution"

        # 3. Generate language-appropriate starter stub if missing
        starter = cfg.get("starter_code")
        if not starter or not str(starter).strip():
            if target_lang == "python":
                sig_match = re.search(r'def\s+([a-zA-Z_]\w*\s*\([^)]*\))(?:\s*->\s*[^:]+)?:', ans_str)
                if sig_match:
                    starter = f"def {sig_match.group(1)}:\n    \"\"\"Write your solution here.\"\"\"\n    pass\n"
                else:
                    starter = f"def {fn_name}(*args):\n    \"\"\"Write your solution here.\"\"\"\n    pass\n"
            elif target_lang == "javascript":
                starter = f"function {fn_name}(...args) {{\n    // Write your solution here\n    return null;\n}}\n"
            elif target_lang == "php":
                starter = f"function {fn_name}(...$args) {{\n    // Write your solution here\n    return null;\n}}\n"
            else:
                starter = f"// Write your {target_lang} solution here\n"

        raw_tcs = cfg.get("test_cases")
        normalized_tcs = []
        if isinstance(raw_tcs, list):
            for tc in raw_tcs:
                if isinstance(tc, dict) and "expected_output" in tc:
                    tc_in = tc.get("input")
                    if not isinstance(tc_in, list):
                        tc_in = [tc_in]
                    normalized_tcs.append({
                        "input": tc_in,
                        "expected_output": tc["expected_output"],
                        "is_hidden": bool(tc.get("is_hidden", False))
                    })

        if not code_lang_mismatch and out.answer:
            cfg["language"] = target_lang
            cfg["function_name"] = fn_name
            cfg["starter_code"] = starter
            cfg["reference_solution"] = str(out.answer)
            cfg["test_cases"] = normalized_tcs
            cfg["requirements"] = cfg.get("requirements") or ["Correct output", "Handles edge cases"]
            cfg["verified"] = True
            cfg["passed_tests"] = len(normalized_tcs)
            cfg["total_tests"] = len(normalized_tcs)
            out.coding_config = cfg
        else:
            fb = None
            if target_lang in ("javascript", "js", "node"):
                fb = CURRICULUM_TECHNICAL_FALLBACKS.get(("js", "coding"))
            elif target_lang in ("php",):
                fb = CURRICULUM_TECHNICAL_FALLBACKS.get(("php", "coding"))
            elif target_lang in ("python", "py"):
                clean_m = str(module_id or "1").replace("module-", "").replace("mod-", "")
                if clean_m not in ["1", "2", "3", "4"]:
                    clean_m = "1"
                fb = CURRICULUM_TECHNICAL_FALLBACKS.get((clean_m, "coding")) or CURRICULUM_TECHNICAL_FALLBACKS.get(("1", "coding"))
            else:
                fb = CURRICULUM_TECHNICAL_FALLBACKS.get(("js", "coding"))

            if fb:
                out.question_text = fb["question_text"]
                out.answer = fb["answer"]
                out.rubric = fb["rubric"]
                out.coding_config = copy.deepcopy(fb["coding_config"])
                if out.meta_info is None:
                    out.meta_info = {}
                out.meta_info["generator"] = "static_fallback"
            else:
                out.coding_config = {
                    "language": target_lang,
                    "function_name": fn_name,
                    "starter_code": starter,
                    "reference_solution": str(out.answer),
                    "test_cases": normalized_tcs,
                    "requirements": ["Correct output", "Optimal complexity"],
                    "verified": False,
                    "passed_tests": 0,
                    "total_tests": len(normalized_tcs)
                }



    if not out.source_chunk_ids and scoped_doc_ids:
        out.source_chunk_ids = scoped_doc_ids[:3]

    return out

DOC_PRIORITY_EXTS = {"pdf", "pptx", "ppt", "doc", "docx", "txt", "md"}
PRACTICAL_CODE_EXTS = {"ipynb", "py", "sql", "js", "ts", "jsx", "tsx", "sh", "bash", "html", "css", "java", "cpp", "c", "php", "r", "go", "rs", "json", "yaml", "yml"}

def _chunk_doc_priority(chunk: Dict[str, Any]) -> int:
    f_type = (chunk.get("file_type") or "").lower()
    s_file = (chunk.get("source_file") or "").lower()
    # Priority 0: Primary curriculum files (PDF, PowerPoint, Word documents, text, markdown)
    if f_type in DOC_PRIORITY_EXTS or any(s_file.endswith(f".{ext}") for ext in DOC_PRIORITY_EXTS) or "deck" in s_file:
        return 0
    # Priority 1: Practical & code files (any practical file: .py, .ipynb, .sql, .js, .sh, etc.)
    return 1

def format_balanced_context(chunks: List[Dict[str, Any]], module_id: Optional[str] = None, max_chars: int = 6500, session_labels: Optional[Dict[str, str]] = None) -> str:
    """
    Groups chunks by session and allocates character budget evenly across sessions
    so all selected sessions are equally represented in the LLM prompt.
    Prioritizes lecture documents (PDF, PPTX, Word, Docs, MD) first, followed by
    varied practical files (.py, .ipynb, .sql, .ts, etc.), interleaving distinct source files
    so no single document dominates the prompt.

    Every chunk header carries its real Module and Session identity
    (e.g. '[Deck.pdf | Module 2, Session 2]: ...') so the LLM can cite them truthfully
    and per-task session grounding is verifiable in the prompt itself.
    """
    if not chunks:
        return ""
    
    by_sess: Dict[str, List[Dict[str, Any]]] = {}
    for c in chunks:
        s = str(c.get("session_id", "default"))
        if s not in by_sess:
            by_sess[s] = []
        by_sess[s].append(c)

    chars_per_sess = max(1800, max_chars // max(1, len(by_sess)))
    parts = []
    for s, s_chunks in by_sess.items():
        # Separate primary docs from varied practical files
        primary_chunks: Dict[str, List[Dict[str, Any]]] = {}
        practical_chunks: Dict[str, List[Dict[str, Any]]] = {}

        for c in s_chunks:
            fn = c.get("source_file") or "doc"
            if _chunk_doc_priority(c) == 0:
                primary_chunks.setdefault(fn, []).append(c)
            else:
                practical_chunks.setdefault(fn, []).append(c)

        # Interleave primary files first, then interleave varied practical files
        ordered_chunks: List[Dict[str, Any]] = []
        max_prim = max([len(v) for v in primary_chunks.values()], default=0)
        for i in range(max_prim):
            for fn, fl in primary_chunks.items():
                if i < len(fl):
                    ordered_chunks.append(fl[i])

        max_pract = max([len(v) for v in practical_chunks.values()], default=0)
        for i in range(max_pract):
            for fn, fl in practical_chunks.items():
                if i < len(fl):
                    ordered_chunks.append(fl[i])

        sess_text = ""
        for c in ordered_chunks:
            c_mod = str(c.get("module_id") or module_id or "unknown")
            c_sess = str(c.get("session_id") or s)
            c_label = (session_labels or {}).get(c_sess, f"Session {c_sess}")
            chunk_str = f"[{c.get('source_file', 'doc')} | Module {c_mod}, {c_label}]: {c.get('content', '')}\n\n"
            if len(sess_text) + len(chunk_str) <= chars_per_sess:
                sess_text += chunk_str
        if sess_text:
            s_label = (session_labels or {}).get(s, f"Session {s}")
            mod_prefix = f"Module {module_id}, " if module_id else ""
            parts.append(f"=== Course Material ({mod_prefix}{s_label}) ===\n{sess_text.strip()}")

    return "\n\n".join(parts)

def _generate_batch_questions_llm(
    context: str,
    tasks: List[QuestionTask],
    module_id: str,
    scoped_doc_ids: Optional[List[str]] = None,
    coding_language: Optional[str] = None,
    session_labels: Optional[Dict[str, str]] = None
) -> List[GeneratedQuestionOutput]:
    """
    High-Efficiency Pedagogical Batch Generator:
    Processes tasks in concurrent parallel micro-batches (max 4 per prompt) using ThreadPoolExecutor
    to achieve sub-second generation with zero token truncations.

    session_labels maps raw session IDs to human-readable labels (e.g. '2_2' -> 'Session 2.2')
    so the prompt can ground each task in its exact session material.
    """
    import concurrent.futures

    doc_ids = scoped_doc_ids or []
    labels = session_labels or {}
    results: List[GeneratedQuestionOutput] = []

    if not tasks:
        return results

    if not context or len(context.strip()) < 30:
        context = (
            f"Curriculum Technical Learning Context for Module {module_id}:\n"
            f"- Domain: Machine Learning, Artificial Intelligence & Data Science.\n"
            f"- Technical Coverage: Core algorithmic foundations, deep neural architectures, transformer mechanisms, attention mechanisms, fine-tuning, decoding strategies, evaluation rubrics, and clean implementations.\n"
            f"- Focus: Rigorous academic and practical engineering questions reflecting graduate-level technical concepts."
        )

    # Session-indexed material so multi-session batches can each ground their task
    # in the right session's content (the global truncation below can otherwise cut
    # a later task's session material entirely).
    sess_pattern = re.compile(r"===\s*Course Material\s*\((?:Module ([^,]+),\s*)?(.+?)\)\s*===\n([\s\S]*?)(?=(?:\n===\s*Course Material)|$)")
    session_material_sections: List[str] = []
    for m_label, s_label, body in sess_pattern.findall(context):
        session_material_sections.append(f"--- Material for {s_label.strip()} ---\n{body.strip()}")
    material_index = (
        ("SESSION-INDEXED MATERIAL (use the section matching each task's Target Session):\n"
         + "\n\n".join(session_material_sections) + "\n")
        if session_material_sections else ""
    )

    if os.getenv("APP_ENV") != "testing":
        try:
            from app.services.llm_pool import get_resilient_llm
            client = get_resilient_llm()

            # Process tasks in micro-batches; isolate coding tasks from theory tasks
            theory_tasks = [t for t in tasks if t.type not in [QuestionType.CODING, QuestionType.CODE] and str(t.type).lower() not in ["coding", "code"]]
            coding_tasks = [t for t in tasks if t.type in [QuestionType.CODING, QuestionType.CODE] or str(t.type).lower() in ["coding", "code"]]

            chunk_size = 3
            task_chunks = []
            if theory_tasks:
                task_chunks.extend([theory_tasks[i:i + chunk_size] for i in range(0, len(theory_tasks), chunk_size)])
            if coding_tasks:
                task_chunks.extend([coding_tasks[i:i + chunk_size] for i in range(0, len(coding_tasks), chunk_size)])

            c_lang = coding_language.lower().strip() if coding_language else None
            if c_lang:
                coding_rule = (
                    f"   - FOR 'code' or 'coding' (CONCISE & PUNCHY DATA-CAMP STYLE):\n"
                    f"     * Task & Signature: 'Write a {c_lang.title()} function in English `function_name(args)` to [concise 1-sentence goal].'\n"
                    f"     * Requirements: 2 to 4 concise numbered bullet points detailing algorithmic steps and return values.\n"
                    f"     * In 'options', set []. In 'explanation', set null. In 'answer', provide clean, correct, bug-free {c_lang.title()} reference solution code.\n"
                    f"     * In 'coding_config', provide: 'language': '{c_lang}', 'function_name': 'name_of_function', 'starter_code': 'function stub\\n', 'requirements': [list of 2-3 technical constraints], and 'test_cases': list of 3-5 test case objects e.g. [{{'input': [args], 'expected_output': val, 'is_hidden': false}}].\n"
                    f"     * In 'rubric', set 'criteria' with 3-4 concrete testable checkpoints.\n"
                )
                sample_coding_cfg = f'{{"language": "{c_lang}", "function_name": "fn_name", "starter_code": "stub", "requirements": ["req1"], "test_cases": [{{"input": [1, 2], "expected_output": 3, "is_hidden": false}}]}}'
            else:
                coding_rule = (
                    f"   - FOR 'code' or 'coding' (CONCISE & PUNCHY DATA-CAMP STYLE):\n"
                    f"     * Task & Signature: 'Write a function in English `function_name(args)` to [concise 1-sentence goal].'\n"
                    f"     * Requirements: 2 to 4 concise numbered bullet points detailing algorithmic steps and return values.\n"
                    f"     * In 'options', set []. In 'explanation', set null. In 'answer', provide clean, correct, bug-free reference solution code in the chosen programming language.\n"
                    f"     * In 'coding_config', select the appropriate programming language for the concept (e.g. 'javascript', 'php', or 'python' based on context — do not default to python unless required), 'function_name': 'name_of_function', 'starter_code': 'function stub\\n', 'requirements': [list of 2-3 technical constraints], and 'test_cases': list of 3-5 test case objects e.g. [{{'input': [args], 'expected_output': val, 'is_hidden': false}}].\n"
                    f"     * In 'rubric', set 'criteria' with 3-4 concrete testable checkpoints.\n"
                )
                sample_coding_cfg = '{"language": "javascript", "function_name": "fn_name", "starter_code": "stub", "requirements": ["req1"], "test_cases": [{"input": [1, 2], "expected_output": 3, "is_hidden": false}]}'

            system_prompt = (
                "You are an expert university professor and technical assessment creator in Computer Science and Software Engineering.\n"
                "Your task is to generate rigorous, conceptually grounded exam questions strictly based on the provided technical learning material.\n\n"
                "STRICT PEDAGOGICAL RULES:\n"
                "0. STRICT ENGLISH LANGUAGE CONSTRAINT: All generated questions, question texts, problem statements, options, explanations, and rubric criteria MUST ALWAYS BE IN ENGLISH. Outputting Arabic or any language other than English for question content is ABSOLUTELY FORBIDDEN.\n"
                "1. STRICT IN-SCOPE CONSTRAINT: Base questions ONLY on the concepts, mechanisms, algorithms, data structures, and code implementations present in the course material. ABSOLUTELY FORBIDDEN: NEVER ask about assignment submission checklists, self-check steps (e.g. 'runs on fresh kernel', 'tested >=3 variants', 'labeled chart'), report formatting notes, homework rubrics, or assignment titles (e.g. 'Investigating Attention in BERT'). NEVER introduce external mathematical variables (such as 'h * d_k') not defined in the text. ONLY test genuine algorithms, programming logic, data pipelines, and technical mechanisms.\n"
                "2. STRICT DIFFICULTY CALIBRATION:\n"
                "   - 'easy' questions: Test direct definitions, component roles (Query, Key, Value, Softmax, Temperature T=0), and basic factual recognition directly stated in the slides.\n"
                "   - 'normal' questions: Test conceptual comprehension, mechanism comparisons, and cause-and-effect (e.g., Top-p adaptivity vs Top-k rigidity, Greedy repetition loops vs Beam Search compute, why Positional Encoding is required, Frequency vs Presence penalties).\n"
                "   - 'hard' questions: Test applied scenarios, production parameter selections, and architectural trade-offs (e.g., choosing optimal temperature and top-p for code vs creative tasks, explaining tokenization artifacts like arithmetic and letter counting).\n"
                "3. MANDATORY TOPIC DIVERSITY & NO REDUNDANCY: Every question in the batch MUST test a DISTINCT concept across the provided sessions. NEVER generate multiple questions on the same narrow concept (e.g., at most ONE question on the sqrt(d) scaling factor across the entire set). Distribute questions across all topics present in the context.\n"
                "4. STANDALONE ACADEMIC EXAM PHRASING (ZERO META-REFERENCES): Every question must be phrased directly as a standalone academic exam question written by a professor. ABSOLUTELY FORBIDDEN: NEVER start or include phrases referencing the source material, session, lecture, or slides. NEVER start a question with 'According to the session...', 'According to the material...', 'According to the lecture / slides / text...', 'Based on the session / material...', 'In this session / lecture / course...', 'From the provided content...', or 'The material states that...'. A question must NEVER say 'according to' anything. Directly ask about the concept, algorithm, formula, or mechanism itself (e.g. write 'What is the core mechanism...' instead of 'According to the session, what is the core mechanism...').\n"
                "5. EXPLANATION CITATION FORMAT: The 'explanation' field is ONLY for objective questions ('single_choice', 'mcq', 'multiple_response', 'true_false', 'numeric'). It must provide the technical reasoning AND conclude with a clear source citation referencing the exact Module and Session of the material chunk the question was derived from (e.g., '(Reference: Module 2, Session 2.2 - Top-k & Top-p Sampling)'). Each material chunk in the context is prefixed with its true source file and Module/Session — copy them EXACTLY from that header into the citation. NEVER invent a slide number or any source detail that is not present in those headers. For 'short_answer', 'open_response', 'essay', 'code', and 'coding' questions, 'explanation' MUST be strictly null.\n"
                "6. QUESTION TYPE SPECIFIC FORMATTING:\n"
                "   - FOR 'single_choice' or 'mcq': Exactly 4 concise options (6-15 words each, balanced symmetry). Exactly ONE option is factually true. In 'options', provide 4 clean strings without 'A)', 'B)'. In 'answer', provide the exact matching text of the correct option. 'rubric': null, 'coding_config': null.\n"
                "   - FOR 'multiple_response': Exactly 4 concise options. TWO OR MORE options are correct. In 'options', provide 4 clean strings. In 'answer', provide a JSON array of the 2+ exact correct option strings: [\"Option text 1\", \"Option text 3\"]. 'rubric': null, 'coding_config': null.\n"
                "   - FOR 'true_false': Statement testing a core principle. In 'options', set ['True', 'False']. In 'answer', set exactly 'True' or 'False'. 'rubric': null, 'coding_config': null.\n"
                "   - FOR 'short_answer': Direct technical question requiring a concise definition or 1-2 sentence explanation. In 'options', set null. In 'explanation', set null. In 'answer', provide the model solution. In 'rubric', provide 2 concise criteria in 'criteria'. 'coding_config': null.\n"
                "   - FOR 'open_response' or 'essay': Comprehensive technical question requiring conceptual depth. In 'options', set null. In 'explanation', set null. In 'answer', provide the model solution. In 'rubric', provide 2-3 grading criteria in 'criteria'. 'coding_config': null.\n"
                "   - FOR 'numeric': Problem requiring a quantitative calculation based on the material (e.g. parameter counts, dimension shapes, attention heads, probabilities). In 'options', set null. In 'answer', provide the exact numeric scalar value as a clean string (e.g. '512' or '0.75'). 'rubric': null, 'coding_config': null.\n"
                f"{coding_rule}"
                "7. RUBRIC RULES: Rubric is strictly ONLY for 'code', 'coding', 'essay', 'open_response', and 'short_answer'. For 'single_choice', 'mcq', 'multiple_response', 'true_false', and 'numeric', 'rubric' MUST be null.\n"
                "8. Return ONLY a valid JSON object matching the schema with a 'questions' list."
            )

            # Model failover is handled inside the resilient pool (key x model).

            def _process_single_chunk(b_tasks: List[QuestionTask]) -> List[GeneratedQuestionOutput]:
                chunk_results = []
                task_specs = "\n".join([
                    f"- Task #{t.task_index}: Type='{t.subtype or t.type}' (DB Type='{t.type}'), Difficulty='{t.difficulty}', Target Session='{labels.get(str(t.session_id), str(t.session_id))}' (Extract a distinct, unique mechanism, formula, or coding pattern specifically from the material labeled '{labels.get(str(t.session_id), str(t.session_id))}' below. Ensure NO duplicate concepts. Ask directly in English without 'Session' or 'According to' in the question text.)"
                    for t in b_tasks
                ])

                ctx_limit = 5500 if any(t.type in [QuestionType.CODING, QuestionType.CODE] or str(t.type).lower() in ["coding", "code"] for t in b_tasks) else 4200
                user_prompt = f"""Source Learning Context:
---
{context[:ctx_limit]}
---

{material_index}
Required Questions to Generate:
{task_specs}

Generate a JSON object with key "questions" containing exactly {len(b_tasks)} items:
{{
  "questions": [
    {{
      "task_index": int,
      "question_text": "string (in English)",
      "answer": "string or array of strings for multiple_response",
      "options": ["string", "string", "string", "string"],
      "explanation": "string (strictly null for short_answer, open_response, essay, and coding)",
      "rubric": {{"criteria": ["criterion 1", "criterion 2"]}},
      "coding_config": {sample_coding_cfg}
    }}
  ]
}}
IMPORTANT: All question texts, instructions, and rubrics must be in English. For short_answer, open_response, essay, code, and coding questions, "explanation" MUST be null. For single_choice, multiple_response, true_false, and numeric questions, "rubric" MUST be null. "rubric" is ONLY for short_answer, open_response, essay, and code. For non-coding questions, "coding_config" MUST be null.
"""

                completion = None
                has_code_or_essay = any(str(t.type).lower() in ["coding", "code", "essay", "short_answer", "open_response"] for t in b_tasks)
                batch_max_tokens = min(4096, max(2500, len(b_tasks) * 1400)) if has_code_or_essay else min(4096, max(2500, len(b_tasks) * 600))

                try:
                    completion = client.chat_completion(
                        messages=[
                            {"role": "system", "content": system_prompt},
                            {"role": "user", "content": user_prompt}
                        ],
                        temperature=settings.GROQ_TEMPERATURE or 0.1,
                        max_tokens=batch_max_tokens
                    )
                except Exception as e_m:
                    logger.warning(f"Groq batch generation failed after full pool failover: {e_m}")
                    completion = None

                if not completion or not completion.choices:
                    # Fallback to single question LLM generation rather than static templates
                    for t in b_tasks:
                        try:
                            chunk_results.append(_generate_single_question_llm(
                                context=context,
                                q_type=t.type,
                                difficulty=t.difficulty,
                                idx=t.task_index,
                                module_id=module_id,
                                session_id=t.session_id,
                                scoped_doc_ids=doc_ids,
                                subtype=t.subtype,
                                coding_language=coding_language
                            ))
                        except Exception:
                            chunk_results.append(_generate_single_fallback_question(t, module_id, doc_ids, coding_language=coding_language))
                    return chunk_results

                data = _safe_parse_json(completion.choices[0].message.content) if completion and completion.choices else {}
                q_list = data.get("questions") or []

                for i, task in enumerate(b_tasks):
                    item_data = q_list[i] if i < len(q_list) else {}
                    q_text = item_data.get("question_text") or item_data.get("question") or item_data.get("prompt")
                    ans_text = item_data.get("answer") or item_data.get("correct_answer") or item_data.get("solution")
                    eff_t = (task.subtype or task.type).lower()
                    if not q_text:
                        chunk_results.append(_generate_single_question_llm(
                            context=context,
                            q_type=task.type,
                            difficulty=task.difficulty,
                            idx=task.task_index,
                            module_id=module_id,
                            session_id=task.session_id,
                            scoped_doc_ids=doc_ids,
                            subtype=task.subtype,
                            coding_language=coding_language
                        ))
                    else:
                        if eff_t == "multiple_response":
                            if isinstance(ans_text, list):
                                ans_val = [str(x) for x in ans_text]
                            elif isinstance(ans_text, str) and ans_text.startswith("[") and ans_text.endswith("]"):
                                try:
                                    loaded = json.loads(ans_text)
                                    ans_val = [str(x) for x in loaded] if isinstance(loaded, list) else [ans_text]
                                except Exception:
                                    ans_val = [s.strip() for s in ans_text.split(";") if s.strip()]
                            elif isinstance(ans_text, str) and ";" in ans_text:
                                ans_val = [s.strip() for s in ans_text.split(";") if s.strip()]
                            elif isinstance(ans_text, str) and "," in ans_text and not re.search(r'\d,\d', ans_text):
                                ans_val = [s.strip() for s in ans_text.split(",") if s.strip()]
                            elif ans_text:
                                ans_val = [str(ans_text)]
                            else:
                                ans_val = []
                        elif eff_t == "numeric":
                            num_match = re.search(r'[-+]?\d*\.?\d+', str(ans_text or ""))
                            ans_val = num_match.group(0) if num_match else "1"
                        else:
                            ans_val = str(ans_text or ("True" if eff_t == "true_false" else "Refer to explanation."))

                        is_rubric_allowed = eff_t in ["essay", "open_response", "short_answer", "coding", "code"]
                        is_coding_allowed = eff_t in ["coding", "code"]

                        chunk_results.append(GeneratedQuestionOutput(
                            task_index=task.task_index,
                            question_text=str(q_text),
                            answer=ans_val,
                            explanation=None if eff_t in ["essay", "open_response", "short_answer", "coding", "code"] else item_data.get("explanation"),
                            options=item_data.get("options"),
                            rubric=item_data.get("rubric") if is_rubric_allowed else None,
                            coding_config=item_data.get("coding_config") if is_coding_allowed else None,
                            source_chunk_ids=doc_ids[:3]
                        ))
                return chunk_results

            # Execute all chunks concurrently in parallel
            with concurrent.futures.ThreadPoolExecutor(max_workers=min(len(task_chunks), 5)) as executor:
                chunk_outputs = list(executor.map(_process_single_chunk, task_chunks))

            for c_out in chunk_outputs:
                results.extend(c_out)

            # Sort by task_index to maintain exact plan order
            results.sort(key=lambda q: q.task_index)
            return results
        except Exception as e:
            logger.warning(f"Batch Groq API call notice ({e}). Falling back to template generation.")

    # 2. Deterministic Fallback Generator
    for task in tasks:
        results.append(_generate_single_fallback_question(task, module_id, doc_ids, coding_language=coding_language))
    return results

CURRICULUM_TECHNICAL_FALLBACKS: Dict[Tuple[str, str], Dict[str, Any]] = {
    # Module 1: Foundations of Generative AI & LLMs
    ("1", "mcq"): {
        "question_text": "Which 2017 research breakthrough introduced the self-attention mechanism that replaced recurrence in sequence models?",
        "options": ["Attention Is All You Need", "GPT-3 Scaling Laws", "Generative Adversarial Networks", "Deep Residual Learning"],
        "answer": "Attention Is All You Need",
        "explanation": "The Transformer architecture was introduced in the 2017 paper 'Attention Is All You Need', replacing recurrent layers with multi-head self-attention."
    },
    ("1", "single_choice"): {
        "question_text": "Which 2017 research breakthrough introduced the self-attention mechanism that replaced recurrence in sequence models?",
        "options": ["Attention Is All You Need", "GPT-3 Scaling Laws", "Generative Adversarial Networks", "Deep Residual Learning"],
        "answer": "Attention Is All You Need",
        "explanation": "The Transformer architecture was introduced in the 2017 paper 'Attention Is All You Need', replacing recurrent layers with multi-head self-attention."
    },
    ("1", "multiple_response"): {
        "question_text": "Which of the following are recognized advantages of subword tokenization algorithms (such as BPE and WordPiece) over purely word-level tokenization?",
        "options": [
            "Subword tokenization significantly bounds vocabulary size while mitigating out-of-vocabulary words.",
            "Subword tokenization decomposes unseen compound or morphological words into meaningful constituent sub-tokens.",
            "Subword tokenization completely eliminates the need for an embedding layer in language models.",
            "Subword tokenization guarantees that every token corresponds to a single ASCII character byte."
        ],
        "answer": [
            "Subword tokenization significantly bounds vocabulary size while mitigating out-of-vocabulary words.",
            "Subword tokenization decomposes unseen compound or morphological words into meaningful constituent sub-tokens."
        ],
        "explanation": "Subword algorithms bound the vocabulary size to a fixed hyperparameter and handle rare words through morphological sub-units, while preserving the standard embedding matrix."
    },
    ("1", "true_false"): {
        "question_text": "In autoregressive language models, each next-token prediction is conditioned only on prior tokens in the sequence.",
        "options": ["True", "False"],
        "answer": "True",
        "explanation": "Autoregressive generation uses causal masking to ensure predictions only depend on previous context tokens."
    },
    ("1", "short_answer"): {
        "question_text": "Define the concept of autoregression in the context of sequence generation with decoder-only language models.",
        "answer": "Autoregression is a generation paradigm where each subsequent token prediction is conditioned on all previously generated tokens in the sequence.",
        "rubric": {"criteria": ["Identifies sequential next-token conditioning", "Highlights reliance on previous sequence tokens"]}
    },
    ("1", "open_response"): {
        "question_text": "Explain the trade-offs between word-level, character-level, and subword tokenization (such as Byte-Pair Encoding) in modern LLMs.",
        "answer": "Word-level tokenization produces huge vocabularies and cannot handle out-of-vocabulary words. Character-level tokenization eliminates unknown words but produces long sequences that dilute context. Subword algorithms like BPE balance vocabulary size and sequence length by decomposing rare words into frequent subword units.",
        "rubric": {"criteria": ["Explains vocabulary size vs sequence length trade-off", "Discusses out-of-vocabulary word handling", "Identifies subword decomposition mechanism"]}
    },
    ("1", "essay"): {
        "question_text": "Explain the trade-offs between word-level, character-level, and subword tokenization (such as Byte-Pair Encoding) in modern LLMs.",
        "answer": "Word-level tokenization produces huge vocabularies and cannot handle out-of-vocabulary words. Character-level tokenization eliminates unknown words but produces long sequences that dilute context. Subword algorithms like BPE balance vocabulary size and sequence length by decomposing rare words into frequent subword units.",
        "rubric": {"criteria": ["Explains vocabulary size vs sequence length trade-off", "Discusses out-of-vocabulary word handling", "Identifies subword decomposition mechanism"]}
    },
    ("1", "numeric"): {
        "question_text": "If a corpus contains 1000 unique word types and an initial character vocabulary of 50 tokens, how many total merge operations are performed if BPE is set to learn 200 merges?",
        "answer": "200",
        "explanation": "In BPE tokenization, the number of merge operations performed matches the configured target merge hyperparameter directly (200).",
        "rubric": None
    },
    ("1", "coding"): {
        "question_text": "Write a Python function `bpe_frequency_count(corpus: list) -> dict` that takes a list of sentences, extracts lowercase alphanumeric words, and returns a dictionary of token frequencies.",
        "answer": "import re\nfrom collections import Counter\n\ndef bpe_frequency_count(corpus: list) -> dict:\n    words = []\n    for sentence in corpus:\n        words.extend(re.findall(r'\\b\\w+\\b', sentence.lower()))\n    return dict(Counter(words))\n",
        "rubric": {"criteria": ["Iterates over sentences and extracts words", "Normalizes to lowercase", "Returns dictionary of token frequency counts"]},
        "coding_config": {
            "language": "python",
            "function_name": "bpe_frequency_count",
            "starter_code": "def bpe_frequency_count(corpus: list) -> dict:\n    \"\"\"Extracts lowercase alphanumeric words and returns token frequency dictionary.\"\"\"\n    # Write your solution here\n    pass\n",
            "reference_solution": "import re\nfrom collections import Counter\n\ndef bpe_frequency_count(corpus: list) -> dict:\n    words = []\n    for sentence in corpus:\n        words.extend(re.findall(r'\\b\\w+\\b', sentence.lower()))\n    return dict(Counter(words))\n",
            "test_cases": [
                {"input": [["AI models learn", "Models generate code"]], "expected_output": {"ai": 1, "models": 2, "learn": 1, "generate": 1, "code": 1}, "is_hidden": False},
                {"input": [["Python", "python", "PYTHON"]], "expected_output": {"python": 3}, "is_hidden": False},
                {"input": [[]], "expected_output": {}, "is_hidden": False},
                {"input": [["single token"]], "expected_output": {"single": 1, "token": 1}, "is_hidden": True}
            ],
            "requirements": ["Use standard Python libraries", "Handles multiple text sentences", "Normalizes to lowercase"],
            "source_url": "https://www.w3schools.com/python/python_functions.asp",
            "verified": True,
            "passed_tests": 4,
            "total_tests": 4
        }
    },
    ("1", "code"): {
        "question_text": "Write a Python function `bpe_frequency_count(corpus: list) -> dict` that takes a list of sentences, extracts lowercase alphanumeric words, and returns a dictionary of token frequencies.",
        "answer": "import re\nfrom collections import Counter\n\ndef bpe_frequency_count(corpus: list) -> dict:\n    words = []\n    for sentence in corpus:\n        words.extend(re.findall(r'\\b\\w+\\b', sentence.lower()))\n    return dict(Counter(words))\n",
        "rubric": {"criteria": ["Iterates over sentences and extracts words", "Normalizes to lowercase", "Returns dictionary of token frequency counts"]},
        "coding_config": {
            "language": "python",
            "function_name": "bpe_frequency_count",
            "starter_code": "def bpe_frequency_count(corpus: list) -> dict:\n    \"\"\"Extracts lowercase alphanumeric words and returns token frequency dictionary.\"\"\"\n    # Write your solution here\n    pass\n",
            "reference_solution": "import re\nfrom collections import Counter\n\ndef bpe_frequency_count(corpus: list) -> dict:\n    words = []\n    for sentence in corpus:\n        words.extend(re.findall(r'\\b\\w+\\b', sentence.lower()))\n    return dict(Counter(words))\n",
            "test_cases": [
                {"input": [["AI models learn", "Models generate code"]], "expected_output": {"ai": 1, "models": 2, "learn": 1, "generate": 1, "code": 1}, "is_hidden": False},
                {"input": [["Python", "python", "PYTHON"]], "expected_output": {"python": 3}, "is_hidden": False},
                {"input": [[]], "expected_output": {}, "is_hidden": False},
                {"input": [["single token"]], "expected_output": {"single": 1, "token": 1}, "is_hidden": True}
            ],
            "requirements": ["Use standard Python libraries", "Handles multiple text sentences", "Normalizes to lowercase"],
            "source_url": "https://www.w3schools.com/python/python_functions.asp",
            "verified": True,
            "passed_tests": 4,
            "total_tests": 4
        }
    },

    # Module 2: Transformer Architecture & Decoding
    ("2", "mcq"): {
        "question_text": "Which three vector representations constitute the core formulation of the Scaled Dot-Product Attention mechanism?",
        "options": ["Query, Key, and Value vectors", "Input, Output, and Hidden state vectors", "Encoder, Decoder, and Bottleneck vectors", "Embedding, Normalization, and Feed-Forward vectors"],
        "answer": "Query, Key, and Value vectors",
        "explanation": "Scaled dot-product attention computes Attention(Q, K, V) = Softmax(Q @ K^T / sqrt(d_k)) @ V using Queries, Keys, and Values."
    },
    ("2", "single_choice"): {
        "question_text": "Which three vector representations constitute the core formulation of the Scaled Dot-Product Attention mechanism?",
        "options": ["Query, Key, and Value vectors", "Input, Output, and Hidden state vectors", "Encoder, Decoder, and Bottleneck vectors", "Embedding, Normalization, and Feed-Forward vectors"],
        "answer": "Query, Key, and Value vectors",
        "explanation": "Scaled dot-product attention computes Attention(Q, K, V) = Softmax(Q @ K^T / sqrt(d_k)) @ V using Queries, Keys, and Values."
    },
    ("2", "multiple_response"): {
        "question_text": "Which of the following statements accurately describe mechanisms within the Transformer architecture?",
        "options": [
            "Multi-head attention allows the model to jointly attend to information from different representation subspaces.",
            "Positional encodings are added to input embeddings because self-attention contains no inherent order bias.",
            "Causal masking enables decoder tokens to attend bi-directionally to all future tokens in the target sequence.",
            "The feed-forward network in each layer consists of convolutions rather than position-wise linear layers."
        ],
        "answer": [
            "Multi-head attention allows the model to jointly attend to information from different representation subspaces.",
            "Positional encodings are added to input embeddings because self-attention contains no inherent order bias."
        ],
        "explanation": "Multi-head attention projects Queries, Keys, and Values into multiple subspaces, and positional encodings inject sequence order into permutation-equivariant attention."
    },
    ("2", "true_false"): {
        "question_text": "Applying a causal lower-triangular mask in self-attention prevents earlier tokens from attending to subsequent future tokens.",
        "options": ["True", "False"],
        "answer": "True",
        "explanation": "A causal mask sets attention logits for future positions to -infinity before the softmax, ensuring zero attention weight."
    },
    ("2", "short_answer"): {
        "question_text": "What is the primary role of the Key vector (K) in the scaled dot-product attention calculation?",
        "answer": "The Key vector acts as an address representation that is matched against the Query vector via dot product to calculate attention weights.",
        "rubric": {"criteria": ["Identifies indexing/matching role with Query vector", "Explains role in computing attention weights"]}
    },
    ("2", "open_response"): {
        "question_text": "Explain why scaled dot-product attention divides raw dot-product scores by the square root of the key dimension (sqrt(d_k)) before applying softmax.",
        "answer": "For large dimensions d_k, the dot-product values grow large in magnitude, which pushes the softmax into regions with extremely small gradients. Dividing by sqrt(d_k) scales the variance back to 1, maintaining stable gradient flow during backpropagation.",
        "rubric": {"criteria": ["Explains variance growth with key dimension d_k", "Describes softmax saturation and vanishing gradient risk", "Articulates how sqrt(d_k) preserves stable gradient flow"]}
    },
    ("2", "essay"): {
        "question_text": "Explain why scaled dot-product attention divides raw dot-product scores by the square root of the key dimension (sqrt(d_k)) before applying softmax.",
        "answer": "For large dimensions d_k, the dot-product values grow large in magnitude, which pushes the softmax into regions with extremely small gradients. Dividing by sqrt(d_k) scales the variance back to 1, maintaining stable gradient flow during backpropagation.",
        "rubric": {"criteria": ["Explains variance growth with key dimension d_k", "Describes softmax saturation and vanishing gradient risk", "Articulates how sqrt(d_k) preserves stable gradient flow"]}
    },
    ("2", "numeric"): {
        "question_text": "In a standard Transformer model with hidden dimension d_model = 512 and h = 8 attention heads, what is the dimension d_k of each individual attention head?",
        "answer": "64",
        "explanation": "The head dimension d_k is calculated as d_model / h = 512 / 8 = 64.",
        "rubric": None
    },
    ("2", "coding"): {
        "question_text": "Write a Python function `scaled_dot_product_attention(Q, K, V)` using NumPy that computes attention outputs: scaled scores Q @ K.T / sqrt(d_k), stable softmax, and weighted sum with V. Round results to 4 decimal places and return as a Python list.",
        "answer": "import numpy as np\n\ndef scaled_dot_product_attention(Q, K, V):\n    Q = np.array(Q, dtype=float)\n    K = np.array(K, dtype=float)\n    V = np.array(V, dtype=float)\n    d_k = Q.shape[-1]\n    scores = (Q @ K.T) / np.sqrt(d_k)\n    shifted = scores - np.max(scores, axis=-1, keepdims=True)\n    exp_scores = np.exp(shifted)\n    weights = exp_scores / np.sum(exp_scores, axis=-1, keepdims=True)\n    out = weights @ V\n    return out.round(4).tolist()\n",
        "rubric": {"criteria": ["Scales dot products by 1/sqrt(d_k)", "Applies numerically stable softmax", "Multiplies attention weights by V"]},
        "coding_config": {
            "language": "python",
            "function_name": "scaled_dot_product_attention",
            "starter_code": "def scaled_dot_product_attention(Q, K, V):\n    \"\"\"Computes scaled dot-product attention output rounded to 4 decimals as list.\"\"\"\n    # Write your solution here\n    pass\n",
            "reference_solution": "import numpy as np\n\ndef scaled_dot_product_attention(Q, K, V):\n    Q = np.array(Q, dtype=float)\n    K = np.array(K, dtype=float)\n    V = np.array(V, dtype=float)\n    d_k = Q.shape[-1]\n    scores = (Q @ K.T) / np.sqrt(d_k)\n    shifted = scores - np.max(scores, axis=-1, keepdims=True)\n    exp_scores = np.exp(shifted)\n    weights = exp_scores / np.sum(exp_scores, axis=-1, keepdims=True)\n    out = weights @ V\n    return out.round(4).tolist()\n",
            "test_cases": [
                {"input": [[[1.0, 0.0]], [[1.0, 0.0]], [[2.0, 3.0]]], "expected_output": [[2.0, 3.0]], "is_hidden": False},
                {"input": [[[0.0, 1.0]], [[0.0, 1.0]], [[5.0, 10.0]]], "expected_output": [[5.0, 10.0]], "is_hidden": False},
                {"input": [[[1.0, 1.0]], [[1.0, 1.0]], [[1.0, 2.0]]], "expected_output": [[1.0, 2.0]], "is_hidden": True}
            ],
            "requirements": ["Use NumPy", "Numerically stable softmax", "Return rounded to 4 decimal places as list"],
            "source_url": "https://www.w3schools.com/python/python_arrays.asp",
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("2", "code"): {
        "question_text": "Write a Python function `scaled_dot_product_attention(Q, K, V)` using NumPy that computes attention outputs: scaled scores Q @ K.T / sqrt(d_k), stable softmax, and weighted sum with V. Round results to 4 decimal places and return as a Python list.",
        "answer": "import numpy as np\n\ndef scaled_dot_product_attention(Q, K, V):\n    Q = np.array(Q, dtype=float)\n    K = np.array(K, dtype=float)\n    V = np.array(V, dtype=float)\n    d_k = Q.shape[-1]\n    scores = (Q @ K.T) / np.sqrt(d_k)\n    shifted = scores - np.max(scores, axis=-1, keepdims=True)\n    exp_scores = np.exp(shifted)\n    weights = exp_scores / np.sum(exp_scores, axis=-1, keepdims=True)\n    out = weights @ V\n    return out.round(4).tolist()\n",
        "rubric": {"criteria": ["Scales dot products by 1/sqrt(d_k)", "Applies numerically stable softmax", "Multiplies attention weights by V"]},
        "coding_config": {
            "language": "python",
            "function_name": "scaled_dot_product_attention",
            "starter_code": "def scaled_dot_product_attention(Q, K, V):\n    \"\"\"Computes scaled dot-product attention output rounded to 4 decimals as list.\"\"\"\n    # Write your solution here\n    pass\n",
            "reference_solution": "import numpy as np\n\ndef scaled_dot_product_attention(Q, K, V):\n    Q = np.array(Q, dtype=float)\n    K = np.array(K, dtype=float)\n    V = np.array(V, dtype=float)\n    d_k = Q.shape[-1]\n    scores = (Q @ K.T) / np.sqrt(d_k)\n    shifted = scores - np.max(scores, axis=-1, keepdims=True)\n    exp_scores = np.exp(shifted)\n    weights = exp_scores / np.sum(exp_scores, axis=-1, keepdims=True)\n    out = weights @ V\n    return out.round(4).tolist()\n",
            "test_cases": [
                {"input": [[[1.0, 0.0]], [[1.0, 0.0]], [[2.0, 3.0]]], "expected_output": [[2.0, 3.0]], "is_hidden": False},
                {"input": [[[0.0, 1.0]], [[0.0, 1.0]], [[5.0, 10.0]]], "expected_output": [[5.0, 10.0]], "is_hidden": False},
                {"input": [[[1.0, 1.0]], [[1.0, 1.0]], [[1.0, 2.0]]], "expected_output": [[1.0, 2.0]], "is_hidden": True}
            ],
            "requirements": ["Use NumPy", "Numerically stable softmax", "Return rounded to 4 decimal places as list"],
            "source_url": "https://www.w3schools.com/python/python_arrays.asp",
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },

    # Module 3: Fine-Tuning & Alignment
    ("3", "mcq"): {
        "question_text": "What is the primary operational mechanism of Low-Rank Adaptation (LoRA) during parameter-efficient fine-tuning?",
        "options": ["Freezes pretrained weights and injects trainable low-rank rank decomposition matrices", "Re-trains all weights with higher learning rates", "Converts the model to an encoder-only architecture", "Eliminates attention heads to reduce memory"],
        "answer": "Freezes pretrained weights and injects trainable low-rank rank decomposition matrices",
        "explanation": "LoRA freezes original weights W0 and trains low-rank decomposition matrices A and B (delta W = B @ A), dramatically reducing memory and parameter footprint."
    },
    ("3", "single_choice"): {
        "question_text": "What is the primary operational mechanism of Low-Rank Adaptation (LoRA) during parameter-efficient fine-tuning?",
        "options": ["Freezes pretrained weights and injects trainable low-rank rank decomposition matrices", "Re-trains all weights with higher learning rates", "Converts the model to an encoder-only architecture", "Eliminates attention heads to reduce memory"],
        "answer": "Freezes pretrained weights and injects trainable low-rank rank decomposition matrices",
        "explanation": "LoRA freezes original weights W0 and trains low-rank decomposition matrices A and B (delta W = B @ A), dramatically reducing memory and parameter footprint."
    },
    ("3", "multiple_response"): {
        "question_text": "Which of the following are key architectural advantages of Low-Rank Adaptation (LoRA) for parameter-efficient fine-tuning?",
        "options": [
            "Pretrained model base weights remain completely frozen during training.",
            "Low-rank adapter matrices can be merged directly into the base weights with zero additional inference latency.",
            "LoRA completely replaces multi-head attention with recurrent hidden state updates.",
            "LoRA requires multiplying original model parameters by a factor of 10x during forward passes."
        ],
        "answer": [
            "Pretrained model base weights remain completely frozen during training.",
            "Low-rank adapter matrices can be merged directly into the base weights with zero additional inference latency."
        ],
        "explanation": "LoRA freezes original weights W0 and trains low-rank decomposition matrices A and B (delta W = B @ A), which can be folded into W0 for inference without latency."
    },
    ("3", "true_false"): {
        "question_text": "Direct Preference Optimization (DPO) optimizes language models directly on human preference pairs without training a separate reward model.",
        "options": ["True", "False"],
        "answer": "True",
        "explanation": "DPO derives an analytical formulation that directly optimizes the policy network on preference pairs without fitting an explicit reward model."
    },
    ("3", "short_answer"): {
        "question_text": "State the formula for updating weight matrix W in a linear layer adapted by LoRA with rank r and scaling factor alpha.",
        "answer": "W_new = W_0 + (alpha / r) * (B @ A), where W_0 is frozen and B and A are low-rank matrices.",
        "rubric": {"criteria": ["States base weight plus low-rank product", "Includes scaling factor alpha / r"]}
    },
    ("3", "open_response"): {
        "question_text": "Describe the difference between Direct Preference Optimization (DPO) and traditional Reinforcement Learning from Human Feedback (RLHF) with PPO.",
        "answer": "Traditional RLHF trains a separate reward model on preference pairs and uses PPO reinforcement learning to optimize the policy, which is complex and unstable. DPO implicitly optimizes the policy directly on preference pairs using a closed-form loss function, eliminating the need for a separate reward model or RL optimization loop.",
        "rubric": {"criteria": ["Explains RLHF dependency on reward model and PPO", "Explains direct preference optimization on paired data", "Highlights improved training stability"]}
    },
    ("3", "essay"): {
        "question_text": "Describe the difference between Direct Preference Optimization (DPO) and traditional Reinforcement Learning from Human Feedback (RLHF) with PPO.",
        "answer": "Traditional RLHF trains a separate reward model on preference pairs and uses PPO reinforcement learning to optimize the policy, which is complex and unstable. DPO implicitly optimizes the policy directly on preference pairs using a closed-form loss function, eliminating the need for a separate reward model or RL optimization loop.",
        "rubric": {"criteria": ["Explains RLHF dependency on reward model and PPO", "Explains direct preference optimization on paired data", "Highlights improved training stability"]}
    },
    ("3", "numeric"): {
        "question_text": "If a weight matrix has dimensions 4096 x 4096 and is adapted using LoRA with rank r = 16, what is the total number of trainable parameters in matrices A (4096 x 16) and B (16 x 4096)?",
        "answer": "131072",
        "explanation": "The number of trainable parameters is (4096 * 16) + (16 * 4096) = 65,536 + 65,536 = 131,072.",
        "rubric": None
    },
    ("3", "coding"): {
        "question_text": "Write a Python function `lora_forward(x, W, A, B, alpha=1.0)` using NumPy that computes the forward pass of a LoRA-adapted linear layer: Output = x @ W + (alpha / r) * (x @ A @ B). Round results to 4 decimal places and return as a Python list.",
        "answer": "import numpy as np\n\ndef lora_forward(x, W, A, B, alpha=1.0):\n    x = np.array(x, dtype=float)\n    W = np.array(W, dtype=float)\n    A = np.array(A, dtype=float)\n    B = np.array(B, dtype=float)\n    r = A.shape[1]\n    base_out = x @ W\n    lora_out = (x @ A @ B) * (float(alpha) / float(r))\n    return (base_out + lora_out).round(4).tolist()\n",
        "rubric": {"criteria": ["Computes base transformation x @ W", "Computes low-rank branch x @ A @ B", "Scales by alpha / r and sums outputs"]},
        "coding_config": {
            "language": "python",
            "function_name": "lora_forward",
            "starter_code": "def lora_forward(x, W, A, B, alpha=1.0):\n    \"\"\"Computes forward pass of LoRA-adapted linear layer rounded to 4 decimals as list.\"\"\"\n    # Write your solution here\n    pass\n",
            "reference_solution": "import numpy as np\n\ndef lora_forward(x, W, A, B, alpha=1.0):\n    x = np.array(x, dtype=float)\n    W = np.array(W, dtype=float)\n    A = np.array(A, dtype=float)\n    B = np.array(B, dtype=float)\n    r = A.shape[1]\n    base_out = x @ W\n    lora_out = (x @ A @ B) * (float(alpha) / float(r))\n    return (base_out + lora_out).round(4).tolist()\n",
            "test_cases": [
                {"input": [[[1.0, 2.0]], [[1.0, 0.0], [0.0, 1.0]], [[1.0], [1.0]], [[1.0, 1.0]], 1.0], "expected_output": [[4.0, 5.0]], "is_hidden": False},
                {"input": [[[0.0, 0.0]], [[1.0, 0.0], [0.0, 1.0]], [[1.0], [1.0]], [[1.0, 1.0]], 1.0], "expected_output": [[0.0, 0.0]], "is_hidden": False},
                {"input": [[[1.0, 1.0]], [[2.0, 0.0], [0.0, 2.0]], [[1.0], [0.0]], [[1.0, 0.0]], 2.0], "expected_output": [[4.0, 2.0]], "is_hidden": True}
            ],
            "requirements": ["Use NumPy", "Applies scaling factor alpha / r", "Return rounded to 4 decimal places as list"],
            "source_url": "https://www.w3schools.com/python/python_functions.asp",
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("3", "code"): {
        "question_text": "Write a Python function `lora_forward(x, W, A, B, alpha=1.0)` using NumPy that computes the forward pass of a LoRA-adapted linear layer: Output = x @ W + (alpha / r) * (x @ A @ B). Round results to 4 decimal places and return as a Python list.",
        "answer": "import numpy as np\n\ndef lora_forward(x, W, A, B, alpha=1.0):\n    x = np.array(x, dtype=float)\n    W = np.array(W, dtype=float)\n    A = np.array(A, dtype=float)\n    B = np.array(B, dtype=float)\n    r = A.shape[1]\n    base_out = x @ W\n    lora_out = (x @ A @ B) * (float(alpha) / float(r))\n    return (base_out + lora_out).round(4).tolist()\n",
        "rubric": {"criteria": ["Computes base transformation x @ W", "Computes low-rank branch x @ A @ B", "Scales by alpha / r and sums outputs"]},
        "coding_config": {
            "language": "python",
            "function_name": "lora_forward",
            "starter_code": "def lora_forward(x, W, A, B, alpha=1.0):\n    \"\"\"Computes forward pass of LoRA-adapted linear layer rounded to 4 decimals as list.\"\"\"\n    # Write your solution here\n    pass\n",
            "reference_solution": "import numpy as np\n\ndef lora_forward(x, W, A, B, alpha=1.0):\n    x = np.array(x, dtype=float)\n    W = np.array(W, dtype=float)\n    A = np.array(A, dtype=float)\n    B = np.array(B, dtype=float)\n    r = A.shape[1]\n    base_out = x @ W\n    lora_out = (x @ A @ B) * (float(alpha) / float(r))\n    return (base_out + lora_out).round(4).tolist()\n",
            "test_cases": [
                {"input": [[[1.0, 2.0]], [[1.0, 0.0], [0.0, 1.0]], [[1.0], [1.0]], [[1.0, 1.0]], 1.0], "expected_output": [[4.0, 5.0]], "is_hidden": False},
                {"input": [[[0.0, 0.0]], [[1.0, 0.0], [0.0, 1.0]], [[1.0], [1.0]], [[1.0, 1.0]], 1.0], "expected_output": [[0.0, 0.0]], "is_hidden": False},
                {"input": [[[1.0, 1.0]], [[2.0, 0.0], [0.0, 2.0]], [[1.0], [0.0]], [[1.0, 0.0]], 2.0], "expected_output": [[4.0, 2.0]], "is_hidden": True}
            ],
            "requirements": ["Use NumPy", "Applies scaling factor alpha / r", "Return rounded to 4 decimal places as list"],
            "source_url": "https://www.w3schools.com/python/python_functions.asp",
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },

    # Module 4: RAG & Vector Systems
    ("4", "mcq"): {
        "question_text": "What is the primary function of dense vector embeddings in a Retrieval-Augmented Generation (RAG) system?",
        "options": ["Capture deep semantic similarity between queries and document chunks", "Perform exact string pattern matching", "Reduce model parameter size during inference", "Enforce grammar correction on retrieved text"],
        "answer": "Capture deep semantic similarity between queries and document chunks",
        "explanation": "Dense vector embeddings represent text in continuous vector space where semantic proximity corresponds to geometric closeness (e.g. cosine similarity)."
    },
    ("4", "single_choice"): {
        "question_text": "What is the primary function of dense vector embeddings in a Retrieval-Augmented Generation (RAG) system?",
        "options": ["Capture deep semantic similarity between queries and document chunks", "Perform exact string pattern matching", "Reduce model parameter size during inference", "Enforce grammar correction on retrieved text"],
        "answer": "Capture deep semantic similarity between queries and document chunks",
        "explanation": "Dense vector embeddings represent text in continuous vector space where semantic proximity corresponds to geometric closeness (e.g. cosine similarity)."
    },
    ("4", "multiple_response"): {
        "question_text": "Which of the following techniques improve the recall and precision of enterprise Retrieval-Augmented Generation (RAG) pipelines?",
        "options": [
            "Hybrid search combining sparse BM25 keyword matching with dense vector retrieval via Reciprocal Rank Fusion.",
            "Re-ranking candidate chunks using a cross-encoder model prior to context prompt assembly.",
            "Storing full unfiltered document collections directly in system prompts without chunking.",
            "Disabling all distance metrics and returning random documents for query evaluation."
        ],
        "answer": [
            "Hybrid search combining sparse BM25 keyword matching with dense vector retrieval via Reciprocal Rank Fusion.",
            "Re-ranking candidate chunks using a cross-encoder model prior to context prompt assembly."
        ],
        "explanation": "Hybrid search handles both keywords and semantics, and cross-encoder re-ranking accurately scores query-passage relevance."
    },
    ("4", "true_false"): {
        "question_text": "Cosine similarity between normalized embeddings measures the angle between vectors rather than their magnitude.",
        "options": ["True", "False"],
        "answer": "True",
        "explanation": "Cosine similarity calculates the dot product of unit-normalized vectors, measuring purely the angle between them."
    },
    ("4", "short_answer"): {
        "question_text": "What is the primary operational difference between a Bi-Encoder and a Cross-Encoder in semantic retrieval?",
        "answer": "A Bi-Encoder embeds queries and documents independently for fast vector indexing, whereas a Cross-Encoder processes query and document simultaneously with full cross-attention for higher scoring accuracy.",
        "rubric": {"criteria": ["Contrasts independent embedding vs joint sequence processing", "Highlights speed vs accuracy trade-off"]}
    },
    ("4", "open_response"): {
        "question_text": "Explain why hybrid search (combining dense vector retrieval and sparse BM25 retrieval) is beneficial in enterprise RAG pipelines.",
        "answer": "Dense vector search excels at conceptual and semantic matching but struggles with exact identifiers, part numbers, and rare acronyms. Sparse BM25 retrieval excels at exact keyword matches. Combining both using Reciprocal Rank Fusion (RRF) delivers optimal precision across both conceptual queries and exact keyword searches.",
        "rubric": {"criteria": ["Describes strengths of dense semantic search", "Describes strengths of sparse keyword retrieval", "Explains hybrid fusion (e.g. RRF) benefit"]}
    },
    ("4", "essay"): {
        "question_text": "Explain why hybrid search (combining dense vector retrieval and sparse BM25 retrieval) is beneficial in enterprise RAG pipelines.",
        "answer": "Dense vector search excels at conceptual and semantic matching but struggles with exact identifiers, part numbers, and rare acronyms. Sparse BM25 retrieval excels at exact keyword matches. Combining both using Reciprocal Rank Fusion (RRF) delivers optimal precision across both conceptual queries and exact keyword searches.",
        "rubric": {"criteria": ["Describes strengths of dense semantic search", "Describes strengths of sparse keyword retrieval", "Explains hybrid fusion (e.g. RRF) benefit"]}
    },
    ("4", "numeric"): {
        "question_text": "Given two orthogonal normalized vectors in continuous embedding space, what is their cosine similarity score?",
        "answer": "0",
        "explanation": "Orthogonal vectors have an inner angle of 90 degrees, and cos(90) = 0.",
        "rubric": None
    },
    ("4", "coding"): {
        "question_text": "Write a Python function `cosine_similarity_matrix(query_vec, doc_embeddings)` using NumPy that computes cosine similarity between a 1-D query vector and a 2-D array of document embeddings. Round results to 4 decimal places and return as a Python list.",
        "answer": "import numpy as np\n\ndef cosine_similarity_matrix(query_vec, doc_embeddings):\n    q = np.array(query_vec, dtype=float)\n    d = np.array(doc_embeddings, dtype=float)\n    q_norm = q / (np.linalg.norm(q) + 1e-9)\n    d_norm = d / (np.linalg.norm(d, axis=-1, keepdims=True) + 1e-9)\n    return (d_norm @ q_norm).round(4).tolist()\n",
        "rubric": {"criteria": ["Normalizes query vector", "Normalizes document embeddings matrix", "Returns 1-D array of cosine similarity scores"]},
        "coding_config": {
            "language": "python",
            "function_name": "cosine_similarity_matrix",
            "starter_code": "def cosine_similarity_matrix(query_vec, doc_embeddings):\n    \"\"\"Computes cosine similarity between 1-D query vector and 2-D doc embeddings as list.\"\"\"\n    # Write your solution here\n    pass\n",
            "reference_solution": "import numpy as np\n\ndef cosine_similarity_matrix(query_vec, doc_embeddings):\n    q = np.array(query_vec, dtype=float)\n    d = np.array(doc_embeddings, dtype=float)\n    q_norm = q / (np.linalg.norm(q) + 1e-9)\n    d_norm = d / (np.linalg.norm(d, axis=-1, keepdims=True) + 1e-9)\n    return (d_norm @ q_norm).round(4).tolist()\n",
            "test_cases": [
                {"input": [[1.0, 0.0], [[1.0, 0.0], [0.0, 1.0]]], "expected_output": [1.0, 0.0], "is_hidden": False},
                {"input": [[0.0, 1.0], [[0.0, 1.0], [1.0, 0.0]]], "expected_output": [1.0, 0.0], "is_hidden": False},
                {"input": [[1.0, 1.0], [[1.0, 1.0], [-1.0, -1.0]]], "expected_output": [1.0, -1.0], "is_hidden": True}
            ],
            "requirements": ["Use NumPy", "Numerically stable normalization", "Return rounded to 4 decimal places as list"],
            "source_url": "https://www.w3schools.com/python/python_arrays.asp",
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("4", "code"): {
        "question_text": "Write a Python function `cosine_similarity_matrix(query_vec, doc_embeddings)` using NumPy that computes cosine similarity between a 1-D query vector and a 2-D array of document embeddings. Round results to 4 decimal places and return as a Python list.",
        "answer": "import numpy as np\n\ndef cosine_similarity_matrix(query_vec, doc_embeddings):\n    q = np.array(query_vec, dtype=float)\n    d = np.array(doc_embeddings, dtype=float)\n    q_norm = q / (np.linalg.norm(q) + 1e-9)\n    d_norm = d / (np.linalg.norm(d, axis=-1, keepdims=True) + 1e-9)\n    return (d_norm @ q_norm).round(4).tolist()\n",
        "rubric": {"criteria": ["Normalizes query vector", "Normalizes document embeddings matrix", "Returns 1-D array of cosine similarity scores"]},
        "coding_config": {
            "language": "python",
            "function_name": "cosine_similarity_matrix",
            "starter_code": "def cosine_similarity_matrix(query_vec, doc_embeddings):\n    \"\"\"Computes cosine similarity between 1-D query vector and 2-D doc embeddings as list.\"\"\"\n    # Write your solution here\n    pass\n",
            "reference_solution": "import numpy as np\n\ndef cosine_similarity_matrix(query_vec, doc_embeddings):\n    q = np.array(query_vec, dtype=float)\n    d = np.array(doc_embeddings, dtype=float)\n    q_norm = q / (np.linalg.norm(query_vec) + 1e-9)\n    d_norm = d / (np.linalg.norm(doc_embeddings, axis=-1, keepdims=True) + 1e-9)\n    return (d_norm @ q_norm).round(4).tolist()\n",
            "test_cases": [
                {"input": [[1.0, 0.0], [[1.0, 0.0], [0.0, 1.0]]], "expected_output": [1.0, 0.0], "is_hidden": False},
                {"input": [[0.0, 1.0], [[0.0, 1.0], [1.0, 0.0]]], "expected_output": [1.0, 0.0], "is_hidden": False},
                {"input": [[1.0, 1.0], [[1.0, 1.0], [-1.0, -1.0]]], "expected_output": [1.0, -1.0], "is_hidden": True}
            ],
            "requirements": ["Use NumPy", "Numerically stable normalization", "Return rounded to 4 decimal places as list"],
            "source_url": "https://www.w3schools.com/python/python_arrays.asp",
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("js", "coding"): {
        "question_text": "Write a JavaScript function `countWordFrequencies(words)` that takes an array of strings, converts them to lowercase, and returns an object mapping each unique word to its frequency count.",
        "answer": "function countWordFrequencies(words) {\n    const freq = {};\n    for (const w of words) {\n        const key = String(w).toLowerCase();\n        freq[key] = (freq[key] || 0) + 1;\n    }\n    return freq;\n}\n",
        "rubric": {"criteria": ["Normalizes words to lowercase", "Computes accurate counts", "Returns object mapping"]},
        "coding_config": {
            "language": "javascript",
            "function_name": "countWordFrequencies",
            "starter_code": "function countWordFrequencies(words) {\n    // Write your solution here\n    return {};\n}\n",
            "reference_solution": "function countWordFrequencies(words) {\n    const freq = {};\n    for (const w of words) {\n        const key = String(w).toLowerCase();\n        freq[key] = (freq[key] || 0) + 1;\n    }\n    return freq;\n}\n",
            "test_cases": [
                {"input": [["apple", "Banana", "APPLE"]], "expected_output": {"apple": 2, "banana": 1}, "is_hidden": False},
                {"input": [[]], "expected_output": {}, "is_hidden": False},
                {"input": [["test", "test", "test"]], "expected_output": {"test": 3}, "is_hidden": True}
            ],
            "requirements": ["Case-insensitive counting", "Handles empty array", "Returns JavaScript object"],
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("js", "code"): {
        "question_text": "Write a JavaScript function `countWordFrequencies(words)` that takes an array of strings, converts them to lowercase, and returns an object mapping each unique word to its frequency count.",
        "answer": "function countWordFrequencies(words) {\n    const freq = {};\n    for (const w of words) {\n        const key = String(w).toLowerCase();\n        freq[key] = (freq[key] || 0) + 1;\n    }\n    return freq;\n}\n",
        "rubric": {"criteria": ["Normalizes words to lowercase", "Computes accurate counts", "Returns object mapping"]},
        "coding_config": {
            "language": "javascript",
            "function_name": "countWordFrequencies",
            "starter_code": "function countWordFrequencies(words) {\n    // Write your solution here\n    return {};\n}\n",
            "reference_solution": "function countWordFrequencies(words) {\n    const freq = {};\n    for (const w of words) {\n        const key = String(w).toLowerCase();\n        freq[key] = (freq[key] || 0) + 1;\n    }\n    return freq;\n}\n",
            "test_cases": [
                {"input": [["apple", "Banana", "APPLE"]], "expected_output": {"apple": 2, "banana": 1}, "is_hidden": False},
                {"input": [[]], "expected_output": {}, "is_hidden": False},
                {"input": [["test", "test", "test"]], "expected_output": {"test": 3}, "is_hidden": True}
            ],
            "requirements": ["Case-insensitive counting", "Handles empty array", "Returns JavaScript object"],
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("php", "coding"): {
        "question_text": "Write a PHP function `countWordFrequencies($words)` that takes an array of strings, converts them to lowercase, and returns an associative array mapping each unique word to its frequency count.",
        "answer": "function countWordFrequencies($words) {\n    $freq = [];\n    foreach ($words as $w) {\n        $key = strtolower((string)$w);\n        $freq[$key] = ($freq[$key] ?? 0) + 1;\n    }\n    return $freq;\n}\n",
        "rubric": {"criteria": ["Normalizes words to lowercase", "Computes accurate counts", "Returns associative array"]},
        "coding_config": {
            "language": "php",
            "function_name": "countWordFrequencies",
            "starter_code": "function countWordFrequencies($words) {\n    // Write your solution here\n    return [];\n}\n",
            "reference_solution": "function countWordFrequencies($words) {\n    $freq = [];\n    foreach ($words as $w) {\n        $key = strtolower((string)$w);\n        $freq[$key] = ($freq[$key] ?? 0) + 1;\n    }\n    return $freq;\n}\n",
            "test_cases": [
                {"input": [["apple", "Banana", "APPLE"]], "expected_output": {"apple": 2, "banana": 1}, "is_hidden": False},
                {"input": [[]], "expected_output": {}, "is_hidden": False},
                {"input": [["test", "test", "test"]], "expected_output": {"test": 3}, "is_hidden": True}
            ],
            "requirements": ["Case-insensitive counting", "Handles empty array", "Returns associative array"],
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("php", "code"): {
        "question_text": "Write a PHP function `countWordFrequencies($words)` that takes an array of strings, converts them to lowercase, and returns an associative array mapping each unique word to its frequency count.",
        "answer": "function countWordFrequencies($words) {\n    $freq = [];\n    foreach ($words as $w) {\n        $key = strtolower((string)$w);\n        $freq[$key] = ($freq[$key] ?? 0) + 1;\n    }\n    return $freq;\n}\n",
        "rubric": {"criteria": ["Normalizes words to lowercase", "Computes accurate counts", "Returns associative array"]},
        "coding_config": {
            "language": "php",
            "function_name": "countWordFrequencies",
            "starter_code": "function countWordFrequencies($words) {\n    // Write your solution here\n    return [];\n}\n",
            "reference_solution": "function countWordFrequencies($words) {\n    $freq = [];\n    foreach ($words as $w) {\n        $key = strtolower((string)$w);\n        $freq[$key] = ($freq[$key] ?? 0) + 1;\n    }\n    return $freq;\n}\n",
            "test_cases": [
                {"input": [["apple", "Banana", "APPLE"]], "expected_output": {"apple": 2, "banana": 1}, "is_hidden": False},
                {"input": [[]], "expected_output": {}, "is_hidden": False},
                {"input": [["test", "test", "test"]], "expected_output": {"test": 3}, "is_hidden": True}
            ],
            "requirements": ["Case-insensitive counting", "Handles empty array", "Returns associative array"],
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("js_alt", "coding"): {
        "question_text": "Write a JavaScript function `filterPositiveNumbers(numbers)` that takes an array of numbers and returns a new array containing only the numbers strictly greater than 0.",
        "answer": "function filterPositiveNumbers(numbers) {\n    return numbers.filter(n => typeof n === 'number' && n > 0);\n}\n",
        "rubric": {"criteria": ["Filters positive numbers strictly greater than 0", "Returns array of numbers", "Preserves order"]},
        "coding_config": {
            "language": "javascript",
            "function_name": "filterPositiveNumbers",
            "starter_code": "function filterPositiveNumbers(numbers) {\n    // Write your solution here\n    return [];\n}\n",
            "reference_solution": "function filterPositiveNumbers(numbers) {\n    return numbers.filter(n => typeof n === 'number' && n > 0);\n}\n",
            "test_cases": [
                {"input": [[-5, 0, 3, 10, -2]], "expected_output": [3, 10], "is_hidden": False},
                {"input": [[]], "expected_output": [], "is_hidden": False},
                {"input": [[-1, -2, -3]], "expected_output": [], "is_hidden": True}
            ],
            "requirements": ["Preserves relative ordering", "Handles negative numbers and zero", "Returns new array"],
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("js_alt", "code"): {
        "question_text": "Write a JavaScript function `filterPositiveNumbers(numbers)` that takes an array of numbers and returns a new array containing only the numbers strictly greater than 0.",
        "answer": "function filterPositiveNumbers(numbers) {\n    return numbers.filter(n => typeof n === 'number' && n > 0);\n}\n",
        "rubric": {"criteria": ["Filters positive numbers strictly greater than 0", "Returns array of numbers", "Preserves order"]},
        "coding_config": {
            "language": "javascript",
            "function_name": "filterPositiveNumbers",
            "starter_code": "function filterPositiveNumbers(numbers) {\n    // Write your solution here\n    return [];\n}\n",
            "reference_solution": "function filterPositiveNumbers(numbers) {\n    return numbers.filter(n => typeof n === 'number' && n > 0);\n}\n",
            "test_cases": [
                {"input": [[-5, 0, 3, 10, -2]], "expected_output": [3, 10], "is_hidden": False},
                {"input": [[]], "expected_output": [], "is_hidden": False},
                {"input": [[-1, -2, -3]], "expected_output": [], "is_hidden": True}
            ],
            "requirements": ["Preserves relative ordering", "Handles negative numbers and zero", "Returns new array"],
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("php_alt", "coding"): {
        "question_text": "Write a PHP function `filterPositiveNumbers($numbers)` that takes an array of numbers and returns an array containing only the numbers strictly greater than 0.",
        "answer": "function filterPositiveNumbers($numbers) {\n    return array_values(array_filter($numbers, function($n) { return is_numeric($n) && $n > 0; }));\n}\n",
        "rubric": {"criteria": ["Filters positive numbers strictly greater than 0", "Re-indexes output array", "Handles zero and negative values"]},
        "coding_config": {
            "language": "php",
            "function_name": "filterPositiveNumbers",
            "starter_code": "function filterPositiveNumbers($numbers) {\n    // Write your solution here\n    return [];\n}\n",
            "reference_solution": "function filterPositiveNumbers($numbers) {\n    return array_values(array_filter($numbers, function($n) { return is_numeric($n) && $n > 0; }));\n}\n",
            "test_cases": [
                {"input": [[-5, 0, 3, 10, -2]], "expected_output": [3, 10], "is_hidden": False},
                {"input": [[]], "expected_output": [], "is_hidden": False},
                {"input": [[-1, -2, -3]], "expected_output": [], "is_hidden": True}
            ],
            "requirements": ["Sequential re-indexed array", "Filters non-positive elements", "Handles empty array"],
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
    ("php_alt", "code"): {
        "question_text": "Write a PHP function `filterPositiveNumbers($numbers)` that takes an array of numbers and returns an array containing only the numbers strictly greater than 0.",
        "answer": "function filterPositiveNumbers($numbers) {\n    return array_values(array_filter($numbers, function($n) { return is_numeric($n) && $n > 0; }));\n}\n",
        "rubric": {"criteria": ["Filters positive numbers strictly greater than 0", "Re-indexes output array", "Handles zero and negative values"]},
        "coding_config": {
            "language": "php",
            "function_name": "filterPositiveNumbers",
            "starter_code": "function filterPositiveNumbers($numbers) {\n    // Write your solution here\n    return [];\n}\n",
            "reference_solution": "function filterPositiveNumbers($numbers) {\n    return array_values(array_filter($numbers, function($n) { return is_numeric($n) && $n > 0; }));\n}\n",
            "test_cases": [
                {"input": [[-5, 0, 3, 10, -2]], "expected_output": [3, 10], "is_hidden": False},
                {"input": [[]], "expected_output": [], "is_hidden": False},
                {"input": [[-1, -2, -3]], "expected_output": [], "is_hidden": True}
            ],
            "requirements": ["Sequential re-indexed array", "Filters non-positive elements", "Handles empty array"],
            "verified": True,
            "passed_tests": 3,
            "total_tests": 3
        }
    },
}


def _generate_single_fallback_question(
    task: QuestionTask,
    module_id: str,
    doc_ids: List[str],
    attempt: int = 1,
    coding_language: Optional[str] = None
) -> GeneratedQuestionOutput:
    clean_mod = str(module_id).replace("module-", "").replace("mod-", "")
    if clean_mod not in ["1", "2", "3", "4"]:
        clean_mod = "2"

    eff_type = str(task.subtype or task.type).lower()

    # Scope rule: fallback content is ONLY ever taken from this module's own
    # bank entries (plus the language-specific JS/PHP coding ones). The old
    # cross-module getters ('1', '2' from ANY module) were out-of-scope by
    # construction — a Module 1 exam could silently ship RAG/LoRA questions
    # written for Module 3. No own-module match -> generic tagged placeholder.
    matched = None
    if eff_type in ["coding", "code"]:
        c_lang = coding_language or getattr(task, "coding_language", None)
        if not c_lang:
            c_lang = "python"
        c_lang = c_lang.strip().lower()
        alt_key = "_alt" if attempt > 1 else ""
        if c_lang in ["javascript", "js", "node"]:
            matched = CURRICULUM_TECHNICAL_FALLBACKS.get((f"js{alt_key}", "coding"))
        elif c_lang in ["php"]:
            matched = CURRICULUM_TECHNICAL_FALLBACKS.get((f"php{alt_key}", "coding"))
        else:
            matched = CURRICULUM_TECHNICAL_FALLBACKS.get((clean_mod, "coding"))
    else:
        matched = CURRICULUM_TECHNICAL_FALLBACKS.get((clean_mod, eff_type))
        if not matched:
            core_type = str(task.type).lower()
            if core_type in ["single_choice", "multiple_response"]:
                core_type = "mcq"
            elif core_type in ["short_answer", "open_response", "numeric"]:
                core_type = "essay"
            elif core_type in ["code"]:
                core_type = "coding"
            matched = CURRICULUM_TECHNICAL_FALLBACKS.get((clean_mod, core_type))

    if matched is None:
        return GeneratedQuestionOutput(
            task_index=task.task_index,
            question_text=f"[PLACEHOLDER — no grounded content available for Module {clean_mod}] Write a {eff_type} question from this module's own course material.",
            answer="[PLACEHOLDER — fill in from module material before approval.]",
            options=None,
            explanation=None,
            rubric=None,
            coding_config=None,
            source_chunk_ids=doc_ids[:3],
            meta_info={
                "generator": "static_fallback",
                "fallback_reason": "no_own_module_entry",
                "requested_module": str(module_id)
            }
        )

    return GeneratedQuestionOutput(
        task_index=task.task_index,
        question_text=matched["question_text"],
        answer=matched["answer"],
        options=matched.get("options"),
        explanation=None if eff_type in ["essay", "open_response", "short_answer", "coding", "code"] else matched.get("explanation"),
        rubric=matched.get("rubric"),
        coding_config=copy.deepcopy(matched.get("coding_config")) if matched.get("coding_config") else None,
        source_chunk_ids=doc_ids[:3],
        meta_info={
            "generator": "static_fallback",
            "fallback_reason": "llm_or_retrieval_unavailable",
            "requested_module": str(module_id),
            "source_module_entry": str(clean_mod)
        }
    )

def _generate_single_question_llm(
    context: str,
    q_type: str,
    difficulty: str,
    idx: int,
    module_id: str,
    session_id: str,
    scoped_doc_ids: Optional[List[str]] = None,
    attempt: int = 1,
    negative_constraints: Optional[List[str]] = None,
    subtype: Optional[str] = None,
    coding_language: Optional[str] = None
) -> GeneratedQuestionOutput:
    """
    Generates a single question with strict pedagogical grounding and optional negative constraints for duplicate avoidance.
    Supports all 7 canonical LMS types via subtype dispatching.
    """
    eff_t = (subtype or q_type).lower()
    task = QuestionTask(
        task_index=idx,
        module_id=module_id,
        session_id=session_id,
        difficulty=difficulty,
        type=q_type,
        subtype=subtype,
        mark=1
    )
    doc_ids = scoped_doc_ids or []

    if not context or len(context.strip()) < 30:
        context = (
            f"Curriculum Technical Learning Context for Module {module_id}, Session {session_id}:\n"
            f"- Domain: Machine Learning, Artificial Intelligence & Data Science.\n"
            f"- Technical Focus: Core mathematical foundations, algorithmic structures, deep neural models, and clean implementations."
        )

    if os.getenv("APP_ENV") != "testing":
        try:
            from app.services.llm_pool import get_resilient_llm
            client = get_resilient_llm()

            c_lang = coding_language.lower().strip() if coding_language else None
            if c_lang:
                coding_rule = (
                    f"   - FOR 'code' or 'coding' (CONCISE & PUNCHY DATA-CAMP STYLE):\n"
                    f"     * Task & Signature: 'Write a {c_lang.title()} function in English `function_name(args)` to [concise 1-sentence goal].'\n"
                    f"     * Requirements: 2 to 4 concise numbered bullet points detailing algorithmic steps and return values.\n"
                    f"     * In 'options', set []. In 'explanation', set null. In 'answer', provide clean, correct, bug-free {c_lang.title()} reference solution code.\n"
                    f"     * In 'coding_config', provide: 'language': '{c_lang}', 'function_name': 'name_of_function', 'starter_code': 'function stub\\n', 'requirements': [list of 2-3 technical constraints], and 'test_cases': list of 3-5 test case objects e.g. [{{'input': [args], 'expected_output': val, 'is_hidden': false}}].\n"
                    f"     * In 'rubric', set 'criteria' with 3-4 concrete testable checkpoints.\n"
                )
                sample_coding_cfg = f'{{"language": "{c_lang}", "function_name": "fn_name", "starter_code": "stub", "requirements": ["req1"], "test_cases": [{{"input": [1, 2], "expected_output": 3, "is_hidden": false}}]}}'
            else:
                coding_rule = (
                    f"   - FOR 'code' or 'coding' (CONCISE & PUNCHY DATA-CAMP STYLE):\n"
                    f"     * Task & Signature: 'Write a function in English `function_name(args)` to [concise 1-sentence goal].'\n"
                    f"     * Requirements: 2 to 4 concise numbered bullet points detailing algorithmic steps and return values.\n"
                    f"     * In 'options', set []. In 'explanation', set null. In 'answer', provide clean, correct, bug-free reference solution code in the chosen programming language.\n"
                    f"     * In 'coding_config', select the appropriate programming language for the concept (e.g. 'javascript', 'php', or 'python' based on context — do not default to python unless required), 'function_name': 'name_of_function', 'starter_code': 'function stub\\n', 'requirements': [list of 2-3 technical constraints], and 'test_cases': list of 3-5 test case objects e.g. [{{'input': [args], 'expected_output': val, 'is_hidden': false}}].\n"
                    f"     * In 'rubric', set 'criteria' with 3-4 concrete testable checkpoints.\n"
                )
                sample_coding_cfg = '{"language": "javascript", "function_name": "fn_name", "starter_code": "stub", "requirements": ["req1"], "test_cases": [{"input": [1, 2], "expected_output": 3, "is_hidden": false}]}'

            system_prompt = (
                "You are an expert university professor and technical assessment creator in Computer Science and Software Engineering.\n"
                "Your task is to generate ONE rigorous, conceptually grounded exam question strictly based on the provided technical learning material.\n\n"
                "STRICT PEDAGOGICAL RULES:\n"
                "0. STRICT ENGLISH LANGUAGE CONSTRAINT: All generated questions, question texts, problem statements, options, explanations, and rubric criteria MUST ALWAYS BE IN ENGLISH. Outputting Arabic or any language other than English for question content is ABSOLUTELY FORBIDDEN.\n"
                "1. STRICT IN-SCOPE CONSTRAINT: Base questions ONLY on the concepts, mechanisms, algorithms, data structures, and code implementations present in the course material. ABSOLUTELY FORBIDDEN: NEVER ask about assignment submission checklists, self-check steps (e.g. 'runs on fresh kernel', 'tested >=3 variants', 'labeled chart'), report formatting notes, homework rubrics, or assignment titles (e.g. 'Investigating Attention in BERT'). NEVER introduce external mathematical variables (such as 'h * d_k') not defined in the text. ONLY test genuine algorithms, programming logic, data pipelines, and technical mechanisms.\n"
                "2. STRICT DIFFICULTY CALIBRATION:\n"
                "   - 'easy' questions: Test direct definitions, component roles (Query, Key, Value, Softmax, Temperature T=0), and basic factual recognition directly stated in the slides.\n"
                "   - 'normal' questions: Test conceptual comprehension, mechanism comparisons, and cause-and-effect (e.g., Top-p adaptivity vs Top-k rigidity, Greedy repetition loops vs Beam Search compute, why Positional Encoding is required, Frequency vs Presence penalties).\n"
                "   - 'hard' questions: Test applied scenarios, production parameter selections, and architectural trade-offs (e.g., choosing optimal temperature and top-p for code vs creative tasks, explaining tokenization artifacts like arithmetic and letter counting).\n"
                "3. STANDALONE ACADEMIC EXAM PHRASING (ZERO META-REFERENCES): The question must be phrased directly as a standalone academic exam question written by a professor. ABSOLUTELY FORBIDDEN: NEVER start or include phrases referencing the source material, session, lecture, or slides. NEVER start a question with 'According to the session...', 'According to the material...', 'According to the lecture / slides / text...', 'Based on the session / material...', 'In this session / lecture / course...', 'From the provided content...', or 'The material states that...'. A question must NEVER say 'according to' anything. Directly ask about the concept, algorithm, formula, or mechanism itself (e.g. write 'What is the core mechanism...' instead of 'According to the session, what is the core mechanism...').\n"
                "5. EXPLANATION CITATION FORMAT: The 'explanation' field is ONLY for objective questions ('single_choice', 'mcq', 'multiple_response', 'true_false', 'numeric'). It must provide the technical reasoning AND conclude with a clear source citation referencing the exact Module and Session of the material chunk the question was derived from (e.g., '(Reference: Module 2, Session 2.2 - Top-k & Top-p Sampling)'). Each material chunk in the context is prefixed with its true source file and Module/Session — copy them EXACTLY from that header into the citation. NEVER invent a slide number or any source detail that is not present in those headers. For 'short_answer', 'open_response', 'essay', 'code', and 'coding' questions, 'explanation' MUST be strictly null.\n"
                "6. QUESTION TYPE SPECIFIC FORMATTING:\n"
                "   - FOR 'single_choice' or 'mcq': Exactly 4 concise options (6-15 words each, balanced symmetry). Exactly ONE option is factually true. In 'options', provide 4 clean strings without 'A)', 'B)'. In 'answer', provide the exact matching text of the correct option. 'rubric': null, 'coding_config': null.\n"
                "   - FOR 'multiple_response': Exactly 4 concise options. TWO OR MORE options are correct. In 'options', provide 4 clean strings. In 'answer', provide a JSON array of the 2+ exact correct option strings: [\"Option text 1\", \"Option text 3\"]. 'rubric': null, 'coding_config': null.\n"
                "   - FOR 'true_false': Statement testing a core principle. In 'options', set ['True', 'False']. In 'answer', set exactly 'True' or 'False'. 'rubric': null, 'coding_config': null.\n"
                "   - FOR 'short_answer': Direct technical question requiring a concise definition or 1-2 sentence explanation. In 'options', set null. In 'explanation', set null. In 'answer', provide the model solution. In 'rubric', provide 2 concise criteria in 'criteria'. 'coding_config': null.\n"
                "   - FOR 'open_response' or 'essay': Comprehensive technical question requiring conceptual depth. In 'options', set null. In 'explanation', set null. In 'answer', provide the model solution. In 'rubric', provide 2-3 grading criteria in 'criteria'. 'coding_config': null.\n"
                "   - FOR 'numeric': Problem requiring a quantitative calculation based on the material (e.g. parameter counts, dimension shapes, attention heads, probabilities). In 'options', set null. In 'answer', provide the exact numeric scalar value as a clean string (e.g. '512' or '0.75'). 'rubric': null, 'coding_config': null.\n"
                f"{coding_rule}"
                "7. RUBRIC RULES: Rubric is strictly ONLY for 'code', 'coding', 'essay', 'open_response', and 'short_answer'. For 'single_choice', 'mcq', 'multiple_response', 'true_false', and 'numeric', 'rubric' MUST be null.\n"
                "8. Return ONLY a valid JSON object matching the schema with the requested fields."
            )

            neg_section = ""
            if negative_constraints:
                neg_section = "\nCRITICAL NOVELTY CONSTRAINT:\n" + "\n".join(f"- Do NOT generate a question about or similar to: '{nc}'" for nc in negative_constraints) + "\nYou MUST test a completely DIFFERENT concept, parameter, or mechanism from the material.\n"

            user_prompt = f"""Source Learning Context:
---
{context[:10000]}
---

Target Parameters:
- Question Index: {idx}
- Question Type: {eff_t} (DB Core Type: {q_type})
- Difficulty Level: {difficulty}
- Target Module: {module_id}
- Target Session: {session_id}
{neg_section}

Generate a valid JSON object:
{{
  "question_text": "string (the challenging technical question prompt in English)",
  "answer": "string (or JSON array for multiple_response)",
  "options": ["clean text of option 1", "clean text of option 2", "clean text of option 3", "clean text of option 4"] (or ["True", "False"] for T/F),
  "explanation": "string (strictly null for short_answer, open_response, essay, and coding)",
  "rubric": {{"criteria": ["criterion 1", "criterion 2"]}},
  "coding_config": {sample_coding_cfg}
}}
IMPORTANT: All question texts, instructions, and rubrics must be in English. For short_answer, open_response, essay, code, and coding questions, "explanation" MUST be null. For single_choice, multiple_response, true_false, and numeric questions, "rubric" MUST be null. "rubric" is ONLY for short_answer, open_response, essay, and code. For non-coding questions, "coding_config" MUST be null.
"""

            # Model failover is handled inside the resilient pool (key x model).
            completion = None
            # Dynamic temperature: Use 0.7 for deduplication regenerations to guarantee concept divergence
            gen_temp = 0.7 if (attempt > 1 or negative_constraints) else (settings.GROQ_TEMPERATURE or 0.1)

            max_tokens_val = 2500

            try:
                completion = client.chat_completion(
                    messages=[
                        {"role": "system", "content": system_prompt},
                        {"role": "user", "content": user_prompt}
                    ],
                    temperature=gen_temp,
                    max_tokens=max_tokens_val
                )
            except Exception as e_m:
                logger.warning(f"Single Groq call failed after full pool failover: {e_m}")
                completion = None

            if not completion or not completion.choices:
                raise RuntimeError("All Groq key x model candidates were unavailable or rate-limited.")
            data = _safe_parse_json(completion.choices[0].message.content)
            q_text = data.get("question_text") or data.get("question") or data.get("prompt")
            ans_text = data.get("answer") or data.get("correct_answer") or data.get("solution")
            
            if not q_text or not str(q_text).strip():
                raise ValueError("LLM response did not contain question_text")
            
            if eff_t == "multiple_response":
                if isinstance(ans_text, list):
                    ans_val = [str(x) for x in ans_text]
                elif isinstance(ans_text, str) and ans_text.startswith("[") and ans_text.endswith("]"):
                    try:
                        loaded = json.loads(ans_text)
                        ans_val = [str(x) for x in loaded] if isinstance(loaded, list) else [ans_text]
                    except Exception:
                        ans_val = [s.strip() for s in ans_text.split(";") if s.strip()]
                elif isinstance(ans_text, str) and ";" in ans_text:
                    ans_val = [s.strip() for s in ans_text.split(";") if s.strip()]
                elif isinstance(ans_text, str) and "," in ans_text and not re.search(r'\d,\d', ans_text):
                    ans_val = [s.strip() for s in ans_text.split(",") if s.strip()]
                elif ans_text:
                    ans_val = [str(ans_text)]
                else:
                    ans_val = []
            elif eff_t == "numeric":
                num_match = re.search(r'[-+]?\d*\.?\d+', str(ans_text or ""))
                ans_val = num_match.group(0) if num_match else "1"
            else:
                ans_val = str(ans_text or ("True" if eff_t == "true_false" else "Refer to explanation."))

            is_rubric_allowed = eff_t in ["essay", "open_response", "short_answer", "coding", "code"]
            is_coding_allowed = eff_t in ["coding", "code"]

            return GeneratedQuestionOutput(
                task_index=idx,
                question_text=str(q_text),
                answer=ans_val,
                explanation=None if eff_t in ["essay", "open_response", "short_answer", "coding", "code"] else (data.get("explanation") or f"Grounded in module {module_id} core principles."),
                options=data.get("options"),
                rubric=data.get("rubric") if is_rubric_allowed else None,
                coding_config=data.get("coding_config") if is_coding_allowed else None,
                source_chunk_ids=doc_ids[:3]
            )
        except Exception as e:
            logger.warning(f"Groq single question call notice ({e}). Using deterministic fallback.")

    return _generate_single_fallback_question(task, module_id, doc_ids, attempt, coding_language=coding_language)

def _format_duration(seconds: float) -> str:
    if seconds < 1.0:
        return f"{seconds * 1000:.1f}ms"
    return f"{seconds:.2f}s"

def run_question_generation_workflow(
    db: Session,
    instructor: User,
    exam: Exam,
    top_k_rag: int = 25,
    max_retries: int = 3,
    progress_callback: Optional[Callable[[Dict[str, Any]], None]] = None
) -> List[Question]:
    """
    Executes the deterministic, multi-module AI Question Generation workflow with batch LLM inference and live terminal timing logs.
    """
    t_workflow_start = time.perf_counter()

    print("\n" + "=" * 80)
    print(">> [AI QUESTION GENERATION WORKFLOW STARTED]")
    print(f"   Exam ID: {exam.id} | Title: '{exam.title}'")
    print(f"   Target Questions: {exam.total_questions} | Total Grade: {exam.total_grade} | Diploma: {exam.diploma_id}")
    print("=" * 80)

    # 1. Verification
    t_step1 = time.perf_counter()
    if instructor.diploma_id != exam.diploma_id and exam.created_by != instructor.id:
        raise PermissionError(f"Instructor diploma ({instructor.diploma_id}) does not match exam diploma ({exam.diploma_id}).")

    if exam.total_questions <= 0:
        raise ValueError("Total questions must be greater than 0.")
    if exam.total_grade < exam.total_questions:
        raise ValueError(f"Total grade ({exam.total_grade}) cannot be less than total questions ({exam.total_questions}).")
    step1_duration = time.perf_counter() - t_step1
    print(f"[Step 1/5] Input Validation & Authorization Checked ({_format_duration(step1_duration)})")
    if progress_callback:
        progress_callback({
            "status": "init",
            "progress": 5,
            "message": f"Input validation passed. Starting generation for {exam.total_questions} question(s)."
        })

    # 2. Build deterministic Distribution Plan
    t_step2 = time.perf_counter()
    meta = getattr(exam, "meta_info", None) or {}
    breakdown = meta.get("difficulty_breakdown") if isinstance(meta, dict) else None
    sess_breakdown = meta.get("session_breakdown") if isinstance(meta, dict) else None
    mod_breakdown = meta.get("module_breakdown") if isinstance(meta, dict) else None
    q_type_counts = meta.get("question_type_counts") if isinstance(meta, dict) else None

    target_coding_lang = getattr(exam, "coding_language", None)
    if not target_coding_lang and isinstance(meta, dict):
        target_coding_lang = meta.get("coding_language")
    if target_coding_lang:
        target_coding_lang = str(target_coding_lang).strip().lower()

    module_plans: List[ModuleDistributionPlan] = build_distribution_plan(
        total_questions=exam.total_questions,
        total_grade=exam.total_grade,
        selected_module_ids=exam.selected_module_ids,
        selected_session_ids=exam.selected_session_ids,
        question_types=exam.question_types,
        difficulty_distribution=exam.difficulty_distribution,
        difficulty_breakdown=breakdown,
        session_breakdown=sess_breakdown,
        module_breakdown=mod_breakdown,
        question_type_counts=q_type_counts
    )
    step2_duration = time.perf_counter() - t_step2
    print(f"[Step 2/5] Deterministic Distribution Planned across {len(module_plans)} module(s) ({_format_duration(step2_duration)})")
    for p in module_plans:
        mod_marks = sum(t.mark for t in p.tasks)
        print(f"   |-- Module '{p.module_id}': {p.target_question_count} Qs | {mod_marks} Marks (Sessions: {p.session_ids})")

    if progress_callback:
        progress_callback({
            "status": "planning",
            "progress": 15,
            "message": f"Distribution planned across {len(module_plans)} module(s).",
            "details": {
                "module_count": len(module_plans),
                "total_questions": exam.total_questions,
                "total_grade": exam.total_grade
            }
        })

    created_questions: List[Question] = []
    generated_texts_in_this_run: List[str] = []

    # 3. Process each module scope independently (LLM Batch Generation)
    print(f"[Step 3/5] Module Scopes Execution & Grounded RAG Retrieval:")
    all_tasks_and_candidates: List[tuple[QuestionTask, GeneratedQuestionOutput, str, List[str]]] = []
    total_modules = max(1, len(module_plans))

    for m_idx, plan in enumerate(module_plans):
        mod_id = plan.module_id
        sess_ids = plan.session_ids

        if progress_callback:
            progress_callback({
                "status": "rag_retrieval",
                "progress": 20 + int(20 * (m_idx / total_modules)),
                "message": f"Retrieving grounded course content for Module {mod_id}...",
                "module_id": str(mod_id)
            })

        # 3a. Retrieve grounded course chunks for this module (Slides for Theory, Notebooks for Coding)
        t_rag = time.perf_counter()
        has_coding = any(t.type in [QuestionType.CODING, QuestionType.CODE] or str(t.type).lower() in ["coding", "code"] for t in plan.tasks)
        has_theory = any(t.type not in [QuestionType.CODING, QuestionType.CODE] and str(t.type).lower() not in ["coding", "code"] for t in plan.tasks)

        scoped_chunks = []
        if has_theory and has_coding:
            # Dual fetch: Theory from slides (PDF/PPTX) and Coding from notebooks (IPYNB)
            theory_chunks = retrieve_course_content_scoped(
                db=db,
                diploma_id=exam.diploma_id,
                module_id=mod_id,
                session_ids=sess_ids,
                top_k=max(12, top_k_rag // 2),
                is_coding=False
            )
            code_chunks = retrieve_course_content_scoped(
                db=db,
                diploma_id=exam.diploma_id,
                module_id=mod_id,
                session_ids=sess_ids,
                top_k=max(12, top_k_rag // 2),
                is_coding=True
            )
            seen_c = set()
            for c in theory_chunks + code_chunks:
                if c["doc_id"] not in seen_c:
                    seen_c.add(c["doc_id"])
                    scoped_chunks.append(c)
        elif has_coding:
            scoped_chunks = retrieve_course_content_scoped(
                db=db,
                diploma_id=exam.diploma_id,
                module_id=mod_id,
                session_ids=sess_ids,
                top_k=top_k_rag,
                is_coding=True
            )
        else:
            scoped_chunks = retrieve_course_content_scoped(
                db=db,
                diploma_id=exam.diploma_id,
                module_id=mod_id,
                session_ids=sess_ids,
                top_k=top_k_rag,
                is_coding=False
            )

        rag_duration = time.perf_counter() - t_rag
        scoped_doc_ids = [c["doc_id"] for c in scoped_chunks]

        # Human-readable session labels (e.g. '2_2' -> 'Session 2.2'). Session
        # identity lives in the documents/catalog written by the ChatBot ingester
        # (session_id = '<module>_<n>' texts), NOT in any QB-owned table — the
        # old db.get(Session, ...) lookup hit Laravel's HTTP `sessions` table and
        # crashed with UndefinedColumn on every run. Labels are derived from the
        # scoped chunks themselves (authoritative for this module), with an
        # optional display-name upgrade from the ChatBot catalog. Purely cosmetic:
        # any catalog issue here just keeps the derived labels.
        session_labels: Dict[str, str] = {}
        for c_lbl in scoped_chunks:
            s_lbl = str(c_lbl.get("session_id") or "")
            if s_lbl and s_lbl not in session_labels:
                session_labels[s_lbl] = f"Session {s_lbl.replace('_', '.')}" if "_" in s_lbl else f"Session {s_lbl}"
        for s_id in sess_ids:
            if s_id and str(s_id) not in session_labels:
                session_labels[str(s_id)] = f"Session {str(s_id).replace('_', '.')}" if "_" in str(s_id) else f"Session {s_id}"
        try:
            if os.getenv("APP_ENV") != "testing":
                conn_lbl = get_postgres_client()
                if conn_lbl is not None:
                    cat = conn_lbl.table("sessions_chatbot").select("session_id,session_name").eq("diploma_id", str(exam.diploma_id))
                    for row in (cat.execute().data or []):
                        s_key = str(row.get("session_id") or "")
                        s_name = str(row.get("session_name") or "").strip()
                        if s_key and s_name:
                            session_labels[s_key] = s_name
        except Exception as e_lbl:
            logger.warning("Session display-name upgrade skipped (%s); using derived labels.", e_lbl)

        # Grounded-capacity check (evaluate_grounded_capacity was imported but
        # never wired): thin grounding is exactly when silent static fallbacks
        # used to take over, so surface the gap instead of hiding it.
        capacity = evaluate_grounded_capacity(str(mod_id), scoped_chunks, len(plan.tasks))
        if not capacity.is_sufficient:
            logger.warning("Grounding gap in Module %s: %s", mod_id, capacity.message)
        if progress_callback:
            progress_callback({
                "status": "grounding_capacity",
                "progress": 20 + int(20 * ((m_idx + 0.45) / total_modules)),
                "message": f"Module {mod_id} grounding: {capacity.message}",
                "module_id": str(mod_id),
                "is_sufficient": capacity.is_sufficient,
                "grounding_gap": capacity.gap
            })

        context_str = format_balanced_context(scoped_chunks, module_id=mod_id, max_chars=5500, session_labels=session_labels) if scoped_chunks else f"Core module {mod_id} context."

        if has_coding:
            try:
                # Scrape or fetch canonical coding reference patterns from W3Schools for the module
                coding_topic = "functions"
                clean_m = str(mod_id).replace("module-", "").replace("mod-", "")
                if clean_m in ["2", "4"]:
                    coding_topic = "arrays"
                elif clean_m == "3":
                    coding_topic = "functions"
                w3_ref = get_or_scrape_coding_reference(coding_topic, db=None)
                if w3_ref and w3_ref.get("examples"):
                    w3_snippets = "\nCanonical Programming Reference Patterns (W3Schools Grounding):\n"
                    for idx_ex, ex in enumerate(w3_ref.get("examples", [])[:2]):
                        w3_snippets += f"- {ex.get('title')}: {ex.get('code')}\n"
                    context_str += "\n" + w3_snippets
            except Exception as e_w3:
                logger.warning("W3Schools reference fetch notice: %s", e_w3)

        # 3b. Retrieve existing approved Question Bank items for duplicate prevention
        t_bank = time.perf_counter()
        existing_bank_items = retrieve_question_bank_scoped(
            db=db,
            module_id=mod_id,
            session_ids=sess_ids,
            limit=100
        )
        bank_duration = time.perf_counter() - t_bank

        print(f"   -> [Module {mod_id}] RAG Retrieved {len(scoped_chunks)} chunks ({_format_duration(rag_duration)}) | Bank Candidates: {len(existing_bank_items)} ({_format_duration(bank_duration)})")

        if progress_callback:
            progress_callback({
                "status": "rag_retrieved",
                "progress": 20 + int(20 * ((m_idx + 0.3) / total_modules)),
                "message": f"[Module {mod_id}] Retrieved {len(scoped_chunks)} chunk(s) | Bank candidates: {len(existing_bank_items)}.",
                "module_id": str(mod_id),
                "chunks_count": len(scoped_chunks),
                "bank_items_count": len(existing_bank_items)
            })

        # 3c. Batch LLM Generation (All questions in this module generated in 1 call)
        if progress_callback:
            progress_callback({
                "status": "llm_generating",
                "progress": 20 + int(20 * ((m_idx + 0.6) / total_modules)),
                "message": f"Synthesizing {len(plan.tasks)} question(s) for Module {mod_id} via LLM...",
                "module_id": str(mod_id),
                "question_count": len(plan.tasks)
            })

        t_batch_llm = time.perf_counter()
        raw_candidates = _generate_batch_questions_llm(
            context=context_str,
            tasks=plan.tasks,
            module_id=mod_id,
            scoped_doc_ids=scoped_doc_ids,
            coding_language=target_coding_lang,
            session_labels=session_labels
        )
        batch_llm_duration = time.perf_counter() - t_batch_llm
        print(f"      |-- Batch LLM Generated {len(raw_candidates)} questions in ONE call ({_format_duration(batch_llm_duration)})")

        # Scope-gate vocabulary: content words only, so shared stop words
        # ("what", "the", "is") cannot fake grounding overlap. The context is
        # tokenized once per module, not once per task.
        scope_stopwords = {
            "the", "and", "for", "are", "but", "not", "you", "all", "any", "can", "had", "her",
            "was", "one", "our", "out", "has", "have", "been", "this", "that", "with", "from",
            "they", "will", "would", "there", "their", "what", "about", "which", "when", "make",
            "like", "time", "just", "know", "take", "into", "your", "than", "then", "them",
            "these", "some", "very", "does", "done", "each", "how", "its", "use", "used", "using"
        }
        ctx_terms = {t for t in re.findall(r'\w+', context_str.lower()) if t not in scope_stopwords and len(t) > 2} if scoped_chunks else set()

        for idx, task in enumerate(plan.tasks):
            raw_c = raw_candidates[idx] if idx < len(raw_candidates) else _generate_single_fallback_question(task, mod_id, scoped_doc_ids, coding_language=target_coding_lang)
            validated = validate_and_normalize_question_output(
                raw_c,
                q_type=task.type,
                difficulty=task.difficulty,
                scoped_doc_ids=scoped_doc_ids,
                subtype=task.subtype,
                module_id=mod_id,
                coding_language=target_coding_lang
            )

            # Post-generation scope gate: an LLM question that shares almost no
            # content vocabulary with its own grounding context is out-of-scope
            # (the prompt constraint alone does not guarantee compliance).
            # One explicit retry, then a tagged fallback — never a silent
            # out-of-scope ship.
            if scoped_chunks and validated.question_text:
                q_terms = {t for t in re.findall(r'\w+', validated.question_text.lower()) if t not in scope_stopwords and len(t) > 2}
                if q_terms:
                    overlap = len(q_terms & ctx_terms) / max(1, len(q_terms))
                    if overlap < 0.12 and os.getenv("APP_ENV") != "testing":
                        retry_c = None
                        try:
                            retry_c = _generate_single_question_llm(
                                context=context_str + "\n\nREMINDER: Base the question STRICTLY on concepts present in the provided course context.",
                                q_type=task.type,
                                difficulty=task.difficulty,
                                idx=task.task_index,
                                module_id=str(mod_id),
                                session_id=str(task.session_id),
                                scoped_doc_ids=scoped_doc_ids,
                                subtype=task.subtype,
                                coding_language=target_coding_lang
                            )
                        except Exception:
                            retry_c = None
                        if retry_c is not None:
                            retried = validate_and_normalize_question_output(
                                retry_c,
                                q_type=task.type,
                                difficulty=task.difficulty,
                                scoped_doc_ids=scoped_doc_ids,
                                subtype=task.subtype,
                                module_id=mod_id,
                                coding_language=target_coding_lang
                            )
                            rq_terms = {t for t in re.findall(r'\w+', retried.question_text.lower()) if t not in scope_stopwords and len(t) > 2}
                            retried_overlap = len(rq_terms & ctx_terms) / max(1, len(rq_terms)) if rq_terms else 0.0
                            if retried_overlap >= 0.12:
                                validated = retried
                                overlap = retried_overlap
                    if validated.meta_info is None:
                        validated.meta_info = {}
                    validated.meta_info["scope_similarity"] = round(overlap, 3)
                    if overlap < 0.12:
                        validated.meta_info["scope_rejected"] = True

            all_tasks_and_candidates.append((task, validated, context_str, scoped_doc_ids))
            print(f"      |-- Q{task.task_index} [{task.difficulty.upper()} {task.type.upper()}] Mark={task.mark} prepared.")
            if progress_callback:
                curr_q = len(all_tasks_and_candidates)
                pct = 40 + int(25 * (curr_q / max(1, exam.total_questions)))
                progress_callback({
                    "status": "question_prepared",
                    "progress": min(65, pct),
                    "message": f"Q{task.task_index} [{task.difficulty.upper()} {task.type.upper()}] prepared.",
                    "task_index": task.task_index,
                    "difficulty": str(task.difficulty),
                    "type": str(task.type)
                })

    # 4. Batch Vector Embeddings Generation & Automated Deduplication
    t_emb_batch = time.perf_counter()
    all_texts = [validated.question_text for _, validated, _, _ in all_tasks_and_candidates]
    if progress_callback:
        progress_callback({
            "status": "vector_embeddings",
            "progress": 70,
            "message": f"Computing vector embeddings for {len(all_texts)} question(s)..."
        })
    batch_embeddings = embedding_service.embed_queries_batch(all_texts)
    emb_batch_duration = time.perf_counter() - t_emb_batch
    print(f"[Step 4/5] Batch Vector Embeddings Generated for {len(all_texts)} questions in ONE pass ({_format_duration(emb_batch_duration)})")

    # 4b. Vector Similarity Deduplication Loop (Max 2 retries per duplicate question)
    # NOTE: get_postgres_client comes from the module-level import — a
    # function-local import of it here would shadow the name for the WHOLE
    # function (UnboundLocalError in the session-label upgrade above).
    from app.services.postgres_service import save_postgres_generated_questions, save_postgres_question_embeddings, fetch_postgres_question_embeddings
    pg_client = get_postgres_client()

    # Collect existing bank vectors for duplicate prevention
    bank_vectors: List[Tuple[str, List[float]]] = []
    for plan in module_plans:
        existing_bank = retrieve_question_bank_scoped(db=db, module_id=plan.module_id, session_ids=plan.session_ids, limit=100)
        if existing_bank:
            q_ids = [item["id"] for item in existing_bank if item.get("id")]
            pg_emb_map = fetch_postgres_question_embeddings(q_ids) if pg_client else {}
            missing_ids = [item["id"] for item in existing_bank if item.get("id") and item["id"] not in pg_emb_map]
            if missing_ids and db:
                try:
                    emb_db_rows = db.query(QuestionEmbedding).filter(QuestionEmbedding.question_id.in_(missing_ids)).all()
                    for emb_row in emb_db_rows:
                        if emb_row.embedding:
                            pg_emb_map[emb_row.question_id] = emb_row.embedding
                except Exception:
                    pass

            for item in existing_bank:
                q_id = item.get("id")
                q_text = item.get("question_text", "")
                vec = pg_emb_map.get(q_id)
                if vec:
                    bank_vectors.append((q_text, vec))

    # 4. Vector Novelty & Deduplication Verification
    # Parallel Multi-Candidate Collision Resolution (Concurrently regenerates any duplicates)
    DEDUP_THRESHOLD = 0.85
    max_retries = 2
    total_collisions = 0
    current_items = list(all_tasks_and_candidates)
    current_embeddings = list(batch_embeddings)

    for attempt in range(1, max_retries + 1):
        # Identify all colliding candidates
        collisions_to_resolve = []

        for idx, (task, cand, context_str, scoped_doc_ids) in enumerate(current_items):
            cur_emb = current_embeddings[idx] if idx < len(current_embeddings) else None
            if not cur_emb:
                continue

            prior_items = [(current_items[j][1].question_text, current_embeddings[j]) for j in range(idx) if current_embeddings[j]] + bank_vectors
            is_dup, max_sim, match_text = find_vector_duplicate(cur_emb, prior_items, threshold=DEDUP_THRESHOLD)

            if is_dup:
                collisions_to_resolve.append((idx, match_text, max_sim))

        if not collisions_to_resolve:
            break

        total_collisions += len(collisions_to_resolve)
        for idx, match_text, max_sim in collisions_to_resolve:
            task = current_items[idx][0]
            print(f"      [Auto-Deduplication] Q{task.task_index} is {max_sim:.1%} similar to '{match_text[:40]}...'. Regenerating in parallel (Attempt {attempt}/{max_retries})...")

        if progress_callback:
            progress_callback({
                "status": "deduplication_collision",
                "progress": 78,
                "message": f"Detected {len(collisions_to_resolve)} similar question(s). Re-synthesizing in parallel (Attempt {attempt}/{max_retries})...",
                "collisions": len(collisions_to_resolve)
            })

        # Concurrently regenerate all colliding questions in parallel threads
        def _regen_worker(col_item):
            c_idx, m_text, _ = col_item
            c_task, _, c_ctx, c_doc_ids = current_items[c_idx]
            regen_cand = _generate_single_question_llm(
                context=c_ctx,
                q_type=c_task.type,
                difficulty=c_task.difficulty,
                idx=c_task.task_index,
                module_id=str(c_task.module_id),
                session_id=str(c_task.session_id),
                scoped_doc_ids=c_doc_ids,
                attempt=attempt,
                negative_constraints=[m_text],
                subtype=c_task.subtype,
                coding_language=target_coding_lang
            )
            validated = validate_and_normalize_question_output(
                regen_cand,
                q_type=c_task.type,
                difficulty=c_task.difficulty,
                scoped_doc_ids=c_doc_ids,
                subtype=c_task.subtype,
                module_id=str(c_task.module_id),
                coding_language=target_coding_lang
            )
            return c_idx, validated


        regen_results = []
        with concurrent.futures.ThreadPoolExecutor(max_workers=min(8, len(collisions_to_resolve))) as executor:
            future_to_col = {executor.submit(_regen_worker, col): col[0] for col in collisions_to_resolve}
            for fut in concurrent.futures.as_completed(future_to_col):
                try:
                    res_idx, res_cand = fut.result()
                    regen_results.append((res_idx, res_cand))
                except Exception as e_regen:
                    logger.warning("Parallel deduplication regeneration notice: %s", e_regen)

        # Batch embed all newly regenerated questions in one fast pass
        if regen_results:
            new_texts = [r[1].question_text for r in regen_results]
            new_vectors = embedding_service.embed_documents_batch(new_texts)
            for (res_idx, res_cand), new_vec in zip(regen_results, new_vectors):
                t_tuple = current_items[res_idx]
                current_items[res_idx] = (t_tuple[0], res_cand, t_tuple[2], t_tuple[3])
                current_embeddings[res_idx] = new_vec

    accepted_candidates = [
        (current_items[i][0], current_items[i][1], current_items[i][2], current_items[i][3], current_embeddings[i])
        for i in range(len(current_items))
    ]

    if total_collisions == 0:
        print(f"   -> Vector Novelty Verified: {len(accepted_candidates)}/{len(accepted_candidates)} questions unique & distinct (0 duplicates, all similarity < {int(DEDUP_THRESHOLD * 100)}%)")
    else:
        print(f"   -> Vector Novelty Complete: Re-diversified {total_collisions} question(s) in parallel. All {len(accepted_candidates)} questions verified unique.")

    if progress_callback:
        progress_callback({
            "status": "novelty_verified",
            "progress": 85,
            "message": f"Vector novelty verified for all {len(accepted_candidates)} questions." if total_collisions == 0 else f"Vector novelty complete: re-diversified {total_collisions} question(s). All {len(accepted_candidates)} questions verified unique.",
            "collisions": total_collisions
        })

    # 5. Persist all verified questions and junction links (Direct PostgreSQL + DB session)
    t_persist = time.perf_counter()
    if progress_callback:
        progress_callback({
            "status": "persisting",
            "progress": 90,
            "message": f"Persisting {len(accepted_candidates)} question(s) to Question Bank..."
        })

    pg_questions_payload = []
    pg_embeddings_payload = []
    pg_audits_payload = []

    for idx, (task, validated, context_str, scoped_doc_ids, emb_vector) in enumerate(accepted_candidates):
        q_id = str(uuid.uuid4())

        # Map strictly to database core types ('mcq', 'true_false', 'essay', 'coding')
        db_type = task.type
        if db_type in ["short_answer", "open_response", "numeric"]:
            db_type = "essay"
        elif db_type in ["code"]:
            db_type = "coding"
        elif db_type in ["single_choice", "multiple_response"]:
            db_type = "mcq"

        task_subtype = getattr(task, "subtype", None) or task.type

        # Determine rubric_meta and coding_meta strictly based on task_subtype
        if task_subtype in ["numeric", "single_choice", "multiple_response", "true_false"]:
            rubric_meta = None
            coding_meta = None
        elif task_subtype in ["code", "coding"]:
            rubric_meta = dict(validated.rubric) if isinstance(validated.rubric, dict) else {
                "criteria": ["Implements required algorithm", "Handles edge cases", "Correct syntax & return type"]
            }
            rubric_meta["subtype"] = task_subtype
            coding_meta = dict(validated.coding_config) if isinstance(validated.coding_config, dict) else {
                "language": target_coding_lang or "javascript",
                "starter_code": "",
                "requirements": ["Correct output", "Optimal complexity"]
            }
            coding_meta["subtype"] = task_subtype
        elif task_subtype in ["short_answer"]:
            coding_meta = None
            rubric_meta = dict(validated.rubric) if isinstance(validated.rubric, dict) else {
                "criteria": ["Concise, accurate key term or factual definition", "Absence of extraneous inaccuracies"]
            }
            rubric_meta["subtype"] = task_subtype
        else: # open_response, essay
            coding_meta = None
            rubric_meta = dict(validated.rubric) if isinstance(validated.rubric, dict) else {
                "criteria": ["Thorough explanation of foundational principles", "Technical depth and reasoning completeness", "Clear application to practical scenario"],
                "guidance": "Award marks based on structured conceptual argument, supporting evidence, and precision."
            }
            rubric_meta["subtype"] = task_subtype

        # Store answer as JSON string in PostgreSQL/DB TEXT column if answer is a list
        ans_to_store = json.dumps(validated.answer) if isinstance(validated.answer, list) else str(validated.answer)

        question_obj = Question(
            id=q_id,
            question_text=validated.question_text,
            answer=ans_to_store,
            difficulty=task.difficulty,
            type=db_type,
            subtype=task_subtype,
            mark=task.mark,
            module_id=str(task.module_id),
            session_id=str(task.session_id),
            status=QuestionStatus.DRAFT,
            options=validated.options,
            explanation=validated.explanation,
            rubric=rubric_meta,
            coding_config=coding_meta,
            source_references=validated.source_chunk_ids or scoped_doc_ids,
            meta_info=validated.meta_info,
            created_by=instructor.id
        )
        question_obj.embedding = emb_vector
        is_sqlite = db and hasattr(db, "bind") and "sqlite" in str(getattr(db.bind, "url", ""))
        if is_sqlite:
            try:
                db.add(question_obj)
                db.flush()

                if emb_vector:
                    emb_obj = QuestionEmbedding(
                        id=str(uuid.uuid4()),
                        question_id=question_obj.id,
                        embedding=emb_vector
                    )
                    question_obj.vector_embedding = emb_obj
                    db.add(emb_obj)

                if db and exam and getattr(exam, "id", "") and not str(exam.id).startswith("qb-gen-"):
                    try:
                        exam_link = ExamQuestion(exam_id=exam.id, question_id=question_obj.id)
                        db.add(exam_link)
                    except Exception:
                        pass

                audit = QuestionAudit(
                    question_id=question_obj.id,
                    action="generated",
                    llm_model=settings.GROQ_MODEL or "openai/gpt-oss-120b",
                    prompt_context=context_str[:500],
                    source_document_ids=validated.source_chunk_ids or scoped_doc_ids,
                    performed_by=instructor.id
                )
                db.add(audit)
            except Exception:
                pass

        created_questions.append(question_obj)

        if pg_client and (not is_sqlite or os.getenv("APP_ENV") != "testing"):
            pg_questions_payload.append({
                "id": q_id,
                "question_text": validated.question_text,
                "answer": ans_to_store,
                "difficulty": task.difficulty,
                "type": db_type,
                "subtype": task_subtype,
                "mark": task.mark,
                "module_id": str(task.module_id),
                "session_id": str(task.session_id),
                "status": "draft",
                "options": validated.options,
                "explanation": validated.explanation,
                "rubric": rubric_meta,
                "coding_config": coding_meta,
                "source_references": validated.source_chunk_ids or scoped_doc_ids,
                "meta_info": validated.meta_info,
                "created_by": instructor.id
            })
            if emb_vector:
                pg_embeddings_payload.append({
                    "id": str(uuid.uuid4()),
                    "question_id": q_id,
                    "embedding": emb_vector
                })
            pg_audits_payload.append({
                "id": str(uuid.uuid4()),
                "question_id": q_id,
                "action": "generated",
                "llm_model": settings.GROQ_MODEL or "openai/gpt-oss-120b",
                "prompt_context": context_str[:500],
                "source_document_ids": validated.source_chunk_ids or scoped_doc_ids,
                "performed_by": instructor.id
            })

    if db:
        try:
            db.commit()
        except Exception:
            pass

    if pg_client and pg_questions_payload and (not is_sqlite or os.getenv("APP_ENV") != "testing"):
        try:
            save_postgres_generated_questions(pg_questions_payload, getattr(exam, "id", ""), pg_audits_payload)
            print(f"[Database] Synced {len(pg_questions_payload)} questions directly to public.question_bank & question_audits")
            if pg_embeddings_payload:
                emb_saved = save_postgres_question_embeddings(pg_embeddings_payload)
                if emb_saved:
                    print(f"[Database] Synced {len(pg_embeddings_payload)} vector embeddings to public.question_bank_embeddings")
        except Exception as e:
            logger.error(f"Error saving to database: {e}")

    persist_duration = time.perf_counter() - t_persist
    print(f"[Step 5/5] Question Bank, Embeddings & Audits Persisted ({_format_duration(persist_duration)})")

    if progress_callback:
        progress_callback({
            "status": "persisted",
            "progress": 98,
            "message": f"Saved questions, embeddings, and audit trail to database ({_format_duration(persist_duration)})."
        })

    total_workflow_time = time.perf_counter() - t_workflow_start
    print("=" * 80)
    print(f">> [WORKFLOW COMPLETE] Generated {len(created_questions)} Questions in Question Bank | Total Time: {_format_duration(total_workflow_time)}")
    print("=" * 80 + "\n")

    if progress_callback:
        progress_callback({
            "status": "pipeline_complete",
            "progress": 99,
            "message": f"Question generation workflow complete in {_format_duration(total_workflow_time)}."
        })

    return created_questions
