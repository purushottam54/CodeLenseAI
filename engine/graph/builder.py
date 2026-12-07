"""
CodeLens AI — Graph Builders (File, Folder, Class)
"""
import posixpath
import networkx as nx
from typing import Dict, Any, List, Tuple, Set


class GraphBuilder:
    def __init__(
        self,
        files: List[Dict[str, Any]],
        symbols: List[Dict[str, Any]],
        dep_edges: List[Dict[str, Any]],
        sym_edges: List[Dict[str, Any]],
    ):
        self.files = files
        self.symbols = symbols
        self.dep_edges = dep_edges
        self.sym_edges = sym_edges

        self.file_by_id = {f["id"]: f for f in files}
        self.symbol_by_id = {s["id"]: s for s in symbols}

    def build_file_graph(self) -> nx.DiGraph:
        """
        Builds directed file graph from dependency edges (file to file, and file to external).
        """
        G = nx.DiGraph()

        # Add all internal file nodes
        for f in self.files:
            node_id = f"f:{f['id']}"
            rel_path = f.get("path", "").replace("\\", "/")
            folder = posixpath.dirname(rel_path) or "/"
            G.add_node(
                node_id,
                node_type="file",
                node_ref=str(f["id"]),
                label=posixpath.basename(rel_path),
                path=rel_path,
                folder=folder,
                language=f.get("language") or "Other",
                category=f.get("category") or "source",
                is_external=False,
            )

        # Add edges and external nodes
        for e in self.dep_edges:
            src_fid = e.get("source_file_id")
            if not src_fid or src_fid not in self.file_by_id:
                continue

            src_node = f"f:{src_fid}"
            tgt_fid = e.get("target_file_id")
            tgt_ext = e.get("target_external")
            weight = e.get("weight", 1)

            if tgt_fid and tgt_fid in self.file_by_id:
                tgt_node = f"f:{tgt_fid}"
                if src_node == tgt_node:
                    continue  # Self loop dropped
                if G.has_edge(src_node, tgt_node):
                    G[src_node][tgt_node]["weight"] += weight
                else:
                    G.add_edge(src_node, tgt_node, weight=weight, edge_type=e.get("edge_type", "import"))

            elif tgt_ext:
                ext_node = f"x:{tgt_ext}"
                if not G.has_node(ext_node):
                    G.add_node(
                        ext_node,
                        node_type="external",
                        node_ref=tgt_ext,
                        label=tgt_ext,
                        path=tgt_ext,
                        folder="external",
                        language="Package",
                        category="external",
                        is_external=True,
                    )
                if G.has_edge(src_node, ext_node):
                    G[src_node][ext_node]["weight"] += weight
                else:
                    G.add_edge(src_node, ext_node, weight=weight, edge_type=e.get("edge_type", "import"))

        return G

    def build_folder_graph(self) -> nx.DiGraph:
        """
        Aggregates file edges into folder-to-folder edges.
        Edges within the same folder are dropped.
        """
        G = nx.DiGraph()

        # Collect folder for each file
        file_folders: Dict[int, str] = {}
        for f in self.files:
            rel_path = f.get("path", "").replace("\\", "/")
            folder = posixpath.dirname(rel_path) or "/"
            file_folders[f["id"]] = folder
            folder_id = f"d:{folder}"
            if not G.has_node(folder_id):
                G.add_node(
                    folder_id,
                    node_type="folder",
                    node_ref=folder,
                    label=folder,
                    path=folder,
                    folder=folder,
                    language="Folder",
                    category="folder",
                    is_external=False,
                )

        # Aggregate edges
        for e in self.dep_edges:
            src_fid = e.get("source_file_id")
            tgt_fid = e.get("target_file_id")
            weight = e.get("weight", 1)

            if not src_fid or not tgt_fid:
                continue

            src_folder = file_folders.get(src_fid)
            tgt_folder = file_folders.get(tgt_fid)

            if not src_folder or not tgt_folder or src_folder == tgt_folder:
                continue

            src_node = f"d:{src_folder}"
            tgt_node = f"d:{tgt_folder}"

            if G.has_edge(src_node, tgt_node):
                G[src_node][tgt_node]["weight"] += weight
            else:
                G.add_edge(src_node, tgt_node, weight=weight, edge_type="import")

        return G

    def build_class_graph(self) -> nx.DiGraph:
        """
        Collapses symbol edges to class-to-class edges.
        """
        G = nx.DiGraph()

        # Map each symbol to its enclosing class/interface
        symbol_class_map: Dict[int, int] = {}
        for s in self.symbols:
            sid = s["id"]
            kind = s.get("kind")
            if kind in ("class", "interface", "trait"):
                symbol_class_map[sid] = sid
                node_id = f"c:{sid}"
                f = self.file_by_id.get(s["file_id"], {})
                rel_path = f.get("path", "").replace("\\", "/")
                folder = posixpath.dirname(rel_path) or "/"
                G.add_node(
                    node_id,
                    node_type="symbol",
                    node_ref=str(sid),
                    label=s.get("name") or "Class",
                    path=s.get("qualified_name") or s.get("name") or "Class",
                    folder=folder,
                    language=f.get("language") or "Other",
                    category="symbol",
                    is_external=False,
                )
            elif kind in ("method", "constructor") and s.get("parent_id"):
                symbol_class_map[sid] = s["parent_id"]

        for e in self.sym_edges:
            src_sym_id = e.get("source_symbol_id")
            tgt_sym_id = e.get("target_symbol_id")
            weight = e.get("weight", 1)

            src_class = symbol_class_map.get(src_sym_id)
            tgt_class = symbol_class_map.get(tgt_sym_id)

            if not src_class or not tgt_class or src_class == tgt_class:
                continue

            src_node = f"c:{src_class}"
            tgt_node = f"c:{tgt_class}"

            if not G.has_node(src_node) or not G.has_node(tgt_node):
                continue

            if G.has_edge(src_node, tgt_node):
                G[src_node][tgt_node]["weight"] += weight
            else:
                G.add_edge(src_node, tgt_node, weight=weight, edge_type=e.get("edge_type", "calls"))

        return G
