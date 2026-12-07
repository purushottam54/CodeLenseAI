<?php
/**
 * Health check endpoint.
 * Returns {status: "ok"} with optional DB connectivity check.
 */

// Already bootstrapped by api/index.php

$response = [
    'status'    => 'ok',
    'timestamp' => date('c'),
    'php'       => PHP_VERSION,
];

// Optionally check DB if ?db=1
if (isset($_GET['db'])) {
    try {
        $pdo = Database::connect();
        $pdo->query('SELECT 1');
        $response['database'] = 'connected';
    } catch (PDOException $ex) {
        $response['database'] = 'error';
        if (APP_DEBUG) {
            $response['db_error'] = $ex->getMessage();
        }
    }
}

json_response($response);
