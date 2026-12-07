"""
CodeLens AI — Laravel & Slim API Route Detector
"""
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

LARAVEL_RESOURCE_MAP = {
    "index": ("GET", "", "index"),
    "store": ("POST", "", "store"),
    "show": ("GET", "/{id}", "show"),
    "update": ("PUT", "/{id}", "update"),
    "destroy": ("DELETE", "/{id}", "destroy"),
}

LARAVEL_WEB_RESOURCE_EXTRAS = {
    "create": ("GET", "/create", "create"),
    "edit": ("GET", "/{id}/edit", "edit"),
}


class PhpLaravelSlimDetector(BaseDetector):
    """Detects Laravel and Slim route definitions and associates parameters and auth."""

    def detect(self, tree, source_bytes: bytes, file_info: Dict[str, Any]) -> Dict[str, List[Dict[str, Any]]]:
        endpoints = []
        rel_path = file_info.get("path", "").replace("\\", "/")
        file_id = file_info.get("id", 0)

        # Quick pre-filter: must contain Route:: or $app-> or $router->
        source_text = source_bytes.decode("utf-8", errors="replace")
        has_laravel = "Route::" in source_text
        has_slim = ("$app->" in source_text or "$router->" in source_text) and ("get(" in source_text or "post(" in source_text or "group(" in source_text)

        if not (has_laravel or has_slim):
            return {"endpoints": [], "consumers": []}

        root = tree.root_node if tree else None
        if not root:
            return {"endpoints": [], "consumers": []}

        # Context helpers
        symbols = self.context.get("symbols", {})  # (file_id, name) or qualified_name -> sym_id
        form_requests = self.context.get("form_requests", {})  # class_name -> list of rules

        if has_laravel:
            self._parse_laravel_routes(
                root, source_bytes, source_text, file_id, rel_path,
                prefix_stack=[""], middleware_stack=[], endpoints=endpoints,
                form_requests=form_requests
            )

        if has_slim:
            self._parse_slim_routes(
                root, source_bytes, source_text, file_id, rel_path,
                prefix_stack=[""], middleware_stack=[], endpoints=endpoints
            )

        return {"endpoints": endpoints, "consumers": []}

    def _parse_laravel_routes(
        self,
        node,
        source_bytes: bytes,
        source_text: str,
        file_id: int,
        rel_path: str,
        prefix_stack: List[str],
        middleware_stack: List[str],
        endpoints: List[Dict[str, Any]],
        form_requests: Dict[str, Any]
    ):
        """Walk AST and detect Laravel route definitions, maintaining prefix and middleware context."""
        node_type = node.type

        # Look for scoped call expressions or member call expressions
        # e.g., Route::get('/users', ...), Route::prefix('api')->middleware('auth')->group(...)
        if node_type in ("scoped_call_expression", "member_call_expression"):
            call_text = get_node_text(node, source_bytes)
            # Route group patterns
            if "Route::group" in call_text or "->group" in call_text:
                new_prefixes = list(prefix_stack)
                new_middlewares = list(middleware_stack)

                # Check prefix
                pref_match = re.search(r"(?:Route::|->)prefix\s*\(\s*['\"]([^'\"]+)['\"]\s*\)", call_text)
                if pref_match:
                    new_prefixes.append(pref_match.group(1).strip("/"))

                # Check middleware
                mid_match = re.search(r"(?:Route::|->)middleware\s*\(\s*(['\"][^'\"]+['\"]|\[[^\]]+\])\s*\)", call_text)
                if mid_match:
                    raw_mid = mid_match.group(1)
                    extracted = re.findall(r"['\"]([^'\"]+)['\"]", raw_mid)
                    new_middlewares.extend(extracted)

                # Route::group(['prefix' => 'api', 'middleware' => '...'], ...)
                if "Route::group" in call_text:
                    array_pref = re.search(r"['\"]prefix['\"]\s*=>\s*['\"]([^'\"]+)['\"]", call_text)
                    if array_pref:
                        new_prefixes.append(array_pref.group(1).strip("/"))
                    array_mid = re.search(r"['\"]middleware['\"]\s*=>\s*(['\"][^'\"]+['\"]|\[[^\]]+\])", call_text)
                    if array_mid:
                        extracted = re.findall(r"['\"]([^'\"]+)['\"]", array_mid.group(1))
                        new_middlewares.extend(extracted)

                # Traverse children with updated stacks
                for child in node.children:
                    self._parse_laravel_routes(
                        child, source_bytes, source_text, file_id, rel_path,
                        new_prefixes, new_middlewares, endpoints, form_requests
                    )
                return

            # Check Route::get/post/put/patch/delete/any/match/resource/apiResource
            m = re.match(r"^Route::(get|post|put|patch|delete|any|match|resource|apiResource)\b", call_text)
            if m:
                action = m.group(1)
                line_no = node.start_point[0] + 1
                end_line = node.end_point[0] + 1

                # Extract arguments
                # Path is usually argument 1
                path_match = re.search(r"Route::[a-zA-Z]+\s*\(\s*['\"]([^'\"]*)['\"]", call_text)
                route_subpath = path_match.group(1) if path_match else ""

                # Construct full route path
                path_parts = [p for p in prefix_stack if p]
                if route_subpath:
                    path_parts.append(route_subpath.strip("/"))
                full_path = "/" + "/".join(path_parts) if path_parts else "/"
                norm_path = normalize_url_path(full_path)

                # Extract chained middleware if any on this call: ->middleware('...')
                local_middlewares = list(middleware_stack)
                mid_chain = re.search(r"->middleware\s*\(\s*(['\"][^'\"]+['\"]|\[[^\]]+\])\s*\)", call_text)
                if mid_chain:
                    extracted = re.findall(r"['\"]([^'\"]+)['\"]", mid_chain.group(1))
                    local_middlewares.extend(extracted)

                # Determine auth
                auth_required = "no"
                auth_evidence = None
                for mid in local_middlewares:
                    if any(k in mid.lower() for k in ["auth", "sanctum", "jwt", "passport"]):
                        auth_required = "yes"
                        auth_evidence = f"middleware:{mid}"
                        break

                # Extract handler name
                handler_name = None
                handler_match = re.search(r"\[\s*([a-zA-Z0-9_]+)::class\s*,\s*['\"]([a-zA-Z0-9_]+)['\"]\s*\]", call_text)
                if handler_match:
                    handler_name = f"{handler_match.group(1)}@{handler_match.group(2)}"
                else:
                    str_match = re.search(r"['\"]([a-zA-Z0-9_]+Controller)@([a-zA-Z0-9_]+)['\"]", call_text)
                    if str_match:
                        handler_name = f"{str_match.group(1)}@{str_match.group(2)}"
                    elif "function" in call_text:
                        handler_name = "Closure"

                # Extract path params
                params = []
                for p_match in re.finditer(r"\{([a-zA-Z0-9_]+)\??\}", full_path):
                    params.append({
                        "location": "path",
                        "name": p_match.group(1),
                        "data_type": "string",
                        "required": 1,
                        "evidence": "route_path",
                    })

                # Check form request rules if controller method known
                if handler_name and "@" in handler_name:
                    ctrl_name = handler_name.split("@")[0]
                    # check rules for this controller or matching FormRequest
                    req_rules = form_requests.get(ctrl_name, [])
                    for r in req_rules:
                        params.append(r)

                if action in ("resource", "apiResource"):
                    res_map = dict(LARAVEL_RESOURCE_MAP)
                    if action == "resource":
                        res_map.update(LARAVEL_WEB_RESOURCE_EXTRAS)

                    for action_name, (meth, path_suffix, action_handler) in res_map.items():
                        res_full_path = full_path.rstrip("/") + path_suffix
                        if not res_full_path:
                            res_full_path = "/"
                        res_norm_path = normalize_url_path(res_full_path)

                        res_params = list(params)
                        if "{id}" in res_full_path and not any(p["name"] == "id" for p in res_params):
                            res_params.append({
                                "location": "path",
                                "name": "id",
                                "data_type": "string",
                                "required": 1,
                                "evidence": "resource_param",
                            })

                        endpoints.append({
                            "file_id": file_id,
                            "http_method": meth,
                            "path": truncate(res_full_path, 500),
                            "normalized_path": truncate(res_norm_path, 500),
                            "framework": "laravel",
                            "handler_name": f"{handler_name.split('@')[0]}@{action_handler}" if handler_name else action_name,
                            "start_line": line_no,
                            "end_line": end_line,
                            "auth_required": auth_required,
                            "auth_evidence": truncate(auth_evidence, 255),
                            "middleware_json": json.dumps(local_middlewares) if local_middlewares else None,
                            "response_type": "json" if "api" in full_path or action == "apiResource" else "html",
                            "summary": f"{action_name.capitalize()} resource",
                            "detection": "route_definition",
                            "confidence": "high",
                            "params": res_params,
                        })
                    return

                # Normal methods
                methods_to_add = []
                if action == "match":
                    match_arr = re.search(r"Route::match\s*\(\s*\[([^\]]+)\]", call_text)
                    if match_arr:
                        methods_to_add = [m.strip().strip("'\"").upper() for m in match_arr.group(1).split(",")]
                    else:
                        methods_to_add = ["GET"]
                elif action == "any":
                    methods_to_add = ["ANY"]
                else:
                    methods_to_add = [action.upper()]

                for meth in methods_to_add:
                    endpoints.append({
                        "file_id": file_id,
                        "http_method": meth,
                        "path": truncate(full_path, 500),
                        "normalized_path": truncate(norm_path, 500),
                        "framework": "laravel",
                        "handler_name": handler_name,
                        "start_line": line_no,
                        "end_line": end_line,
                        "auth_required": auth_required,
                        "auth_evidence": truncate(auth_evidence, 255),
                        "middleware_json": json.dumps(local_middlewares) if local_middlewares else None,
                        "response_type": "json" if "api" in full_path or "api." in rel_path else "unknown",
                        "summary": None,
                        "detection": "route_definition",
                        "confidence": "high",
                        "params": params,
                    })
                return

        for child in node.children:
            self._parse_laravel_routes(
                child, source_bytes, source_text, file_id, rel_path,
                prefix_stack, middleware_stack, endpoints, form_requests
            )

    def _parse_slim_routes(
        self,
        node,
        source_bytes: bytes,
        source_text: str,
        file_id: int,
        rel_path: str,
        prefix_stack: List[str],
        middleware_stack: List[str],
        endpoints: List[Dict[str, Any]]
    ):
        """Walk AST for Slim route definitions."""
        node_type = node.type

        if node_type == "member_call_expression":
            call_text = get_node_text(node, source_bytes)
            # $app->group('/prefix', ...)
            if "->group(" in call_text:
                pref_match = re.search(r"->group\s*\(\s*['\"]([^'\"]+)['\"]", call_text)
                new_prefixes = list(prefix_stack)
                if pref_match:
                    new_prefixes.append(pref_match.group(1).strip("/"))
                for child in node.children:
                    self._parse_slim_routes(child, source_bytes, source_text, file_id, rel_path, new_prefixes, middleware_stack, endpoints)
                return

            m = re.match(r"^\$(?:app|router)->(get|post|put|patch|delete|map)\s*\(\s*['\"]([^'\"]*)['\"]", call_text)
            if m:
                action = m.group(1)
                route_subpath = m.group(2)
                line_no = node.start_point[0] + 1
                end_line = node.end_point[0] + 1

                path_parts = [p for p in prefix_stack if p]
                if route_subpath:
                    path_parts.append(route_subpath.strip("/"))
                full_path = "/" + "/".join(path_parts) if path_parts else "/"
                norm_path = normalize_url_path(full_path)

                # Check chained ->add(new AuthMiddleware())
                local_middlewares = list(middleware_stack)
                adds = re.findall(r"->add\s*\(\s*([^)]+)\)", call_text)
                for a in adds:
                    local_middlewares.append(a.strip())

                auth_required = "no"
                auth_evidence = None
                for mid in local_middlewares:
                    if any(k in mid.lower() for k in ["auth", "jwt", "session", "guard"]):
                        auth_required = "yes"
                        auth_evidence = f"middleware:{mid}"
                        break

                params = []
                for p_match in re.finditer(r"\{([a-zA-Z0-9_]+)\}", full_path):
                    params.append({
                        "location": "path",
                        "name": p_match.group(1),
                        "data_type": "string",
                        "required": 1,
                        "evidence": "route_param",
                    })

                meth = action.upper() if action != "map" else "ANY"
                endpoints.append({
                    "file_id": file_id,
                    "http_method": meth,
                    "path": truncate(full_path, 500),
                    "normalized_path": truncate(norm_path, 500),
                    "framework": "slim",
                    "handler_name": "Closure",
                    "start_line": line_no,
                    "end_line": end_line,
                    "auth_required": auth_required,
                    "auth_evidence": truncate(auth_evidence, 255),
                    "middleware_json": json.dumps(local_middlewares) if local_middlewares else None,
                    "response_type": "json" if "json" in call_text.lower() else "unknown",
                    "summary": None,
                    "detection": "route_definition",
                    "confidence": "high",
                    "params": params,
                })
                return

        for child in node.children:
            self._parse_slim_routes(
                child, source_bytes, source_text, file_id, rel_path,
                prefix_stack, middleware_stack, endpoints
            )
