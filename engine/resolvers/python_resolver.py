"""
CodeLens AI — Python Import Resolver
"""
import os
import posixpath
from typing import Dict, Any, Optional, List
from .base import BaseResolver
from ..graph.builtins import get_python_stdlib


class PythonResolver(BaseResolver):
    def __init__(self):
        self.stdlib = get_python_stdlib()

    def resolve_import(
        self,
        import_row: Dict[str, Any],
        source_file: Dict[str, Any],
        file_index: Any,
    ) -> Dict[str, Any]:
        raw_path = import_row.get("module_path") or ""
        is_relative = bool(import_row.get("is_relative", False))
        source_path = source_file.get("path", "").replace("\\", "/")
        source_dir = posixpath.dirname(source_path)

        # Count leading dots for relative import
        leading_dots = 0
        stripped_path = raw_path
        while stripped_path.startswith("."):
            leading_dots += 1
            stripped_path = stripped_path[1:]

        imported_names = []
        if import_row.get("imported_names_json"):
            try:
                import json
                imported_names = json.loads(import_row["imported_names_json"])
                if not isinstance(imported_names, list):
                    imported_names = []
            except Exception:
                imported_names = []

        # 1. Handle relative imports
        if leading_dots > 0 or is_relative:
            target_file_id = self._resolve_relative(
                source_dir, leading_dots or 1, stripped_path, imported_names, file_index
            )
            if target_file_id and target_file_id != source_file.get("id"):
                return {
                    "target_file_id": target_file_id,
                    "target_external": None,
                    "is_resolved": True,
                    "is_ignored": False,
                }
            elif target_file_id == source_file.get("id"):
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

        # 2. Absolute imports
        # Dotted module path e.g. "a.b.c"
        clean_mod = raw_path.strip()
        if not clean_mod:
            return {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}

        parts = clean_mod.split(".")
        top_pkg = parts[0]

        target_file_id = self._resolve_absolute(parts, imported_names, file_index)
        if target_file_id:
            if target_file_id == source_file.get("id"):
                return {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}
            return {
                "target_file_id": target_file_id,
                "target_external": None,
                "is_resolved": True,
                "is_ignored": False,
            }

        # Check if top package is standard library
        if top_pkg in self.stdlib or top_pkg.startswith("_"):
            return {
                "target_file_id": None,
                "target_external": None,
                "is_resolved": False,
                "is_ignored": True,
            }

        # Otherwise: external package
        return {
            "target_file_id": None,
            "target_external": top_pkg,
            "is_resolved": True,
            "is_ignored": False,
        }

    def _resolve_relative(
        self,
        source_dir: str,
        dots: int,
        rel_mod: str,
        imported_names: List[str],
        file_index: Any,
    ) -> Optional[int]:
        # dots=1 means current directory, dots=2 means parent directory, etc.
        cur_parts = [p for p in source_dir.split("/") if p]
        ascend = dots - 1
        if ascend > len(cur_parts):
            base_dir = ""
        else:
            base_parts = cur_parts[:len(cur_parts) - ascend] if ascend > 0 else cur_parts
            base_dir = "/".join(base_parts)

        mod_subpath = rel_mod.replace(".", "/").strip("/")
        candidate_base = posixpath.join(base_dir, mod_subpath) if mod_subpath else base_dir
        candidate_base = candidate_base.strip("/")

        # Check candidates
        candidates = []
        if candidate_base:
            candidates.append(candidate_base + ".py")
            candidates.append(posixpath.join(candidate_base, "__init__.py"))

        # Also check imported names as submodule files
        for name in imported_names:
            if candidate_base:
                candidates.append(posixpath.join(candidate_base, name + ".py"))
                candidates.append(posixpath.join(candidate_base, name, "__init__.py"))
            else:
                candidates.append(name + ".py")
                candidates.append(posixpath.join(name, "__init__.py"))

        for c in candidates:
            fid = file_index.get_file_id(c)
            if fid:
                return fid

        return None

    def _resolve_absolute(
        self,
        parts: List[str],
        imported_names: List[str],
        file_index: Any,
    ) -> Optional[int]:
        rel_path = "/".join(parts)
        search_roots = [""] + file_index.get_top_level_source_dirs()

        for root in search_roots:
            prefix = (root + "/") if root else ""
            candidate_base = prefix + rel_path

            candidates = [
                candidate_base + ".py",
                posixpath.join(candidate_base, "__init__.py"),
            ]

            # If parts is longer, also check parent prefix + imported name as file or __init__.py
            if len(parts) > 1:
                parent_base = prefix + "/".join(parts[:-1])
                candidates.append(parent_base + ".py")
                candidates.append(posixpath.join(parent_base, "__init__.py"))

            for name in imported_names:
                candidates.append(posixpath.join(candidate_base, name + ".py"))
                candidates.append(posixpath.join(candidate_base, name, "__init__.py"))

            for c in candidates:
                fid = file_index.get_file_id(c.strip("/"))
                if fid:
                    return fid

        return None
