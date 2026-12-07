"""
CodeLens AI — Base API Detector and Utilities
"""
import re
from typing import List, Dict, Any, Optional, Tuple


class BaseDetector:
    """Base class for all framework and language-specific API detectors."""

    def __init__(self, project_path: str, context: Optional[Dict[str, Any]] = None):
        self.project_path = project_path
        self.context = context or {}

    def detect(self, tree, source_bytes: bytes, file_info: Dict[str, Any]) -> Dict[str, List[Dict[str, Any]]]:
        """
        Analyze AST and return:
        {
            "endpoints": [ { ... } ],
            "consumers": [ { ... } ]
        }
        """
        raise NotImplementedError


def normalize_url_path(raw_path: str) -> str:
    """
    Normalise URL path:
    - Ensure leading slash
    - Collapse multiple slashes '//+' into single '/'
    - Strip trailing slash (except root '/')
    - Convert parameter formats :param, <int:param>, <param> into {param}
    """
    if not raw_path or not raw_path.strip():
        return "/"

    p = raw_path.strip()

    # Ensure leading slash
    if not p.startswith("/"):
        p = "/" + p

    # Collapse double slashes
    p = re.sub(r"/+", "/", p)

    # Convert Flask/Django style <type:param> or <param> to {param}
    p = re.sub(r"<(?:[a-zA-Z0-9_]+:)?([a-zA-Z0-9_]+)>", r"{\1}", p)

    # Convert Express style :param to {param}
    p = re.sub(r":([a-zA-Z0-9_]+)", r"{\1}", p)

    # Convert Laravel optional params {param?} to {param}
    p = re.sub(r"\{([a-zA-Z0-9_]+)\?\}", r"{\1}", p)

    # Strip trailing slash if longer than 1 character
    if len(p) > 1 and p.endswith("/"):
        p = p[:-1]

    return p


def extract_docstring_summary(docstring: Optional[str]) -> Optional[str]:
    """Extract first non-empty line of a docstring or docblock."""
    if not docstring:
        return None
    lines = docstring.replace("\r\n", "\n").replace("\r", "\n").split("\n")
    for line in lines:
        cleaned = line.strip().lstrip("/*# \t").rstrip("*/ \t").strip()
        if cleaned and not cleaned.startswith("@"):
            return cleaned[:255]
    return None


def truncate(val: Optional[str], length: int) -> Optional[str]:
    if val is None:
        return None
    s = str(val)
    return s[:length] if len(s) > length else s


def find_child_by_type(node, type_name: str):
    """Find first direct child of a given tree-sitter node type."""
    if not node:
        return None
    for child in node.children:
        if child.type == type_name:
            return child
    return None


def find_children_by_type(node, type_name: str) -> list:
    """Find all direct children of a given tree-sitter node type."""
    if not node:
        return []
    return [child for child in node.children if child.type == type_name]


def get_node_text(node, source_bytes: bytes) -> str:
    """Safely decode text from a tree-sitter node."""
    if not node or not source_bytes:
        return ""
    try:
        return source_bytes[node.start_byte:node.end_byte].decode("utf-8", errors="replace")
    except Exception:
        return ""


def clean_string_literal(text: str) -> str:
    """Strip quotes from literal string: 'foo', \"foo\", `foo`."""
    if not text:
        return ""
    text = text.strip()
    if (text.startswith("'") and text.endswith("'")) or \
       (text.startswith('"') and text.endswith('"')) or \
       (text.startswith('`') and text.endswith('`')):
        return text[1:-1]
    return text
