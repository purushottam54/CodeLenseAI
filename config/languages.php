<?php
/**
 * CodeLens AI — Programming Languages & Extension Mapping Configuration
 *
 * Defines supported languages (full analysis tier), category classification,
 * extension lookups, and special filename patterns.
 */

// Languages with full analysis planned/supported in CodeLens AI
const SUPPORTED_LANGUAGES = [
    'Python',
    'JavaScript',
    'TypeScript',
    'PHP',
];

// Special exact filename mappings (highest precedence)
const FILENAME_MAP = [
    'dockerfile'       => ['language' => 'Dockerfile', 'category' => 'build'],
    'makefile'         => ['language' => 'Makefile', 'category' => 'build'],
    'cmakelists.txt'   => ['language' => 'CMake', 'category' => 'build'],
    'composer.json'    => ['language' => 'PHP', 'category' => 'config'],
    'package.json'     => ['language' => 'JavaScript', 'category' => 'config'],
    'pom.xml'          => ['language' => 'XML', 'category' => 'build'],
    'build.gradle'     => ['language' => 'Gradle', 'category' => 'build'],
    'gemfile'          => ['language' => 'Ruby', 'category' => 'config'],
    'cargo.toml'       => ['language' => 'Rust', 'category' => 'config'],
    'go.mod'           => ['language' => 'Go', 'category' => 'build'],
    'go.sum'           => ['language' => 'Go', 'category' => 'build'],
    '.gitignore'       => ['language' => 'Git Config', 'category' => 'config'],
    '.gitattributes'   => ['language' => 'Git Config', 'category' => 'config'],
    '.dockerignore'    => ['language' => 'Docker Config', 'category' => 'config'],
    '.editorconfig'    => ['language' => 'EditorConfig', 'category' => 'config'],
    '.env'             => ['language' => 'Env Config', 'category' => 'config'],
    '.env.example'     => ['language' => 'Env Config', 'category' => 'config'],
];

// Extension to Language and Category Map
const EXTENSION_MAP = [
    // Source Code (Counts toward primary language & percentage)
    'py'         => ['language' => 'Python', 'category' => 'source'],
    'pyw'        => ['language' => 'Python', 'category' => 'source'],
    'js'         => ['language' => 'JavaScript', 'category' => 'source'],
    'jsx'        => ['language' => 'JavaScript', 'category' => 'source'],
    'mjs'        => ['language' => 'JavaScript', 'category' => 'source'],
    'cjs'        => ['language' => 'JavaScript', 'category' => 'source'],
    'ts'         => ['language' => 'TypeScript', 'category' => 'source'],
    'tsx'        => ['language' => 'TypeScript', 'category' => 'source'],
    'java'       => ['language' => 'Java', 'category' => 'source'],
    'php'        => ['language' => 'PHP', 'category' => 'source'],
    'phtml'      => ['language' => 'PHP', 'category' => 'source'],
    'cs'         => ['language' => 'C#', 'category' => 'source'],
    'cpp'        => ['language' => 'C++', 'category' => 'source'],
    'cc'         => ['language' => 'C++', 'category' => 'source'],
    'cxx'        => ['language' => 'C++', 'category' => 'source'],
    'hpp'        => ['language' => 'C++', 'category' => 'source'],
    'hh'         => ['language' => 'C++', 'category' => 'source'],
    'c'          => ['language' => 'C', 'category' => 'source'],
    'go'         => ['language' => 'Go', 'category' => 'source'],
    'rb'         => ['language' => 'Ruby', 'category' => 'source'],
    'rs'         => ['language' => 'Rust', 'category' => 'source'],
    'kt'         => ['language' => 'Kotlin', 'category' => 'source'],
    'kts'        => ['language' => 'Kotlin', 'category' => 'source'],
    'swift'      => ['language' => 'Swift', 'category' => 'source'],
    'vue'        => ['language' => 'Vue', 'category' => 'source'],
    'dart'       => ['language' => 'Dart', 'category' => 'source'],
    'scala'      => ['language' => 'Scala', 'category' => 'source'],
    'lua'        => ['language' => 'Lua', 'category' => 'source'],
    'r'          => ['language' => 'R', 'category' => 'source'],
    'pl'         => ['language' => 'Perl', 'category' => 'source'],
    'pm'         => ['language' => 'Perl', 'category' => 'source'],

    // Markup
    'html'       => ['language' => 'HTML', 'category' => 'markup'],
    'htm'        => ['language' => 'HTML', 'category' => 'markup'],
    'svg'        => ['language' => 'SVG', 'category' => 'markup'],

    // Style
    'css'        => ['language' => 'CSS', 'category' => 'style'],
    'scss'       => ['language' => 'SCSS', 'category' => 'style'],
    'sass'       => ['language' => 'SASS', 'category' => 'style'],
    'less'       => ['language' => 'Less', 'category' => 'style'],

    // Data
    'sql'        => ['language' => 'SQL', 'category' => 'data'],
    'json'       => ['language' => 'JSON', 'category' => 'data'],
    'xml'        => ['language' => 'XML', 'category' => 'data'],
    'csv'        => ['language' => 'CSV', 'category' => 'data'],
    'graphql'    => ['language' => 'GraphQL', 'category' => 'data'],
    'gql'        => ['language' => 'GraphQL', 'category' => 'data'],
    'proto'      => ['language' => 'Protocol Buffers', 'category' => 'data'],

    // Config
    'yml'        => ['language' => 'YAML', 'category' => 'config'],
    'yaml'       => ['language' => 'YAML', 'category' => 'config'],
    'toml'       => ['language' => 'TOML', 'category' => 'config'],
    'ini'        => ['language' => 'INI', 'category' => 'config'],
    'conf'       => ['language' => 'Config', 'category' => 'config'],

    // Documentation
    'md'         => ['language' => 'Markdown', 'category' => 'docs'],
    'markdown'   => ['language' => 'Markdown', 'category' => 'docs'],
    'txt'        => ['language' => 'Plain Text', 'category' => 'docs'],
    'rst'        => ['language' => 'reStructuredText', 'category' => 'docs'],

    // Build / Scripts
    'sh'         => ['language' => 'Shell', 'category' => 'build'],
    'bash'       => ['language' => 'Shell', 'category' => 'build'],
    'zsh'        => ['language' => 'Shell', 'category' => 'build'],
    'bat'        => ['language' => 'Batch', 'category' => 'build'],
    'cmd'        => ['language' => 'Batch', 'category' => 'build'],
    'ps1'        => ['language' => 'PowerShell', 'category' => 'build'],
];

/**
 * Check if a language is in the supported analysis tier.
 */
function is_language_supported(?string $language): bool
{
    if (!$language) return false;
    return in_array($language, SUPPORTED_LANGUAGES, true);
}
