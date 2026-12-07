"""
CodeLens AI — Symbol Edge and Call Resolver

Resolves raw call sites and inheritance data into symbol-level relationships:
- Inheritance (extends, implements, uses_trait)
- Self/this method calls with cycle-safe class hierarchy traversal
- Direct function calls in current or imported modules
- Unknown object method calls with strict disambiguation (no guessing)
- Instantiations (new Foo)
"""
from typing import Dict, Any, List, Set, Tuple, Optional
from ..graph.builtins import is_builtin_call


class SymbolResolver:
    def __init__(
        self,
        symbols: List[Dict[str, Any]],
        calls: List[Dict[str, Any]],
        file_deps: Dict[int, Set[int]],  # file_id -> set of target_file_ids
    ):
        self.symbols = symbols
        self.calls = calls
        self.file_deps = file_deps

        # In-memory indexes
        self.symbol_by_id: Dict[int, Dict[str, Any]] = {}
        self.symbols_by_file: Dict[int, List[Dict[str, Any]]] = {}
        self.symbols_by_name: Dict[str, List[Dict[str, Any]]] = {}
        self.classes_by_name: Dict[str, List[Dict[str, Any]]] = {}
        self.class_methods: Dict[Tuple[int, str], int] = {}  # (class_id, method_name) -> symbol_id
        self.class_extends: Dict[int, int] = {}  # class_id -> parent_class_id

        self._build_indexes()

    def _build_indexes(self):
        for s in self.symbols:
            sid = s["id"]
            fid = s["file_id"]
            name = s.get("name") or ""
            kind = s.get("kind") or ""

            self.symbol_by_id[sid] = s
            self.symbols_by_file.setdefault(fid, []).append(s)
            self.symbols_by_name.setdefault(name, []).append(s)

            if kind in ("class", "interface", "trait"):
                self.classes_by_name.setdefault(name, []).append(s)

            if kind in ("method", "constructor") and s.get("parent_id"):
                self.class_methods[(s["parent_id"], name)] = sid

    def resolve(self) -> List[Dict[str, Any]]:
        edges_map: Dict[Tuple[int, int, str], Dict[str, Any]] = {}

        # 1. Resolve extends, implements, uses_trait
        self._resolve_inheritance(edges_map)

        # 2. Resolve call sites
        self._resolve_calls(edges_map)

        return list(edges_map.values())

    def _resolve_inheritance(self, edges_map: Dict[Tuple[int, int, str], Dict[str, Any]]):
        for s in self.symbols:
            sid = s["id"]
            fid = s["file_id"]
            kind = s.get("kind")

            if kind not in ("class", "interface", "trait"):
                continue

            # A. extends_name
            extends_name = s.get("extends_name")
            if extends_name:
                parent_sym = self._find_symbol_in_scope(extends_name, fid, ("class", "interface"))
                if parent_sym and parent_sym["id"] != sid:
                    pid = parent_sym["id"]
                    self.class_extends[sid] = pid
                    key = (sid, pid, "extends")
                    edges_map[key] = {
                        "source_symbol_id": sid,
                        "target_symbol_id": pid,
                        "edge_type": "extends",
                        "weight": 1,
                        "confidence": "high",
                    }

            # B. implements_json
            impl_json = s.get("implements_json")
            if impl_json:
                names = []
                try:
                    import json
                    parsed = json.loads(impl_json)
                    if isinstance(parsed, list):
                        names = parsed
                except Exception:
                    pass

                for iface_name in names:
                    iface_sym = self._find_symbol_in_scope(iface_name, fid, ("interface",))
                    if iface_sym and iface_sym["id"] != sid:
                        iid = iface_sym["id"]
                        key = (sid, iid, "implements")
                        edges_map[key] = {
                            "source_symbol_id": sid,
                            "target_symbol_id": iid,
                            "edge_type": "implements",
                            "weight": 1,
                            "confidence": "high",
                        }

    def _resolve_calls(self, edges_map: Dict[Tuple[int, int, str], Dict[str, Any]]):
        for call in self.calls:
            caller_id = call.get("caller_symbol_id")
            if not caller_id or caller_id not in self.symbol_by_id:
                continue

            callee_name = (call.get("callee_name") or "").strip()
            if not callee_name or is_builtin_call(callee_name):
                continue

            callee_obj = (call.get("callee_object") or "").strip()
            caller_sym = self.symbol_by_id[caller_id]
            caller_file_id = caller_sym.get("file_id")

            # Case A: self / this / $this
            if callee_obj.lower() in ("self", "this", "$this"):
                target_sym_id = self._find_method_in_class_hierarchy(caller_sym, callee_name)
                if target_sym_id:
                    self._add_or_weight_edge(edges_map, caller_id, target_sym_id, "calls", "high")
                continue

            # Case B: instantiates (new Foo)
            if callee_name in self.classes_by_name and (not callee_obj or callee_obj == "new"):
                target_class = self._find_symbol_in_scope(callee_name, caller_file_id, ("class",))
                if target_class:
                    self._add_or_weight_edge(edges_map, caller_id, target_class["id"], "instantiates", "high")
                    continue

            # Case C: Static class call: Foo::bar() or ClassName.bar()
            if callee_obj and callee_obj in self.classes_by_name:
                target_class = self._find_symbol_in_scope(callee_obj, caller_file_id, ("class", "interface"))
                if target_class:
                    target_method_id = self.class_methods.get((target_class["id"], callee_name))
                    if target_method_id:
                        self._add_or_weight_edge(edges_map, caller_id, target_method_id, "calls", "high")
                        continue

            # Case D: Plain function call foo() without callee_obj
            if not callee_obj:
                # 1. Look in same file
                target_fn = self._find_function_in_file(callee_name, caller_file_id)
                if target_fn:
                    self._add_or_weight_edge(edges_map, caller_id, target_fn["id"], "calls", "medium")
                    continue

                # 2. Look in imported files
                imported_fn = self._find_function_in_imported_files(callee_name, caller_file_id)
                if imported_fn:
                    self._add_or_weight_edge(edges_map, caller_id, imported_fn["id"], "calls", "medium")
                    continue

            # Case E: Unknown object method call obj.method()
            if callee_obj and callee_obj.lower() not in ("self", "this", "$this"):
                # Search for symbols named callee_name in files imported by caller_file_id
                candidates = self._find_method_candidates_in_imported_files(callee_name, caller_file_id)
                if len(candidates) == 1:
                    # Exactly one candidate found -> confidence low
                    self._add_or_weight_edge(edges_map, caller_id, candidates[0]["id"], "calls", "low")
                # If multiple candidates (>1) or 0 -> NEVER GUESS, create NO edge

    def _find_method_in_class_hierarchy(self, caller_sym: Dict[str, Any], method_name: str) -> Optional[int]:
        class_id = None
        if caller_sym.get("kind") in ("method", "constructor"):
            class_id = caller_sym.get("parent_id")
        elif caller_sym.get("kind") in ("class", "interface", "trait"):
            class_id = caller_sym["id"]

        if not class_id:
            return None

        # Cycle-safe class hierarchy walk
        curr: Optional[int] = class_id
        visited: Set[int] = set()

        while curr and curr not in visited:
            visited.add(curr)
            if (curr, method_name) in self.class_methods:
                return self.class_methods[(curr, method_name)]
            curr = self.class_extends.get(curr)

        return None

    def _find_symbol_in_scope(
        self,
        name: str,
        caller_file_id: int,
        kinds: Tuple[str, ...],
    ) -> Optional[Dict[str, Any]]:
        # 1. Current file
        for s in self.symbols_by_file.get(caller_file_id, []):
            if s.get("name") == name and s.get("kind") in kinds:
                return s

        # 2. Imported files
        imported_file_ids = self.file_deps.get(caller_file_id, set())
        for ifid in imported_file_ids:
            for s in self.symbols_by_file.get(ifid, []):
                if s.get("name") == name and s.get("kind") in kinds:
                    return s

        # 3. Global lookup if unique
        matches = [s for s in self.classes_by_name.get(name, []) if s.get("kind") in kinds]
        if len(matches) == 1:
            return matches[0]

        return None

    def _find_function_in_file(self, name: str, file_id: int) -> Optional[Dict[str, Any]]:
        for s in self.symbols_by_file.get(file_id, []):
            if s.get("name") == name and s.get("kind") == "function":
                return s
        return None

    def _find_function_in_imported_files(self, name: str, file_id: int) -> Optional[Dict[str, Any]]:
        imported_file_ids = self.file_deps.get(file_id, set())
        candidates = []
        for ifid in imported_file_ids:
            for s in self.symbols_by_file.get(ifid, []):
                if s.get("name") == name and s.get("kind") == "function":
                    candidates.append(s)
        return candidates[0] if len(candidates) == 1 else None

    def _find_method_candidates_in_imported_files(self, name: str, file_id: int) -> List[Dict[str, Any]]:
        imported_file_ids = self.file_deps.get(file_id, set())
        candidates = []
        for ifid in imported_file_ids:
            for s in self.symbols_by_file.get(ifid, []):
                if s.get("name") == name and s.get("kind") in ("method", "function"):
                    candidates.append(s)
        return candidates

    def _add_or_weight_edge(
        self,
        edges_map: Dict[Tuple[int, int, str], Dict[str, Any]],
        source_id: int,
        target_id: int,
        edge_type: str,
        confidence: str,
    ):
        if source_id == target_id:
            return  # Skip self-call loops

        key = (source_id, target_id, edge_type)
        if key in edges_map:
            edges_map[key]["weight"] += 1
        else:
            edges_map[key] = {
                "source_symbol_id": source_id,
                "target_symbol_id": target_id,
                "edge_type": edge_type,
                "weight": 1,
                "confidence": confidence,
            }
