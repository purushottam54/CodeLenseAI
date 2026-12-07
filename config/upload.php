<?php
/**
 * CodeLens AI — Project Upload & File Scanner Configuration
 *
 * All limits, quotas, and ignore rules for Module 1.
 */

// Maximum ZIP archive size in megabytes allowed for upload
define('MAX_ZIP_SIZE_MB', 100);

// Maximum number of files allowed in a single codebase
define('MAX_FILES', 5000);

// Maximum cumulative uncompressed codebase size in megabytes
define('MAX_UNCOMPRESSED_MB', 500);

// Maximum single file size in megabytes to read for line counting (larger files are indexed but skipped for lines)
define('MAX_SINGLE_FILE_MB', 5);

// Rate limiting: Maximum imports allowed per minute per session
define('MAX_IMPORTS_PER_MINUTE', 5);

// Directories to skip during file scanning and extraction
const IGNORE_DIRS = [
    '.git',
    '.svn',
    '.hg',
    'node_modules',
    'vendor',
    'dist',
    'build',
    '.idea',
    '.vscode',
    '__pycache__',
    '.next',
    '.nuxt',
    'target',
    'bin',
    'obj',
    'venv',
    '.venv',
    'env',
    '.env',
    'coverage',
    '.nyc_output',
    '.turbo',
    '.cache',
];

// Binary file extensions that should be marked is_binary = 1 without line counting
const BINARY_EXTENSIONS = [
    // Images & Icons
    'png', 'jpg', 'jpeg', 'gif', 'bmp', 'ico', 'webp', 'svgz', 'tiff', 'psd', 'ai',
    // Media & Audio/Video
    'mp3', 'mp4', 'wav', 'ogg', 'avi', 'mov', 'flv', 'mkv', 'webm', 'aac', 'm4a',
    // Archives & Compressed
    'zip', 'tar', 'gz', 'bz2', 'xz', '7z', 'rar', 'tgz', 'tbz2', 'z', 'iso', 'dmg',
    // Executables, Libraries, Binaries
    'exe', 'dll', 'so', 'dylib', 'bin', 'o', 'obj', 'class', 'pyc', 'pyd', 'jar', 'war', 'ear',
    // Fonts
    'woff', 'woff2', 'ttf', 'otf', 'eot',
    // Documents & PDFs
    'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
    // Database and misc binaries
    'sqlite', 'db', 'sqlite3', 'dat', 'bak',
];
