"""
CodeLens AI — Python Web API Detector (Flask, FastAPI, Django)
"""
import ast
import json
import re
from typing import List, Dict, Any, Optional
from .base import (
    BaseDetector,
    normalize_url_path,
    extract_docstring_summary,
    truncate,
    get_node_text,
    clean_string_literal
)

AUTH_DECORATORS = re.compile(r"(login_required|jwt_required|permission_classes|Depends\(.*user.*\)|Security\()", re.IGNORECASE)

DRF_VIEWSET_ACTIONS = {
    "list": ("GET", ""),
    "create": ("POST", ""),
    "retrieve": ("GET", "/{id}"),
    "update": ("PUT", "/{id}"),
    "partial_update": ("PATCH", "/{id}"),
    "destroy": ("DELETE", "/{id}"),
}


class PythonWebDetector(BaseDetector):
    """Detects Flask, FastAPI, and Django API endpoints."""

    def detect(self, tree, source_bytes: bytes, file_info: Dict[str, Any]) -> Dict[str, List[Dict[str, Any]]]:
        endpoints = []
        rel_path = file_info.get("path", "").replace("\\", "/")
        file_id = file_info.get("id", 0)

        source_text = source_bytes.decode("utf-8", errors="replace")
        root = tree.root_node if tree else None
        if not root:
            return {"endpoints": [], "consumers": []}

        # Check framework indicators
        has_fastapi = "FastAPI" in source_text or "APIRouter" in source_text
        has_flask = "Flask" in source_text or "Blueprint" in source_text or "@app.route" in source_text or "@bp.route" in source_text
        has_django = "urlpatterns" in source_text or "path(" in source_text or "re_path(" in source_text or "@api_view" in source_text

        # Detect Blueprint or APIRouter prefix in this file
        bp_prefix = ""
        bp_m = re.search(r"(?:Blueprint|APIRouter)\s*\([^)]*url_prefix\s*=\s*['\"]([^'\"]+)['\"]", source_text)
        if not bp_m:
            bp_m = re.search(r"APIRouter\s*\([^)]*prefix\s*=\s*['\"]([^'\"]+)['\"]", source_text)
        if bp_m:
            bp_prefix = bp_m.group(1).rstrip("/")

        # Also check router mounts from context (e.g. register_blueprint or include_router)
        ctx_prefix = self.context.get("python_prefixes", {}).get(file_id, "")
        if ctx_prefix:
            bp_prefix = (ctx_prefix.rstrip("/") + "/" + bp_prefix.lstrip("/")).rstrip("/")

        if has_fastapi or ("@app." in source_text and "FastAPI" in self.context.get("frameworks", [])):
            self._detect_fastapi_and_flask(root, source_bytes, source_text, file_id, rel_path, bp_prefix, "fastapi", endpoints)

        elif has_flask or "@app.route" in source_text or "@bp.route" in source_text:
            self._detect_fastapi_and_flask(root, source_bytes, source_text, file_id, rel_path, bp_prefix, "flask", endpoints)

        if has_django or "urls.py" in rel_path or "@api_view" in source_text:
            self._detect_django(root, source_bytes, source_text, file_id, rel_path, endpoints)

        return {"endpoints": endpoints, "consumers": []}

    def _detect_fastapi_and_flask(
        self,
        node,
        source_bytes: bytes,
        source_text: str,
        file_id: int,
        rel_path: str,
        prefix: str,
        framework: str,
        endpoints: List[Dict[str, Any]]
    ):
        """Walk AST to find decorated function definitions (@app.route, @app.get, etc.)."""
        for fn in self._find_nodes_of_type(node, ["function_definition", "decorated_definition"]):
            # Skip inner function_definition if parent is decorated_definition
            if fn.type == "function_definition" and fn.parent and fn.parent.type == "decorated_definition":
                continue

            fn_text = get_node_text(fn, source_bytes)
            line_no = fn.start_point[0] + 1
            end_line = fn.end_point[0] + 1

            # Extract decorators
            # In tree-sitter python, decorator nodes are children or preceding decorated_definition
            # Easiest & reliable is inspecting decorators in fn_text up to def keyword
            def_idx = fn_text.find("def ")
            if def_idx == -1:
                continue
            decorators_part = fn_text[:def_idx]
            if "@" not in decorators_part:
                continue

            # Check route decorators
            # e.g., @app.route('/path', methods=['GET', 'POST']), @router.get('/path'), @bp.route(...)
            route_m = re.search(
                r"@(?:app|bp|router|api)\.(route|get|post|put|patch|delete|api_view)\s*\(\s*['\"]([^'\"]*)['\"](?:\s*,\s*methods\s*=\s*\[([^\]]+)\])?",
                decorators_part, re.IGNORECASE
            )
            if not route_m:
                continue

            dec_verb = route_m.group(1).lower()
            raw_route = route_m.group(2)
            methods_str = route_m.group(3)

            # Determine methods
            methods = []
            if methods_str:
                methods = [m.strip().strip("'\"").upper() for m in methods_str.split(",")]
            elif dec_verb in ("get", "post", "put", "patch", "delete"):
                methods = [dec_verb.upper()]
            elif dec_verb == "route":
                methods = ["GET"]
            else:
                methods = ["GET"]

            # Full path
            combined = (prefix.rstrip("/") + "/" + raw_route.lstrip("/")).rstrip("/")
            if not combined:
                combined = "/"
            norm_path = normalize_url_path(combined)

            # Function name
            fn_name_m = re.search(r"def\s+([a-zA-Z0-9_]+)\s*\(", fn_text[def_idx:])
            handler_name = fn_name_m.group(1) if fn_name_m else None

            # Docstring / summary
            summary = None
            doc_m = re.search(r'"""(.*?)"""', fn_text[def_idx:], re.DOTALL)
            if doc_m:
                summary = extract_docstring_summary(doc_m.group(1))

            # Auth detection
            auth_required = "no"
            auth_evidence = None
            if AUTH_DECORATORS.search(decorators_part) or "Depends(" in fn_text:
                auth_m = AUTH_DECORATORS.search(decorators_part)
                if auth_m:
                    auth_required = "yes"
                    auth_evidence = f"decorator:{auth_m.group(1)}"
                elif "Depends(get_current_user" in fn_text or "Security(" in fn_text:
                    auth_required = "yes"
                    auth_evidence = "Depends(auth)"

            # Extract params
            params = []
            # 1. Path params: <int:id> or <id> or {id}
            for pm in re.finditer(r"<(?:\s*([a-zA-Z0-9_]+)\s*:)?\s*([a-zA-Z0-9_]+)\s*>", raw_route):
                dtype = pm.group(1) or "string"
                pname = pm.group(2)
                params.append({
                    "location": "path",
                    "name": pname,
                    "data_type": dtype,
                    "required": 1,
                    "evidence": "route_path",
                })
            for pm in re.finditer(r"\{([a-zA-Z0-9_]+)\}", raw_route):
                pname = pm.group(1)
                if not any(p["name"] == pname for p in params):
                    params.append({
                        "location": "path",
                        "name": pname,
                        "data_type": "string",
                        "required": 1,
                        "evidence": "route_path",
                    })

            # 2. Body / query parameters from function signature or request usage
            if framework == "fastapi":
                self._extract_fastapi_params(fn_text[def_idx:], params)
            else:
                self._extract_flask_params(fn_text[def_idx:], params)

            for meth in methods:
                endpoints.append({
                    "file_id": file_id,
                    "http_method": meth,
                    "path": truncate(combined, 500),
                    "normalized_path": truncate(norm_path, 500),
                    "framework": framework,
                    "handler_name": handler_name,
                    "start_line": line_no,
                    "end_line": end_line,
                    "auth_required": auth_required,
                    "auth_evidence": truncate(auth_evidence, 255),
                    "middleware_json": None,
                    "response_type": "json",
                    "summary": truncate(summary, 255),
                    "detection": "decorator",
                    "confidence": "high",
                    "params": params,
                })

    def _extract_fastapi_params(self, fn_header_text: str, params: List[Dict[str, Any]]):
        """Extract params from FastAPI type annotations and Pydantic models."""
        sig_m = re.search(r"def\s+[a-zA-Z0-9_]+\s*\((.*?)\)", fn_header_text, re.DOTALL)
        if not sig_m:
            return
        args_text = sig_m.group(1)
        path_param_names = {p["name"] for p in params if p["location"] == "path"}

        for arg in args_text.split(","):
            arg = arg.strip()
            if not arg or arg in ("self", "cls") or arg.startswith("*"):
                continue
            if ":" in arg:
                parts = arg.split(":")
                pname = parts[0].strip()
                type_part = parts[1].split("=")[0].strip()
                default_part = parts[1].split("=")[1].strip() if "=" in parts[1] else None

                if pname in path_param_names:
                    # update type
                    for p in params:
                        if p["name"] == pname:
                            p["data_type"] = type_part
                    continue

                if "Depends(" in type_part or (default_part and "Depends(" in default_part):
                    continue

                if type_part in ("int", "str", "float", "bool", "Optional[str]", "Optional[int]"):
                    params.append({
                        "location": "query",
                        "name": pname,
                        "data_type": type_part,
                        "required": 0 if default_part else 1,
                        "evidence": "signature",
                    })
                elif "Body(" in (default_part or "") or type_part.endswith("Model") or type_part.endswith("Schema") or type_part.endswith("In"):
                    # Check if Pydantic model fields are known in context
                    pydantic_fields = self.context.get("pydantic_classes", {}).get(type_part, [])
                    if pydantic_fields:
                        for f in pydantic_fields:
                            params.append({
                                "location": "body",
                                "name": f.get("name", pname),
                                "data_type": f.get("type", "any"),
                                "required": f.get("required", 0),
                                "evidence": f"Pydantic:{type_part}",
                            })
                    else:
                        params.append({
                            "location": "body",
                            "name": pname,
                            "data_type": type_part,
                            "required": 1,
                            "evidence": "Pydantic body",
                        })

    def _extract_flask_params(self, fn_body_text: str, params: List[Dict[str, Any]]):
        """Extract params from request.args, request.form, request.json in Flask."""
        seen = {(p["location"], p["name"]) for p in params}

        # request.args.get('x') or request.args['x']
        for m in re.finditer(r"request\.args(?:\.get\s*\(\s*['\"]([^'\"]+)['\"]|\[\s*['\"]([^'\"]+)['\"]\s*\])", fn_body_text):
            pname = m.group(1) or m.group(2)
            if ("query", pname) not in seen:
                seen.add(("query", pname))
                params.append({"location": "query", "name": pname, "data_type": "string", "required": 0, "evidence": "request.args"})

        # request.form.get('x') or request.form['x']
        for m in re.finditer(r"request\.form(?:\.get\s*\(\s*['\"]([^'\"]+)['\"]|\[\s*['\"]([^'\"]+)['\"]\s*\])", fn_body_text):
            pname = m.group(1) or m.group(2)
            if ("body", pname) not in seen:
                seen.add(("body", pname))
                params.append({"location": "body", "name": pname, "data_type": "string", "required": 0, "evidence": "request.form"})

        # request.json.get('x') or request.json['x'] or request.get_json()
        for m in re.finditer(r"request\.(?:json|get_json\(\))(?:\.get\s*\(\s*['\"]([^'\"]+)['\"]|\[\s*['\"]([^'\"]+)['\"]\s*\])", fn_body_text):
            pname = m.group(1) or m.group(2)
            if pname and ("body", pname) not in seen:
                seen.add(("body", pname))
                params.append({"location": "body", "name": pname, "data_type": "any", "required": 0, "evidence": "request.json"})

    def _detect_django(
        self,
        node,
        source_bytes: bytes,
        source_text: str,
        file_id: int,
        rel_path: str,
        endpoints: List[Dict[str, Any]]
    ):
        """Detect Django url patterns and DRF @api_view / ViewSets."""
        # Find urlpatterns list or calls to path/re_path/url
        path_matches = re.finditer(
            r"\b(path|re_path|url)\s*\(\s*['\"]([^'\"]*)['\"]\s*,\s*([^,)]+)",
            source_text
        )
        for pm in path_matches:
            call_type = pm.group(1)
            raw_pattern = pm.group(2)
            target_view = pm.group(3).strip()

            line_no = source_text[:pm.start()].count("\n") + 1

            # Check if this is an include: include('app.urls')
            if "include(" in target_view:
                continue

            full_path = "/" + raw_pattern.lstrip("/")
            norm_path = normalize_url_path(full_path)

            # Handler name
            handler_name = target_view.split("(")[0].strip()
            # If ClassBasedView.as_view()
            is_cbv = ".as_view(" in target_view

            # Auth check in target view or file
            auth_required = "no"
            auth_evidence = None
            if "login_required" in source_text or "IsAuthenticated" in source_text:
                auth_required = "yes"
                auth_evidence = "IsAuthenticated / login_required"

            # Path params
            params = []
            for conv in re.finditer(r"<(?:\s*([a-zA-Z0-9_]+)\s*:)?\s*([a-zA-Z0-9_]+)\s*>", raw_pattern):
                dtype = conv.group(1) or "string"
                pname = conv.group(2)
                params.append({
                    "location": "path",
                    "name": pname,
                    "data_type": dtype,
                    "required": 1,
                    "evidence": "django_converter",
                })

            methods = ["GET", "POST"] if is_cbv else ["GET"]
            for meth in methods:
                endpoints.append({
                    "file_id": file_id,
                    "http_method": meth,
                    "path": truncate(full_path, 500),
                    "normalized_path": truncate(norm_path, 500),
                    "framework": "django",
                    "handler_name": handler_name,
                    "start_line": line_no,
                    "end_line": line_no + 1,
                    "auth_required": auth_required,
                    "auth_evidence": truncate(auth_evidence, 255),
                    "middleware_json": None,
                    "response_type": "json" if "api" in full_path or "@api_view" in source_text else "html",
                    "summary": None,
                    "detection": "route_definition",
                    "confidence": "high",
                    "params": params,
                })

    def _find_nodes_of_type(self, node, types: List[str]) -> list:
        results = []
        if not node:
            return results
        if node.type in types:
            results.append(node)
        for child in node.children:
            results.extend(self._find_nodes_of_type(child, types))
        return results
