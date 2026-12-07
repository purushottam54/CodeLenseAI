"""
CodeLens AI — Language Builtins and Standard Libraries

Contains lists of language-level built-in functions and standard libraries
that should be skipped during call and import resolution to avoid false edges.
"""
import sys

# Built-in call names to ignore
PYTHON_BUILTINS = {
    "abs", "all", "any", "ascii", "bin", "bool", "breakpoint", "bytearray", "bytes",
    "callable", "chr", "classmethod", "compile", "complex", "delattr", "dict", "dir",
    "divmod", "enumerate", "eval", "exec", "filter", "float", "format", "frozenset",
    "getattr", "globals", "hasattr", "hash", "help", "hex", "id", "input", "int",
    "isinstance", "issubclass", "iter", "len", "list", "locals", "map", "max",
    "memoryview", "min", "next", "object", "oct", "open", "ord", "pow", "print",
    "property", "range", "repr", "reversed", "round", "set", "setattr", "slice",
    "sorted", "staticmethod", "str", "sum", "super", "tuple", "type", "vars", "zip",
}

JS_BUILTINS = {
    "console", "log", "warn", "error", "info", "debug", "trace", "table", "assert",
    "alert", "prompt", "confirm", "setTimeout", "setInterval", "clearTimeout", "clearInterval",
    "requestAnimationFrame", "cancelAnimationFrame", "fetch", "parseInt", "parseFloat",
    "isNaN", "isFinite", "encodeURI", "decodeURI", "encodeURIComponent", "decodeURIComponent",
    "escape", "unescape", "eval", "Function", "Object", "Array", "String", "Number", "Boolean",
    "Symbol", "BigInt", "Date", "RegExp", "Error", "TypeError", "RangeError", "SyntaxError",
    "Map", "Set", "WeakMap", "WeakSet", "Promise", "Proxy", "Reflect", "JSON", "Math",
    "Intl", "ArrayBuffer", "DataView", "Float32Array", "Float64Array", "Int8Array", "Int16Array",
    "Int32Array", "Uint8Array", "Uint16Array", "Uint32Array", "require",
}

PHP_BUILTINS = {
    "echo", "print", "var_dump", "print_r", "isset", "empty", "die", "exit", "count",
    "sizeof", "strlen", "substr", "strpos", "strrpos", "stripos", "str_replace", "preg_replace",
    "preg_match", "preg_match_all", "explode", "implode", "join", "trim", "ltrim", "rtrim",
    "array_merge", "array_map", "array_filter", "array_reduce", "array_keys", "array_values",
    "array_key_exists", "in_array", "array_search", "array_push", "array_pop", "array_shift",
    "array_unshift", "json_encode", "json_decode", "sprintf", "printf", "file_get_contents",
    "file_put_contents", "file_exists", "is_file", "is_dir", "mkdir", "unlink", "header",
    "time", "date", "strtotime", "microtime", "md5", "sha1", "hash", "is_array", "is_string",
    "is_numeric", "is_int", "is_bool", "is_null", "is_object", "intval", "strval", "floatval",
    "boolval", "define", "defined", "function_exists", "class_exists", "method_exists",
    "property_exists", "error_log", "trigger_error", "session_start", "session_destroy",
}

# Standard modules/packages
NODE_BUILTINS = {
    "assert", "async_hooks", "buffer", "child_process", "cluster", "console", "constants",
    "crypto", "dgram", "diagnostics_channel", "dns", "domain", "events", "fs", "fs/promises",
    "http", "http2", "https", "inspector", "module", "net", "os", "path", "perf_hooks",
    "process", "punycode", "querystring", "readline", "repl", "stream", "stream/promises",
    "stream/consumers", "stream/web", "string_decoder", "timers", "timers/promises", "tls",
    "trace_events", "tty", "url", "util", "util/types", "v8", "vm", "wasi", "worker_threads",
    "zlib",
}

def get_python_stdlib() -> set:
    if hasattr(sys, "stdlib_module_names"):
        return set(sys.stdlib_module_names)
    # Fallback for Python < 3.10
    return {
        "abc", "argparse", "array", "ast", "asyncio", "base64", "collections", "contextlib",
        "copy", "csv", "datetime", "decimal", "functools", "glob", "hashlib", "http",
        "importlib", "inspect", "io", "itertools", "json", "logging", "math", "os",
        "pathlib", "pickle", "random", "re", "shutil", "socket", "sqlite3", "ssl",
        "string", "subprocess", "sys", "tempfile", "threading", "time", "traceback",
        "typing", "unittest", "urllib", "uuid", "warnings", "weakref", "xml", "zipfile",
    }

def is_builtin_call(name: str) -> bool:
    if not name:
        return True
    n = name.lower()
    return (n in PYTHON_BUILTINS) or (n in JS_BUILTINS) or (n in PHP_BUILTINS)
