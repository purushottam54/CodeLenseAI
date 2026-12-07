"""
CodeLens AI — Code Parser Analysis Module (Tree-sitter AST Extraction)

Coordinates AST parsing for Python, JavaScript, TypeScript, and PHP:
- Streams progress updates to progress_file
- Dispatches AST extraction to language extractors
- Enforces size limits (< 1 MB), error tolerance, and safe fallback
- Returns unified JSON output format
"""
import os
import json
import traceback
from typing import Dict, Any, List, Set, Optional

try:
    from common.ts_loader import get_parser_for_file
    from common.fs import walk_source_files, is_binary
    from parsers.python_extractor import PythonExtractor
    from parsers.javascript_extractor import JavaScriptExtractor
    from parsers.php_extractor import PHPExtractor
except ImportError:
    from engine.common.ts_loader import get_parser_for_file
    from engine.common.fs import walk_source_files, is_binary
    from engine.parsers.python_extractor import PythonExtractor
    from engine.parsers.javascript_extractor import JavaScriptExtractor
    from engine.parsers.php_extractor import PHPExtractor

MAX_FILE_BYTES = 1024 * 1024  # 1 MB limit
DEFAULT_SUPPORTED = {"Python", "JavaScript", "TypeScript", "PHP"}


def write_progress(progress_file: Optional[str], total: int, done: int, current_file: str):
    if not progress_file:
        return
    try:
        data = {
            "total": total,
            "done": done,
            "current_file": current_file,
            "percent": int(round((done / max(1, total)) * 100)),
        }
        with open(progress_file, "w", encoding="utf-8") as f:
            json.dump(data, f)
    except Exception:
        pass


def run_code_parse(job_data: dict) -> dict:
    source_root = os.path.abspath(job_data["source_path"])
    progress_file = job_data.get("progress_file")
    ignore_dirs = job_data.get("ignore_dirs", [])
    supported_langs: Set[str] = set(job_data.get("supported_languages", DEFAULT_SUPPORTED))

    # Single extractor instances reused across all files
    py_extractor = PythonExtractor()
    js_extractor = JavaScriptExtractor()
    php_extractor = PHPExtractor()

    # 1. Determine list of files to parse
    files_to_process: List[Dict[str, Any]] = []

    if "files_to_parse" in job_data and isinstance(job_data["files_to_parse"], list):
        # Explicit file manifest passed from PHP
        for f in job_data["files_to_parse"]:
            files_to_process.append({
                "path": f["path"],
                "language": f.get("language") or "",
                "category": f.get("category", "source"),
                "size_bytes": f.get("size_bytes", 0),
            })
    else:
        # Standalone walk
        for full_p, rel_p, sz, is_bin in walk_source_files(source_root, ignore_dirs):
            files_to_process.append({
                "path": rel_p,
                "language": "",
                "category": "source",
                "size_bytes": sz,
                "_is_bin": is_bin,
            })

    total_files = len(files_to_process)
    write_progress(progress_file, total_files, 0, "Initializing AST parser...")

    results: List[Dict[str, Any]] = []
    parsed_count = 0
    failed_count = 0
    skipped_count = 0
    total_symbols = 0

    for idx, item in enumerate(files_to_process):
        rel_path = item["path"]
        lang = item.get("language") or ""
        cat = item.get("category", "source")
        sz = item.get("size_bytes", 0)

        # Update progress every 25 files
        if idx % 25 == 0 or idx == total_files - 1:
            write_progress(progress_file, total_files, idx, rel_path)

        full_path = os.path.join(source_root, rel_path)

        # Check category & language support if metadata is present
        if cat != "source" and cat != "":
            skipped_count += 1
            results.append({
                "path": rel_path,
                "language": lang or "Other",
                "status": "skipped",
                "error": f"Non-source category ({cat})",
                "symbols": [],
                "imports": [],
                "calls": [],
            })
            continue

        # Check 1 MB size limit
        if sz > MAX_FILE_BYTES:
            skipped_count += 1
            results.append({
                "path": rel_path,
                "language": lang or "Unknown",
                "status": "skipped",
                "error": "File size exceeds 1 MB limit",
                "symbols": [],
                "imports": [],
                "calls": [],
            })
            continue

        # Check file exists and is readable
        if not os.path.isfile(full_path):
            failed_count += 1
            results.append({
                "path": rel_path,
                "language": lang or "Unknown",
                "status": "failed",
                "error": "File not found on disk",
                "symbols": [],
                "imports": [],
                "calls": [],
            })
            continue

        # Binary check
        if is_binary(full_path):
            skipped_count += 1
            results.append({
                "path": rel_path,
                "language": lang or "Binary",
                "status": "skipped",
                "error": "Binary file",
                "symbols": [],
                "imports": [],
                "calls": [],
            })
            continue

        # Acquire tree-sitter parser
        parser, lang_key = get_parser_for_file(rel_path, lang)
        if not parser or not lang_key:
            skipped_count += 1
            results.append({
                "path": rel_path,
                "language": lang or "Unsupported",
                "status": "skipped",
                "error": "Unsupported grammar or language",
                "symbols": [],
                "imports": [],
                "calls": [],
            })
            continue

        # Read source bytes safely
        try:
            with open(full_path, "rb") as f:
                source_bytes = f.read()
        except Exception as e:
            failed_count += 1
            results.append({
                "path": rel_path,
                "language": lang_key.capitalize(),
                "status": "failed",
                "error": f"IO read error: {str(e)}",
                "symbols": [],
                "imports": [],
                "calls": [],
            })
            continue

        # Parse with tree-sitter & extract symbols
        try:
            tree = parser.parse(source_bytes)
            has_syntax_errors = tree.root_node.has_error

            if lang_key == "python":
                ext_data = py_extractor.extract(tree, source_bytes, rel_path)
            elif lang_key in ("javascript", "typescript", "tsx"):
                ext_data = js_extractor.extract(tree, source_bytes, rel_path)
            elif lang_key == "php":
                ext_data = php_extractor.extract(tree, source_bytes, rel_path)
            else:
                ext_data = {"symbols": [], "imports": [], "calls": []}

            syms = ext_data["symbols"]
            imps = ext_data["imports"]
            calls = ext_data["calls"]

            parsed_count += 1
            total_symbols += len(syms)

            results.append({
                "path": rel_path,
                "language": lang or lang_key.capitalize(),
                "status": "parsed",
                "error": "had syntax errors" if has_syntax_errors else None,
                "symbols": syms,
                "imports": imps,
                "calls": calls,
            })

        except Exception as e:
            failed_count += 1
            results.append({
                "path": rel_path,
                "language": lang_key.capitalize(),
                "status": "failed",
                "error": f"Parser crash: {str(e)}",
                "symbols": [],
                "imports": [],
                "calls": [],
            })

    # Complete progress
    write_progress(progress_file, total_files, total_files, "Done")

    return {
        "files": results,
        "summary": {
            "total": total_files,
            "parsed": parsed_count,
            "failed": failed_count,
            "skipped": skipped_count,
            "symbols": total_symbols,
        }
    }
