"""
CodeLens AI — Python AST Extractor (Tree-sitter)

Extracts:
- Classes (inheritance, bases, docstrings)
- Functions & Methods (async, static/class/property decorators, typed parameters, returns, docstrings)
- Module-level constants (UPPER_CASE assignments)
- Imports (import, import as, from import with relative indicators)
- Call sites (identifier and attribute calls e.g. self.save(), with caller_local_id tracking)
"""
import re
from typing import Dict, Any, List, Optional, Tuple
from tree_sitter import Tree, Node

try:
    from parsers.base import BaseExtractor
    from common.ast_utils import (
        node_text,
        node_line_range,
        find_child_by_type,
        find_children_by_type,
        clean_docstring,
        truncate_text,
    )
except ImportError:
    from engine.parsers.base import BaseExtractor
    from engine.common.ast_utils import (
        node_text,
        node_line_range,
        find_child_by_type,
        find_children_by_type,
        clean_docstring,
        truncate_text,
    )

CONST_NAME_REGEX = re.compile(r"^[A-Z][A-Z0-9_]{1,60}$")


class PythonExtractor(BaseExtractor):
    def __init__(self):
        super().__init__()
        self.source_bytes = b""
        self.module_qualifier = ""

    def extract(self, tree: Tree, source_bytes: bytes, file_path: str) -> Dict[str, Any]:
        self.reset()
        self.source_bytes = source_bytes

        # Derive module qualifier from file path, e.g. 'app/models/user.py' -> 'app.models.user'
        clean_path = file_path.replace("\\", "/").rstrip("/")
        if clean_path.endswith(".py"):
            clean_path = clean_path[:-3]
        parts = [p for p in clean_path.split("/") if p and p not in (".", "..")]
        self.module_qualifier = ".".join(parts) if parts else "module"

        root = tree.root_node
        self._traverse_scope(root, parent_sym_id=None, current_qualifier=self.module_qualifier)

        return {
            "symbols": self.symbols,
            "imports": self.imports,
            "calls": self.calls,
        }

    def _traverse_scope(self, scope_node: Node, parent_sym_id: Optional[int], current_qualifier: str):
        """
        Traverse children of a scope node (module root or class body block).
        """
        for child in scope_node.children:
            node_type = child.type

            # 1. Imports at any level
            if node_type == "import_statement":
                self._handle_import(child)
                continue
            elif node_type == "import_from_statement":
                self._handle_import_from(child)
                continue

            # 2. Decorated definitions (@deco class ... or @deco def ...)
            decorators = []
            target_node = child
            if node_type == "decorated_definition":
                for sub in child.children:
                    if sub.type == "decorator":
                        dec_txt = node_text(sub, self.source_bytes).strip().lstrip("@")
                        if dec_txt:
                            decorators.append(dec_txt)
                    elif sub.type in ("class_definition", "function_definition"):
                        target_node = sub

            # 3. Class definition
            if target_node.type == "class_definition":
                self._handle_class(target_node, decorators, parent_sym_id, current_qualifier)
                continue

            # 4. Function / Method definition
            if target_node.type == "function_definition":
                self._handle_function(target_node, decorators, parent_sym_id, current_qualifier)
                continue

            # 5. Top-level Constants
            if parent_sym_id is None and node_type in ("expression_statement", "assignment"):
                self._handle_constant(child, current_qualifier)

            # 6. Global calls at file scope
            if parent_sym_id is None and node_type in ("expression_statement", "call"):
                self._extract_calls(child, caller_sym_id=None)

    def _handle_class(
        self,
        class_node: Node,
        decorators: List[str],
        parent_sym_id: Optional[int],
        current_qualifier: str,
    ):
        name_node = find_child_by_type(class_node, "identifier")
        class_name = node_text(name_node, self.source_bytes) if name_node else "AnonymousClass"
        start_line, end_line, loc = node_line_range(class_node)

        qual_name = f"{current_qualifier}.{class_name}" if current_qualifier else class_name

        # Bases / Superclasses
        extends_name = None
        implements: List[str] = []
        args_node = find_child_by_type(class_node, "argument_list")
        if args_node:
            bases = []
            for arg_child in args_node.children:
                if arg_child.type in ("identifier", "attribute"):
                    base_str = node_text(arg_child, self.source_bytes)
                    if base_str:
                        bases.append(base_str)
            if bases:
                extends_name = bases[0]
                if len(bases) > 1:
                    implements = bases[1:]

        # Docstring
        docstring = self._extract_docstring(class_node)

        class_sym_id = self.add_symbol(
            name=class_name,
            kind="class",
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=parent_sym_id,
            qualified_name=qual_name,
            visibility="public",
            decorators=decorators,
            docstring=docstring,
            extends_name=extends_name,
            implements=implements,
        )

        # Walk class body
        body_node = find_child_by_type(class_node, "block")
        if body_node:
            self._traverse_scope(body_node, parent_sym_id=class_sym_id, current_qualifier=qual_name)

    def _handle_function(
        self,
        fn_node: Node,
        decorators: List[str],
        parent_sym_id: Optional[int],
        current_qualifier: str,
    ):
        name_node = find_child_by_type(fn_node, "identifier")
        fn_name = node_text(name_node, self.source_bytes) if name_node else "anonymous"
        start_line, end_line, loc = node_line_range(fn_node)

        qual_name = f"{current_qualifier}.{fn_name}" if current_qualifier else fn_name

        # Check async
        is_async = any(c.type == "async" for c in fn_node.children) or (
            fn_node.parent and fn_node.parent.type == "decorated_definition" and any(c.type == "async" for c in fn_node.parent.children)
        )

        # Static / Class / Property heuristics
        is_static = any(d in ("staticmethod", "classmethod") for d in decorators)
        is_property = "property" in decorators

        # Parameters
        params: List[Dict[str, Any]] = []
        is_method = False
        params_node = find_child_by_type(fn_node, "parameters")
        if params_node:
            params, is_method = self._parse_parameters(params_node)

        # If inside a class, treat as method or constructor
        if parent_sym_id is not None:
            if fn_name in ("__init__", "__new__"):
                kind = "constructor"
            elif is_property:
                kind = "property"
            else:
                kind = "method"
        else:
            kind = "function"

        # Visibility heuristic
        if fn_name.startswith("__") and not fn_name.endswith("__"):
            visibility = "private"
        elif fn_name.startswith("_") and not fn_name.endswith("__"):
            visibility = "protected"
        else:
            visibility = "public"

        # Return type
        return_type = None
        type_node = find_child_by_type(fn_node, "type")
        if type_node:
            return_type = node_text(type_node, self.source_bytes).strip()

        # Docstring
        docstring = self._extract_docstring(fn_node)

        fn_sym_id = self.add_symbol(
            name=fn_name,
            kind=kind,
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=parent_sym_id,
            qualified_name=qual_name,
            visibility=visibility,
            is_static=is_static,
            is_async=is_async,
            return_type=return_type,
            params=params,
            decorators=decorators,
            docstring=docstring,
        )

        # Extract calls inside function body
        body_node = find_child_by_type(fn_node, "block")
        if body_node:
            self._extract_calls(body_node, caller_sym_id=fn_sym_id)
            # Support nested functions inside function body
            for child in body_node.children:
                if child.type in ("function_definition", "decorated_definition"):
                    self._traverse_scope(body_node, parent_sym_id=fn_sym_id, current_qualifier=qual_name)
                    break

    def _parse_parameters(self, params_node: Node) -> Tuple[List[Dict[str, Any]], bool]:
        params: List[Dict[str, Any]] = []
        is_method = False

        idx = 0
        for child in params_node.children:
            if child.type in (",", "(", ")"):
                continue

            p_name = ""
            p_type = None
            p_default = None
            is_variadic = False

            if child.type == "identifier":
                p_name = node_text(child, self.source_bytes)
            elif child.type == "typed_parameter":
                id_node = find_child_by_type(child, "identifier")
                p_name = node_text(id_node, self.source_bytes) if id_node else ""
                t_node = find_child_by_type(child, "type")
                if t_node:
                    p_type = node_text(t_node, self.source_bytes)
            elif child.type == "default_parameter":
                id_node = find_child_by_type(child, "identifier")
                p_name = node_text(id_node, self.source_bytes) if id_node else ""
                # Default expression
                val_node = child.children[-1] if len(child.children) > 1 else None
                if val_node:
                    p_default = truncate_text(node_text(val_node, self.source_bytes), 100)
            elif child.type == "typed_default_parameter":
                id_node = find_child_by_type(child, "identifier")
                p_name = node_text(id_node, self.source_bytes) if id_node else ""
                t_node = find_child_by_type(child, "type")
                if t_node:
                    p_type = node_text(t_node, self.source_bytes)
                val_node = child.children[-1] if len(child.children) > 1 else None
                if val_node:
                    p_default = truncate_text(node_text(val_node, self.source_bytes), 100)
            elif child.type == "list_splat_pattern":  # *args
                id_node = find_child_by_type(child, "identifier")
                p_name = "*" + (node_text(id_node, self.source_bytes) if id_node else "args")
                is_variadic = True
            elif child.type == "dictionary_splat_pattern":  # **kwargs
                id_node = find_child_by_type(child, "identifier")
                p_name = "**" + (node_text(id_node, self.source_bytes) if id_node else "kwargs")
                is_variadic = True

            if p_name:
                if idx == 0 and p_name in ("self", "cls"):
                    is_method = True
                params.append({
                    "name": p_name,
                    "type": p_type,
                    "default": p_default,
                    "variadic": is_variadic,
                })
                idx += 1

        return params, is_method

    def _extract_docstring(self, def_node: Node) -> Optional[str]:
        body = find_child_by_type(def_node, "block")
        if not body:
            return None
        for child in body.children:
            if child.type == "expression_statement":
                str_node = find_child_by_type(child, "string")
                if str_node:
                    raw = node_text(str_node, self.source_bytes)
                    return clean_docstring(raw, 500)
            elif child.type not in ("comment", "\n"):
                break
        return None

    def _handle_constant(self, node: Node, current_qualifier: str):
        assign_node = node if node.type == "assignment" else find_child_by_type(node, "assignment")
        if not assign_node:
            return
        left = assign_node.child_by_field_name("left") or assign_node.children[0]
        if left and left.type == "identifier":
            var_name = node_text(left, self.source_bytes)
            if CONST_NAME_REGEX.match(var_name):
                start_line, end_line, loc = node_line_range(assign_node)
                self.add_symbol(
                    name=var_name,
                    kind="constant",
                    start_line=start_line,
                    end_line=end_line,
                    loc=loc,
                    qualified_name=f"{current_qualifier}.{var_name}",
                    visibility="public",
                )

    def _handle_import(self, imp_node: Node):
        line = imp_node.start_point[0] + 1
        for child in imp_node.children:
            if child.type == "dotted_name":
                mod_name = node_text(child, self.source_bytes)
                self.add_import(module_path=mod_name, import_type="import", line=line)
            elif child.type == "aliased_import":
                name_child = child.child_by_field_name("name") or child.children[0]
                alias_child = child.child_by_field_name("alias") or child.children[-1]
                mod_name = node_text(name_child, self.source_bytes)
                alias_name = node_text(alias_child, self.source_bytes) if alias_child != name_child else None
                self.add_import(module_path=mod_name, alias=alias_name, import_type="import", line=line)

    def _handle_import_from(self, imp_node: Node):
        line = imp_node.start_point[0] + 1

        mod_child = imp_node.child_by_field_name("module_name")
        raw_mod = node_text(mod_child, self.source_bytes) if mod_child else ""

        # Check for relative dots
        is_rel = False
        dots = ""
        for c in imp_node.children:
            if c.type == "relative_import" or c.type == ".":
                dots += node_text(c, self.source_bytes)
                is_rel = True

        module_path = (dots + raw_mod) if dots else raw_mod
        if not module_path:
            module_path = "."
            is_rel = True

        names: List[str] = []
        for c in imp_node.children:
            if c.type == "dotted_name" and c != mod_child:
                names.append(node_text(c, self.source_bytes))
            elif c.type == "aliased_import":
                alias_txt = node_text(c, self.source_bytes)
                names.append(alias_txt)

        self.add_import(
            module_path=module_path,
            names=names,
            import_type="from_import",
            is_relative=is_rel,
            line=line,
        )

    def _extract_calls(self, container_node: Node, caller_sym_id: Optional[int]):
        """
        Iteratively walk container node and extract function/method calls.
        """
        stack = [container_node]
        while stack:
            curr = stack.pop()

            if curr.type == "call":
                fn_child = curr.child_by_field_name("function") or curr.children[0]
                line = curr.start_point[0] + 1

                if fn_child.type == "identifier":
                    callee_name = node_text(fn_child, self.source_bytes)
                    self.add_call(
                        callee_name=callee_name,
                        callee_object=None,
                        line=line,
                        caller_local_id=caller_sym_id,
                    )
                elif fn_child.type == "attribute":
                    obj_child = fn_child.child_by_field_name("object") or fn_child.children[0]
                    attr_child = fn_child.child_by_field_name("attribute") or fn_child.children[-1]
                    callee_obj = node_text(obj_child, self.source_bytes)
                    callee_name = node_text(attr_child, self.source_bytes)
                    self.add_call(
                        callee_name=callee_name,
                        callee_object=callee_obj,
                        line=line,
                        caller_local_id=caller_sym_id,
                    )

            # Avoid descending into nested function definitions while extracting calls for outer scope
            for child in reversed(curr.children):
                if curr == container_node or child.type not in ("function_definition", "class_definition"):
                    stack.append(child)
