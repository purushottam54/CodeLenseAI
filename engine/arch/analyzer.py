"""
Component dependency aggregation, style scoring, metrics, and architectural findings.
"""
import posixpath
from collections import defaultdict
from typing import Dict, List, Any, Tuple, Optional

import networkx as nx

LAYER_RANK = {
    "presentation": 5,
    "api": 4,
    "business": 3,
    "data": 2,
    "infrastructure": 1,
}


def _conservative_import_match(
    code_imports: List[Dict[str, Any]],
    files: List[Dict[str, Any]],
) -> List[Tuple[int, int, int]]:
    """Fallback approximate edge matching when dependency_edges is empty."""
    path_map: Dict[str, int] = {}
    for f in files:
        p = (f.get("path") or "").replace("\\", "/").strip("/")
        path_map[p.lower()] = f["id"]

    file_by_id = {f["id"]: f for f in files}
    edge_weights: Dict[Tuple[int, int], int] = defaultdict(int)

    for imp in code_imports:
        src_id = imp.get("file_id")
        src_file = file_by_id.get(src_id)
        raw = (imp.get("module_path") or "").strip().strip("\"'")
        if not src_file or not raw or raw.startswith(("http://", "https://")):
            continue

        src_dir = posixpath.dirname((src_file.get("path") or "").replace("\\", "/"))
        clean = raw.split("?", 1)[0].split("#", 1)[0]
        candidates = []
        if clean.startswith("./") or clean.startswith("../"):
            base = posixpath.normpath(posixpath.join(src_dir, clean)).strip("/")
            candidates.append(base)
            for ext in (".php", ".ts", ".tsx", ".js", ".jsx", ".py"):
                candidates.append(base + ext)
                candidates.append(posixpath.join(base, "index" + ext))
        else:
            dotted = clean.replace(".", "/").replace("\\", "/").strip("/")
            candidates.append(dotted)
            for ext in (".php", ".py", ".ts", ".js"):
                candidates.append(dotted + ext)

        for cand in candidates:
            tgt_id = path_map.get(cand.lower())
            if tgt_id and tgt_id != src_id:
                edge_weights[(src_id, tgt_id)] += 1
                break

    return [(s, t, w) for (s, t), w in sorted(edge_weights.items())]


def _score_styles(
    components: List[Dict[str, Any]],
    files: List[Dict[str, Any]],
    api_endpoints: List[Dict[str, Any]],
    manifest_names: List[str],
) -> Tuple[str, str, List[Dict[str, Any]]]:
    layers_present = {c["layer"] for c in components}
    comp_names = {c["name"].lower() for c in components}
    prefixes = [c["path_prefix"].lower() for c in components]
    manifests = {m.lower() for m in manifest_names}

    has_frontend = any(
        (f.get("extension") or "").lower() in ("jsx", "tsx", "vue", "svelte", "html")
        for f in files
    )
    has_backend_api = len(api_endpoints) > 0 or "api" in layers_present

    scores: Dict[str, Tuple[int, List[str]]] = {}

    # 1. MVC
    mvc_score = 0
    mvc_ev = []
    if any("controller" in n or "controllers" in n for n in comp_names):
        mvc_score += 3; mvc_ev.append("controllers present")
    if any("model" in n or "models" in n for n in comp_names):
        mvc_score += 3; mvc_ev.append("models present")
    if any("view" in n or "views" in n or "template" in n for n in comp_names):
        mvc_score += 3; mvc_ev.append("views/templates present")
    scores["MVC"] = (mvc_score, mvc_ev)

    # 2. Layered
    non_misc_layers = layers_present - {"tests", "unclassified"}
    lay_score = len(non_misc_layers) * 2 if len(non_misc_layers) >= 3 else 0
    lay_ev = [f"{len(non_misc_layers)} distinct layers ({', '.join(sorted(non_misc_layers))})"] if lay_score else []
    scores["Layered"] = (lay_score, lay_ev)

    # 3. Component-Based Frontend
    cbf_score = 0
    cbf_ev = []
    if has_frontend and any("component" in p for p in prefixes):
        cbf_score += 5; cbf_ev.append("frontend components directory")
    if "package.json" in manifests and has_frontend and not has_backend_api:
        cbf_score += 3; cbf_ev.append("frontend package manifest")
    scores["Component-Based Frontend"] = (cbf_score, cbf_ev)

    # 4. Client-Server SPA + REST API
    spa_score = 0
    spa_ev = []
    if has_frontend and has_backend_api:
        spa_score += 6; spa_ev.append("both frontend UI and REST/API endpoints detected")
    scores["Client-Server SPA + REST API"] = (spa_score, spa_ev)

    # 5. Microservices
    ms_score = 0
    ms_ev = []
    svc_comps = [p for p in prefixes if p.startswith("services/")]
    if len(svc_comps) >= 2:
        ms_score += 6; ms_ev.append(f"{len(svc_comps)} services/* modules")
    if any("docker-compose" in m for m in manifests):
        ms_score += 2; ms_ev.append("docker-compose manifest")
    scores["Microservices"] = (ms_score, ms_ev)

    # 6. Modular Monolith
    mm_score = 0
    mm_ev = []
    mod_comps = [p for p in prefixes if p.startswith(("modules/", "packages/"))]
    if len(mod_comps) >= 2:
        mm_score += 5; mm_ev.append(f"{len(mod_comps)} modules/packages")
    scores["Modular Monolith"] = (mm_score, mm_ev)

    # 7. Flat Page-Per-File Scripts
    flat_score = 0
    flat_ev = []
    if len(components) <= 2 and any(c["key"] == "(root)" for c in components):
        flat_score += 5; flat_ev.append("files organized directly at root")
    scores["Flat Page-Per-File Scripts"] = (flat_score, flat_ev)

    # 8. Library
    lib_score = 0
    lib_ev = []
    if any(p.startswith("lib/") for p in prefixes) and not has_backend_api and not has_frontend:
        lib_score += 5; lib_ev.append("lib/* structure without UI/API")
    if ("pyproject.toml" in manifests or "setup.py" in manifests) and not has_backend_api:
        lib_score += 2; lib_ev.append("Python package manifest")
    scores["Library"] = (lib_score, lib_ev)

    ranked = sorted(scores.items(), key=lambda kv: (-kv[1][0], kv[0]))
    candidates = []
    for style, (sc, ev) in ranked[:3]:
        conf = "high" if sc >= 7 else ("medium" if sc >= 4 else "low")
        candidates.append({
            "style": style,
            "score": sc,
            "confidence": conf,
            "evidence": "; ".join(ev) if ev else "Weak or no matching signals",
        })

    top_style, (top_score, _) = ranked[0]
    if top_score >= 4:
        best_style = top_style
        best_conf = "high" if top_score >= 7 else "medium"
    else:
        best_style = "Unclear / mixed"
        best_conf = "low"

    return best_style, best_conf, candidates


def analyze_architecture(
    components: List[Dict[str, Any]],
    file_to_comp: Dict[int, str],
    files: List[Dict[str, Any]],
    code_imports: List[Dict[str, Any]],
    dependency_edges: List[Dict[str, Any]],
    api_endpoints: List[Dict[str, Any]],
    db_table_usage: List[Dict[str, Any]],
    manifest_names: List[str],
) -> Dict[str, Any]:
    comp_by_key = {c["key"]: c for c in components}
    file_by_id = {f["id"]: f for f in files}

    # 1. File-level edges
    approximate = False
    file_edges: List[Tuple[int, int, int]] = []
    if dependency_edges:
        for e in dependency_edges:
            sf = e.get("source_file_id")
            tf = e.get("target_file_id")
            if sf and tf and sf != tf:
                file_edges.append((sf, tf, int(e.get("weight") or 1)))
    else:
        approximate = True
        file_edges = _conservative_import_match(code_imports, files)

    # 2. Aggregate component edges & internal counts
    comp_edge_weights: Dict[Tuple[str, str], int] = defaultdict(int)
    internal_edges_by_comp: Dict[str, int] = defaultdict(int)
    total_file_edge_weight = 0
    internal_file_edge_weight = 0

    for sf, tf, w in file_edges:
        sc = file_to_comp.get(sf)
        tc = file_to_comp.get(tf)
        if not sc or not tc:
            continue
        total_file_edge_weight += w
        if sc == tc:
            internal_edges_by_comp[sc] += w
            internal_file_edge_weight += w
        else:
            comp_edge_weights[(sc, tc)] += w

    modularity: Optional[int] = None
    if total_file_edge_weight > 0:
        modularity = round(100 * internal_file_edge_weight / total_file_edge_weight)

    # 3. Style detection
    arch_style, arch_conf, candidates = _score_styles(components, files, api_endpoints, manifest_names)

    # 4. Build component edges & mark layer violations
    edges_out: List[Dict[str, Any]] = []
    fan_in: Dict[str, int] = defaultdict(int)
    fan_out: Dict[str, int] = defaultdict(int)
    external_touch_weight: Dict[str, int] = defaultdict(int)
    findings: List[Dict[str, Any]] = []

    for (sc, tc), w in sorted(comp_edge_weights.items()):
        fan_out[sc] += 1
        fan_in[tc] += 1
        external_touch_weight[sc] += w
        external_touch_weight[tc] += w

        src_layer = comp_by_key[sc]["layer"]
        tgt_layer = comp_by_key[tc]["layer"]
        is_violation = 0
        reason = None

        if src_layer in LAYER_RANK and tgt_layer in LAYER_RANK:
            if LAYER_RANK[src_layer] < LAYER_RANK[tgt_layer]:
                is_violation = 1
                reason = f"Lower layer '{src_layer}' depends on higher layer '{tgt_layer}'"
                findings.append({
                    "finding_type": "layer_violation",
                    "severity": "high",
                    "component_key": sc,
                    "message": f"Layer violation detected: {comp_by_key[sc]['name']} ({src_layer}) depends on {comp_by_key[tc]['name']} ({tgt_layer}).",
                    "details": {"from": sc, "to": tc, "weight": w},
                })
            elif arch_style in ("MVC", "Layered") and src_layer == "presentation" and tgt_layer == "data":
                is_violation = 1
                reason = "Presentation layer accesses data layer directly"
                findings.append({
                    "finding_type": "presentation_to_data",
                    "severity": "medium",
                    "component_key": sc,
                    "message": f"Layer bypass detected: {comp_by_key[sc]['name']} (presentation) depends directly on {comp_by_key[tc]['name']} (data).",
                    "details": {"from": sc, "to": tc, "weight": w},
                })

        if src_layer != "tests" and tgt_layer == "tests":
            is_violation = 1
            reason = "Production component imports test code"
            findings.append({
                "finding_type": "source_imports_test",
                "severity": "medium",
                "component_key": sc,
                "message": f"Test dependency detected: {comp_by_key[sc]['name']} imports test component {comp_by_key[tc]['name']}.",
                "details": {"from": sc, "to": tc, "weight": w},
            })

        edges_out.append({
            "from_key": sc,
            "to_key": tc,
            "weight": w,
            "is_violation": is_violation,
            "violation_reason": reason,
        })

    # 5. Compute instability & cohesion per component
    total_loc = sum(c["loc"] for c in components)
    for c in components:
        k = c["key"]
        fi = fan_in[k]
        fo = fan_out[k]
        c["fan_in"] = fi
        c["fan_out"] = fo
        c["instability"] = round(fo / (fi + fo), 4) if (fi + fo) > 0 else None

        internal_w = internal_edges_by_comp[k]
        touch_w = internal_w + external_touch_weight[k]
        c["cohesion"] = round(internal_w / touch_w, 4) if touch_w > 0 else None

        # >35% LOC concentration (only if 4+ components)
        if len(components) >= 4 and total_loc > 0 and (c["loc"] / total_loc) > 0.35:
            pct = round(100 * c["loc"] / total_loc, 1)
            findings.append({
                "finding_type": "oversized_component",
                "severity": "medium",
                "component_key": k,
                "message": f"Large component detected: {c['name']} holds {pct}% of codebase lines ({c['loc']} LOC).",
                "details": {"loc": c["loc"], "total_loc": total_loc, "percent": pct},
            })

        # Isolated components
        if len(components) >= 2 and fi == 0 and fo == 0:
            findings.append({
                "finding_type": "isolated_component",
                "severity": "info",
                "component_key": k,
                "message": f"Isolated component detected: {c['name']} has no incoming or outgoing component dependencies.",
                "details": {"component": k},
            })

    # 6. Stable depending on unstable
    for e in edges_out:
        sc = comp_by_key[e["from_key"]]
        tc = comp_by_key[e["to_key"]]
        if sc["instability"] is not None and tc["instability"] is not None:
            if sc["instability"] <= 0.3 and tc["instability"] >= 0.7:
                findings.append({
                    "finding_type": "unstable_dependency",
                    "severity": "low",
                    "component_key": sc["key"],
                    "message": f"Unstable dependency detected: stable {sc['name']} (I={sc['instability']}) depends on unstable {tc['name']} (I={tc['instability']}).",
                    "details": {"from": sc["key"], "to": tc["key"]},
                })

    # 7. Component cycles via NetworkX
    G = nx.DiGraph()
    for c in components:
        G.add_node(c["key"])
    for e in edges_out:
        G.add_edge(e["from_key"], e["to_key"])
    for idx, cyc in enumerate(nx.simple_cycles(G)):
        if idx >= 20:
            break
        names = [comp_by_key[k]["name"] for k in cyc]
        findings.append({
            "finding_type": "component_cycle",
            "severity": "high",
            "component_key": cyc[0],
            "message": f"Component cycle detected: {' -> '.join(names)} -> {names[0]}.",
            "details": {"cycle": cyc},
        })

    # 8. Shared DB tables across components (optional)
    if db_table_usage:
        table_comps: Dict[str, set] = defaultdict(set)
        for u in db_table_usage:
            fid = u.get("file_id")
            tname = u.get("table_name") or str(u.get("table_id") or "")
            ck = file_to_comp.get(fid)
            if ck and tname:
                table_comps[tname].add(comp_by_key[ck]["name"])
        for tname, cnames in sorted(table_comps.items()):
            if len(cnames) >= 2:
                findings.append({
                    "finding_type": "shared_db_table",
                    "severity": "low",
                    "component_key": None,
                    "message": f"Shared database table detected: '{tname}' is accessed by multiple components ({', '.join(sorted(cnames))}).",
                    "details": {"table": tname, "components": sorted(cnames)},
                })

    violation_count = sum(1 for e in edges_out if e["is_violation"])

    return {
        "arch_style": arch_style,
        "arch_style_confidence": arch_conf,
        "arch_candidates": candidates,
        "arch_modularity": modularity,
        "arch_approximate": 1 if approximate else 0,
        "component_count": len(components),
        "violation_count": violation_count,
        "components": components,
        "edges": edges_out,
        "findings": findings[:200],
    }
