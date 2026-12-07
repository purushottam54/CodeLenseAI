"""
CodeLens AI — Tree-sitter Grammar and Parser Loader

Caches compiled tree-sitter grammars and provides parsers configured
for Python, JavaScript, TypeScript (TS and TSX), and PHP.
"""
from typing import Optional, Tuple
from tree_sitter import Language, Parser

# Language instances cached once
_LANG_PYTHON: Optional[Language] = None
_LANG_JAVASCRIPT: Optional[Language] = None
_LANG_TYPESCRIPT: Optional[Language] = None
_LANG_TSX: Optional[Language] = None
_LANG_PHP: Optional[Language] = None


def get_language(lang_key: str) -> Optional[Language]:
    """
    Get or initialize a tree-sitter Language instance.
    Supported keys: 'python', 'javascript', 'typescript', 'tsx', 'php'.
    """
    global _LANG_PYTHON, _LANG_JAVASCRIPT, _LANG_TYPESCRIPT, _LANG_TSX, _LANG_PHP

    lang_key = lang_key.lower()

    if lang_key == "python":
        if _LANG_PYTHON is None:
            import tree_sitter_python
            _LANG_PYTHON = Language(tree_sitter_python.language())
        return _LANG_PYTHON

    if lang_key == "javascript":
        if _LANG_JAVASCRIPT is None:
            import tree_sitter_javascript
            _LANG_JAVASCRIPT = Language(tree_sitter_javascript.language())
        return _LANG_JAVASCRIPT

    if lang_key == "typescript":
        if _LANG_TYPESCRIPT is None:
            import tree_sitter_typescript
            _LANG_TYPESCRIPT = Language(tree_sitter_typescript.language_typescript())
        return _LANG_TYPESCRIPT

    if lang_key == "tsx":
        if _LANG_TSX is None:
            import tree_sitter_typescript
            _LANG_TSX = Language(tree_sitter_typescript.language_tsx())
        return _LANG_TSX

    if lang_key == "php":
        if _LANG_PHP is None:
            import tree_sitter_php
            _LANG_PHP = Language(tree_sitter_php.language_php())
        return _LANG_PHP

    return None


def get_parser_for_file(file_path: str, detected_language: str = "") -> Tuple[Optional[Parser], Optional[str]]:
    """
    Given a file path and/or detected language, return (Parser, lang_key) or (None, None).
    """
    ext = file_path.rsplit(".", 1)[-1].lower() if "." in file_path else ""
    det = detected_language.lower()

    lang_key = None

    if ext == "py" or det == "python":
        lang_key = "python"
    elif ext in ("ts", "mts", "cts"):
        lang_key = "typescript"
    elif ext == "tsx":
        lang_key = "tsx"
    elif ext in ("js", "jsx", "mjs", "cjs") or det == "javascript":
        lang_key = "javascript"
    elif ext in ("php", "phtml") or det == "php":
        lang_key = "php"

    if not lang_key:
        return None, None

    lang = get_language(lang_key)
    if not lang:
        return None, None

    parser = Parser(lang)
    return parser, lang_key
