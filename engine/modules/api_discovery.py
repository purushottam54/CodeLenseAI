"""
CodeLens AI — Module 5 API Discovery Orchestrator
"""
import os
import sys
import json
import traceback
from typing import Dict, Any, List, Set, Optional

# Ensure imports resolve
ENGINE_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
if ENGINE_DIR not in sys.path:
    sys.path.insert(0, ENGINE_DIR)

try:
    from common.ts_loader import get_parser_for_file
    from api_detect.base import BaseDetector, truncate
    from api_detect.php_plain import PhpPlainDetector
    from api_detect.php_laravel_slim import PhpLaravelSlimDetector
    from api_detect.js_express_nest import JsExpressNestDetector
    from api_detect.python_web import PythonWebDetector
    from api_detect.js_clients import JsClientsDetector
    from api_detect.matcher import ApiMatcher
    from api_detect.openapi import build_openapi_spec
except ImportError:
    from engine.common.ts_loader import get_parser_for_file
    from engine.api_detect.base import BaseDetector, truncate
    from engine.api_detect.php_plain import PhpPlainDetector
    from engine.api_detect.php_laravel_slim import PhpLaravelSlimDetector
    from engine.api_detect.js_express_nest import JsExpressNestDetector
    from engine.api_detect.python_web import PythonWebDetector
    from engine.api_detect.js_clients import JsClientsDetector
    from engine.api_detect.matcher import ApiMatcher
    from engine.api_detect.openapi import build_openapi_spec

MAX_FILE_BYTES = 1024 * 1024  # 1 MB limit


def write_progress(
    progress_file: Optional[str],
    stage: str,
    percent: int,
    endpoint_count: int = 0,
    consumer_count: int = 0,
    message: str = ""
):
    if not progress_file:
        return
    try:
        data = {
            "status": "running",
            "stage": stage,
            "percent": percent,
            "endpoint_count": endpoint_count,
            "consumer_count": consumer_count,
            "message": message,
        }
        with open(progress_file, "w", encoding="utf-8") as f:
            json.dump(data, f)
    except Exception:
        pass


def run_api_discovery(job_data: dict) -> dict:
    """
    Run Module 5 API Discovery orchestrator.
    """
    opts = job_data.get("options", {})
    project_id = job_data.get("project_id") or opts.get("project_id", 0)
    source_root = os.path.abspath(job_data.get("source_path") or opts.get("source_path", ""))
    progress_file = job_data.get("progress_file") or opts.get("progress_file")
    files_input = job_data.get("files") or opts.get("files", [])
    frameworks_input = job_data.get("frameworks") or opts.get("frameworks", [])
    dep_edges = job_data.get("dependency_edges") or opts.get("dependency_edges", [])
    symbols_input = job_data.get("symbols") or opts.get("symbols", [])

    write_progress(progress_file, "Scanning files", 5, 0, 0, "Initializing file index and context")

    # 1. Build File Map and Context
    file_map: Dict[int, str] = {}
    path_to_id: Dict[str, int] = {}
    web_root = ""
    incoming_includes: Set[Any] = set()
    file_includes: Dict[int, List[str]] = {}
    unresolved_includes: Dict[int, int] = {}
    include_sources: Dict[str, str] = {}

    for f in files_input:
        fid = f.get("id", 0)
        p = f.get("path", "").replace("\\", "/").strip("/")
        file_map[fid] = p
        path_to_id[p] = fid
        path_to_id[p.lower()] = fid

        # Check for web root folder (public or public_html)
        if not web_root:
            parts = p.split("/")
            if len(parts) > 1 and parts[0].lower() in ("public", "public_html"):
                web_root = parts[0]

    # Process dependency edges for includes
    for edge in dep_edges:
        src = edge.get("source_file_id")
        tgt = edge.get("target_file_id")
        etype = edge.get("edge_type", "")
        if etype in ("include", "require"):
            if tgt:
                incoming_includes.add(tgt)
                tgt_path = file_map.get(tgt)
                if tgt_path:
                    incoming_includes.add(tgt_path)
                    file_includes.setdefault(src, []).append(tgt_path)
            else:
                unresolved_includes[src] = unresolved_includes.get(src, 0) + 1

    # Pre-cache include file source text for 1-level-deep auth checks
    for fid, inc_paths in file_includes.items():
        for inc_p in inc_paths:
            if inc_p not in include_sources:
                full_p = os.path.join(source_root, inc_p)
                if os.path.exists(full_p) and os.path.getsize(full_p) <= MAX_FILE_BYTES:
                    try:
                        with open(full_p, "r", encoding="utf-8", errors="replace") as f_inc:
                            include_sources[inc_p] = f_inc.read()
                    except Exception:
                        pass

    # Extract Express router mounts from dependency edges or imports
    router_mounts: Dict[int, List[str]] = {}
    # Extract FormRequests & Pydantic models from symbols
    form_requests: Dict[str, List[Dict[str, Any]]] = {}
    pydantic_classes: Dict[str, List[Dict[str, Any]]] = {}

    for sym in symbols_input:
        s_kind = sym.get("kind")
        s_name = sym.get("name", "")
        if s_kind == "class":
            extends = sym.get("extends_name", "") or ""
            if "FormRequest" in extends or "Request" in s_name:
                form_requests[s_name] = []
            elif "BaseModel" in extends:
                pydantic_classes[s_name] = []

    context: Dict[str, Any] = {
        "web_root": web_root,
        "incoming_includes": incoming_includes,
        "file_includes": file_includes,
        "unresolved_includes": unresolved_includes,
        "include_sources": include_sources,
        "router_mounts": router_mounts,
        "form_requests": form_requests,
        "pydantic_classes": pydantic_classes,
        "symbols": symbols_input,
        "frameworks": [f.get("name", "") for f in frameworks_input],
    }

    # Initialize Detectors
    php_plain_det = PhpPlainDetector(source_root, context)
    php_laraslim_det = PhpLaravelSlimDetector(source_root, context)
    js_express_det = JsExpressNestDetector(source_root, context)
    py_web_det = PythonWebDetector(source_root, context)
    js_clients_det = JsClientsDetector(source_root, context)

    # 2. Scanning and Route Detection
    write_progress(progress_file, "Detecting routes", 20, 0, 0, "Analyzing endpoints and routes")

    all_endpoints: List[Dict[str, Any]] = []
    all_consumers: List[Dict[str, Any]] = []

    total_files = len(files_input)
    for idx, finfo in enumerate(files_input):
        fid = finfo.get("id", 0)
        rel_p = finfo.get("path", "").replace("\\", "/").strip("/")
        full_p = os.path.join(source_root, rel_p)

        # Safety & size checks
        if not os.path.abspath(full_p).startswith(source_root):
            continue
        if not os.path.isfile(full_p):
            continue
        try:
            fsize = os.path.getsize(full_p)
            if fsize > MAX_FILE_BYTES:
                continue
            with open(full_p, "rb") as f_obj:
                source_bytes = f_obj.read()
        except Exception:
            continue

        ext = rel_p.rsplit(".", 1)[-1].lower() if "." in rel_p else ""
        lang = finfo.get("language", "").lower() if finfo.get("language") else ""
        cat = finfo.get("category", "")

        # Get tree-sitter parser
        parser, lang_key = get_parser_for_file(rel_p, lang)
        tree = None
        if parser:
            try:
                tree = parser.parse(source_bytes)
            except Exception:
                tree = None

        # Execute relevant detectors inside try/except per file
        # A. PHP files
        if ext in ("php", "phtml") or lang == "php":
            try:
                res_plain = php_plain_det.detect(tree, source_bytes, finfo)
                all_endpoints.extend(res_plain.get("endpoints", []))
            except Exception as e:
                sys.stderr.write(f"Error in php_plain on {rel_p}: {e}\n")

            try:
                res_ls = php_laraslim_det.detect(tree, source_bytes, finfo)
                all_endpoints.extend(res_ls.get("endpoints", []))
            except Exception as e:
                sys.stderr.write(f"Error in php_laraslim on {rel_p}: {e}\n")

            # Detect consumers in script tags inside PHP files
            try:
                res_cli = js_clients_det.detect(tree, source_bytes, finfo)
                all_consumers.extend(res_cli.get("consumers", []))
            except Exception as e:
                sys.stderr.write(f"Error in js_clients on {rel_p}: {e}\n")

        # B. JavaScript / TypeScript files
        elif ext in ("js", "jsx", "ts", "tsx", "mjs", "cjs") or lang in ("javascript", "typescript"):
            try:
                res_js = js_express_det.detect(tree, source_bytes, finfo)
                all_endpoints.extend(res_js.get("endpoints", []))
            except Exception as e:
                sys.stderr.write(f"Error in js_express on {rel_p}: {e}\n")

            try:
                res_cli = js_clients_det.detect(tree, source_bytes, finfo)
                all_consumers.extend(res_cli.get("consumers", []))
            except Exception as e:
                sys.stderr.write(f"Error in js_clients on {rel_p}: {e}\n")

        # C. Python files
        elif ext == "py" or lang == "python":
            try:
                res_py = py_web_det.detect(tree, source_bytes, finfo)
                all_endpoints.extend(res_py.get("endpoints", []))
            except Exception as e:
                sys.stderr.write(f"Error in python_web on {rel_p}: {e}\n")

        # D. HTML / Vue / template files for client calls
        elif ext in ("html", "htm", "vue"):
            try:
                res_cli = js_clients_det.detect(tree, source_bytes, finfo)
                all_consumers.extend(res_cli.get("consumers", []))
            except Exception as e:
                sys.stderr.write(f"Error in js_clients on {rel_p}: {e}\n")

        if idx % 100 == 0:
            pct = 20 + int(40 * (idx / max(1, total_files)))
            write_progress(progress_file, "Detecting routes", pct, len(all_endpoints), len(all_consumers), f"Processed {idx}/{total_files} files")

    # 3. Deduplicate Endpoints
    write_progress(progress_file, "Extracting parameters", 65, len(all_endpoints), len(all_consumers), "Deduplicating endpoints and params")

    deduped_endpoints = []
    seen_endpoints = set()
    for ep in all_endpoints:
        key = (
            ep.get("http_method"),
            ep.get("normalized_path"),
            ep.get("file_id"),
            ep.get("start_line")
        )
        if key not in seen_endpoints:
            seen_endpoints.add(key)
            deduped_endpoints.append(ep)

    # Assign temporary sequential ID to each endpoint for consumer matching
    for i, ep in enumerate(deduped_endpoints, start=1):
        ep["id"] = i

    # 4. Consumer Detection & Matching
    write_progress(progress_file, "Detecting API calls", 75, len(deduped_endpoints), len(all_consumers), "Finalizing client calls")
    write_progress(progress_file, "Matching", 85, len(deduped_endpoints), len(all_consumers), "Matching calls to endpoints")

    matcher = ApiMatcher(deduped_endpoints, file_map)
    matched_consumers = matcher.match_consumers(all_consumers)

    matched_count = sum(1 for c in matched_consumers if c.get("match_status") == "matched")
    unmatched_count = len(matched_consumers) - matched_count

    # 5. Build Stats & Summary
    write_progress(progress_file, "Saving", 95, len(deduped_endpoints), len(all_consumers), "Generating final statistics")

    methods_breakdown: Dict[str, int] = {}
    frameworks_breakdown: Dict[str, int] = {}
    protected_count = 0
    unprotected_count = 0
    unprotected_write_count = 0

    for ep in deduped_endpoints:
        m = ep.get("http_method", "GET")
        methods_breakdown[m] = methods_breakdown.get(m, 0) + 1

        fw = ep.get("framework", "generic")
        frameworks_breakdown[fw] = frameworks_breakdown.get(fw, 0) + 1

        auth_req = ep.get("auth_required", "unknown")
        if auth_req == "yes":
            protected_count += 1
        elif auth_req == "no":
            unprotected_count += 1
            if m in ("POST", "PUT", "PATCH", "DELETE"):
                unprotected_write_count += 1

    stats = {
        "endpoint_count": len(deduped_endpoints),
        "consumer_count": len(matched_consumers),
        "matched_consumer_count": matched_count,
        "unmatched_consumer_count": unmatched_count,
        "protected_count": protected_count,
        "unprotected_count": unprotected_count,
        "unprotected_write_count": unprotected_write_count,
        "methods": methods_breakdown,
        "frameworks": frameworks_breakdown,
    }

    write_progress(progress_file, "Saving", 100, len(deduped_endpoints), len(all_consumers), "Completed")

    return {
        "ok": True,
        "endpoints": deduped_endpoints,
        "consumers": matched_consumers,
        "stats": stats,
    }
