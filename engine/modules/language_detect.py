"""
CodeLens AI — Module 2: Language Detection & Classification
"""
import os
import re
from typing import Dict, List, Tuple, Any

try:
    from engine.common.fs import (
        walk_source_files,
        read_head_text,
        count_lines
    )
except ModuleNotFoundError:
    from common.fs import (
        walk_source_files,
        read_head_text,
        count_lines
    )

# Supported analysis tier languages (full AST planned)
DEFAULT_SUPPORTED_LANGUAGES = {"Python", "JavaScript", "TypeScript", "PHP"}

# Filename to (Language, Category)
EXACT_FILENAMES: Dict[str, Tuple[str, str]] = {
    "dockerfile": ("Dockerfile", "build"),
    "makefile": ("Makefile", "build"),
    "cmakelists.txt": ("CMake", "build"),
    "composer.json": ("PHP", "config"),
    "package.json": ("JavaScript", "config"),
    "package-lock.json": ("JSON", "data"),
    "yarn.lock": ("YAML", "config"),
    "pnpm-lock.yaml": ("YAML", "config"),
    "pom.xml": ("XML", "build"),
    "build.gradle": ("Gradle", "build"),
    "settings.gradle": ("Gradle", "build"),
    "gemfile": ("Ruby", "config"),
    "cargo.toml": ("Rust", "config"),
    "cargo.lock": ("TOML", "config"),
    "go.mod": ("Go", "build"),
    "go.sum": ("Go", "build"),
    ".gitignore": ("Git Config", "config"),
    ".gitattributes": ("Git Config", "config"),
    ".dockerignore": ("Docker Config", "config"),
    ".editorconfig": ("EditorConfig", "config"),
    ".env": ("Env Config", "config"),
    ".env.example": ("Env Config", "config"),
    ".env.local": ("Env Config", "config"),
    "requirements.txt": ("Python", "config"),
    "pyproject.toml": ("TOML", "config"),
    "pipfile": ("TOML", "config"),
}

# Extension to (Language, Category)
EXTENSION_MAP: Dict[str, Tuple[str, str]] = {
    # Source / Logic
    "py": ("Python", "source"),
    "pyw": ("Python", "source"),
    "js": ("JavaScript", "source"),
    "jsx": ("JavaScript", "source"),
    "mjs": ("JavaScript", "source"),
    "cjs": ("JavaScript", "source"),
    "ts": ("TypeScript", "source"),
    "tsx": ("TypeScript", "source"),
    "java": ("Java", "source"),
    "php": ("PHP", "source"),
    "phtml": ("PHP", "source"),
    "cs": ("C#", "source"),
    "cpp": ("C++", "source"),
    "cc": ("C++", "source"),
    "cxx": ("C++", "source"),
    "hpp": ("C++", "source"),
    "hh": ("C++", "source"),
    "c": ("C", "source"),
    "go": ("Go", "source"),
    "rb": ("Ruby", "source"),
    "rs": ("Rust", "source"),
    "kt": ("Kotlin", "source"),
    "kts": ("Kotlin", "source"),
    "swift": ("Swift", "source"),
    "vue": ("Vue", "source"),
    "dart": ("Dart", "source"),
    "scala": ("Scala", "source"),
    "lua": ("Lua", "source"),
    "r": ("R", "source"),
    "pl": ("Perl", "source"),
    "pm": ("Perl", "source"),

    # Markup
    "html": ("HTML", "markup"),
    "htm": ("HTML", "markup"),
    "svg": ("SVG", "markup"),

    # Style
    "css": ("CSS", "style"),
    "scss": ("SCSS", "style"),
    "sass": ("SASS", "style"),
    "less": ("Less", "style"),

    # Data
    "sql": ("SQL", "data"),
    "json": ("JSON", "data"),
    "xml": ("XML", "data"),
    "csv": ("CSV", "data"),
    "graphql": ("GraphQL", "data"),
    "gql": ("GraphQL", "data"),
    "proto": ("Protocol Buffers", "data"),

    # Config
    "yml": ("YAML", "config"),
    "yaml": ("YAML", "config"),
    "toml": ("TOML", "config"),
    "ini": ("INI", "config"),
    "conf": ("Config", "config"),

    # Documentation
    "md": ("Markdown", "docs"),
    "markdown": ("Markdown", "docs"),
    "txt": ("Plain Text", "docs"),
    "rst": ("reStructuredText", "docs"),

    # Build / Scripts
    "sh": ("Shell", "build"),
    "bash": ("Shell", "build"),
    "zsh": ("Shell", "build"),
    "bat": ("Batch", "build"),
    "cmd": ("Batch", "build"),
    "ps1": ("PowerShell", "build"),
}

# C++ keyword patterns in .h headers
CPP_HEADER_KEYWORDS = re.compile(
    r"\b(class\s+[A-Za-z0-9_]+|namespace\s+[A-Za-z0-9_]+|template\s*<|std::|public:|private:|protected:|#include\s*<iostream>|#include\s*<vector>|#include\s*<string>|#include\s*<memory>)\b"
)

# Objective-C keywords in .m
OBJC_KEYWORDS = re.compile(r"(@interface|@implementation|@protocol|#import\s*<)")


def is_test_file(rel_path: str, filename: str) -> bool:
    """
    Check if a file belongs to the 'test' category.
    """
    rel_lower = rel_path.lower()
    file_lower = filename.lower()

    # Check directory segments
    segments = rel_lower.split("/")
    if any(s in ("test", "tests", "spec", "specs", "__tests__", "__test__") for s in segments[:-1]):
        return True

    # Check file patterns: *Test.*, test_*.py, *.spec.*, *.test.*
    base, _ = os.path.splitext(file_lower)
    if base.startswith("test_") or base.endswith("test") or base.endswith("_test"):
        return True
    if ".test." in file_lower or ".spec." in file_lower:
        return True
    if re.search(r"[a-z0-9]test$", base, re.IGNORECASE):
        return True

    return False


def detect_file_language(
    full_path: str,
    rel_path: str,
    ext: str,
    filename: str,
    sibling_files: List[str]
) -> Tuple[str, str]:
    """
    Determine language and base category following the strict specification precedence.
    """
    fn_lower = filename.lower()

    # a) Exact filename
    if fn_lower in EXACT_FILENAMES:
        return EXACT_FILENAMES[fn_lower]

    # b) Extension map
    if ext and ext in EXTENSION_MAP:
        return EXTENSION_MAP[ext]

    # d) Ambiguous extensions
    if ext == "h":
        head = read_head_text(full_path, 8192)
        if CPP_HEADER_KEYWORDS.search(head):
            return ("C++", "source")
        # Check sibling files
        has_cpp_siblings = any(
            sf.lower().endswith((".cpp", ".cc", ".cxx", ".hpp"))
            for sf in sibling_files
        )
        if has_cpp_siblings:
            return ("C++", "source")
        return ("C", "source")

    if ext == "m":
        head = read_head_text(full_path, 8192)
        if OBJC_KEYWORDS.search(head):
            return ("Objective-C", "source")
        return ("Unknown", "other")

    # c) Shebang check for files without extension (or unknown)
    head = read_head_text(full_path, 512)
    first_line = head.split("\n", 1)[0].strip()
    if first_line.startswith("#!"):
        shebang_lower = first_line.lower()
        if "python" in shebang_lower:
            return ("Python", "source")
        if "node" in shebang_lower or "javascript" in shebang_lower:
            return ("JavaScript", "source")
        if "php" in shebang_lower:
            return ("PHP", "source")
        if "bash" in shebang_lower or "sh" in shebang_lower:
            return ("Shell", "build")
        if "ruby" in shebang_lower:
            return ("Ruby", "source")
        if "perl" in shebang_lower:
            return ("Perl", "source")

    # e) Otherwise Unknown
    return ("Unknown", "other")


def run_language_detection(job_data: dict) -> dict:
    """
    Execute full codebase language detection and statistics generation.
    """
    source_root = job_data["source_path"]
    ignore_dirs = job_data.get("ignore_dirs", [])
    supported_langs = set(job_data.get("supported_languages", DEFAULT_SUPPORTED_LANGUAGES))

    # Pre-index directory sibling files for ambiguous .h resolution
    dir_siblings: Dict[str, List[str]] = {}
    for root, _, files in os.walk(source_root):
        dir_siblings[root] = files

    file_results: List[dict] = []
    lang_stats: Dict[str, dict] = {}

    for full_path, rel_path, size_bytes, is_bin in walk_source_files(source_root, ignore_dirs):
        filename = os.path.basename(full_path)
        ext = os.path.splitext(filename)[1].lstrip(".").lower()

        # If binary, skip language content
        if is_bin:
            language = "Binary Data"
            category = "other"
            lines = 0
        else:
            siblings = dir_siblings.get(os.path.dirname(full_path), [])
            language, category = detect_file_language(
                full_path, rel_path, ext, filename, siblings
            )
            # Override category to 'test' if it's a test file
            if is_test_file(rel_path, filename):
                category = "test"
            lines = count_lines(full_path)

        file_results.append({
            "path": rel_path,
            "language": language,
            "category": category,
            "lines": lines,
            "size_bytes": size_bytes,
            "is_binary": is_bin
        })

        # Aggregate language metrics
        if language not in lang_stats:
            lang_stats[language] = {
                "language": language,
                "category": category,
                "file_count": 0,
                "total_lines": 0,
                "total_bytes": 0,
                "is_source": (category in ("source", "test")),
                "is_supported": 1 if language in supported_langs else 0,
            }

        lang_stats[language]["file_count"] += 1
        lang_stats[language]["total_lines"] += lines
        lang_stats[language]["total_bytes"] += size_bytes
        # If any file of this language is source, keep is_source True
        if category == "source":
            lang_stats[language]["is_source"] = True

    # Compute source lines total for percentage calculation
    source_lines_total = sum(
        s["total_lines"] for s in lang_stats.values()
        if s["is_source"] and s["language"] not in ("Binary Data", "Unknown")
    )

    # Determine primary language among category 'source'
    source_candidates = [
        s for s in lang_stats.values()
        if s["is_source"] and s["language"] not in ("Binary Data", "Unknown")
    ]

    primary_language = None
    if source_candidates:
        # Sort by total_lines DESC, file_count DESC
        source_candidates.sort(
            key=lambda x: (x["total_lines"], x["file_count"]),
            reverse=True
        )
        primary_language = source_candidates[0]["language"]
    elif lang_stats:
        # Fallback if no source files exist (e.g. docs repo)
        sorted_all = sorted(
            lang_stats.values(),
            key=lambda x: (x["total_lines"], x["file_count"]),
            reverse=True
        )
        primary_language = sorted_all[0]["language"]

    # Calculate percentages
    languages_list: List[dict] = []
    for lang, stat in lang_stats.items():
        if source_lines_total > 0 and stat["is_source"]:
            percentage = round((stat["total_lines"] / source_lines_total) * 100, 2)
        else:
            percentage = 0.0

        is_primary = 1 if (lang == primary_language) else 0

        languages_list.append({
            "language": lang,
            "category": stat["category"],
            "file_count": stat["file_count"],
            "total_lines": stat["total_lines"],
            "total_bytes": stat["total_bytes"],
            "percentage": percentage,
            "is_primary": is_primary,
            "is_supported": stat["is_supported"],
            "is_source": stat["is_source"]
        })

    # Sort languages: primary first, then total_lines DESC, file_count DESC
    languages_list.sort(
        key=lambda x: (x["is_primary"], x["total_lines"], x["file_count"]),
        reverse=True
    )

    return {
        "ok": True,
        "primary_language": primary_language or "Unknown",
        "primary_percentage": languages_list[0]["percentage"] if languages_list else 0.0,
        "language_count": len(languages_list),
        "source_lines_total": source_lines_total,
        "languages": languages_list,
        "files": file_results
    }
