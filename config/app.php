<?php
/**
 * Application Configuration
 * Central place for app-wide constants and path definitions.
 */

// App identity
define('APP_NAME', 'CodeLens AI');
define('APP_VERSION', '0.1.0');

// Environment: 'development' or 'production'
define('APP_ENV', 'development');
define('APP_DEBUG', APP_ENV === 'development');

// Base URL — change this to match your XAMPP vhost or subfolder
define('BASE_URL', '/Codelense');

// Filesystem paths (absolute)
define('ROOT_PATH', dirname(__DIR__));
define('CONFIG_PATH', ROOT_PATH . '/config');
define('INCLUDES_PATH', ROOT_PATH . '/includes');
define('ASSETS_PATH', ROOT_PATH . '/assets');
define('STORAGE_PATH', ROOT_PATH . '/storage');
define('ENGINE_PATH', ROOT_PATH . '/engine');
define('UPLOADS_PATH', STORAGE_PATH . '/uploads');
define('CACHE_PATH', STORAGE_PATH . '/cache');
define('LOGS_PATH', STORAGE_PATH . '/logs');

// Gemini AI — actual key lives in config/secrets.php (gitignored)
define('GEMINI_API_KEY', ''); // Overridden by secrets.php if present
define('GEMINI_MODEL', 'gemini-2.0-flash');
define('GEMINI_ENDPOINT', 'https://generativelanguage.googleapis.com/v1beta');

// Python engine
if (!defined('PYTHON_BIN')) {
    $venvWin = ROOT_PATH . '/.venv/Scripts/python.exe';
    $venvUnix = ROOT_PATH . '/.venv/bin/python';
    if (file_exists($venvWin)) {
        define('PYTHON_BIN', $venvWin);
    } elseif (file_exists($venvUnix)) {
        define('PYTHON_BIN', $venvUnix);
    } else {
        define('PYTHON_BIN', strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' ? 'python' : 'python3');
    }
}
define('ENGINE_ENTRY', ENGINE_PATH . '/main.py');
