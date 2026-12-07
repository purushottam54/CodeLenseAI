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

// Show errors in dev, hide in production
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', LOGS_PATH . '/php-errors.log');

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
