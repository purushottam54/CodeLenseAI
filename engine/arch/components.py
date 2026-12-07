"""
Deterministic component grouping and layer classification.
"""
import posixpath
from collections import defaultdict
from typing import Dict, List, Any, Tuple

SOURCE_ROOTS = {"src", "app", "lib"}
MULTI_ROOTS = {"packages", "apps", "modules", "services"}

LAYER_RULES = [
    ("tests", "test_suite", [
        "test", "tests", "__tests__", "spec", "specs", "e2e", "cypress", "playwright"
    ], ["test_", "_test.", ".test.", ".spec."], ["Test", "Spec"]),
    ("presentation", "ui_layer", [
        "view", "views", "ui", "component", "components", "page", "pages",
        "screen", "screens", "template", "templates", "frontend", "client",
        "widget", "widgets", "layout", "layouts", "styles", "css", "public", "assets"
    ], [".html", ".css", ".scss", ".jsx", ".tsx", ".vue", ".svelte"], ["Component", "View", "Page", "Widget"]),
    ("api", "api_layer", [
        "api", "route", "routes", "router", "routers", "controller", "controllers",
        "endpoint", "endpoints", "handler", "handlers", "rest", "graphql", "http", "middleware"
    ], ["controller", "router", "routes", "endpoint"], ["Controller", "Router", "Handler", "Endpoint", "Middleware"]),
    ("business", "domain_layer", [
        "service", "services", "domain", "usecase", "usecases", "business",
        "logic", "core", "manager", "managers", "workflow", "workflows", "hooks", "engine"
    ], ["service", "usecase", "manager"], ["Service", "Manager", "UseCase", "Interactor", "Engine"]),
    ("data", "data_layer", [
        "model", "models", "entity", "entities", "repo", "repository", "repositories",
        "dao", "db", "database", "schema", "schemas", "migration", "migrations",
        "store", "stores", "storage", "prisma", "supabase"
    ], ["model", "schema", "repository", "dao"], ["Model", "Entity", "Repository", "DAO", "Store"]),
    ("infrastructure", "infra_layer", [
        "config", "configs", "infra", "infrastructure", "util", "utils", "helper",
        "helpers", "common", "shared", "vendor", "bin", "scripts", "docker", "ci", ".github"
    ], ["config", "bootstrap", "helper", "util"], ["Config", "Helper", "Util", "Factory", "Adapter"]),
]


def _raw_group_key(rel_path: str, all_paths: List[str]) -> str:
    p = rel_path.replace("\\", "/").strip("/")
    parts = [x for x in p.split("/") if x]
    if len(parts) <= 1:
        return "(root)"

    first = parts[0].lower()
    if first in MULTI_ROOTS and len(parts) >= 3:
        return f"{parts[0]}/{parts[1]}"
    if first in SOURCE_ROOTS and len(parts) >= 3:
        return f"{parts[0]}/{parts[1]}"
    return parts[0]


def _classify_component(
    key: str,
    comp_files: List[Dict[str, Any]],
    symbols_by_file: Dict[int, List[Dict[str, Any]]],
    api_file_ids: set,
    db_file_ids: set,
) -> Tuple[str, str, str, str]:
    """Return (layer, component_type, confidence, evidence)."""
    if key == "(root)":
        # Check if root files are mostly markup/styles or scripts
        cats = [f.get("category", "") for f in comp_files]
        if any(f["id"] in api_file_ids for f in comp_files):
            return "api", "entrypoint", "medium", "Root files contain API endpoints"
        if cats and all(c in ("config", "docs", "build", "other") for c in cats):
            return "infrastructure", "config", "medium", "Root configuration/manifest files"
        return "unclassified", "root_module", "low", "Top-level root files"

    scores: Dict[str, int] = defaultdict(int)
    evidences: Dict[str, List[str]] = defaultdict(list)

    key_parts = [seg.lower() for seg in key.replace("\\", "/").split("/") if seg]

    for layer, _ctype, dir_tokens, file_tokens, sym_suffixes in LAYER_RULES:
        for seg in key_parts:
            if seg in dir_tokens:
                scores[layer] += 4
                evidences[layer].append(f"folder '{seg}'")

        for f in comp_files:
            fpath = (f.get("path") or "").lower()
            fname = posixpath.basename(fpath)
            if f.get("category") == "test" and layer == "tests":
                scores["tests"] += 3
                evidences["tests"].append("test category")
            for tok in file_tokens:
                if tok in fname:
                    scores[layer] += 2
                    evidences[layer].append(f"file '{fname}'")
                    break
            for sym in symbols_by_file.get(f["id"], []):
                sname = sym.get("name") or ""
                for suf in sym_suffixes:
                    if sname.endswith(suf) and len(sname) > len(suf):
                        scores[layer] += 2
                        evidences[layer].append(f"symbol '*{suf}'")
                        break

    if any(f["id"] in api_file_ids for f in comp_files):
        scores["api"] += 5
        evidences["api"].append("API endpoint definitions")

    if any(f["id"] in db_file_ids for f in comp_files):
        scores["data"] += 5
        evidences["data"].append("DB table usage")

    if not scores:
        return "unclassified", "module", "low", "No clear layer signals in paths or symbols"

    best_layer = sorted(scores.items(), key=lambda kv: (-kv[1], kv[0]))[0][0]
    best_score = scores[best_layer]
    ctype = next((ct for l, ct, *_ in LAYER_RULES if l == best_layer), "module")

    if best_score >= 6:
        conf = "high"
    elif best_score >= 3:
        conf = "medium"
    else:
        conf = "low"

    uniq_ev = sorted(set(evidences[best_layer]))[:4]
    ev_str = "; ".join(uniq_ev) if uniq_ev else "Heuristic path match"
    return best_layer, ctype, conf, ev_str


def recover_components(
    files: List[Dict[str, Any]],
    symbols: List[Dict[str, Any]],
    api_endpoints: List[Dict[str, Any]],
    db_table_usage: List[Dict[str, Any]],
) -> Tuple[List[Dict[str, Any]], Dict[int, str]]:
    """
    Group files into components and classify each component.
    Returns (components_list, file_id_to_component_key).
    """
    if not files:
        return [], {}

    all_paths = [f.get("path", "") for f in files]
    groups: Dict[str, List[Dict[str, Any]]] = defaultdict(list)
    for f in files:
        k = _raw_group_key(f.get("path", ""), all_paths)
        groups[k].append(f)

    # Merge small folders (<3 files) into parent or "misc", unless it would leave only 1 component
    if len(groups) > 1:
        merged: Dict[str, List[Dict[str, Any]]] = defaultdict(list)
        small_keys = [k for k, flist in groups.items() if len(flist) < 3 and k != "(root)"]
        large_keys = [k for k in groups.keys() if k not in small_keys]

        if large_keys:
            for k in large_keys:
                merged[k].extend(groups[k])
            for k in small_keys:
                parent = k.split("/")[0] if "/" in k else "misc"
                if parent in merged:
                    merged[parent].extend(groups[k])
                elif len(merged) >= 1 and parent != k:
                    merged["misc"].extend(groups[k])
                else:
                    merged[k].extend(groups[k])
            if len(merged) >= 2 or len(groups) == 1:
                groups = merged

    symbols_by_file: Dict[int, List[Dict[str, Any]]] = defaultdict(list)
    for s in symbols:
        symbols_by_file[s["file_id"]].append(s)

    api_file_ids = {ep.get("file_id") for ep in api_endpoints if ep.get("file_id")}
    db_file_ids = {u.get("file_id") for u in db_table_usage if u.get("file_id")}

    components: List[Dict[str, Any]] = []
    file_to_comp: Dict[int, str] = {}

    for key in sorted(groups.keys()):
        comp_files = groups[key]
        layer, ctype, conf, evidence = _classify_component(
            key, comp_files, symbols_by_file, api_file_ids, db_file_ids
        )
        sym_count = sum(len(symbols_by_file.get(f["id"], [])) for f in comp_files)
        loc = sum(int(f.get("lines") or 0) for f in comp_files)
        name = key if key in ("(root)", "misc") else posixpath.basename(key)
        if any(c["name"] == name for c in components):
            name = key

        for f in comp_files:
            file_to_comp[f["id"]] = key

        components.append({
            "key": key,
            "name": name,
            "path_prefix": key,
            "layer": layer,
            "component_type": ctype,
            "file_count": len(comp_files),
            "symbol_count": sym_count,
            "loc": loc,
            "fan_in": 0,
            "fan_out": 0,
            "instability": None,
            "cohesion": None,
            "confidence": conf,
            "evidence": evidence,
            "file_ids": [f["id"] for f in comp_files],
        })

    return components, file_to_comp
