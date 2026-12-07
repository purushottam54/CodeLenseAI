"""
CodeLens AI — JavaScript/TypeScript API Detector (Express, Fastify, NestJS)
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

AUTH_REGEX = re.compile(r"(auth|protect|jwt|passport|session|guard|verify|isLoggedIn|requireUser)", re.IGNORECASE)
HTTP_METHODS = {"get", "post", "put", "patch", "delete", "all", "head", "options"}


class JsExpressNestDetector(BaseDetector):
    """Detects Express, Fastify, and NestJS endpoints and extracts parameters and auth."""

    def detect(self, tree, source_bytes: bytes, file_info: Dict[str, Any]) -> Dict[str, List[Dict[str, Any]]]:
        endpoints = []
        rel_path = file_info.get("path", "").replace("\\", "/")
        file_id = file_info.get("id", 0)

        source_text = source_bytes.decode("utf-8", errors="replace")
        root = tree.root_node if tree else None
        if not root:
            return {"endpoints": [], "consumers": []}

        # Check if NestJS (look for @Controller)
        if "@Controller" in source_text or "@controller" in source_text:
            self._detect_nestjs(root, source_bytes, source_text, file_id, rel_path, endpoints)
            if endpoints:
                return {"endpoints": endpoints, "consumers": []}

        # Express / Fastify
        # Check router mounts from context if this file was mounted with a prefix:
        mounted_prefixes = self.context.get("router_mounts", {}).get(file_id, [""])
        if not mounted_prefixes:
            mounted_prefixes = [""]

        for base_prefix in mounted_prefixes:
            self._detect_express(root, source_bytes, source_text, file_id, rel_path, base_prefix, endpoints)

        return {"endpoints": endpoints, "consumers": []}

    def _detect_nestjs(
        self,
        node,
        source_bytes: bytes,
        source_text: str,
        file_id: int,
        rel_path: str,
        endpoints: List[Dict[str, Any]]
    ):
        """Walk AST to detect NestJS @Controller class and decorated methods."""
        candidates = self._find_nodes_of_type(node, ["export_statement", "class_declaration"])
        for cand in candidates:
            cand_text = get_node_text(cand, source_bytes)
            # Find @Controller('prefix')
            ctrl_match = re.search(r"@Controller\s*\(\s*(?:['\"]([^'\"]*)['\"])?\s*\)", cand_text)
            if not ctrl_match:
                continue

            ctrl_prefix = ctrl_match.group(1) or ""
            class_auth = "no"
            class_evidence = None
            if "@UseGuards" in cand_text:
                guard_m = re.search(r"@UseGuards\s*\(\s*([^)]+)\)", cand_text)
                class_auth = "yes"
                class_evidence = f"guard:{guard_m.group(1).strip()}" if guard_m else "UseGuards"

            class_decl = cand if cand.type == "class_declaration" else None
            if not class_decl:
                for c in cand.children:
                    if c.type == "class_declaration":
                        class_decl = c
                        break
            if not class_decl:
                continue

            class_body = None
            for c in class_decl.children:
                if c.type == "class_body":
                    class_body = c
                    break
            if not class_body:
                continue

            curr_decs = []
            for child in class_body.children:
                if child.type == "decorator":
                    curr_decs.append(get_node_text(child, source_bytes))
                    continue
                if child.type != "method_definition":
                    continue

                m_node = child
                m_text = "\n".join(curr_decs) + "\n" + get_node_text(m_node, source_bytes)
                curr_decs = []
                line_no = m_node.start_point[0] + 1
                end_line = m_node.end_point[0] + 1

                # Check HTTP decorators @Get, @Post, @Put, @Patch, @Delete, @All
                dec_match = re.search(r"@(Get|Post|Put|Patch|Delete|All)\s*\(\s*(?:['\"]([^'\"]*)['\"])?\s*\)", m_text)
                if not dec_match:
                    continue

                http_verb = dec_match.group(1).upper()
                if http_verb == "ALL":
                    http_verb = "ANY"
                sub_path = dec_match.group(2) or ""

                path_parts = [p.strip("/") for p in [ctrl_prefix, sub_path] if p and p.strip("/")]
                full_path = "/" + "/".join(path_parts) if path_parts else "/"
                norm_path = normalize_url_path(full_path)

                # Auth
                auth_req = class_auth
                auth_ev = class_evidence
                if "@UseGuards" in m_text:
                    guard_m = re.search(r"@UseGuards\s*\(\s*([^)]+)\)", m_text)
                    auth_req = "yes"
                    auth_ev = f"guard:{guard_m.group(1).strip()}" if guard_m else "UseGuards"

                # Summary from @ApiOperation or docstring
                summary = None
                api_op = re.search(r"@ApiOperation\s*\(\s*\{[^}]*summary\s*:\s*['\"]([^'\"]+)['\"]", m_text)
                if api_op:
                    summary = api_op.group(1)

                # Method name
                name_match = re.search(r"\b([a-zA-Z0-9_]+)\s*\(", m_text.split("@")[-1])
                handler_name = name_match.group(1) if name_match else None

                # Extract parameters
                params = []
                # Path params from URL
                for p_match in re.finditer(r"\{([a-zA-Z0-9_]+)\}", norm_path):
                    params.append({
                        "location": "path",
                        "name": p_match.group(1),
                        "data_type": "string",
                        "required": 1,
                        "evidence": "route_path",
                    })

                # Parameters from decorators: @Param('x'), @Query('x'), @Body(), @Headers('x')
                for p_dec in re.finditer(r"@(Param|Query|Body|Headers)\s*\(\s*(?:['\"]([^'\"]*)['\"])?\s*\)\s*([a-zA-Z0-9_]+)?(?:\s*:\s*([a-zA-Z0-9_<>]+))?", m_text):
                    loc_name = p_dec.group(1).lower()
                    loc_map = {"param": "path", "query": "query", "body": "body", "headers": "header"}
                    loc = loc_map.get(loc_name, "query")
                    name = p_dec.group(2) or p_dec.group(3) or "body"
                    data_t = p_dec.group(4) or "any"
                    if loc == "path" and any(p["name"] == name for p in params):
                        continue
                    params.append({
                        "location": loc,
                        "name": name,
                        "data_type": data_t,
                        "required": 1 if loc in ("path", "body") else 0,
                        "evidence": f"@{p_dec.group(1)}",
                    })

                endpoints.append({
                    "file_id": file_id,
                    "http_method": http_verb,
                    "path": truncate(full_path, 500),
                    "normalized_path": truncate(norm_path, 500),
                    "framework": "nestjs",
                    "handler_name": handler_name,
                    "start_line": line_no,
                    "end_line": end_line,
                    "auth_required": auth_req,
                    "auth_evidence": truncate(auth_ev, 255),
                    "middleware_json": None,
                    "response_type": "json",
                    "summary": truncate(summary, 255),
                    "detection": "decorator",
                    "confidence": "high",
                    "params": params,
                })

    def _detect_express(
        self,
        node,
        source_bytes: bytes,
        source_text: str,
        file_id: int,
        rel_path: str,
        base_prefix: str,
        endpoints: List[Dict[str, Any]]
    ):
        """Walk AST to detect Express/Fastify routes."""
        # Find call expressions
        calls = self._find_nodes_of_type(node, ["call_expression"])
        for call in calls:
            call_text = get_node_text(call, source_bytes)

            # Match router.get('/path', ...), app.post('/path', ...), server.put(...)
            m = re.match(
                r"^(?:app|router|server|[a-zA-Z0-9_]+Router|[a-zA-Z0-9_]+Routes)\.(get|post|put|patch|delete|all|options|head)\s*\(",
                call_text
            )
            if not m:
                continue

            verb = m.group(1).lower()
            http_method = "ANY" if verb == "all" else verb.upper()
            line_no = call.start_point[0] + 1
            end_line = call.end_point[0] + 1

            # Extract arguments from call node
            args_node = None
            for child in call.children:
                if child.type == "arguments":
                    args_node = child
                    break

            if not args_node or len(args_node.children) < 2:
                continue

            args = [c for c in args_node.children if c.type not in ("(", ")", ",")]
            if not args:
                continue

            # First arg is route path
            first_arg = args[0]
            raw_path_text = get_node_text(first_arg, source_bytes)
            route_subpath = clean_string_literal(raw_path_text)
            if not route_subpath.startswith("/"):
                # could be non-string or variable
                if not raw_path_text.startswith("'") and not raw_path_text.startswith('"'):
                    continue

            # Prepend base prefix
            full_path = (base_prefix.rstrip("/") + "/" + route_subpath.lstrip("/")).rstrip("/")
            if not full_path:
                full_path = "/"
            norm_path = normalize_url_path(full_path)

            # Handler arguments: args[1:]
            handler_args = args[1:]
            middlewares = []
            handler_name = None
            auth_required = "no"
            auth_evidence = None

            for idx, arg in enumerate(handler_args):
                arg_text = get_node_text(arg, source_bytes).strip()
                is_last = (idx == len(handler_args) - 1)

                if is_last and (arg.type in ("function_expression", "arrow_function") or not is_last):
                    handler_name = "handler"
                    # If it's a named function:
                    fn_name_m = re.search(r"function\s+([a-zA-Z0-9_]+)", arg_text)
                    if fn_name_m:
                        handler_name = fn_name_m.group(1)
                elif is_last and arg.type == "identifier":
                    handler_name = arg_text
                else:
                    # Middleware
                    mid_name = arg_text.split("(")[0].strip()
                    middlewares.append(mid_name)
                    if AUTH_REGEX.search(mid_name):
                        auth_required = "yes"
                        auth_evidence = f"middleware:{mid_name} L{arg.start_point[0] + 1}"

            # Check req usage in handler body for parameters
            params = []
            # 1. Path parameters from path itself
            for p_m in re.finditer(r":([a-zA-Z0-9_]+)", route_subpath):
                params.append({
                    "location": "path",
                    "name": p_m.group(1),
                    "data_type": "string",
                    "required": 1,
                    "evidence": "route_param",
                })

            # 2. Parameters inside handler body
            handler_body_text = call_text
            self._extract_express_params(handler_body_text, params)

            endpoints.append({
                "file_id": file_id,
                "http_method": http_method,
                "path": truncate(full_path, 500),
                "normalized_path": truncate(norm_path, 500),
                "framework": "express",
                "handler_name": handler_name,
                "start_line": line_no,
                "end_line": end_line,
                "auth_required": auth_required,
                "auth_evidence": truncate(auth_evidence, 255),
                "middleware_json": json.dumps(middlewares) if middlewares else None,
                "response_type": "json" if "res.json" in call_text or "res.send" in call_text else "unknown",
                "summary": None,
                "detection": "route_definition",
                "confidence": "high",
                "params": params,
            })

    def _extract_express_params(self, body_text: str, params: List[Dict[str, Any]]):
        """Extract params from req.query.x, req.body.x, destructuring, and express-validator."""
        seen = {(p["location"], p["name"]) for p in params}

        # req.query.x or req.query['x']
        for m in re.finditer(r"req\.query(?:\.([a-zA-Z0-9_]+)|\[\s*['\"]([^'\"]+)['\"]\s*\])", body_text):
            name = m.group(1) or m.group(2)
            if ("query", name) not in seen:
                seen.add(("query", name))
                params.append({"location": "query", "name": name, "data_type": "string", "required": 0, "evidence": "req.query"})

        # const { a, b } = req.query
        for m in re.finditer(r"const\s*\{([^}]+)\}\s*=\s*req\.query", body_text):
            for part in m.group(1).split(","):
                pname = part.strip().split(":")[0].strip()
                if pname and ("query", pname) not in seen:
                    seen.add(("query", pname))
                    params.append({"location": "query", "name": pname, "data_type": "string", "required": 0, "evidence": "req.query destructure"})

        # req.body.x or req.body['x']
        for m in re.finditer(r"req\.body(?:\.([a-zA-Z0-9_]+)|\[\s*['\"]([^'\"]+)['\"]\s*\])", body_text):
            name = m.group(1) or m.group(2)
            if ("body", name) not in seen:
                seen.add(("body", name))
                params.append({"location": "body", "name": name, "data_type": "any", "required": 0, "evidence": "req.body"})

        # const { a, b } = req.body
        for m in re.finditer(r"const\s*\{([^}]+)\}\s*=\s*req\.body", body_text):
            for part in m.group(1).split(","):
                pname = part.strip().split(":")[0].strip()
                if pname and ("body", pname) not in seen:
                    seen.add(("body", pname))
                    params.append({"location": "body", "name": pname, "data_type": "any", "required": 0, "evidence": "req.body destructure"})

        # req.headers['x']
        for m in re.finditer(r"req\.headers\[\s*['\"]([^'\"]+)['\"]\s*\]", body_text):
            name = m.group(1)
            if ("header", name) not in seen:
                seen.add(("header", name))
                params.append({"location": "header", "name": name, "data_type": "string", "required": 0, "evidence": "req.headers"})

        # express-validator: body('title').notEmpty()
        for m in re.finditer(r"\b(body|query|param)\s*\(\s*['\"]([^'\"]+)['\"]\s*\)(.*?)(?:,|$)", body_text):
            loc = m.group(1)
            name = m.group(2)
            rest = m.group(3)
            is_req = 1 if "notEmpty" in rest or "isLength" in rest else 0
            if (loc, name) not in seen:
                seen.add((loc, name))
                params.append({"location": loc, "name": name, "data_type": "string", "required": is_req, "evidence": "validator"})

    def _find_nodes_of_type(self, node, types: List[str]) -> list:
        results = []
        if not node:
            return results
        if node.type in types:
            results.append(node)
        for child in node.children:
            results.extend(self._find_nodes_of_type(child, types))
        return results
