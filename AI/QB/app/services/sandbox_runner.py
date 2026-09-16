import ast
import sys
import subprocess
import tempfile
import os
import json
import re
from typing import List, Dict, Any, Optional

class ASTAnalyzer(ast.NodeVisitor):
    def __init__(self):
        self.has_loop = False
        self.has_function = False
        self.function_names = []
        self.banned_imports = []
        self.print_call_count = 0
        self.loop_count = 0

    def visit_For(self, node):
        self.has_loop = True
        self.loop_count += 1
        self.generic_visit(node)

    def visit_While(self, node):
        self.has_loop = True
        self.loop_count += 1
        self.generic_visit(node)

    def visit_FunctionDef(self, node):
        self.has_function = True
        self.function_names.append(node.name)
        self.generic_visit(node)

    def visit_Import(self, node):
        for alias in node.names:
            self.banned_imports.append(alias.name)
        self.generic_visit(node)

    def visit_ImportFrom(self, node):
        if node.module:
            self.banned_imports.append(node.module)
        self.generic_visit(node)

    def visit_Call(self, node):
        if isinstance(node.func, ast.Name) and node.func.id == 'print':
            self.print_call_count += 1
        self.generic_visit(node)

def analyze_code_structure(student_code: str) -> Dict[str, Any]:
    """
    Parses Python code into AST to inspect structural constraints.
    """
    try:
        tree = ast.parse(student_code)
        analyzer = ASTAnalyzer()
        analyzer.visit(tree)
        return {
            "valid_syntax": True,
            "has_loop": analyzer.has_loop,
            "has_function": analyzer.has_function,
            "function_names": analyzer.function_names,
            "loop_count": analyzer.loop_count,
            "print_call_count": analyzer.print_call_count,
            "imports": analyzer.banned_imports,
            "error": None
        }
    except Exception as e:
        return {
            "valid_syntax": False,
            "has_loop": False,
            "has_function": False,
            "function_names": [],
            "loop_count": 0,
            "print_call_count": 0,
            "imports": [],
            "error": str(e)
        }

def run_python_code_safely(code: str, test_input: str = "", timeout_seconds: float = 3.0) -> Dict[str, Any]:
    """
    Executes Python code in a isolated subprocess with CPU timeout limit.
    """
    with tempfile.NamedTemporaryFile("w", suffix=".py", delete=False) as f:
        f.write(code)
        temp_path = f.name

    try:
        process = subprocess.run(
            [sys.executable, temp_path],
            input=test_input,
            capture_output=True,
            text=True,
            timeout=timeout_seconds
        )
        return {
            "success": process.returncode == 0,
            "stdout": process.stdout.strip(),
            "stderr": process.stderr.strip(),
            "exit_code": process.returncode,
            "timed_out": False
        }
    except subprocess.TimeoutExpired:
        return {
            "success": False,
            "stdout": "",
            "stderr": "Execution timed out (CPU / Infinite loop limit exceeded).",
            "exit_code": -1,
            "timed_out": True
        }
    finally:
        if os.path.exists(temp_path):
            os.remove(temp_path)

def evaluate_coding_submission(
    student_code: str,
    coding_config: Dict[str, Any],
    max_mark: int
) -> Dict[str, Any]:
    """
    Evaluates a student's code against test cases and AST constraints.
    Returns test results, constraint verification, and suggested base score.
    """
    ast_res = analyze_code_structure(student_code)
    if not ast_res["valid_syntax"]:
        return {
            "score": 0,
            "passed_tests": 0,
            "total_tests": 0,
            "ast_analysis": ast_res,
            "feedback": f"Syntax Error in submitted code: {ast_res['error']}"
        }

    # Check structural constraints if required in coding_config
    requirements = coding_config.get("requirements", [])
    failed_constraints = []

    if coding_config.get("must_use_loop") and not ast_res["has_loop"]:
        failed_constraints.append("Solution must include a loop (for or while).")

    if coding_config.get("must_define_function") and not ast_res["has_function"]:
        failed_constraints.append("Solution must define a function.")

    banned_modules = coding_config.get("banned_imports", [])
    for imp in ast_res["imports"]:
        if imp in banned_modules:
            failed_constraints.append(f"Forbidden library imported: '{imp}'.")

    # Run test cases
    test_cases = coding_config.get("test_cases", [])
    passed_count = 0
    test_details = []

    for tc in test_cases:
        t_input = str(tc.get("input", ""))
        expected_output = str(tc.get("expected_output", "")).strip()
        
        exec_res = run_python_code_safely(student_code, test_input=t_input)
        actual_output = exec_res["stdout"].strip()

        passed = exec_res["success"] and actual_output == expected_output
        if passed:
            passed_count += 1

        test_details.append({
            "input": t_input,
            "expected": expected_output,
            "actual": actual_output,
            "passed": passed,
            "stderr": exec_res["stderr"]
        })

    total_tests = len(test_cases)
    if total_tests > 0:
        test_ratio = passed_count / total_tests
    else:
        test_ratio = 1.0 if not failed_constraints else 0.0

    # Calculate initial integer score
    raw_score = round(test_ratio * max_mark)
    if failed_constraints:
        # Deduct marks for structural constraint failure (e.g. max 50% or 0 if loop required)
        raw_score = min(raw_score, max_mark // 2)

    return {
        "score": raw_score,
        "passed_tests": passed_count,
        "total_tests": total_tests,
        "test_details": test_details,
        "ast_analysis": ast_res,
        "failed_constraints": failed_constraints,
        "feedback": f"Passed {passed_count}/{total_tests} test cases." + (f" Constraints failed: {', '.join(failed_constraints)}" if failed_constraints else "")
    }


def _verify_python_solution(
    solution_code: str,
    test_cases: List[Dict[str, Any]],
    function_name: Optional[str] = None,
    timeout_seconds: float = 4.0
) -> Dict[str, Any]:
    ast_res = analyze_code_structure(solution_code)
    if not ast_res["valid_syntax"]:
        return {
            "is_perfect": False,
            "syntax_valid": False,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": f"Syntax Error: {ast_res['error']}"}],
            "feedback_prompt": f"The reference solution contains a Python SyntaxError: {ast_res['error']}. Fix the syntax.",
            "ast_analysis": ast_res
        }

    # Check dangerous imports
    banned_security = ["os", "sys", "subprocess", "shutil", "socket", "requests", "urllib"]
    used_banned = [m for m in ast_res["imports"] if m in banned_security]
    if used_banned:
        return {
            "is_perfect": False,
            "syntax_valid": True,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": f"Forbidden libraries used: {used_banned}"}],
            "feedback_prompt": f"The solution imports forbidden security libraries: {used_banned}. Remove them.",
            "ast_analysis": ast_res
        }

    # Resolve function name
    fn_target = function_name
    if not fn_target:
        fn_target = ast_res["function_names"][0] if ast_res["function_names"] else None

    if not fn_target:
        return {
            "is_perfect": False,
            "syntax_valid": True,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": "No function defined in solution code."}],
            "feedback_prompt": "The solution does not define any callable function. Please define the required function.",
            "ast_analysis": ast_res
        }

    # Generate standalone verification harness script
    tc_json = json.dumps(test_cases)
    harness = f'''
import json
import sys

{solution_code}

def _run_all_tests():
    test_cases = json.loads({json.dumps(tc_json)})
    results = []
    all_passed = True

    fn = globals().get({json.dumps(fn_target)})
    if not fn or not callable(fn):
        print(json.dumps({{"success": False, "error": f"Function '{fn_target}' not found or not callable"}}))
        return

    for idx, tc in enumerate(test_cases):
        inp = tc.get("input")
        exp = tc.get("expected_output")
        
        try:
            if isinstance(inp, dict) and "args" in inp:
                args = inp.get("args", [])
                kwargs = inp.get("kwargs", {{}})
                actual = fn(*args, **kwargs)
            else:
                try:
                    import inspect
                    sig = inspect.signature(fn)
                    req_params = [
                        p for p in sig.parameters.values() 
                        if p.default == inspect.Parameter.empty and p.kind in (inspect.Parameter.POSITIONAL_ONLY, inspect.Parameter.POSITIONAL_OR_KEYWORD)
                    ]
                    min_params = len(req_params) if req_params else 1
                    max_params = len(sig.parameters)
                    if isinstance(inp, (list, tuple)) and (min_params <= len(inp) <= max_params) and len(inp) > 1:
                        actual = fn(*inp)
                    elif len(sig.parameters) == 1 and isinstance(inp, list) and len(inp) == 1 and isinstance(inp[0], (list, dict, set, tuple)):
                        actual = fn(inp[0])
                    else:
                        actual = fn(inp)
                except Exception:
                    actual = fn(inp)

            # Compare equality
            passed = False
            if actual == exp:
                passed = True
            elif isinstance(exp, (dict, list)) and isinstance(actual, (dict, list)):
                try:
                    passed = json.dumps(actual, sort_keys=True) == json.dumps(exp, sort_keys=True)
                except Exception:
                    passed = (actual == exp)
            elif str(actual).strip() == str(exp).strip():
                passed = True

            if not passed:
                all_passed = False

            results.append({{
                "case": idx + 1,
                "passed": passed,
                "input": inp,
                "expected": exp,
                "actual": actual
            }})
        except Exception as e:
            all_passed = False
            results.append({{
                "case": idx + 1,
                "passed": False,
                "input": inp,
                "expected": exp,
                "error": f"{{type(e).__name__}}: {{str(e)}}"
            }})

    print(json.dumps({{"success": True, "all_passed": all_passed, "results": results}}))

if __name__ == "__main__":
    _run_all_tests()
'''

    with tempfile.NamedTemporaryFile("w", suffix=".py", delete=False, encoding="utf-8") as f:
        f.write(harness)
        temp_path = f.name

    try:
        proc = subprocess.run(
            [sys.executable, temp_path],
            capture_output=True,
            text=True,
            timeout=timeout_seconds,
            encoding="utf-8"
        )
        if proc.returncode != 0:
            err_msg = proc.stderr.strip() or f"Process exited with code {proc.returncode}"
            return {
                "is_perfect": False,
                "syntax_valid": True,
                "passed_count": 0,
                "total_count": len(test_cases),
                "failures": [{"error": err_msg}],
                "feedback_prompt": f"Execution error running reference solution: {err_msg}",
                "ast_analysis": ast_res
            }

        out = proc.stdout.strip()
        data = json.loads(out)
        if not data.get("success"):
            return {
                "is_perfect": False,
                "syntax_valid": True,
                "passed_count": 0,
                "total_count": len(test_cases),
                "failures": [{"error": data.get("error")}],
                "feedback_prompt": data.get("error"),
                "ast_analysis": ast_res
            }

        results = data.get("results", [])
        passed_count = sum(1 for r in results if r.get("passed"))
        failures = [r for r in results if not r.get("passed")]
        is_perfect = (passed_count == len(test_cases)) and len(test_cases) > 0

        feedback_parts = []
        for fail in failures:
            if "error" in fail:
                feedback_parts.append(f"Test case #{fail['case']} with input {fail['input']} raised exception: {fail['error']}.")
            else:
                feedback_parts.append(
                    f"Test case #{fail['case']} with input {fail['input']} returned {fail['actual']!r}, but expected {fail['expected']!r}."
                )

        return {
            "is_perfect": is_perfect,
            "syntax_valid": True,
            "function_name": fn_target,
            "passed_count": passed_count,
            "total_count": len(test_cases),
            "results": results,
            "failures": failures,
            "feedback_prompt": " ".join(feedback_parts) if feedback_parts else "All test cases passed perfectly.",
            "ast_analysis": ast_res
        }
    except subprocess.TimeoutExpired:
        return {
            "is_perfect": False,
            "syntax_valid": True,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": "TimeoutExpired (possible infinite loop)"}],
            "feedback_prompt": "The reference solution exceeded execution time limit (infinite loop). Ensure termination.",
            "ast_analysis": ast_res
        }
    except Exception as e:
        return {
            "is_perfect": False,
            "syntax_valid": True,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": str(e)}],
            "feedback_prompt": f"Unexpected execution error: {str(e)}",
            "ast_analysis": ast_res
        }
    finally:
        if os.path.exists(temp_path):
            try:
                os.remove(temp_path)
            except Exception:
                pass


def _verify_javascript_solution(
    solution_code: str,
    test_cases: List[Dict[str, Any]],
    function_name: Optional[str] = None,
    timeout_seconds: float = 4.0
) -> Dict[str, Any]:
    banned_js = ["child_process", "require('fs')", 'require("fs")', "process.exit", "eval(", "Function("]
    for b in banned_js:
        if b in solution_code:
            return {
                "is_perfect": False,
                "syntax_valid": True,
                "passed_count": 0,
                "total_count": len(test_cases),
                "failures": [{"error": f"Forbidden keyword/library: {b}"}],
                "feedback_prompt": f"The solution contains forbidden security keywords: {b}.",
            }

    fn_target = function_name
    if not fn_target:
        fn_m = re.search(r'function\s+([a-zA-Z_]\w*)', solution_code)
        if not fn_m:
            fn_m = re.search(r'(?:const|let|var)\s+([a-zA-Z_]\w*)\s*=\s*(?:function|\([^)]*\)\s*=>)', solution_code)
        fn_target = fn_m.group(1) if fn_m else None

    if not fn_target:
        return {
            "is_perfect": False,
            "syntax_valid": True,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": "No callable function found in JavaScript solution."}],
            "feedback_prompt": "No callable JavaScript function found.",
        }

    tc_json = json.dumps(test_cases)
    harness = f"""
{solution_code}

const testCases = {tc_json};
const fn = typeof {fn_target} !== 'undefined' ? {fn_target} : null;

if (typeof fn !== 'function') {{
    console.log(JSON.stringify({{ success: false, error: "Function '{fn_target}' is not defined or not a function" }}));
    process.exit(0);
}}

let results = [];
let allPassed = true;

for (let i = 0; i < testCases.length; i++) {{
    const tc = testCases[i];
    try {{
        const inp = tc.input;
        const actual = Array.isArray(inp) ? fn(...inp) : fn(inp);
        let passed = false;
        try {{
            passed = JSON.stringify(actual) === JSON.stringify(tc.expected_output);
        }} catch(e) {{
            passed = (actual === tc.expected_output);
        }}
        if (!passed) allPassed = false;
        results.push({{ case: i + 1, passed: passed, input: tc.input, expected: tc.expected_output, actual: actual }});
    }} catch(e) {{
        allPassed = false;
        results.push({{ case: i + 1, passed: false, input: tc.input, expected: tc.expected_output, error: e.message || String(e) }});
    }}
}}

console.log(JSON.stringify({{ success: true, all_passed: allPassed, results: results }}));
"""
    with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False, encoding="utf-8") as f:
        f.write(harness)
        temp_path = f.name

    try:
        proc = subprocess.run(
            ["node", temp_path],
            capture_output=True,
            text=True,
            timeout=timeout_seconds,
            encoding="utf-8"
        )
        if proc.returncode != 0:
            err_msg = proc.stderr.strip() or f"Node process exited with code {proc.returncode}"
            return {
                "is_perfect": False,
                "syntax_valid": False,
                "passed_count": 0,
                "total_count": len(test_cases),
                "failures": [{"error": err_msg}],
                "feedback_prompt": f"Node.js execution error: {err_msg}",
            }
        out = proc.stdout.strip()
        data = json.loads(out)
        if not data.get("success"):
            return {
                "is_perfect": False,
                "syntax_valid": True,
                "passed_count": 0,
                "total_count": len(test_cases),
                "failures": [{"error": data.get("error")}],
                "feedback_prompt": data.get("error"),
            }
        results = data.get("results", [])
        passed_count = sum(1 for r in results if r.get("passed"))
        failures = [r for r in results if not r.get("passed")]
        is_perfect = (passed_count == len(test_cases)) and len(test_cases) > 0
        return {
            "is_perfect": is_perfect,
            "syntax_valid": True,
            "function_name": fn_target,
            "passed_count": passed_count,
            "total_count": len(test_cases),
            "results": results,
            "failures": failures,
            "feedback_prompt": "All test cases passed." if is_perfect else f"Passed {passed_count}/{len(test_cases)} tests."
        }
    except subprocess.TimeoutExpired:
        return {
            "is_perfect": False,
            "syntax_valid": True,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": "TimeoutExpired in Node.js execution"}],
            "feedback_prompt": "Execution timed out.",
        }
    except Exception as e:
        return {
            "is_perfect": False,
            "syntax_valid": True,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": str(e)}],
            "feedback_prompt": str(e),
        }
    finally:
        if os.path.exists(temp_path):
            try:
                os.remove(temp_path)
            except Exception:
                pass


def _verify_php_solution(
    solution_code: str,
    test_cases: List[Dict[str, Any]],
    function_name: Optional[str] = None,
    timeout_seconds: float = 4.0
) -> Dict[str, Any]:
    banned_php = ["exec(", "shell_exec(", "system(", "passthru(", "proc_open(", "popen(", "eval("]
    for b in banned_php:
        if b in solution_code:
            return {
                "is_perfect": False,
                "syntax_valid": True,
                "passed_count": 0,
                "total_count": len(test_cases),
                "failures": [{"error": f"Forbidden keyword: {b}"}],
                "feedback_prompt": f"The solution contains forbidden security keywords: {b}.",
            }

    fn_target = function_name
    if not fn_target:
        fn_m = re.search(r'function\s+([a-zA-Z_]\w*)', solution_code)
        fn_target = fn_m.group(1) if fn_m else None

    if not fn_target:
        return {
            "is_perfect": False,
            "syntax_valid": True,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": "No callable function found in PHP solution."}],
            "feedback_prompt": "No callable PHP function found.",
        }

    clean_code = solution_code.strip()
    if clean_code.startswith("<?php"):
        clean_code = clean_code[5:]
    if clean_code.endswith("?>"):
        clean_code = clean_code[:-2]

    tc_json = json.dumps(test_cases)
    harness = f"""<?php
{clean_code}

$testCases = json_decode('{tc_json}', true);
$fn = '{fn_target}';

if (!function_exists($fn)) {{
    echo json_encode(['success' => false, 'error' => "Function " . $fn . " is not defined"]);
    exit(0);
}}

$results = [];
$allPassed = true;

foreach ($testCases as $i => $tc) {{
    try {{
        $inp = $tc['input'];
        $actual = is_array($inp) ? call_user_func_array($fn, $inp) : call_user_func($fn, $inp);
        $passed = (json_encode($actual) === json_encode($tc['expected_output']));
        if (!$passed) $allPassed = false;
        $results[] = ['case' => $i + 1, 'passed' => $passed, 'input' => $tc['input'], 'expected' => $tc['expected_output'], 'actual' => $actual];
    }} catch (Throwable $e) {{
        $allPassed = false;
        $results[] = ['case' => $i + 1, 'passed' => false, 'input' => $tc['input'], 'expected' => $tc['expected_output'], 'error' => $e->getMessage()];
    }}
}}

echo json_encode(['success' => true, 'all_passed' => $allPassed, 'results' => $results]);
"""
    with tempfile.NamedTemporaryFile("w", suffix=".php", delete=False, encoding="utf-8") as f:
        f.write(harness)
        temp_path = f.name

    try:
        proc = subprocess.run(
            ["php", temp_path],
            capture_output=True,
            text=True,
            timeout=timeout_seconds,
            encoding="utf-8"
        )
        if proc.returncode != 0:
            err_msg = proc.stderr.strip() or f"PHP process exited with code {proc.returncode}"
            return {
                "is_perfect": False,
                "syntax_valid": False,
                "passed_count": 0,
                "total_count": len(test_cases),
                "failures": [{"error": err_msg}],
                "feedback_prompt": f"PHP execution error: {err_msg}",
            }
        out = proc.stdout.strip()
        data = json.loads(out)
        if not data.get("success"):
            return {
                "is_perfect": False,
                "syntax_valid": True,
                "passed_count": 0,
                "total_count": len(test_cases),
                "failures": [{"error": data.get("error")}],
                "feedback_prompt": data.get("error"),
            }
        results = data.get("results", [])
        passed_count = sum(1 for r in results if r.get("passed"))
        failures = [r for r in results if not r.get("passed")]
        is_perfect = (passed_count == len(test_cases)) and len(test_cases) > 0
        return {
            "is_perfect": is_perfect,
            "syntax_valid": True,
            "function_name": fn_target,
            "passed_count": passed_count,
            "total_count": len(test_cases),
            "results": results,
            "failures": failures,
            "feedback_prompt": "All test cases passed." if is_perfect else f"Passed {passed_count}/{len(test_cases)} tests."
        }
    except subprocess.TimeoutExpired:
        return {
            "is_perfect": False,
            "syntax_valid": True,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": "TimeoutExpired in PHP execution"}],
            "feedback_prompt": "Execution timed out.",
        }
    except Exception as e:
        return {
            "is_perfect": False,
            "syntax_valid": True,
            "passed_count": 0,
            "total_count": len(test_cases),
            "failures": [{"error": str(e)}],
            "feedback_prompt": str(e),
        }
    finally:
        if os.path.exists(temp_path):
            try:
                os.remove(temp_path)
            except Exception:
                pass


def verify_reference_solution(
    solution_code: str,
    test_cases: List[Dict[str, Any]],
    function_name: Optional[str] = None,
    timeout_seconds: float = 4.0,
    language: Optional[str] = None
) -> Dict[str, Any]:
    """
    Closed-loop sandbox verification engine supporting Python, JavaScript (Node.js), and PHP.
    Executes the reference solution against 100% of test cases in an isolated subprocess.
    Returns:
      is_perfect: bool (True only if 100% of test cases pass with zero errors)
      passed_count: int
      total_count: int
      failures: List of failure details (case, input, expected, actual, error)
      feedback_prompt: Detailed string of errors to feed back to LLM for self-healing.
    """
    lang = (language or "").strip().lower()
    if not lang:
        if "<?php" in solution_code or ("function " in solution_code and "$" in solution_code):
            lang = "php"
        elif "def " in solution_code:
            lang = "python"
        elif "function " in solution_code or "const " in solution_code or "console.log" in solution_code:
            lang = "javascript"
        else:
            lang = "python"

    if lang in ("javascript", "js", "node"):
        return _verify_javascript_solution(solution_code, test_cases, function_name, timeout_seconds)
    elif lang in ("php",):
        return _verify_php_solution(solution_code, test_cases, function_name, timeout_seconds)
    else:
        return _verify_python_solution(solution_code, test_cases, function_name, timeout_seconds)


