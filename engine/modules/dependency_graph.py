"""
CodeLens AI — Dependency Graph Analysis Module

Resolves imports and call sites into file, folder, and symbol relationships.
Computes graph topology and network metrics (PageRank, cycles, hubs, orphans).
"""
import os
import re
import json
import posixpath
from html.parser import HTMLParser
from urllib.parse import urlparse
from typing import Dict, Any, List, Set, Tuple, Optional

try:
    from resolvers.python_resolver import PythonResolver
    from resolvers.js_resolver import JSResolver
    from resolvers.php_resolver import PHPResolver
    from resolvers.symbol_resolver import SymbolResolver
    from graph.builder import GraphBuilder
    from graph.metrics import compute_graph_metrics
except ImportError:
    from engine.resolvers.python_resolver import PythonResolver
    from engine.resolvers.js_resolver import JSResolver
    from engine.resolvers.php_resolver import PHPResolver
    from engine.resolvers.symbol_resolver import SymbolResolver
    from engine.graph.builder import GraphBuilder
    from engine.graph.metrics import compute_graph_metrics


def write_progress(progress_file: Optional[str], stage: str, percent: int):
    if not progress_file:
        return
    try:
        data = {
            "stage": stage,
            "percent": percent,
        }
        with open(progress_file, "w", encoding="utf-8") as f:
            json.dump(data, f)
    except Exception:
        pass


class FileIndex:
    def __init__(self, files: List[Dict[str, Any]], symbols: List[Dict[str, Any]], configs: Dict[str, Any]):
        self.files = files
        self.symbols = symbols
        self.configs = configs

        self.path_to_id: Dict[str, int] = {}
        self.top_dirs: Set[str] = set()
        self.symbol_qualified_to_file_id: Dict[str, int] = {}

        for f in files:
            p = f.get("path", "").replace("\\", "/").strip("/")
            self.path_to_id[p] = f["id"]
            # Also store case-insensitive fallback
            self.path_to_id[p.lower()] = f["id"]

            parts = [x for x in p.split("/") if x]
            if len(parts) > 1:
                self.top_dirs.add(parts[0])

        for s in symbols:
            qname = s.get("qualified_name")
            if qname:
                self.symbol_qualified_to_file_id[qname] = s["file_id"]
                self.symbol_qualified_to_file_id[qname.lstrip("\\")] = s["file_id"]

    def get_file_id(self, path: str) -> Optional[int]:
        clean = path.replace("\\", "/").strip("/")
        return self.path_to_id.get(clean) or self.path_to_id.get(clean.lower())

    def get_top_level_source_dirs(self) -> List[str]:
        return sorted(list(self.top_dirs))

    def get_file_id_by_symbol_qualified_name(self, qname: str) -> Optional[int]:
        clean = qname.lstrip("\\")
        return self.symbol_qualified_to_file_id.get(clean)

    def resolve_tsconfig_path(self, specifier: str) -> Optional[str]:
        tsconfig = self.configs.get("tsconfig") or {}
        comp_opts = tsconfig.get("compilerOptions") or {}
        base_url = comp_opts.get("baseUrl", "").replace("\\", "/").strip("./")
        paths = comp_opts.get("paths") or {}

        for pattern, targets in paths.items():
            if not isinstance(targets, list) or not targets:
                continue
            target = targets[0].replace("\\", "/").strip("./")

            if pattern.endswith("/*") and target.endswith("/*"):
                prefix = pattern[:-2]
                target_prefix = target[:-2]
                if specifier.startswith(prefix + "/"):
                    rel = specifier[len(prefix) + 1:]
                    resolved = posixpath.join(target_prefix, rel)
                    if base_url:
                        resolved = posixpath.join(base_url, resolved)
                    return resolved.strip("/")

            elif pattern == specifier:
                resolved = target
                if base_url:
                    resolved = posixpath.join(base_url, resolved)
                return resolved.strip("/")

        return None

    def resolve_psr4_path(self, namespace: str) -> Optional[str]:
        composer = self.configs.get("composer") or {}
        autoload = composer.get("autoload") or {}
        psr4 = autoload.get("psr-4") or {}

        for prefix, target_dir in psr4.items():
            clean_prefix = prefix.lstrip("\\")
            clean_target = target_dir.replace("\\", "/").strip("/")
            if namespace.startswith(clean_prefix):
                sub = namespace[len(clean_prefix):]
                sub_path = sub.replace("\\", "/").strip("/")
                candidate = posixpath.join(clean_target, sub_path).strip("/")
                return candidate

        return None

    def get_composer_packages(self) -> Set[str]:
        composer = self.configs.get("composer") or {}
        packages = set()
        for sec in ("require", "require-dev"):
            for k in (composer.get(sec) or {}).keys():
                if "/" in k:
                    packages.add(k)
        return packages


class _WebRefHTMLParser(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.refs: List[Tuple[str, bool]] = []  # (raw_url, allow_external_cdn)

    def handle_starttag(self, tag: str, attrs: List[Tuple[str, Optional[str]]]):
        t = tag.lower()
        attr_map = {k.lower(): (v or "") for k, v in attrs if k}
        if t == "script" and attr_map.get("src"):
            self.refs.append((attr_map["src"], True))
        elif t == "link" and attr_map.get("href"):
            rel = attr_map.get("rel", "").lower()
            if "stylesheet" in rel:
                self.refs.append((attr_map["href"], True))
        elif t == "a" and attr_map.get("href"):
            self.refs.append((attr_map["href"], False))
        elif t in ("img", "iframe", "source") and attr_map.get("src"):
            self.refs.append((attr_map["src"], False))
        elif t == "form" and attr_map.get("action"):
            self.refs.append((attr_map["action"], False))


def _extract_external_cdn_name(url_str: str) -> Optional[str]:
    try:
        u = "https:" + url_str if url_str.startswith("//") else url_str
        parsed = urlparse(u)
        host = (parsed.netloc or "").lower()
        if not host:
            return None
        path = parsed.path or ""
        m = re.search(r"/(?:ajax/libs|npm)/(@?[^/@]+(?:/[^/@]+)?)", path)
        if m:
            return m.group(1)
        if "unpkg.com" in host:
            parts = [p for p in path.split("/") if p]
            if parts:
                return parts[0].split("@")[0] or host
        return host
    except Exception:
        return None


def _collect_web_references(
    files: List[Dict[str, Any]],
    source_path: str,
    file_index: "FileIndex",
    dep_edges_map: Dict[Any, Dict[str, Any]],
    external_libs_set: Set[str],
) -> None:
    if not source_path or not os.path.isdir(source_path):
        return

    html_exts = {".html", ".htm", ".phtml", ".php"}
    css_exts = {".css", ".scss"}
    max_bytes = 1024 * 1024

    for f in files:
        try:
            rel_path = (f.get("path") or "").replace("\\", "/").strip("/")
            if not rel_path:
                continue
            ext = os.path.splitext(rel_path)[1].lower()
            if ext not in html_exts and ext not in css_exts:
                continue

            full_path = os.path.join(source_path, rel_path)
            if not os.path.isfile(full_path) or os.path.getsize(full_path) > max_bytes:
                continue

            with open(full_path, "r", encoding="utf-8", errors="ignore") as fp:
                content = fp.read()

            raw_refs: List[Tuple[str, bool]] = []
            if ext in html_exts:
                parser = _WebRefHTMLParser()
                parser.feed(content)
                raw_refs.extend(parser.refs)
            else:
                for m in re.finditer(r"""@import\s+(?:url\(\s*)?['"]([^'"]+)['"]""", content, re.IGNORECASE):
                    raw_refs.append((m.group(1), True))
                for m in re.finditer(r"""url\(\s*['"]?([^'")\s]+)['"]?\s*\)""", content, re.IGNORECASE):
                    raw_refs.append((m.group(1), False))

            src_fid = f["id"]
            src_dir = posixpath.dirname(rel_path)

            for raw_val, allow_cdn in raw_refs:
                val = (raw_val or "").strip()
                if not val or val.startswith("#"):
                    continue
                low = val.lower()
                if low.startswith(("data:", "mailto:", "tel:", "javascript:")):
                    continue

                if low.startswith(("http://", "https://", "//")):
                    if allow_cdn:
                        ext_name = _extract_external_cdn_name(val)
                        if ext_name:
                            external_libs_set.add(ext_name)
                            key = (src_fid, None, ext_name, "include")
                            if key in dep_edges_map:
                                dep_edges_map[key]["weight"] += 1
                            else:
                                dep_edges_map[key] = {
                                    "source_file_id": src_fid,
                                    "target_file_id": None,
                                    "target_external": ext_name,
                                    "edge_type": "include",
                                    "weight": 1,
                                    "is_resolved": 1,
                                    "raw_module_path": val[:500],
                                }
                    continue

                clean = val.split("?", 1)[0].split("#", 1)[0].strip()
                if not clean:
                    continue

                if clean.startswith("/"):
                    cand = posixpath.normpath(clean.lstrip("/")).strip("/")
                else:
                    cand = posixpath.normpath(posixpath.join(src_dir, clean)).strip("/")

                tgt_fid = file_index.get_file_id(cand)
                if tgt_fid and tgt_fid != src_fid:
                    key = (src_fid, tgt_fid, None, "include")
                    if key in dep_edges_map:
                        dep_edges_map[key]["weight"] += 1
                    else:
                        dep_edges_map[key] = {
                            "source_file_id": src_fid,
                            "target_file_id": tgt_fid,
                            "target_external": None,
                            "edge_type": "include",
                            "weight": 1,
                            "is_resolved": 1,
                            "raw_module_path": val[:500],
                        }
        except Exception:
            continue


def run_dependency_graph(job_data: dict) -> dict:
    opts = job_data.get("options") or {}
    progress_file = job_data.get("progress_file") or opts.get("progress_file")
    write_progress(progress_file, "Resolving imports", 15)

    files = job_data.get("files") or opts.get("files") or []
    symbols = job_data.get("symbols") or opts.get("symbols") or []
    imports = job_data.get("imports") or opts.get("imports") or []
    calls = job_data.get("calls") or opts.get("calls") or []
    configs = job_data.get("configs") or opts.get("configs") or {}

    file_index = FileIndex(files, symbols, configs)

    py_resolver = PythonResolver()
    js_resolver = JSResolver()
    php_resolver = PHPResolver()

    # Map file_id -> file_dict
    file_by_id = {f["id"]: f for f in files}

    # 1. Resolve imports into dependency_edges
    dep_edges_map: Dict[Any, Dict[str, Any]] = {}
    unresolved_count = 0
    external_libs_set: Set[str] = set()

    for imp in imports:
        src_fid = imp.get("file_id")
        src_file = file_by_id.get(src_fid)
        if not src_file:
            continue

        lang = (src_file.get("language") or "").lower()
        if lang == "python":
            res = py_resolver.resolve_import(imp, src_file, file_index)
        elif lang in ("javascript", "typescript"):
            res = js_resolver.resolve_import(imp, src_file, file_index)
        elif lang == "php":
            res = php_resolver.resolve_import(imp, src_file, file_index)
        else:
            res = {"target_file_id": None, "target_external": None, "is_resolved": False, "is_ignored": True}

        if res.get("is_ignored"):
            continue

        is_resolved = bool(res.get("is_resolved"))
        tgt_fid = res.get("target_file_id")
        tgt_ext = res.get("target_external")
        edge_type = imp.get("import_type") or "import"
        if edge_type not in ("import", "include", "require", "use"):
            edge_type = "import"

        raw_mod = imp.get("module_path") or ""

        if not is_resolved:
            unresolved_count += 1

        if tgt_ext:
            external_libs_set.add(tgt_ext)

        # For resolved edges, merge duplicates by (source, target, external, type)
        # For unresolved edges, maintain distinct raw module paths so they are all recorded
        if is_resolved:
            key = (src_fid, tgt_fid, tgt_ext, edge_type)
        else:
            key = (src_fid, None, None, edge_type, raw_mod)

        if key in dep_edges_map:
            dep_edges_map[key]["weight"] += 1
        else:
            dep_edges_map[key] = {
                "source_file_id": src_fid,
                "target_file_id": tgt_fid,
                "target_external": tgt_ext,
                "edge_type": edge_type,
                "weight": 1,
                "is_resolved": 1 if is_resolved else 0,
                "raw_module_path": raw_mod[:500],
            }

    # 1b. Collect HTML/CSS local and external CDN references
    source_path = job_data.get("source_path") or opts.get("source_path") or ""
    _collect_web_references(files, source_path, file_index, dep_edges_map, external_libs_set)

    dep_edges = list(dep_edges_map.values())

    # Map file_id -> set of resolved target file_ids (for symbol resolution)
    file_deps: Dict[int, Set[int]] = {}
    for de in dep_edges:
        if de["target_file_id"] and de["is_resolved"]:
            file_deps.setdefault(de["source_file_id"], set()).add(de["target_file_id"])

    # 2. Resolve calls and inheritance into symbol_edges
    write_progress(progress_file, "Resolving calls", 45)
    symbol_resolver = SymbolResolver(symbols, calls, file_deps)
    sym_edges = symbol_resolver.resolve()

    # 3. Build Graphs
    write_progress(progress_file, "Building graph", 65)
    builder = GraphBuilder(files, symbols, dep_edges, sym_edges)
    file_graph = builder.build_file_graph()
    folder_graph = builder.build_folder_graph()
    class_graph = builder.build_class_graph()

    # Extract folder edges for database & UI
    folder_edges = []
    for u, v, data in folder_graph.edges(data=True):
        src_ref = folder_graph.nodes[u].get("node_ref", u[2:])
        tgt_ref = folder_graph.nodes[v].get("node_ref", v[2:])
        folder_edges.append({
            "source_folder": src_ref,
            "target_folder": tgt_ref,
            "weight": data.get("weight", 1),
        })

    # 4. Compute Metrics & Cycles
    write_progress(progress_file, "Computing metrics", 80)
    file_metrics, file_cycles = compute_graph_metrics(file_graph, cycle_type="file")
    folder_metrics, folder_cycles = compute_graph_metrics(folder_graph, cycle_type="folder")
    class_metrics, class_cycles = compute_graph_metrics(class_graph, cycle_type="class")

    all_metrics = file_metrics + folder_metrics + class_metrics
    all_cycles = file_cycles + folder_cycles + class_cycles

    write_progress(progress_file, "Saving", 95)

    summary = {
        "total_edges": len(dep_edges) + len(sym_edges),
        "file_edges": len(dep_edges),
        "symbol_edges": len(sym_edges),
        "folder_edges": len(folder_edges),
        "cycle_count": len(all_cycles),
        "unresolved_imports": unresolved_count,
        "external_libraries": len(external_libs_set),
    }

    return {
        "ok": True,
        "file_edges": dep_edges,
        "symbol_edges": sym_edges,
        "folder_edges": folder_edges,
        "metrics": all_metrics,
        "cycles": all_cycles,
        "summary": summary,
    }
