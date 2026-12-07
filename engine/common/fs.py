"""
CodeLens AI Engine — Common Filesystem Utilities
"""
import os
from typing import List, Generator, Tuple

# Default ignore directories matching config/upload.php
DEFAULT_IGNORE_DIRS = {
    ".git", ".svn", ".hg", "node_modules", "vendor", "dist", "build",
    ".idea", ".vscode", "__pycache__", ".next", ".nuxt", "target", "bin",
    "obj", "venv", ".venv", "env", ".env", "coverage", ".nyc_output",
    ".turbo", ".cache"
}

# Known binary extensions
BINARY_EXTENSIONS = {
    "png", "jpg", "jpeg", "gif", "bmp", "ico", "webp", "svgz", "tiff", "psd", "ai",
    "mp3", "mp4", "wav", "ogg", "avi", "mov", "flv", "mkv", "webm", "aac", "m4a",
    "zip", "tar", "gz", "bz2", "xz", "7z", "rar", "tgz", "tbz2", "z", "iso", "dmg",
    "exe", "dll", "so", "dylib", "bin", "o", "obj", "class", "pyc", "pyd", "jar", "war", "ear",
    "woff", "woff2", "ttf", "otf", "eot",
    "pdf", "doc", "docx", "xls", "xlsx", "ppt", "pptx",
    "sqlite", "db", "sqlite3", "dat", "bak"
}


def normalize_rel_path(base_dir: str, full_path: str) -> str:
    """
    Get relative path from base_dir normalized with forward slashes.
    """
    rel = os.path.relpath(full_path, base_dir)
    return rel.replace("\\", "/")


def is_binary(file_path: str, ext: str = None) -> bool:
    """
    Check if a file is binary via extension or first 8KB null byte inspection.
    """
    if ext is None:
        ext = os.path.splitext(file_path)[1].lstrip(".").lower()

    if ext in BINARY_EXTENSIONS:
        return True

    try:
        with open(file_path, "rb") as f:
            chunk = f.read(8192)
            if b"\x00" in chunk:
                return True
    except Exception:
        return True

    return False


def count_lines(file_path: str, max_bytes: int = 5 * 1024 * 1024) -> int:
    """
    Fast chunked line counter for text files under max_bytes.
    """
    try:
        size = os.path.getsize(file_path)
        if size > max_bytes:
            return 0

        lines = 0
        with open(file_path, "rb") as f:
            for chunk in iter(lambda: f.read(65536), b""):
                lines += chunk.count(b"\n")
        return lines
    except Exception:
        return 0


def read_head_text(file_path: str, max_bytes: int = 8192) -> str:
    """
    Read up to max_bytes from file head decoded safely as UTF-8 / latin-1 (no crashes).
    """
    try:
        with open(file_path, "rb") as f:
            chunk = f.read(max_bytes)
            return chunk.decode("utf-8", errors="ignore")
    except Exception:
        return ""


def walk_source_files(
    source_root: str,
    ignore_dirs: List[str] = None
) -> Generator[Tuple[str, str, int, bool], None, None]:
    """
    Yields tuples of (full_path, rel_path, file_size, is_bin)
    skipping ignored directories.
    """
    if ignore_dirs is None:
        ignore_set = DEFAULT_IGNORE_DIRS
    else:
        ignore_set = {d.lower() for d in ignore_dirs}

    source_root = os.path.abspath(source_root)

    for root, dirs, files in os.walk(source_root):
        # Filter directories in-place to avoid descending into ignored folders
        dirs[:] = [d for d in dirs if d.lower() not in ignore_set]

        for file in files:
            full_path = os.path.join(root, file)
            rel_path = normalize_rel_path(source_root, full_path)

            # Extra safety check on path segments
            segments = [s.lower() for s in rel_path.split("/")]
            if any(s in ignore_set for s in segments[:-1]):
                continue

            try:
                size = os.path.getsize(full_path)
            except OSError:
                size = 0

            ext = os.path.splitext(file)[1].lstrip(".").lower()
            bin_flag = is_binary(full_path, ext)

            yield (full_path, rel_path, size, bin_flag)
