"""
CodeLens AI — AST Utility Functions for Tree-sitter Nodes

Provides robust helpers for node text extraction, line calculations,
child filtering, docstring cleaning, and iterative traversal.
"""
from typing import Optional, List, Tuple, Union, Set
from tree_sitter import Node


def node_text(node: Optional[Node], source_bytes: bytes) -> str:
    """
    Safely decode node's slice of source bytes as UTF-8.
    """
    if node is None or source_bytes is None:
        return ""
    try:
        return source_bytes[node.start_byte:node.end_byte].decode("utf-8", errors="replace")
    except Exception:
        return ""


def node_line_range(node: Node) -> Tuple[int, int, int]:
    """
    Returns (start_line, end_line, loc) in 1-indexed integers.
    """
    start_line = node.start_point[0] + 1
    end_line = node.end_point[0] + 1
    loc = max(1, end_line - start_line + 1)
    return start_line, end_line, loc


def find_child_by_type(node: Node, target_type: Union[str, Set[str]]) -> Optional[Node]:
    """
    Find the first immediate child matching the given node type(s).
    """
    is_set = isinstance(target_type, (set, list, tuple))
    for child in node.children:
        if is_set:
            if child.type in target_type:
                return child
        else:
            if child.type == target_type:
                return child
    return None


def find_children_by_type(node: Node, target_type: Union[str, Set[str]]) -> List[Node]:
    """
    Find all immediate children matching the given node type(s).
    """
    is_set = isinstance(target_type, (set, list, tuple))
    results = []
    for child in node.children:
        if is_set:
            if child.type in target_type:
                results.append(child)
        else:
            if child.type == target_type:
                results.append(child)
    return results


def find_child_by_field(node: Node, field_name: str) -> Optional[Node]:
    """
    Safely get child node by tree-sitter field name.
    """
    try:
        return node.child_by_field_name(field_name)
    except Exception:
        return None


def clean_docstring(raw: str, max_chars: int = 500) -> Optional[str]:
    """
    Clean python/js/php docstrings and strip quotes/delimiters, truncating to max_chars.
    """
    if not raw:
        return None

    s = raw.strip()

    # Python triple quotes
    for q in ('"""', "'''"):
        if s.startswith(q) and s.endswith(q) and len(s) >= 6:
            s = s[3:-3].strip()
            break

    # C-style / JSDoc / PHPDoc /** ... */
    if s.startswith("/**") and s.endswith("*/"):
        lines = []
        for line in s[3:-2].splitlines():
            line_clean = line.strip().lstrip("*").strip()
            if line_clean:
                lines.append(line_clean)
        s = " ".join(lines)
    elif s.startswith("/*") and s.endswith("*/"):
        s = s[2:-2].strip()

    # Single line comments // or #
    if s.startswith("//"):
        s = s.lstrip("/").strip()
    elif s.startswith("#"):
        s = s.lstrip("#").strip()

    if not s:
        return None

    if len(s) > max_chars:
        s = s[:max_chars - 3] + "..."

    return s


def truncate_text(text: Optional[str], max_chars: int = 100) -> Optional[str]:
    """
    Truncate text to max_chars with ellipsis.
    """
    if not text:
        return None
    text = text.strip()
    if len(text) > max_chars:
        return text[:max_chars - 3] + "..."
    return text
