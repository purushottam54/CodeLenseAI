"""
CodeLens AI — Plain PHP File-based Endpoint Detector
"""
import os
import re
from typing import List, Dict, Any, Optional, Set
from .base import (
    BaseDetector,
    normalize_url_path,
    extract_docstring_summary,
    truncate,
    get_node_text,
    clean_string_literal
)

API_FOLDER_NAMES = {"api", "ajax", "endpoints", "handlers", "actions", "controllers"}
AUTH_PATTERNS = re.compile(
    r"(requireLogin|checkAuth|isLoggedIn|verifyToken|authMiddleware|JWT::decode|validateSession|authenticate)",
    re.IGNORECASE
)


class PhpPlainDetector(BaseDetector):
    """Detects file-based HTTP endpoints in plain PHP projects."""

    def detect(self, tree, source_bytes: bytes, file_info: Dict[str, Any]) -> Dict[str, List[Dict[str, Any]]]:
        endpoints = []
        rel_path = file_info.get("path", "").replace("\\", "/")
        file_id = file_info.get("id", 0)

        # 1. Check if file is candidate
        folder_parts = [p.lower() for p in rel_path.split("/")[:-1]]
        in_api_folder = any(p in API_FOLDER_NAMES for p in folder_parts)

        # AST analysis
        root = tree.root_node if tree else None
        source_text = source_bytes.decode("utf-8", errors="replace")

        has_json_encode = False
        has_json_header = False
        has_superglobals = False
        methods_checked: Set[str] = set()
        superglobals_found: Set[str] = set()
        params: List[Dict[str, Any]] = []
        guards: List[Dict[str, Any]] = []

        auth_required = "no"
        auth_evidence: Optional[str] = None
        response_type = "unknown"

        # Walk AST
        if root:
            self._walk_ast(
                root, source_bytes,
                params, methods_checked, superglobals_found, guards
            )

        # Check raw text for headers/json keywords if AST walking missed any text nuances
        if "json_encode" in source_text:
            has_json_encode = True
        if re.search(r"header\s*\(\s*['\"]content-type:\s*application/json", source_text, re.IGNORECASE):
            has_json_header = True
            response_type = "json"
        elif has_json_encode and ("echo " in source_text or "print " in source_text or "return " in source_text):
            response_type = "json"
        elif re.search(r"header\s*\(\s*['\"]location:", source_text, re.IGNORECASE):
            response_type = "redirect"
        elif "readfile(" in source_text or "content-disposition" in source_text.lower():
            response_type = "file"
        elif "<html" in source_text.lower() or "<div" in source_text.lower() or "<!DOCTYPE" in source_text:
            response_type = "html"

        has_superglobals = bool(superglobals_found)

        # Incoming includes check (from context)
        incoming_includes = self.context.get("incoming_includes", set())
        has_incoming_include = file_id in incoming_includes or rel_path in incoming_includes

        is_endpoint = False
        if in_api_folder:
            is_endpoint = True
        elif has_json_header or (has_json_encode and ("header" in source_text.lower() or "echo " in source_text)):
            is_endpoint = True
        elif has_superglobals and not has_incoming_include:
            is_endpoint = True

        if not is_endpoint:
            return {"endpoints": [], "consumers": []}

        # Determine path relative to project web root
        web_root = self.context.get("web_root", "")
        clean_rel = rel_path
        if web_root and clean_rel.startswith(web_root + "/"):
            clean_rel = clean_rel[len(web_root) + 1:]
        elif clean_rel.startswith("public/"):
            clean_rel = clean_rel[7:]
        elif clean_rel.startswith("public_html/"):
            clean_rel = clean_rel[12:]

        endpoint_path = "/" + clean_rel
        norm_path = normalize_url_path(endpoint_path)

        # Determine HTTP methods
        methods = list(methods_checked)
        if not methods:
            if "GET" in superglobals_found and not any(k in superglobals_found for k in ["POST", "INPUT"]):
                methods = ["GET"]
            elif ("POST" in superglobals_found or "INPUT" in superglobals_found) and "GET" not in superglobals_found:
                methods = ["POST"]
            elif has_superglobals:
                methods = ["ANY"]
            else:
                methods = ["GET"]

        # Check Auth evidence
        # A. In file itself:
        session_guard = re.search(
            r"session_start\s*\(.*?\).*?\$_SESSION\s*\[\s*['\"](user|user_id|id|auth|admin|logged_in)",
            source_text, re.DOTALL | re.IGNORECASE
        )
        if session_guard:
            # find line number
            match_start = session_guard.start()
            line_no = source_text[:match_start].count("\n") + 1
            auth_required = "yes"
            auth_evidence = f"session check L{line_no}"
        else:
            auth_match = AUTH_PATTERNS.search(source_text)
            if auth_match:
                line_no = source_text[:auth_match.start()].count("\n") + 1
                auth_required = "yes"
                auth_evidence = f"{auth_match.group(1)} L{line_no}"
            elif "authorization" in source_text.lower() or "http_authorization" in source_text.lower():
                line_no = 1
                for idx, line in enumerate(source_text.splitlines(), start=1):
                    if "authorization" in line.lower():
                        line_no = idx
                        break
                auth_required = "yes"
                auth_evidence = f"Authorization header L{line_no}"
            else:
                # Check resolved includes 1 level deep
                resolved_includes = self.context.get("file_includes", {}).get(file_id, [])
                unresolved_includes = self.context.get("unresolved_includes", {}).get(file_id, 0)
                include_sources = self.context.get("include_sources", {})

                found_included_auth = False
                for inc_path in resolved_includes:
                    inc_text = include_sources.get(inc_path, "")
                    if AUTH_PATTERNS.search(inc_text) or "session_start" in inc_text:
                        auth_required = "yes"
                        auth_evidence = f"via {os.path.basename(inc_path)}"
                        found_included_auth = True
                        break

                if not found_included_auth:
                    if unresolved_includes > 0:
                        auth_required = "unknown"
                        auth_evidence = "unresolved include"
                    else:
                        auth_required = "no"

        # Determine required status on params
        # If guard exits/dies on empty/isset for a param
        guarded_param_names = set()
        for guard in guards:
            guarded_param_names.add(guard["name"])

        for p in params:
            if p["name"] in guarded_param_names:
                p["required"] = 1
                p["evidence"] = "empty/isset guard"

        # Confidence
        if in_api_folder and (has_json_header or response_type == "json"):
            confidence = "high"
        elif in_api_folder or response_type == "json":
            confidence = "medium"
        else:
            confidence = "low"

        # Docstring / summary from file top comment
        summary = None
        if root:
            for child in root.children:
                if child.type == "comment":
                    comment_txt = get_node_text(child, source_bytes)
                    summary = extract_docstring_summary(comment_txt)
                    if summary:
                        break

        # Dedupe params by (location, name)
        seen_params = set()
        unique_params = []
        for p in params:
            key = (p["location"], p["name"])
            if key not in seen_params:
                seen_params.add(key)
                unique_params.append(p)

        # Create endpoint for each method
        start_line = 1
        end_line = source_text.count("\n") + 1

        for meth in methods:
            endpoints.append({
                "file_id": file_id,
                "http_method": meth,
                "path": truncate(endpoint_path, 500),
                "normalized_path": truncate(norm_path, 500),
                "framework": "plain_php",
                "handler_name": os.path.basename(rel_path),
                "start_line": start_line,
                "end_line": end_line,
                "auth_required": auth_required,
                "auth_evidence": truncate(auth_evidence, 255),
                "middleware_json": None,
                "response_type": response_type,
                "summary": truncate(summary, 255),
                "detection": "file_based",
                "confidence": confidence,
                "params": unique_params,
            })

        return {"endpoints": endpoints, "consumers": []}

    def _walk_ast(
        self,
        node,
        source_bytes: bytes,
        params: List[Dict[str, Any]],
        methods_checked: Set[str],
        superglobals_found: Set[str],
        guards: List[Dict[str, Any]]
    ):
        """Recursively walk tree-sitter AST nodes to find request usages."""
        node_type = node.type

        # Check binary expressions for REQUEST_METHOD === 'POST' etc
        if node_type in ("binary_expression", "case_statement"):
            text = get_node_text(node, source_bytes)
            if "REQUEST_METHOD" in text:
                for m in ["GET", "POST", "PUT", "PATCH", "DELETE", "OPTIONS", "HEAD"]:
                    if f"'{m}'" in text.upper() or f'"{m}"' in text.upper():
                        methods_checked.add(m)

        # Check in_array($_SERVER['REQUEST_METHOD'], [...])
        if node_type == "function_call_expression":
            text = get_node_text(node, source_bytes)
            if "REQUEST_METHOD" in text:
                for m in ["GET", "POST", "PUT", "PATCH", "DELETE"]:
                    if f"'{m}'" in text.upper() or f'"{m}"' in text.upper():
                        methods_checked.add(m)

        # Check subscript expression: $_GET['...'], $_POST['...']
        if node_type == "subscript_expression":
            text = get_node_text(node, source_bytes)
            if "$_GET" in text:
                superglobals_found.add("GET")
                p_name = self._extract_subscript_key(node, source_bytes)
                if p_name:
                    params.append({"location": "query", "name": p_name, "data_type": "string", "required": 0, "evidence": "$_GET"})
            elif "$_POST" in text:
                superglobals_found.add("POST")
                p_name = self._extract_subscript_key(node, source_bytes)
                if p_name:
                    params.append({"location": "body", "name": p_name, "data_type": "string", "required": 0, "evidence": "$_POST"})
            elif "$_REQUEST" in text:
                superglobals_found.add("GET")
                superglobals_found.add("POST")
                p_name = self._extract_subscript_key(node, source_bytes)
                if p_name:
                    params.append({"location": "query", "name": p_name, "data_type": "string", "required": 0, "evidence": "$_REQUEST"})
                    params.append({"location": "body", "name": p_name, "data_type": "string", "required": 0, "evidence": "$_REQUEST"})
            elif "$_FILES" in text:
                superglobals_found.add("POST")
                p_name = self._extract_subscript_key(node, source_bytes)
                if p_name:
                    params.append({"location": "file", "name": p_name, "data_type": "file", "required": 0, "evidence": "$_FILES"})
            elif "$_COOKIE" in text:
                p_name = self._extract_subscript_key(node, source_bytes)
                if p_name:
                    params.append({"location": "cookie", "name": p_name, "data_type": "string", "required": 0, "evidence": "$_COOKIE"})
            elif "HTTP_" in text or "getallheaders" in text:
                p_name = self._extract_subscript_key(node, source_bytes)
                if p_name:
                    params.append({"location": "header", "name": p_name, "data_type": "string", "required": 0, "evidence": "header"})

        # Check php://input reads
        if "php://input" in get_node_text(node, source_bytes):
            superglobals_found.add("INPUT")

        # Check if condition for empty/isset guards
        if node_type == "if_statement":
            if_text = get_node_text(node, source_bytes)
            if ("die" in if_text or "exit" in if_text or "http_response_code" in if_text) and \
               ("empty(" in if_text or "!isset(" in if_text):
                # extract parameter names guarded
                for m in re.finditer(r"(?:empty|!isset)\s*\(\s*\$_(?:GET|POST|REQUEST)\s*\[\s*['\"]([^'\"]+)['\"]\s*\]", if_text):
                    guards.append({"name": m.group(1), "type": "required_guard"})

        for child in node.children:
            self._walk_ast(child, source_bytes, params, methods_checked, superglobals_found, guards)

    def _extract_subscript_key(self, node, source_bytes: bytes) -> Optional[str]:
        """Extract the string key inside subscript expression node[key]."""
        # Usually children: base, '[', key, ']'
        for child in node.children:
            if child.type in ("string", "encapsed_string", "string_value"):
                txt = get_node_text(child, source_bytes)
                cleaned = clean_string_literal(txt)
                if cleaned:
                    return cleaned
        return None
