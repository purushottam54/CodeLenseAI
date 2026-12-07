"""
CodeLens AI — JavaScript and TypeScript Import Resolver
"""
import posixpath
import re
from typing import Dict, Any, Optional, List
from .base import BaseResolver
from ..graph.builtins import NODE_BUILTINS

JS_EXTENSIONS = [".ts", ".tsx", ".js", ".jsx", ".mjs", ".cjs", ".json"]


class JSResolver(BaseResolver):
    def resolve_import(
        self,
        import_row: Dict[str, Any],
        source_file: Dict[str, Any],
        file_index: Any,
    ) -> Dict[str, Any]:
        raw_path = (import_row.get("module_path") or "").strip()
        source_path = source_file.get("path", "").replace("\\", "/")
        source_dir = posixpath.dirname(source_path)

        if not raw_path:
            return {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}

        # 1. Check Node.js built-ins
        clean_specifier = raw_path
        if clean_specifier.startswith("node:"):
            clean_specifier = clean_specifier[5:]

        if clean_specifier in NODE_BUILTINS:
            return {
                "target_file_id": None,
                "target_external": None,
                "is_resolved": False,
                "is_ignored": True,
            }

        # 2. Check tsconfig path aliases (plus common @/ and ~/ -> src/ fallback)
        aliased_path = file_index.resolve_tsconfig_path(raw_path)
        if not aliased_path and (raw_path.startswith("@/") or raw_path.startswith("~/")):
            aliased_path = "src/" + raw_path[2:]
        if aliased_path:
            target_id = self._try_resolve_file(aliased_path, file_index)
            if target_id and target_id != source_file.get("id"):
                return {
                    "target_file_id": target_id,
                    "target_external": None,
                    "is_resolved": True,
                    "is_ignored": False,
                }

        # 3. Relative paths (./, ../, ., ..)
        if raw_path.startswith("./") or raw_path.startswith("../") or raw_path in (".", ".."):
            normalized_rel = posixpath.normpath(posixpath.join(source_dir, raw_path)).strip("/")
            target_id = self._try_resolve_file(normalized_rel, file_index)
            if target_id and target_id != source_file.get("id"):
                return {
                    "target_file_id": target_id,
                    "target_external": None,
                    "is_resolved": True,
                    "is_ignored": False,
                }
            elif target_id == source_file.get("id"):
                return {
                    "target_file_id": None,
                    "target_external": None,
                    "is_resolved": False,
                    "is_ignored": True,
                }
            return {
                "target_file_id": None,
                "target_external": None,
                "is_resolved": False,
                "is_ignored": False,
            }

        # 4. Bare specifiers -> External library package name
        # Scoped packages: @scope/name (or @scope/name/deep -> @scope/name)
        # Non-scoped: lodash/fp -> lodash
        external_name = self._normalize_package_name(raw_path)

        return {
            "target_file_id": None,
            "target_external": external_name,
            "is_resolved": True,
            "is_ignored": False,
        }

    def _normalize_package_name(self, specifier: str) -> str:
        parts = specifier.split("/")
        if specifier.startswith("@"):
            if len(parts) >= 2:
                return f"{parts[0]}/{parts[1]}"
            return specifier
        return parts[0]

    def _try_resolve_file(self, base_path: str, file_index: Any) -> Optional[int]:
        # 1. Exact match (already has extension)
        fid = file_index.get_file_id(base_path)
        if fid:
            return fid

        # 2. Try extensions
        for ext in JS_EXTENSIONS:
            fid = file_index.get_file_id(base_path + ext)
            if fid:
                return fid

        # 3. Try index.* variants
        for ext in JS_EXTENSIONS:
            candidate = posixpath.join(base_path, "index" + ext).strip("/")
            fid = file_index.get_file_id(candidate)
            if fid:
                return fid

        return None
