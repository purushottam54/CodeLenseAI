"""
CodeLens AI — PHP Import, Require, and Use Resolver
"""
import posixpath
import re
from typing import Dict, Any, Optional
from .base import BaseResolver


class PHPResolver(BaseResolver):
    def resolve_import(
        self,
        import_row: Dict[str, Any],
        source_file: Dict[str, Any],
        file_index: Any,
    ) -> Dict[str, Any]:
        raw_path = (import_row.get("module_path") or "").strip()
        itype = import_row.get("import_type", "use")
        source_path = source_file.get("path", "").replace("\\", "/")
        source_dir = posixpath.dirname(source_path)

        if not raw_path:
            return {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}

        # 1. require / include / require_once / include_once
        if itype in ("require", "include"):
            return self._resolve_require(raw_path, source_dir, source_file, file_index)

        # 2. use / namespace import (e.g. use App\Models\User; use function foo\bar;)
        return self._resolve_use(raw_path, source_file, file_index)

    def _resolve_require(
        self,
        raw_expr: str,
        source_dir: str,
        source_file: Dict[str, Any],
        file_index: Any,
    ) -> Dict[str, Any]:
        expr = raw_expr.strip()

        # Clean __DIR__, dirname(__FILE__), and dirname(__DIR__) before dynamic call check
        clean_expr = expr.replace("dirname(__DIR__)", "'..'").replace("dirname(__FILE__)", "''").replace("__DIR__", "''")

        # Check for dynamic expressions: variables ($foo) or other function calls
        if "$" in clean_expr or "(" in clean_expr:
            return {
                "target_file_id": None,
                "target_external": None,
                "is_resolved": False,
                "is_ignored": False,
            }

        clean = re.sub(r"'\s*\.\s*'", "", clean_expr).strip()
        # Remove leading/trailing concatenation dots
        clean = re.sub(r'^\s*\.\s*', '', clean)
        clean = re.sub(r'\s*\.\s*$', '', clean)
        # Strip surrounding quotes and slashes
        clean = clean.strip("\"' \t\r\n")
        clean_rel = clean.lstrip("/\\")

        # Try relative to including file directory
        candidate_rel = posixpath.normpath(posixpath.join(source_dir, clean_rel)).strip("/")
        fid = file_index.get_file_id(candidate_rel)
        if fid:
            if fid == source_file.get("id"):
                return {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}
            return {
                "target_file_id": fid,
                "target_external": None,
                "is_resolved": True,
                "is_ignored": False,
            }

        # Try relative to project root
        candidate_root = posixpath.normpath(clean_rel).strip("/")
        fid = file_index.get_file_id(candidate_root)
        if fid:
            if fid == source_file.get("id"):
                return {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}
            return {
                "target_file_id": fid,
                "target_external": None,
                "is_resolved": True,
                "is_ignored": False,
            }

        # If it refers to vendor/package, mark as external
        if "vendor/" in clean_rel:
            parts = [p for p in clean_rel.split("vendor/")[1].split("/") if p]
            if len(parts) >= 2:
                ext_name = f"{parts[0]}/{parts[1]}"
                return {
                    "target_file_id": None,
                    "target_external": ext_name,
                    "is_resolved": True,
                    "is_ignored": False,
                }

        # Unresolved require
        return {
            "target_file_id": None,
            "target_external": None,
            "is_resolved": False,
            "is_ignored": False,
        }

    def _resolve_use(
        self,
        raw_path: str,
        source_file: Dict[str, Any],
        file_index: Any,
    ) -> Dict[str, Any]:
        # Normalize backslashes and strip "use function", "use const"
        clean = raw_path.strip()
        clean = re.sub(r"^use\s+(function|const)\s+", "", clean, flags=re.IGNORECASE)
        clean = re.sub(r"^use\s+", "", clean, flags=re.IGNORECASE)
        clean = clean.lstrip("\\").rstrip(";").strip()

        if not clean:
            return {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}

        # 1. Symbol index lookup by qualified_name
        fid = file_index.get_file_id_by_symbol_qualified_name(clean)
        if fid:
            if fid == source_file.get("id"):
                return {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}
            return {
                "target_file_id": fid,
                "target_external": None,
                "is_resolved": True,
                "is_ignored": False,
            }

        # 2. PSR-4 Autoload mapping fallback (e.g. App\ -> src/)
        psr4_path = file_index.resolve_psr4_path(clean)
        if psr4_path:
            fid = file_index.get_file_id(psr4_path)
            if not fid:
                fid = file_index.get_file_id(psr4_path + ".php")
            if fid:
                if fid == source_file.get("id"):
                    return {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}
                return {
                    "target_file_id": fid,
                    "target_external": None,
                    "is_resolved": True,
                    "is_ignored": False,
                }

        # 3. Simple namespace-to-path heuristic: App\Models\User -> app/Models/User.php
        slash_path = clean.replace("\\", "/") + ".php"
        search_roots = [""] + file_index.get_top_level_source_dirs()
        for root in search_roots:
            candidate = (root + "/" + slash_path).strip("/") if root else slash_path
            fid = file_index.get_file_id(candidate)
            if fid:
                if fid == source_file.get("id"):
                    return {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}
                return {
                    "target_file_id": fid,
                    "target_external": None,
                    "is_resolved": True,
                    "is_ignored": False,
                }

        # 4. Check if vendor namespace matches composer.json require package or vendor
        composer_packages = file_index.get_composer_packages()
        first_segment = clean.split("\\")[0].lower()
        for pkg in composer_packages:
            vendor_part = pkg.split("/")[0].lower()
            if first_segment == vendor_part or clean.lower().startswith(pkg.lower().replace("/", "\\")):
                return {
                    "target_file_id": None,
                    "target_external": pkg,
                    "is_resolved": True,
                    "is_ignored": False,
                }

        # If it's a multi-segment namespace (e.g. Monolog\Logger, GuzzleHttp\Client), assume external library
        parts = clean.split("\\")
        if len(parts) >= 2 and parts[0] not in ("App", "Tests"):
            ext_pkg = f"{parts[0].lower()}/{parts[1].lower()}" if len(parts) > 2 else parts[0].lower()
            return {
                "target_file_id": None,
                "target_external": ext_pkg,
                "is_resolved": True,
                "is_ignored": False,
            }

        # Unresolved
        return {
            "target_file_id": None,
            "target_external": None,
            "is_resolved": False,
            "is_ignored": False,
        }
