"""
CodeLens AI — OpenAPI 3.0 Specification Builder
"""
import json
from typing import List, Dict, Any, Optional


def build_openapi_spec(project_name: str, endpoints: List[Dict[str, Any]]) -> Dict[str, Any]:
    """
    Construct a compliant OpenAPI 3.0.3 dictionary from discovered endpoints.
    """
    spec = {
        "openapi": "3.0.3",
        "info": {
            "title": f"{project_name} API",
            "version": "1.0.0",
            "description": f"Automatically discovered API specification for {project_name} by CodeLens AI.",
        },
        "servers": [
            {"url": "/", "description": "Default server"}
        ],
        "paths": {},
        "components": {
            "securitySchemes": {
                "ApiKeyAuth": {
                    "type": "apiKey",
                    "in": "header",
                    "name": "Authorization"
                }
            }
        }
    }

    has_auth_endpoints = False

    for ep in endpoints:
        raw_path = ep.get("normalized_path") or ep.get("path") or "/"
        # Ensure path parameters are formatted as {param}
        norm_path = raw_path

        if norm_path not in spec["paths"]:
            spec["paths"][norm_path] = {}

        method_str = ep.get("http_method", "GET").lower()
        methods = ["get", "post", "put", "patch", "delete"] if method_str == "any" else [method_str]

        # Tag from first path segment
        segments = [s for s in norm_path.strip("/").split("/") if s]
        tag = segments[0] if segments else "root"
        # If segment is param, use general tag
        if tag.startswith("{") and tag.endswith("}"):
            tag = "default"

        # Parameters
        parameters = []
        body_params = []
        file_params = []

        for p in ep.get("params", []):
            loc = p.get("location", "query")
            p_name = p.get("name", "param")
            data_t = p.get("data_type") or "string"
            is_req = bool(p.get("required", 0))

            if loc in ("path", "query", "header", "cookie"):
                schema_type = "string"
                if data_t in ("int", "integer"):
                    schema_type = "integer"
                elif data_t in ("bool", "boolean"):
                    schema_type = "boolean"
                elif data_t in ("float", "number"):
                    schema_type = "number"

                parameters.append({
                    "name": p_name,
                    "in": loc,
                    "required": True if loc == "path" else is_req,
                    "schema": {
                        "type": schema_type
                    },
                    "description": p.get("evidence") or ""
                })
            elif loc == "body":
                body_params.append(p)
            elif loc == "file":
                file_params.append(p)

        summary = ep.get("summary") or f"{ep.get('http_method', 'GET')} {norm_path}"
        resp_type = ep.get("response_type", "unknown")
        resp_desc = f"{resp_type.upper()} response" if resp_type != "unknown" else "Successful response"

        for m in methods:
            operation = {
                "tags": [tag],
                "summary": summary,
                "description": f"Handler: {ep.get('handler_name') or 'unknown'} ({ep.get('framework', 'generic')})",
                "responses": {
                    "200": {
                        "description": resp_desc
                    }
                }
            }

            if parameters:
                operation["parameters"] = parameters

            # Request Body
            if file_params:
                file_props = {}
                for fp in file_params:
                    file_props[fp["name"]] = {"type": "string", "format": "binary"}
                operation["requestBody"] = {
                    "required": True,
                    "content": {
                        "multipart/form-data": {
                            "schema": {
                                "type": "object",
                                "properties": file_props
                            }
                        }
                    }
                }
            elif body_params:
                body_props = {}
                req_fields = []
                for bp in body_params:
                    b_name = bp["name"]
                    body_props[b_name] = {"type": "string"}
                    if bp.get("required"):
                        req_fields.append(b_name)
                schema_obj = {"type": "object", "properties": body_props}
                if req_fields:
                    schema_obj["required"] = req_fields

                operation["requestBody"] = {
                    "required": bool(req_fields),
                    "content": {
                        "application/json": {
                            "schema": schema_obj
                        }
                    }
                }

            # Security
            if ep.get("auth_required") == "yes":
                operation["security"] = [{"ApiKeyAuth": []}]
                has_auth_endpoints = True

            spec["paths"][norm_path][m] = operation

    if not has_auth_endpoints:
        spec["components"].pop("securitySchemes", None)

    return spec
