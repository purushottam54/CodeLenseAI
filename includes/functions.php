<?php
/**
 * Global helper functions.
 * Kept deliberately small — only the essentials for the skeleton.
 */

/**
 * HTML-escape a string to prevent XSS.
 */
function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Build a URL relative to BASE_URL.
 * e.g. url('/dashboard.php') → '/Codelense/dashboard.php'
 */
function url(string $path = ''): string
{
    return rtrim(BASE_URL, '/') . '/' . ltrim($path, '/');
}

/**
 * Build a URL to an asset file.
 * e.g. asset('css/app.css') → '/Codelense/assets/css/app.css'
 */
function asset(string $path): string
{
    return url('assets/' . ltrim($path, '/'));
}

/**
 * Send a JSON response and exit.
 */
function json_response(mixed $data, int $status = 200): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

/**
 * Generate or retrieve the current CSRF token.
 */
function csrf_token(): string
{
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
}

/**
 * Output a hidden CSRF input field for forms.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Validate the submitted CSRF token. Aborts with 403 on failure.
 */
function csrf_check(): void
{
    $submitted = $_POST['_csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($submitted)) {
        // Check JSON body if Content-Type is json
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && !empty($decoded['_csrf_token'])) {
                $submitted = $decoded['_csrf_token'];
            }
        }
    }

    if (empty($submitted) || !hash_equals(csrf_token(), $submitted)) {
        http_response_code(403);
        $isApi = str_contains($_SERVER['REQUEST_URI'] ?? '', '/api/')
            || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
        if ($isApi) {
            json_response(['ok' => false, 'error' => 'Invalid or missing CSRF token.'], 403);
        }
        exit('Invalid CSRF token.');
    }
}

/**
 * Set or get a one-time flash message (stored in session).
 */
function flash(?string $key = null, ?string $message = null): mixed
{
    // Set
    if ($key !== null && $message !== null) {
        $_SESSION['_flash'][$key] = $message;
        return null;
    }
    // Get + clear
    if ($key !== null) {
        $msg = $_SESSION['_flash'][$key] ?? null;
        unset($_SESSION['_flash'][$key]);
        return $msg;
    }
    // Get all + clear
    $all = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $all;
}

/**
 * Check if the current request matches a given path (for nav highlighting).
 */
function is_active(string $path): bool
{
    $current = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    return str_ends_with($current, $path);
}

/**
 * Include a component partial, passing variables as an associative array.
 */
function component(string $name, array $params = []): void
{
    extract($params, EXTR_SKIP);
    include INCLUDES_PATH . '/components/' . $name . '.php';
}

/**
 * Check session rate limit for imports.
 */
function check_import_rate_limit(): void
{
    $now = time();
    $window = 60; // 1 minute
    $limit = defined('MAX_IMPORTS_PER_MINUTE') ? MAX_IMPORTS_PER_MINUTE : 5;

    if (!isset($_SESSION['_import_timestamps']) || !is_array($_SESSION['_import_timestamps'])) {
        $_SESSION['_import_timestamps'] = [];
    }

    // Filter timestamps within the last 60 seconds
    $_SESSION['_import_timestamps'] = array_filter(
        $_SESSION['_import_timestamps'],
        fn($t) => ($now - $t) < $window
    );

    if (count($_SESSION['_import_timestamps']) >= $limit) {
        json_response([
            'ok' => false,
            'error' => "Rate limit exceeded. Maximum {$limit} imports per minute allowed.",
        ], 429);
    }

    $_SESSION['_import_timestamps'][] = $now;
}

/**
 * Get the current page title for <title> tag.
 */
function page_title(?string $title = null): string
{
    return $title ? e($title) . ' — ' . APP_NAME : APP_NAME;
}
