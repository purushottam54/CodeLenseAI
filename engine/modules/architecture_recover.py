#!/usr/bin/env python3
"""
CodeLens AI — Architecture Recovery CLI Module
Reads arch-input.json, recovers components/layers/style/edges/findings,
logs diagnostics to stderr, and prints one deterministic JSON document to stdout.
"""
import sys
import os
import json
import argparse

if hasattr(sys.stdout, "reconfigure"):
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
if hasattr(sys.stderr, "reconfigure"):
    sys.stderr.reconfigure(encoding="utf-8", errors="replace")

ENGINE_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
PARENT_DIR = os.path.dirname(ENGINE_DIR)
for p in (ENGINE_DIR, PARENT_DIR):
    if p not in sys.path:
        sys.path.insert(0, p)

from arch.components import recover_components
from arch.analyzer import analyze_architecture


def write_progress(progress_file: str, stage: str, percent: int) -> None:
    if not progress_file:
        return
    try:
        with open(progress_file, "w", encoding="utf-8") as fp:
            json.dump({"stage": stage, "percent": percent}, fp)
    except Exception as exc:
        print(f"[arch] progress write failed: {exc}", file=sys.stderr)


def main() -> int:
    parser = argparse.ArgumentParser(description="CodeLens AI Architecture Recovery")
    parser.add_argument("--job", required=True, help="Path to arch-input.json")
    args = parser.parse_args()

    try:
        with open(args.job, "r", encoding="utf-8") as fp:
            job = json.load(fp)
    except Exception as exc:
        print(json.dumps({"ok": False, "error": f"Failed to read job file: {exc}"}))
        return 1

    progress_file = job.get("progress_file") or ""
    write_progress(progress_file, "Grouping files into components...", 25)

    files = job.get("files") or []
    symbols = job.get("symbols") or []
    code_imports = job.get("code_imports") or []
    dependency_edges = job.get("dependency_edges") or []
    api_endpoints = job.get("api_endpoints") or []
    db_table_usage = job.get("db_table_usage") or []
    manifest_names = job.get("manifest_names") or []

    try:
        components, file_to_comp = recover_components(files, symbols, api_endpoints, db_table_usage)
        write_progress(progress_file, "Analyzing layers, dependencies, and style...", 65)
        result = analyze_architecture(
            components=components,
            file_to_comp=file_to_comp,
            files=files,
            code_imports=code_imports,
            dependency_edges=dependency_edges,
            api_endpoints=api_endpoints,
            db_table_usage=db_table_usage,
            manifest_names=manifest_names,
        )
        write_progress(progress_file, "Saving architecture results...", 90)
        print(json.dumps({"ok": True, "data": result}, ensure_ascii=False))
        return 0
    except Exception as exc:
        print(f"[arch] recovery failed: {exc}", file=sys.stderr)
        print(json.dumps({"ok": False, "error": str(exc)}))
        return 1


if __name__ == "__main__":
    sys.exit(main())
