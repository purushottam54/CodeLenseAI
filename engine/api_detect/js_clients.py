"""
CodeLens AI — Frontend API Consumer Detector (fetch, axios, XHR, jQuery)
"""
import re
from typing import List, Dict, Any, Optional, Tuple
from .base import (
    BaseDetector,
    truncate,
    get_node_text,
    clean_string_literal
)


class JsClientsDetector(BaseDetector):
    """Detects HTTP consumer calls across JS, TS, HTML, and PHP files."""

    def detect(self, tree, source_bytes: bytes, file_info: Dict[str, Any]) -> Dict[str, List[Dict[str, Any]]]:
        consumers = []
        rel_path = file_info.get("path", "").replace("\\", "/")
        file_id = file_info.get("id", 0)
        ext = rel_path.rsplit(".", 1)[-1].lower() if "." in rel_path else ""

        source_text = source_bytes.decode("utf-8", errors="replace")

        # For .html and .php, extract <script> blocks and parse each
        if ext in ("html", "htm", "php", "phtml", "vue"):
            script_blocks = self._extract_script_blocks(source_text)
            for offset_line, block_text in script_blocks:
                self._scan_script_text(block_text, file_id, offset_line, consumers)
        else:
            self._scan_script_text(source_text, file_id, 1, consumers)

        return {"endpoints": [], "consumers": consumers}

    def _extract_script_blocks(self, text: str) -> List[Tuple[int, str]]:
        """Find all <script>...</script> blocks with line offset."""
        blocks = []
        pattern = re.compile(r"<script(?:\s+[^>]*)?>(.*?)</script>", re.DOTALL | re.IGNORECASE)
        for m in pattern.finditer(text):
            start_pos = m.start(1)
            offset_line = text[:start_pos].count("\n") + 1
            blocks.append((offset_line, m.group(1)))
        return blocks

    def _scan_script_text(self, text: str, file_id: int, base_line: int, consumers: List[Dict[str, Any]]):
        """Scan JavaScript code using AST / regex for HTTP client calls."""
        lines = text.split("\n")

        # 1. fetch('url', { method: 'POST' })
        for m in re.finditer(r"\bfetch\s*\(\s*([^,\)]+)(?:,\s*(\{.*?\})\s*)?\)", text, re.DOTALL):
            raw_arg = m.group(1).strip()
            opts = m.group(2) or ""
            line_no = base_line + text[:m.start()].count("\n")

            url = self._extract_url_expression(raw_arg)
            method = "GET"
            if opts:
                method_m = re.search(r"method\s*:\s*['\"]([a-zA-Z]+)['\"]", opts, re.IGNORECASE)
                if method_m:
                    method = method_m.group(1).upper()

            consumers.append({
                "file_id": file_id,
                "line": line_no,
                "client_type": "fetch",
                "http_method": method,
                "raw_url": truncate(url, 500),
                "match_status": "unmatched",
            })

        # 2. axios.get/post/put/patch/delete('url', ...)
        for m in re.finditer(r"\baxios\.(get|post|put|patch|delete)\s*\(\s*([^,\)]+)", text, re.IGNORECASE):
            verb = m.group(1).upper()
            raw_arg = m.group(2).strip()
            line_no = base_line + text[:m.start()].count("\n")
            url = self._extract_url_expression(raw_arg)

            consumers.append({
                "file_id": file_id,
                "line": line_no,
                "client_type": "axios",
                "http_method": verb,
                "raw_url": truncate(url, 500),
                "match_status": "unmatched",
            })

        # 3. axios({ url: '...', method: 'POST' }) or axios(url, { method: '...' })
        for m in re.finditer(r"\baxios\s*\(\s*\{([^}]+)\}\s*\)", text, re.DOTALL):
            body = m.group(1)
            line_no = base_line + text[:m.start()].count("\n")

            url_m = re.search(r"url\s*:\s*([^,\n]+)", body)
            if not url_m:
                continue
            url = self._extract_url_expression(url_m.group(1).strip())
            meth_m = re.search(r"method\s*:\s*['\"]([a-zA-Z]+)['\"]", body, re.IGNORECASE)
            method = meth_m.group(1).upper() if meth_m else "GET"

            consumers.append({
                "file_id": file_id,
                "line": line_no,
                "client_type": "axios",
                "http_method": method,
                "raw_url": truncate(url, 500),
                "match_status": "unmatched",
            })

        # 4. jQuery $.get, $.post, $.getJSON
        for m in re.finditer(r"\$(?:\.|\s*\(\s*['\"]document['\"]\s*\)\s*\.)(get|post|getJSON)\s*\(\s*([^,\)]+)", text):
            action = m.group(1)
            raw_arg = m.group(2).strip()
            line_no = base_line + text[:m.start()].count("\n")
            method = "POST" if action == "post" else "GET"
            url = self._extract_url_expression(raw_arg)

            consumers.append({
                "file_id": file_id,
                "line": line_no,
                "client_type": "jquery",
                "http_method": method,
                "raw_url": truncate(url, 500),
                "match_status": "unmatched",
            })

        # 5. jQuery $.ajax({ url: '...', type/method: 'POST' })
        for m in re.finditer(r"\$\.ajax\s*\(\s*\{([^}]+)\}\s*\)", text, re.DOTALL):
            body = m.group(1)
            line_no = base_line + text[:m.start()].count("\n")

            url_m = re.search(r"url\s*:\s*([^,\n]+)", body)
            if not url_m:
                continue
            url = self._extract_url_expression(url_m.group(1).strip())
            meth_m = re.search(r"(?:type|method)\s*:\s*['\"]([a-zA-Z]+)['\"]", body, re.IGNORECASE)
            method = meth_m.group(1).upper() if meth_m else "GET"

            consumers.append({
                "file_id": file_id,
                "line": line_no,
                "client_type": "jquery",
                "http_method": method,
                "raw_url": truncate(url, 500),
                "match_status": "unmatched",
            })

        # 6. XMLHttpRequest: xhr.open('METHOD', 'url')
        for m in re.finditer(r"\.open\s*\(\s*['\"]([a-zA-Z]+)['\"]\s*,\s*([^,\)]+)", text):
            verb = m.group(1).upper()
            raw_arg = m.group(2).strip()
            line_no = base_line + text[:m.start()].count("\n")
            url = self._extract_url_expression(raw_arg)

            consumers.append({
                "file_id": file_id,
                "line": line_no,
                "client_type": "xhr",
                "http_method": verb,
                "raw_url": truncate(url, 500),
                "match_status": "unmatched",
            })

    def _extract_url_expression(self, expr: str) -> str:
        """
        Extract normalized representation from JS expression:
        - 'url' -> url
        - `prefix/${param}` -> prefix/{param}
        - 'prefix/' + param -> prefix/{param}
        - pure variable -> '<dynamic>'
        """
        expr = expr.strip()

        # Simple string literal: '...', "..."
        if (expr.startswith("'") and expr.endswith("'")) or (expr.startswith('"') and expr.endswith('"')):
            return expr[1:-1]

        # Template literal: `...`
        if expr.startswith("`") and expr.endswith("`"):
            inner = expr[1:-1]
            # Replace ${...} with {param}
            converted = re.sub(r"\$\{[^}]+\}", "{param}", inner)
            return converted

        # String concatenation: 'foo' + bar + 'baz'
        if "+" in expr and ("'" in expr or '"' in expr):
            parts = expr.split("+")
            result = ""
            for p in parts:
                p = p.strip()
                if (p.startswith("'") and p.endswith("'")) or (p.startswith('"') and p.endswith('"')):
                    result += p[1:-1]
                else:
                    result += "{param}"
            return result

        # If it contains no literal quotes at all:
        return "<dynamic>"
