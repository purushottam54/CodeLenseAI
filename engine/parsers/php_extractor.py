"""
CodeLens AI — PHP AST Extractor (Tree-sitter)

Extracts:
- Namespaces & Use statements (imports with type='use')
- Classes, Abstract/Final classes, Interfaces, Traits, Enums
- Methods (visibility, static, abstract, return types, docstrings)
- Constructors (promoted properties extracted as class properties & parameters)
- Class properties and constants
- Standalone functions
- File inclusions (require, require_once, include, include_once)
- Call sites (function calls, $this->method(), Class::staticMethod(), new Foo())
"""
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


class PHPExtractor(BaseExtractor):
    def __init__(self):
        super().__init__()
        self.source_bytes = b""
        self.current_namespace = ""

    def extract(self, tree: Tree, source_bytes: bytes, file_path: str) -> Dict[str, Any]:
        self.reset()
        self.source_bytes = source_bytes
        self.current_namespace = ""

        root = tree.root_node
        self._traverse_scope(root, parent_sym_id=None)

        return {
            "symbols": self.symbols,
            "imports": self.imports,
            "calls": self.calls,
        }

    def _traverse_scope(self, scope_node: Node, parent_sym_id: Optional[int]):
        for child in scope_node.children:
            self._process_node(child, parent_sym_id)

    def _process_node(self, node: Node, parent_sym_id: Optional[int]):
        ntype = node.type

        # 1. Namespace definition
        if ntype == "namespace_definition":
            self._handle_namespace(node)
            return

        # 2. Namespace Use Declaration (Imports)
        if ntype == "namespace_use_declaration":
            self._handle_use_declaration(node)
            return

        # 3. Class declaration
        if ntype == "class_declaration":
            self._handle_class(node, parent_sym_id)
            return

        # 4. Interface declaration
        if ntype == "interface_declaration":
            self._handle_interface(node, parent_sym_id)
            return

        # 5. Trait declaration
        if ntype == "trait_declaration":
            self._handle_trait(node, parent_sym_id)
            return

        # 6. Enum declaration
        if ntype == "enum_declaration":
            self._handle_enum(node, parent_sym_id)
            return

        # 7. Function definition (file or namespace scope)
        if ntype == "function_definition":
            self._handle_function(node, parent_sym_id)
            return

        # 8. Include / Require expressions
        if ntype in (
            "require_expression",
            "require_once_expression",
            "include_expression",
            "include_once_expression",
        ):
            self._handle_include_expression(node)
            return

        # 9. Expressions at file/namespace scope
        if parent_sym_id is None and ntype == "expression_statement":
            self._extract_calls(node, caller_sym_id=None)

    def _handle_namespace(self, ns_node: Node):
        name_node = find_child_by_type(ns_node, ("namespace_name", "qualified_name", "name"))
        if name_node:
            self.current_namespace = node_text(name_node, self.source_bytes).strip("\\")

        # In case namespace has a body block: namespace Foo { ... }
        body = find_child_by_type(ns_node, "compound_statement")
        if body:
            self._traverse_scope(body, parent_sym_id=None)

    def _handle_use_declaration(self, use_node: Node):
        line = use_node.start_point[0] + 1
        for child in use_node.children:
            if child.type in ("namespace_use_clause", "use_clause"):
                name_child = child.child_by_field_name("name") or find_child_by_type(child, ("qualified_name", "name"))
                if not name_child:
                    continue
                raw_mod = node_text(name_child, self.source_bytes)
                alias_child = child.child_by_field_name("alias")
                alias_str = node_text(alias_child, self.source_bytes) if alias_child else None

                self.add_import(
                    module_path=raw_mod,
                    alias=alias_str,
                    import_type="use",
                    is_relative=False,
                    line=line,
                )

    def _handle_class(self, class_node: Node, parent_sym_id: Optional[int]):
        name_node = class_node.child_by_field_name("name") or find_child_by_type(class_node, "name")
        class_name = node_text(name_node, self.source_bytes) if name_node else "AnonymousClass"
        start_line, end_line, loc = node_line_range(class_node)

        qual_name = f"{self.current_namespace}\\{class_name}" if self.current_namespace else class_name

        is_abstract = any(c.type == "abstract_modifier" for c in class_node.children)
        is_final = any(c.type == "final_modifier" for c in class_node.children)

        decorators = ["final"] if is_final else []

        # Extends & Implements
        extends_name = None
        implements: List[str] = []

        base_clause = find_child_by_type(class_node, "base_clause")
        if base_clause:
            b_name = base_clause.child_by_field_name("name") or find_child_by_type(base_clause, ("name", "qualified_name"))
            if b_name:
                extends_name = node_text(b_name, self.source_bytes)

        if_clause = find_child_by_type(class_node, "class_interface_clause")
        if if_clause:
            for c in if_clause.children:
                if c.type in ("name", "qualified_name"):
                    implements.append(node_text(c, self.source_bytes))

        docstring = self._find_leading_docstring(class_node)

        class_sym_id = self.add_symbol(
            name=class_name,
            kind="class",
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=parent_sym_id,
            qualified_name=qual_name,
            visibility="public",
            is_abstract=is_abstract,
            extends_name=extends_name,
            implements=implements,
            decorators=decorators,
            docstring=docstring,
        )

        body_node = find_child_by_type(class_node, "declaration_list")
        if body_node:
            for member in body_node.children:
                if member.type == "method_declaration":
                    self._handle_method(member, class_sym_id, qual_name)
                elif member.type == "property_declaration":
                    self._handle_property(member, class_sym_id, qual_name)
                elif member.type == "const_declaration":
                    self._handle_class_const(member, class_sym_id, qual_name)
                elif member.type == "use_declaration":
                    self._handle_trait_use_in_class(member, class_sym_id)

    def _handle_interface(self, if_node: Node, parent_sym_id: Optional[int]):
        name_node = if_node.child_by_field_name("name") or find_child_by_type(if_node, "name")
        if_name = node_text(name_node, self.source_bytes) if name_node else "Interface"
        start_line, end_line, loc = node_line_range(if_node)
        qual_name = f"{self.current_namespace}\\{if_name}" if self.current_namespace else if_name

        implements: List[str] = []
        base_clause = find_child_by_type(if_node, "interface_base_clause")
        if base_clause:
            for c in base_clause.children:
                if c.type in ("name", "qualified_name"):
                    implements.append(node_text(c, self.source_bytes))

        docstring = self._find_leading_docstring(if_node)

        if_sym_id = self.add_symbol(
            name=if_name,
            kind="interface",
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=parent_sym_id,
            qualified_name=qual_name,
            visibility="public",
            implements=implements,
            docstring=docstring,
        )

        body_node = find_child_by_type(if_node, "declaration_list")
        if body_node:
            for member in body_node.children:
                if member.type == "method_declaration":
                    self._handle_method(member, if_sym_id, qual_name)

    def _handle_trait(self, trait_node: Node, parent_sym_id: Optional[int]):
        name_node = trait_node.child_by_field_name("name") or find_child_by_type(trait_node, "name")
        trait_name = node_text(name_node, self.source_bytes) if name_node else "Trait"
        start_line, end_line, loc = node_line_range(trait_node)
        qual_name = f"{self.current_namespace}\\{trait_name}" if self.current_namespace else trait_name

        docstring = self._find_leading_docstring(trait_node)

        trait_sym_id = self.add_symbol(
            name=trait_name,
            kind="trait",
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=parent_sym_id,
            qualified_name=qual_name,
            visibility="public",
            docstring=docstring,
        )

        body_node = find_child_by_type(trait_node, "declaration_list")
        if body_node:
            for member in body_node.children:
                if member.type == "method_declaration":
                    self._handle_method(member, trait_sym_id, qual_name)

    def _handle_enum(self, enum_node: Node, parent_sym_id: Optional[int]):
        name_node = enum_node.child_by_field_name("name") or find_child_by_type(enum_node, "name")
        enum_name = node_text(name_node, self.source_bytes) if name_node else "Enum"
        start_line, end_line, loc = node_line_range(enum_node)
        qual_name = f"{self.current_namespace}\\{enum_name}" if self.current_namespace else enum_name

        docstring = self._find_leading_docstring(enum_node)

        self.add_symbol(
            name=enum_name,
            kind="enum",
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=parent_sym_id,
            qualified_name=qual_name,
            visibility="public",
            docstring=docstring,
        )

    def _handle_method(self, method_node: Node, class_sym_id: int, class_qualifier: str):
        name_node = method_node.child_by_field_name("name") or find_child_by_type(method_node, "name")
        method_name = node_text(name_node, self.source_bytes) if name_node else "method"
        start_line, end_line, loc = node_line_range(method_node)
        qual_name = f"{class_qualifier}::{method_name}"

        # Modifiers
        visibility = "public"
        is_static = False
        is_abstract = False

        for c in method_node.children:
            if c.type == "visibility_modifier":
                visibility = node_text(c, self.source_bytes).strip()
            elif c.type == "static_modifier":
                is_static = True
            elif c.type == "abstract_modifier":
                is_abstract = True

        kind = "constructor" if method_name == "__construct" else "method"

        # Parameters & Promoted Properties
        params: List[Dict[str, Any]] = []
        p_node = find_child_by_type(method_node, "formal_parameters")
        if p_node:
            params = self._parse_parameters(p_node, class_sym_id, class_qualifier, is_constructor=(kind == "constructor"))

        # Return type
        return_type = None
        type_node = find_child_by_type(method_node, "return_type")
        if type_node:
            return_type = node_text(type_node, self.source_bytes).lstrip(":").strip()

        docstring = self._find_leading_docstring(method_node)

        method_sym_id = self.add_symbol(
            name=method_name,
            kind=kind,
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=class_sym_id,
            qualified_name=qual_name,
            visibility=visibility,
            is_static=is_static,
            is_abstract=is_abstract,
            return_type=return_type,
            params=params,
            docstring=docstring,
        )

        # Extract calls in method body
        body_node = find_child_by_type(method_node, "compound_statement")
        if body_node:
            self._extract_calls(body_node, caller_sym_id=method_sym_id)

    def _handle_property(self, prop_node: Node, class_sym_id: int, class_qualifier: str):
        visibility = "public"
        is_static = False
        prop_type = None

        for c in prop_node.children:
            if c.type == "visibility_modifier":
                visibility = node_text(c, self.source_bytes).strip()
            elif c.type == "static_modifier":
                is_static = True
            elif c.type in ("type_list", "primitive_type", "named_type", "optional_type"):
                prop_type = node_text(c, self.source_bytes).strip()

        start_line, end_line, loc = node_line_range(prop_node)

        for elem in find_children_by_type(prop_node, "property_element"):
            name_node = find_child_by_type(elem, "variable_name")
            if name_node:
                p_name = node_text(name_node, self.source_bytes).lstrip("$")
                self.add_symbol(
                    name=p_name,
                    kind="property",
                    start_line=start_line,
                    end_line=end_line,
                    loc=loc,
                    parent_local_id=class_sym_id,
                    qualified_name=f"{class_qualifier}::${p_name}",
                    visibility=visibility,
                    is_static=is_static,
                    return_type=prop_type,
                )

    def _handle_class_const(self, const_node: Node, class_sym_id: int, class_qualifier: str):
        visibility = "public"
        for c in const_node.children:
            if c.type == "visibility_modifier":
                visibility = node_text(c, self.source_bytes).strip()

        start_line, end_line, loc = node_line_range(const_node)

        for elem in find_children_by_type(const_node, "const_element"):
            name_node = elem.child_by_field_name("name") or find_child_by_type(elem, "name")
            if name_node:
                c_name = node_text(name_node, self.source_bytes)
                self.add_symbol(
                    name=c_name,
                    kind="constant",
                    start_line=start_line,
                    end_line=end_line,
                    loc=loc,
                    parent_local_id=class_sym_id,
                    qualified_name=f"{class_qualifier}::{c_name}",
                    visibility=visibility,
                )

    def _handle_trait_use_in_class(self, use_node: Node, class_sym_id: int):
        # class Foo { use TraitA, TraitB; }
        for c in use_node.children:
            if c.type in ("name", "qualified_name"):
                trait_name = node_text(c, self.source_bytes)
                # Attach used trait name to class decorators
                for sym in self.symbols:
                    if sym["local_id"] == class_sym_id:
                        sym["decorators"].append(f"use {trait_name}")
                        break

    def _handle_function(self, fn_node: Node, parent_sym_id: Optional[int]):
        name_node = fn_node.child_by_field_name("name") or find_child_by_type(fn_node, "name")
        fn_name = node_text(name_node, self.source_bytes) if name_node else "function"
        start_line, end_line, loc = node_line_range(fn_node)
        qual_name = f"{self.current_namespace}\\{fn_name}" if self.current_namespace else fn_name

        params: List[Dict[str, Any]] = []
        p_node = find_child_by_type(fn_node, "formal_parameters")
        if p_node:
            params = self._parse_parameters(p_node, None, qual_name, is_constructor=False)

        return_type = None
        type_node = find_child_by_type(fn_node, "return_type")
        if type_node:
            return_type = node_text(type_node, self.source_bytes).lstrip(":").strip()

        docstring = self._find_leading_docstring(fn_node)

        fn_sym_id = self.add_symbol(
            name=fn_name,
            kind="function",
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=parent_sym_id,
            qualified_name=qual_name,
            visibility="public",
            return_type=return_type,
            params=params,
            docstring=docstring,
        )

        body_node = find_child_by_type(fn_node, "compound_statement")
        if body_node:
            self._extract_calls(body_node, caller_sym_id=fn_sym_id)

    def _parse_parameters(
        self,
        p_node: Node,
        class_sym_id: Optional[int],
        class_qualifier: str,
        is_constructor: bool,
    ) -> List[Dict[str, Any]]:
        params: List[Dict[str, Any]] = []

        for child in p_node.children:
            if child.type not in ("simple_parameter", "variadic_parameter", "property_promotion_parameter"):
                continue

            p_name = ""
            p_type = None
            p_default = None
            is_variadic = (child.type == "variadic_parameter")
            promoted_visibility = None

            for sub in child.children:
                if sub.type == "visibility_modifier":
                    promoted_visibility = node_text(sub, self.source_bytes).strip()
                elif sub.type == "variable_name":
                    p_name = node_text(sub, self.source_bytes).lstrip("$")
                elif sub.type in ("primitive_type", "named_type", "optional_type", "type_list"):
                    p_type = node_text(sub, self.source_bytes).strip()
                elif sub.type == "default_value":
                    val_node = sub.children[-1] if len(sub.children) > 1 else None
                    if val_node:
                        p_default = truncate_text(node_text(val_node, self.source_bytes), 100)

            if p_name:
                params.append({
                    "name": "$" + p_name,
                    "type": p_type,
                    "default": p_default,
                    "variadic": is_variadic,
                })

                # If promoted property in constructor, create a property symbol for the class
                if is_constructor and promoted_visibility and class_sym_id is not None:
                    p_start, p_end, p_loc = node_line_range(child)
                    self.add_symbol(
                        name=p_name,
                        kind="property",
                        start_line=p_start,
                        end_line=p_end,
                        loc=p_loc,
                        parent_local_id=class_sym_id,
                        qualified_name=f"{class_qualifier}::${p_name}",
                        visibility=promoted_visibility,
                        return_type=p_type,
                    )

        return params

    def _handle_include_expression(self, inc_node: Node):
        line = inc_node.start_point[0] + 1
        raw_text = node_text(inc_node, self.source_bytes).strip()

        # Extract path literal if present
        str_node = find_child_by_type(inc_node, ("string", "encapsed_string"))
        path_expr = node_text(str_node, self.source_bytes).strip("\"'") if str_node else raw_text

        itype = "require"
        if "include" in inc_node.type:
            itype = "include"

        self.add_import(
            module_path=path_expr,
            import_type=itype,
            is_relative=path_expr.startswith("."),
            line=line,
        )

    def _find_leading_docstring(self, node: Node) -> Optional[str]:
        prev = node.prev_named_sibling
        if prev and prev.type == "comment":
            raw = node_text(prev, self.source_bytes)
            return clean_docstring(raw, 500)
        return None

    def _extract_calls(self, container_node: Node, caller_sym_id: Optional[int]):
        stack = [container_node]
        while stack:
            curr = stack.pop()
            ctype = curr.type
            line = curr.start_point[0] + 1

            # 1. Method calls ($this->save(), $user->update())
            if ctype == "member_call_expression":
                obj_child = curr.child_by_field_name("object") or curr.children[0]
                name_child = curr.child_by_field_name("name") or curr.children[-2]
                callee_obj = node_text(obj_child, self.source_bytes)
                callee_name = node_text(name_child, self.source_bytes)
                self.add_call(
                    callee_name=callee_name,
                    callee_object=callee_obj,
                    line=line,
                    caller_local_id=caller_sym_id,
                )

            # 2. Static calls (User::find(), self::init())
            elif ctype == "scoped_call_expression":
                scope_child = curr.child_by_field_name("scope") or curr.children[0]
                name_child = curr.child_by_field_name("name") or curr.children[-2]
                callee_obj = node_text(scope_child, self.source_bytes)
                callee_name = node_text(name_child, self.source_bytes)
                self.add_call(
                    callee_name=callee_name,
                    callee_object=callee_obj,
                    line=line,
                    caller_local_id=caller_sym_id,
                )

            # 3. Object creations (new User())
            elif ctype == "object_creation_expression":
                cls_child = curr.child_by_field_name("class") or curr.children[1] if len(curr.children) > 1 else None
                if cls_child:
                    callee_name = node_text(cls_child, self.source_bytes)
                    self.add_call(
                        callee_name=callee_name,
                        callee_object="new",
                        line=line,
                        caller_local_id=caller_sym_id,
                    )

            # 4. Standard function calls (count(), helper())
            elif ctype == "function_call_expression":
                fn_child = curr.child_by_field_name("function") or curr.children[0]
                if fn_child and fn_child.type in ("name", "qualified_name"):
                    callee_name = node_text(fn_child, self.source_bytes)
                    self.add_call(
                        callee_name=callee_name,
                        callee_object=None,
                        line=line,
                        caller_local_id=caller_sym_id,
                    )

            # 5. Require / Include expressions inside code blocks
            elif ctype in ("require_expression", "require_once_expression", "include_expression", "include_once_expression"):
                self._handle_include_expression(curr)

            # Avoid descending into nested function definitions
            for child in reversed(curr.children):
                if curr == container_node or child.type not in ("function_definition", "class_declaration"):
                    stack.append(child)
