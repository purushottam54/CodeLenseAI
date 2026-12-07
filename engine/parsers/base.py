"""
CodeLens AI — Abstract Base Code Extractor

All language-specific extractors (Python, JS/TS, PHP) inherit from BaseExtractor.
Guarantees consistent schema, local ID assignment, and caller resolution.
"""
from abc import ABC, abstractmethod
from typing import Dict, List, Optional, Any
from tree_sitter import Tree


class BaseExtractor(ABC):
    def __init__(self):
        self.local_id_counter = 0
        self.symbols: List[Dict[str, Any]] = []
        self.imports: List[Dict[str, Any]] = []
        self.calls: List[Dict[str, Any]] = []

    def reset(self):
        self.local_id_counter = 0
        self.symbols = []
        self.imports = []
        self.calls = []

    def next_local_id(self) -> int:
        self.local_id_counter += 1
        return self.local_id_counter

    def add_symbol(
        self,
        name: str,
        kind: str,
        start_line: int,
        end_line: int,
        loc: int,
        parent_local_id: Optional[int] = None,
        qualified_name: Optional[str] = None,
        visibility: str = "none",
        is_static: bool = False,
        is_abstract: bool = False,
        is_async: bool = False,
        return_type: Optional[str] = None,
        params: Optional[List[Dict[str, Any]]] = None,
        decorators: Optional[List[str]] = None,
        docstring: Optional[str] = None,
        extends_name: Optional[str] = None,
        implements: Optional[List[str]] = None,
    ) -> int:
        sym_id = self.next_local_id()

        # Fallback qualified name
        if not qualified_name:
            qualified_name = name

        self.symbols.append({
            "local_id": sym_id,
            "parent_local_id": parent_local_id,
            "kind": kind,
            "name": name,
            "qualified_name": qualified_name,
            "visibility": visibility,
            "is_static": is_static,
            "is_abstract": is_abstract,
            "is_async": is_async,
            "return_type": return_type,
            "params": params or [],
            "decorators": decorators or [],
            "docstring": docstring,
            "extends": extends_name,
            "implements": implements or [],
            "start_line": start_line,
            "end_line": end_line,
            "loc": loc,
        })
        return sym_id

    def add_import(
        self,
        module_path: str,
        import_type: str,
        line: int,
        names: Optional[List[Any]] = None,
        alias: Optional[str] = None,
        is_relative: bool = False,
    ):
        self.imports.append({
            "module_path": module_path,
            "names": names or [],
            "alias": alias,
            "type": import_type,
            "is_relative": is_relative,
            "line": line,
        })

    def add_call(
        self,
        callee_name: str,
        line: int,
        callee_object: Optional[str] = None,
        caller_local_id: Optional[int] = None,
    ):
        self.calls.append({
            "caller_local_id": caller_local_id,
            "callee_name": callee_name,
            "callee_object": callee_object,
            "line": line,
        })

    @abstractmethod
    def extract(self, tree: Tree, source_bytes: bytes, file_path: str) -> Dict[str, Any]:
        """
        Extract symbols, imports, and calls from the parsed AST.
        """
        pass
