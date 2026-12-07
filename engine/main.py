#!/usr/bin/env python3
"""
CodeLens AI — Analysis Engine CLI Dispatcher

Usage:
    python main.py --module <name> --job <path/to/job.json>
"""
import sys
import os
import argparse
import traceback

# Add engine directory and its parent to sys.path so modules resolve cleanly
ENGINE_DIR = os.path.dirname(os.path.abspath(__file__))
PARENT_DIR = os.path.dirname(ENGINE_DIR)
for p in [ENGINE_DIR, PARENT_DIR]:
    if p not in sys.path:
        sys.path.insert(0, p)

from common.io import read_job, print_result, print_error
from modules.language_detect import run_language_detection
from modules.framework_detect import detect_frameworks
try:
    from modules.code_parse import run_code_parse
except ImportError:
    from engine.modules.code_parse import run_code_parse

try:
    from modules.dependency_graph import run_dependency_graph
except ImportError:
    from engine.modules.dependency_graph import run_dependency_graph

try:
    from modules.api_discovery import run_api_discovery
except ImportError:
    from engine.modules.api_discovery import run_api_discovery


import json

def main():
    parser = argparse.ArgumentParser(description="CodeLens AI Analysis Engine")
    parser.add_argument("--module", required=False, help="Analysis module to execute")
    parser.add_argument("--job", required=False, help="Path to job JSON configuration file")
    parser.add_argument("--health", action="store_true", help="Run health check and verify library dependencies")
    args = parser.parse_args()

    if args.health:
        res = {
            "python_version": sys.version.split()[0],
            "tree_sitter": False,
            "networkx": False,
            "radon": False,
            "grammars": {
                "python": False,
                "javascript": False,
                "typescript": False,
                "php": False,
            },
            "grammar_python": False,
            "grammar_javascript": False,
            "grammar_typescript": False,
            "grammar_php": False,
        }
        try:
            import tree_sitter
            res["tree_sitter"] = True
        except Exception:
            pass
        try:
            import networkx
            res["networkx"] = True
        except Exception:
            pass
        try:
            import radon
            res["radon"] = True
        except Exception:
            pass

        try:
            import tree_sitter_python
            from tree_sitter import Language
            Language(tree_sitter_python.language())
            res["grammars"]["python"] = True
            res["grammar_python"] = True
        except Exception:
            pass

        try:
            import tree_sitter_javascript
            from tree_sitter import Language
            Language(tree_sitter_javascript.language())
            res["grammars"]["javascript"] = True
            res["grammar_javascript"] = True
        except Exception:
            pass

        try:
            import tree_sitter_typescript
            from tree_sitter import Language
            Language(tree_sitter_typescript.language_typescript())
            Language(tree_sitter_typescript.language_tsx())
            res["grammars"]["typescript"] = True
            res["grammar_typescript"] = True
        except Exception:
            pass

        try:
            import tree_sitter_php
            from tree_sitter import Language
            Language(tree_sitter_php.language_php())
            res["grammars"]["php"] = True
            res["grammar_php"] = True
        except Exception:
            pass

        print(json.dumps(res))
        sys.exit(0)

    if not args.job:
        print_error("Missing required --job argument.")

    # Read and validate job configuration
    job_data = read_job(args.job)

    # Determine target module from CLI flag or job payload
    module = args.module or job_data.get("module")
    if not module:
        print_error("No module specified in arguments or job JSON.")

    try:
        if module == "language_detect":
            result = run_language_detection(job_data)
            print_result(result)

        elif module == "framework_detect":
            result = detect_frameworks(job_data)
            print_result(result)

        elif module == "language_and_frameworks":
            # Combined runner for convenience & maximum performance
            lang_res = run_language_detection(job_data)
            frame_res = detect_frameworks(job_data)
            combined = {
                "ok": True,
                "primary_language": lang_res.get("primary_language", "Unknown"),
                "primary_percentage": lang_res.get("primary_percentage", 0.0),
                "language_count": lang_res.get("language_count", 0),
                "source_lines_total": lang_res.get("source_lines_total", 0),
                "languages": lang_res.get("languages", []),
                "files": lang_res.get("files", []),
                "frameworks": frame_res.get("frameworks", []),
            }
            print_result(combined)

        elif module == "code_parse":
            result = run_code_parse(job_data)
            print_result(result)

        elif module == "dependency_graph":
            result = run_dependency_graph(job_data)
            print_result(result)

        elif module == "api_discovery":
            result = run_api_discovery(job_data)
            print_result(result)

        else:
            print_error(f"Module '{module}' is not implemented or unknown.", f"Requested module: {module}")

    except Exception as e:
        tb = traceback.format_exc()
        print_error(f"Engine failure in module '{module}': {str(e)}", tb)


if __name__ == "__main__":
    main()
