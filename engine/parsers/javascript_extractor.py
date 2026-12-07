"""
CodeLens AI — JavaScript & TypeScript AST Extractor (Tree-sitter)

Extracts:
- Classes (extends, implements, constructors, methods, properties, static, async)
- Functions (declarations, generator functions, exported functions, arrow functions/expressions assigned to const/let/var)
- TypeScript constructs (interfaces with extends, type aliases, enums, abstract classes, access modifiers)
- Exports (flagged in decorators as 'export' or 'export default')
- Imports (ES modules, CommonJS require(), dynamic import())
- Call sites (identifier and member calls e.g. this.method(), obj.method())
- Handles TSX / JSX syntax cleanly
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


class JavaScriptExtractor(BaseExtractor):
    def __init__(self):
        super().__init__()
        self.source_bytes = b""
        self.module_qualifier = ""

    def extract(self, tree: Tree, source_bytes: bytes, file_path: str) -> Dict[str, Any]:
        self.reset()
        self.source_bytes = source_bytes

        clean_path = file_path.replace("\\", "/").rstrip("/")
        for suffix in (".tsx", ".ts", ".jsx", ".js", ".mjs", ".cjs"):
            if clean_path.endswith(suffix):
                clean_path = clean_path[:-len(suffix)]
                break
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
        for child in scope_node.children:
            self._process_node(child, parent_sym_id, current_qualifier, export_flag=None)

    def _process_node(
        self,
        node: Node,
        parent_sym_id: Optional[int],
        current_qualifier: str,
        export_flag: Optional[str] = None,
    ):
        ntype = node.type

        # 1. Export statements
        if ntype in ("export_statement", "export_default_statement"):
            is_default = (ntype == "export_default_statement") or any(c.type == "default" for c in node.children)
            flag = "export default" if is_default else "export"
            for sub in node.children:
                if sub.type not in ("export", "default", ";"):
                    self._process_node(sub, parent_sym_id, current_qualifier, export_flag=flag)
            return

        # 2. Imports
        if ntype == "import_statement":
            self._handle_import(node)
            return

        # 3. Class declarations (including abstract classes)
        if ntype in ("class_declaration", "class", "abstract_class_declaration"):
            self._handle_class(node, parent_sym_id, current_qualifier, export_flag)
            return

        # 4. Function declarations
        if ntype in ("function_declaration", "generator_function_declaration"):
            self._handle_function_declaration(node, parent_sym_id, current_qualifier, export_flag)
            return

        # 5. Variable / Lexical declarations (const fn = () => {}, const C = class {})
        if ntype in ("lexical_declaration", "variable_declaration"):
            self._handle_variable_declaration(node, parent_sym_id, current_qualifier, export_flag)
            return

        # 6. TypeScript Interface
        if ntype == "interface_declaration":
            self._handle_interface(node, parent_sym_id, current_qualifier, export_flag)
            return

        # 7. TypeScript Enum
        if ntype == "enum_declaration":
            self._handle_enum(node, parent_sym_id, current_qualifier, export_flag)
            return

        # 8. TypeScript Type Alias
        if ntype == "type_alias_declaration":
            self._handle_type_alias(node, parent_sym_id, current_qualifier, export_flag)
            return

        # 9. Standalone expressions (calls, require statements at top level)
        if parent_sym_id is None and ntype in ("expression_statement", "call_expression"):
            self._extract_calls_and_requires(node, caller_sym_id=None)

    def _handle_class(
        self,
        class_node: Node,
        parent_sym_id: Optional[int],
        current_qualifier: str,
        export_flag: Optional[str],
    ):
        name_node = find_child_by_type(class_node, ("identifier", "type_identifier"))
        class_name = node_text(name_node, self.source_bytes) if name_node else "AnonymousClass"
        start_line, end_line, loc = node_line_range(class_node)
        qual_name = f"{current_qualifier}.{class_name}" if current_qualifier else class_name

        is_abstract = (class_node.type == "abstract_class_declaration") or any(c.type == "abstract" for c in class_node.children)

        # Heritage (extends / implements)
        extends_name = None
        implements: List[str] = []
        heritage = find_child_by_type(class_node, "class_heritage")
        if heritage:
            # In JS tree-sitter, identifier is directly inside class_heritage
            for c in heritage.children:
                if c.type in ("identifier", "type_identifier", "member_expression"):
                    extends_name = node_text(c, self.source_bytes)
                    break

            # In TS tree-sitter, identifier may be inside extends_clause
            if not extends_name:
                extends_clause = find_child_by_type(heritage, "extends_clause")
                if extends_clause:
                    for c in extends_clause.children:
                        if c.type in ("identifier", "type_identifier", "member_expression"):
                            extends_name = node_text(c, self.source_bytes)
                            break

            implements_clause = find_child_by_type(heritage, "implements_clause")
            if implements_clause:
                for c in implements_clause.children:
                    if c.type in ("identifier", "type_identifier"):
                        implements.append(node_text(c, self.source_bytes))

        decorators = [export_flag] if export_flag else []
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

        body_node = find_child_by_type(class_node, "class_body")
        if body_node:
            for member in body_node.children:
                if member.type == "method_definition":
                    self._handle_method(member, class_sym_id, qual_name)
                elif member.type in ("field_definition", "public_field_definition", "property_definition"):
                    self._handle_property(member, class_sym_id, qual_name)

    def _handle_method(self, method_node: Node, class_sym_id: int, current_qualifier: str):
        name_node = find_child_by_type(method_node, ("property_identifier", "identifier"))
        method_name = node_text(name_node, self.source_bytes) if name_node else "method"
        start_line, end_line, loc = node_line_range(method_node)
        qual_name = f"{current_qualifier}.{method_name}"

        is_static = any(c.type == "static" for c in method_node.children)
        is_async = any(c.type == "async" for c in method_node.children)
        is_abstract = any(c.type == "abstract" for c in method_node.children)

        # Accessibility modifier (TS: public, protected, private)
        visibility = "public"
        acc_node = find_child_by_type(method_node, "accessibility")
        if acc_node:
            visibility = node_text(acc_node, self.source_bytes).strip()

        kind = "constructor" if method_name == "constructor" else "method"

        # Parameters
        params: List[Dict[str, Any]] = []
        p_node = find_child_by_type(method_node, "formal_parameters")
        if p_node:
            params = self._parse_parameters(p_node)

        # Return type
        return_type = None
        type_node = find_child_by_type(method_node, "type_annotation")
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
            is_async=is_async,
            return_type=return_type,
            params=params,
            docstring=docstring,
        )

        body_node = find_child_by_type(method_node, "statement_block")
        if body_node:
            self._extract_calls_and_requires(body_node, caller_sym_id=method_sym_id)

    def _handle_property(self, prop_node: Node, class_sym_id: int, current_qualifier: str):
        name_node = find_child_by_type(prop_node, ("property_identifier", "identifier"))
        if not name_node:
            return
        prop_name = node_text(name_node, self.source_bytes)
        start_line, end_line, loc = node_line_range(prop_node)

        is_static = any(c.type == "static" for c in prop_node.children)
        visibility = "public"
        acc_node = find_child_by_type(prop_node, "accessibility")
        if acc_node:
            visibility = node_text(acc_node, self.source_bytes).strip()

        return_type = None
        type_node = find_child_by_type(prop_node, "type_annotation")
        if type_node:
            return_type = node_text(type_node, self.source_bytes).lstrip(":").strip()

        self.add_symbol(
            name=prop_name,
            kind="property",
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=class_sym_id,
            qualified_name=f"{current_qualifier}.{prop_name}",
            visibility=visibility,
            is_static=is_static,
            return_type=return_type,
        )

    def _handle_function_declaration(
        self,
        fn_node: Node,
        parent_sym_id: Optional[int],
        current_qualifier: str,
        export_flag: Optional[str],
    ):
        name_node = find_child_by_type(fn_node, "identifier")
        fn_name = node_text(name_node, self.source_bytes) if name_node else "anonymous"
        start_line, end_line, loc = node_line_range(fn_node)
        qual_name = f"{current_qualifier}.{fn_name}" if current_qualifier else fn_name

        is_async = any(c.type == "async" for c in fn_node.children)

        params: List[Dict[str, Any]] = []
        p_node = find_child_by_type(fn_node, "formal_parameters")
        if p_node:
            params = self._parse_parameters(p_node)

        return_type = None
        type_node = find_child_by_type(fn_node, "type_annotation")
        if type_node:
            return_type = node_text(type_node, self.source_bytes).lstrip(":").strip()

        decorators = [export_flag] if export_flag else []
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
            is_async=is_async,
            return_type=return_type,
            params=params,
            decorators=decorators,
            docstring=docstring,
        )

        body_node = find_child_by_type(fn_node, "statement_block")
        if body_node:
            self._extract_calls_and_requires(body_node, caller_sym_id=fn_sym_id)

    def _handle_variable_declaration(
        self,
        decl_node: Node,
        parent_sym_id: Optional[int],
        current_qualifier: str,
        export_flag: Optional[str],
    ):
        for declarator in find_children_by_type(decl_node, "variable_declarator"):
            name_node = declarator.child_by_field_name("name") or find_child_by_type(declarator, "identifier")
            val_node = declarator.child_by_field_name("value")

            if not name_node or not val_node:
                continue

            var_name = node_text(name_node, self.source_bytes)
            start_line, end_line, loc = node_line_range(declarator)
            qual_name = f"{current_qualifier}.{var_name}" if current_qualifier else var_name

            # Case A: Assigned to arrow function or function expression
            if val_node.type in ("arrow_function", "function", "function_expression"):
                is_async = any(c.type == "async" for c in val_node.children)
                params: List[Dict[str, Any]] = []
                p_node = find_child_by_type(val_node, "formal_parameters")
                if p_node:
                    params = self._parse_parameters(p_node)

                return_type = None
                type_node = find_child_by_type(val_node, "type_annotation")
                if type_node:
                    return_type = node_text(type_node, self.source_bytes).lstrip(":").strip()

                decorators = [export_flag] if export_flag else []
                docstring = self._find_leading_docstring(decl_node)

                fn_sym_id = self.add_symbol(
                    name=var_name,
                    kind="function",
                    start_line=start_line,
                    end_line=end_line,
                    loc=loc,
                    parent_local_id=parent_sym_id,
                    qualified_name=qual_name,
                    visibility="public",
                    is_async=is_async,
                    return_type=return_type,
                    params=params,
                    decorators=decorators,
                    docstring=docstring,
                )

                body_node = find_child_by_type(val_node, ("statement_block", "expression"))
                if body_node:
                    self._extract_calls_and_requires(body_node, caller_sym_id=fn_sym_id)

            # Case B: CommonJS require() assignment (const fs = require('fs'))
            elif val_node.type == "call_expression":
                self._check_require_call(val_node)
                self._extract_calls_and_requires(val_node, caller_sym_id=parent_sym_id)

            # Case C: Exported constant / variable
            elif export_flag:
                self.add_symbol(
                    name=var_name,
                    kind="constant" if decl_node.text and b"const" in decl_node.text else "variable_export",
                    start_line=start_line,
                    end_line=end_line,
                    loc=loc,
                    parent_local_id=parent_sym_id,
                    qualified_name=qual_name,
                    visibility="public",
                    decorators=[export_flag],
                )

    def _handle_interface(
        self,
        node: Node,
        parent_sym_id: Optional[int],
        current_qualifier: str,
        export_flag: Optional[str],
    ):
        name_node = find_child_by_type(node, "type_identifier")
        if_name = node_text(name_node, self.source_bytes) if name_node else "AnonymousInterface"
        start_line, end_line, loc = node_line_range(node)
        qual_name = f"{current_qualifier}.{if_name}" if current_qualifier else if_name

        extends_clause = find_child_by_type(node, ("extends_type_clause", "extends_clause"))
        extends_name = None
        if extends_clause:
            id_node = find_child_by_type(extends_clause, ("type_identifier", "identifier"))
            if id_node:
                extends_name = node_text(id_node, self.source_bytes)

        decorators = [export_flag] if export_flag else []
        docstring = self._find_leading_docstring(node)

        self.add_symbol(
            name=if_name,
            kind="interface",
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=parent_sym_id,
            qualified_name=qual_name,
            visibility="public",
            extends_name=extends_name,
            decorators=decorators,
            docstring=docstring,
        )

    def _handle_enum(
        self,
        node: Node,
        parent_sym_id: Optional[int],
        current_qualifier: str,
        export_flag: Optional[str],
    ):
        name_node = find_child_by_type(node, "identifier")
        enum_name = node_text(name_node, self.source_bytes) if name_node else "AnonymousEnum"
        start_line, end_line, loc = node_line_range(node)
        qual_name = f"{current_qualifier}.{enum_name}" if current_qualifier else enum_name

        decorators = [export_flag] if export_flag else []
        docstring = self._find_leading_docstring(node)

        self.add_symbol(
            name=enum_name,
            kind="enum",
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=parent_sym_id,
            qualified_name=qual_name,
            visibility="public",
            decorators=decorators,
            docstring=docstring,
        )

    def _handle_type_alias(
        self,
        node: Node,
        parent_sym_id: Optional[int],
        current_qualifier: str,
        export_flag: Optional[str],
    ):
        name_node = find_child_by_type(node, "type_identifier")
        t_name = node_text(name_node, self.source_bytes) if name_node else "TypeAlias"
        start_line, end_line, loc = node_line_range(node)
        qual_name = f"{current_qualifier}.{t_name}" if current_qualifier else t_name

        decorators = [export_flag] if export_flag else []
        self.add_symbol(
            name=t_name,
            kind="interface",
            start_line=start_line,
            end_line=end_line,
            loc=loc,
            parent_local_id=parent_sym_id,
            qualified_name=qual_name,
            visibility="public",
            decorators=decorators,
        )

    def _parse_parameters(self, p_node: Node) -> List[Dict[str, Any]]:
        params: List[Dict[str, Any]] = []
        for child in p_node.children:
            if child.type in (",", "(", ")"):
                continue

            p_name = ""
            p_type = None
            p_default = None
            is_variadic = False

            if child.type == "identifier":
                p_name = node_text(child, self.source_bytes)
            elif child.type in ("required_parameter", "optional_parameter"):
                p_id = find_child_by_type(child, "identifier")
                p_name = node_text(p_id, self.source_bytes) if p_id else ""
                t_node = find_child_by_type(child, "type_annotation")
                if t_node:
                    p_type = node_text(t_node, self.source_bytes).lstrip(":").strip()
            elif child.type == "rest_pattern":
                is_variadic = True
                p_id = find_child_by_type(child, "identifier")
                p_name = "..." + (node_text(p_id, self.source_bytes) if p_id else "args")
                t_node = find_child_by_type(child, "type_annotation")
                if t_node:
                    p_type = node_text(t_node, self.source_bytes).lstrip(":").strip()
            elif child.type == "assignment_pattern":
                left = child.child_by_field_name("left") or child.children[0]
                right = child.child_by_field_name("right") or child.children[-1]
                p_name = node_text(left, self.source_bytes)
                p_default = truncate_text(node_text(right, self.source_bytes), 100)

            if p_name:
                params.append({
                    "name": p_name,
                    "type": p_type,
                    "default": p_default,
                    "variadic": is_variadic,
                })

        return params

    def _find_leading_docstring(self, node: Node) -> Optional[str]:
        prev = node.prev_named_sibling
        if prev and prev.type == "comment":
            raw = node_text(prev, self.source_bytes)
            return clean_docstring(raw, 500)
        return None

    def _handle_import(self, imp_node: Node):
        line = imp_node.start_point[0] + 1
        src_node = find_child_by_type(imp_node, "string")
        if not src_node:
            return

        raw_path = node_text(src_node, self.source_bytes).strip("\"'")
        is_rel = raw_path.startswith(".")

        names: List[str] = []
        clause = find_child_by_type(imp_node, "import_clause")
        if clause:
            for c in clause.children:
                if c.type == "identifier":
                    names.append(node_text(c, self.source_bytes))
                elif c.type == "named_imports":
                    for spec in find_children_by_type(c, "import_specifier"):
                        spec_name = node_text(spec, self.source_bytes)
                        names.append(spec_name)
                elif c.type == "namespace_import":
                    id_node = find_child_by_type(c, "identifier")
                    if id_node:
                        names.append("* as " + node_text(id_node, self.source_bytes))

        self.add_import(
            module_path=raw_path,
            names=names,
            import_type="import",
            is_relative=is_rel,
            line=line,
        )

    def _check_require_call(self, call_node: Node) -> bool:
        fn_child = call_node.child_by_field_name("function") or call_node.children[0]
        if fn_child and node_text(fn_child, self.source_bytes) in ("require", "import"):
            args = find_child_by_type(call_node, "arguments")
            if args:
                str_arg = find_child_by_type(args, "string")
                if str_arg:
                    mod_path = node_text(str_arg, self.source_bytes).strip("\"'")
                    is_rel = mod_path.startswith(".")
                    line = call_node.start_point[0] + 1
                    itype = "require" if fn_child.type == "identifier" else "dynamic"
                    self.add_import(
                        module_path=mod_path,
                        import_type=itype,
                        is_relative=is_rel,
                        line=line,
                    )
                    return True
        return False

    def _extract_calls_and_requires(self, container_node: Node, caller_sym_id: Optional[int]):
        stack = [container_node]
        while stack:
            curr = stack.pop()

            if curr.type == "call_expression":
                if not self._check_require_call(curr):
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
                    elif fn_child.type == "member_expression":
                        obj_child = fn_child.child_by_field_name("object") or fn_child.children[0]
                        prop_child = fn_child.child_by_field_name("property") or fn_child.children[-1]
                        callee_obj = node_text(obj_child, self.source_bytes)
                        callee_name = node_text(prop_child, self.source_bytes)
                        self.add_call(
                            callee_name=callee_name,
                            callee_object=callee_obj,
                            line=line,
                            caller_local_id=caller_sym_id,
                        )

            for child in reversed(curr.children):
                # Don't descend into nested function or class declarations
                if curr == container_node or child.type not in ("function_declaration", "class_declaration", "arrow_function"):
                    stack.append(child)
