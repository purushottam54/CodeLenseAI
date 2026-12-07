<?php
/**
 * Bootstrap — included at the top of every page.
 * Loads config, starts session, sets error handling, and pulls in helpers.
 */

// ── Errors ──────────────────────────────────────────────────
error_reporting(E_ALL);

// ── Config ──────────────────────────────────────────────────
require_once __DIR__ . '/../config/app.php';

// Load real secrets if available (gitignored)
$secretsFile = CONFIG_PATH . '/secrets.php';
if (file_exists($secretsFile)) {
    require_once $secretsFile;
}

// Upload & file scanner limits
require_once CONFIG_PATH . '/upload.php';

// Language detection mappings & supported tiers
require_once CONFIG_PATH . '/languages.php';

// Ensure logs directory exists
if (!is_dir(LOGS_PATH)) {
    @mkdir(LOGS_PATH, 0755, true);
}

$isApiRequest = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/')
    || str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/')
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

// Show errors in dev for HTML pages; never emit HTML errors on API requests
ini_set('display_errors', (!$isApiRequest && APP_DEBUG) ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', LOGS_PATH . '/php-error.log');

if ($isApiRequest) {
    if (ob_get_level() === 0) {
        ob_start();
    }

    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        error_log("[PHP Error {$severity}] {$message} in {$file}:{$line}");
        if (in_array($severity, [E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
            throw new ErrorException($message, 0, $severity, $file, $line);
        }
        return true;
    });

    set_exception_handler(static function (Throwable $e): void {
        error_log('[Uncaught Exception] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok'    => false,
            'error' => 'A server error occurred. Check storage/logs/php-error.log.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    });

    register_shutdown_function(static function (): void {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            error_log("[Fatal Error {$err['type']}] {$err['message']} in {$err['file']}:{$err['line']}");
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            if (!headers_sent()) {
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'ok'    => false,
                'error' => 'A server error occurred. Check storage/logs/php-error.log.',
            ], JSON_UNESCAPED_UNICODE);
        }
    });
}

// ── Database ────────────────────────────────────────────────
require_once CONFIG_PATH . '/database.php';

// ── Session ─────────────────────────────────────────────────
if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'use_strict_mode' => true,
    ]);
}

// ── Helpers ─────────────────────────────────────────────────
require_once __DIR__ . '/functions.php';

// ── Services ────────────────────────────────────────────────
require_once __DIR__ . '/services/ProjectService.php';
require_once __DIR__ . '/services/FileScanner.php';
require_once __DIR__ . '/services/ZipImporter.php';
require_once __DIR__ . '/services/GitHubImporter.php';
require_once __DIR__ . '/services/EngineRunner.php';
require_once __DIR__ . '/services/LanguageService.php';
require_once __DIR__ . '/services/ParserService.php';
require_once __DIR__ . '/services/GraphService.php';
require_once __DIR__ . '/services/ApiDiscoveryService.php';
