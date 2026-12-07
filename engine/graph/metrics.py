"""
CodeLens AI — Graph Metrics Computation via NetworkX

Calculates:
- fan-in, fan-out
- PageRank (alpha 0.85, edge weights)
- instability (fan_out / (fan_in + fan_out))
- depth (longest path from entry point on condensation DAG)
- cycles (SCCs of size >= 2, with shortest simple cycle for display)
- hubs (top 5% by PageRank AND fan_in >= 3)
- orphans (isolated source files, excluding tests/entrypoints)
"""
import posixpath
import networkx as nx
from typing import Dict, Any, List, Set, Tuple, Optional

ENTRY_POINT_BASENAMES = {
    "index.php", "index.js", "index.ts", "index.jsx", "index.tsx",
    "main.py", "main.js", "main.ts",
    "app.py", "app.js", "app.ts",
    "manage.py", "server.js", "server.ts", "artisan",
}


def is_entry_point_or_exempt(path: str) -> bool:
    if not path:
        return True
    p = path.lower().replace("\\", "/")
    base = posixpath.basename(p)

    # Obvious entry point filenames
    if base in ENTRY_POINT_BASENAMES or p == "public/index.php":
        return True

    # Test directories and files
    if "/tests/" in p or "/test/" in p or base.startswith("test_") or base.endswith("_test.py") or ".test." in base or ".spec." in base:
        return True

    # Config files or migrations
    if "/config/" in p or "/migrations/" in p or ".config." in base:
        return True

    return False


def compute_graph_metrics(
    G: nx.DiGraph,
    cycle_type: str = "file",
) -> Tuple[List[Dict[str, Any]], List[Dict[str, Any]]]:
    """
    Computes graph metrics and detected cycles for a given DiGraph.
    Returns:
        (metrics_list, cycles_list)
    """
    total_nodes = G.number_of_nodes()
    if total_nodes == 0:
        return [], []

    # 1. Deterministic PageRank (sort nodes first)
    sorted_node_list = sorted(list(G.nodes()))
    if total_nodes == 1:
        pagerank_dict = {sorted_node_list[0]: 1.0}
    else:
        try:
            # Deterministic initialization
            init_pr = {n: 1.0 / total_nodes for n in sorted_node_list}
            pagerank_dict = nx.pagerank(
                G,
                alpha=0.85,
                weight="weight",
                max_iter=500,
                tol=1e-06,
                nstart=init_pr,
            )
        except Exception:
            pagerank_dict = {n: 0.0 for n in sorted_node_list}

    # 2. Cycles (SCC of size >= 2)
    sccs = [scc for scc in nx.strongly_connected_components(G) if len(scc) >= 2]
    # Sort SCCs deterministically by size descending, then alphabetically by first node
    sccs.sort(key=lambda s: (-len(s), sorted(list(s))[0]))

    in_cycle_nodes: Set[str] = set()
    cycles_result: List[Dict[str, Any]] = []

    for scc in sccs[:100]:  # Cap at 100 stored cycles
        in_cycle_nodes.update(scc)
        size = len(scc)

        # Severity
        if size >= 6:
            severity = "high"
        elif size >= 3:
            severity = "medium"
        else:
            severity = "low"

        # Find one shortest simple cycle through this SCC for intuitive display
        subG = G.subgraph(scc)
        display_cycle = None
        try:
            for sc in nx.simple_cycles(subG):
                if len(sc) >= 2:
                    display_cycle = sc
                    break
        except Exception:
            pass

        ordered_nodes = display_cycle if display_cycle else sorted(list(scc))

        cycle_nodes_data = []
        for n in ordered_nodes:
            ndata = G.nodes[n]
            cycle_nodes_data.append({
                "id": n,
                "node_ref": ndata.get("node_ref", n),
                "label": ndata.get("label", n),
                "path": ndata.get("path", n),
            })

        cycles_result.append({
            "cycle_type": cycle_type,
            "size": size,
            "severity": severity,
            "nodes": cycle_nodes_data,
        })

    # 3. Depth calculation via Condensation DAG
    # Condensation collapses each SCC into a single supernode, ensuring an acyclic DAG.
    condensed = nx.condensation(G)
    # condensed.graph['mapping'] maps each original node in G to its supernode in condensed
    mapping = condensed.graph.get("mapping", {})

    supernode_depth: Dict[int, int] = {}
    try:
        topo_order = list(nx.topological_sort(condensed))
        for sn in topo_order:
            preds = list(condensed.predecessors(sn))
            if not preds:
                supernode_depth[sn] = 0
            else:
                supernode_depth[sn] = max(supernode_depth[p] + 1 for p in preds)
    except Exception:
        # Fallback if any unexpected graph anomaly
        supernode_depth = {sn: 0 for sn in condensed.nodes()}

    # 4. Hubs calculation
    # Top 5% by PageRank AND fan_in >= 3
    nodes_by_pr = sorted(sorted_node_list, key=lambda n: pagerank_dict.get(n, 0.0), reverse=True)
    cutoff = max(1, int(round(total_nodes * 0.05)))
    top_5_pct = set(nodes_by_pr[:cutoff])

    # 5. Build final metrics list for every node
    metrics_list: List[Dict[str, Any]] = []

    for n in sorted_node_list:
        ndata = G.nodes[n]
        fan_in = G.in_degree(n)
        fan_out = G.out_degree(n)
        total_degree = fan_in + fan_out
        instability = (round(fan_out / total_degree, 4)) if total_degree > 0 else None

        pr = round(pagerank_dict.get(n, 0.0), 8)
        sn = mapping.get(n)
        depth = supernode_depth.get(sn, 0) if sn is not None else 0

        in_cycle = 1 if n in in_cycle_nodes else 0
        is_hub = 1 if (n in top_5_pct and fan_in >= 3) else 0

        # Orphan calculation
        is_orphan = 0
        if fan_in == 0 and fan_out == 0:
            cat = ndata.get("category", "")
            path = ndata.get("path", "")
            if cat == "source" and not is_entry_point_or_exempt(path):
                is_orphan = 1

        metrics_list.append({
            "node_type": ndata.get("node_type", "file"),
            "node_ref": ndata.get("node_ref", n),
            "label": ndata.get("label", n),
            "fan_in": fan_in,
            "fan_out": fan_out,
            "pagerank": pr,
            "instability": instability,
            "depth": depth,
            "in_cycle": in_cycle,
            "is_hub": is_hub,
            "is_orphan": is_orphan,
        })

    return metrics_list, cycles_result
