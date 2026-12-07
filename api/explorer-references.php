<?php
/**
 * API: explorer-references.php
 * Read-only endpoint returning outgoing calls and incoming callers for a symbol
 * from existing code_calls and symbol_edges tables.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$projectId = (int)($_GET['project_id'] ?? $_GET['id'] ?? 0);
$symbolId  = (int)($_GET['symbol_id'] ?? 0);

if ($projectId <= 0 || $symbolId <= 0) {
    json_response(['ok' => false, 'error' => 'Valid Project ID and Symbol ID are required.'], 400);
}

try {
    $db = Database::connect();

    $stmtSym = $db->prepare(
        "SELECT id, file_id, name, qualified_name, kind
         FROM code_symbols
         WHERE id = ? AND project_id = ?"
    );
    $stmtSym->execute([$symbolId, $projectId]);
    $sym = $stmtSym->fetch();

    if (!$sym) {
        json_response(['ok' => false, 'error' => 'Symbol not found in project.'], 404);
    }

    // 1. Outgoing calls made by this symbol (from code_calls)
    $stmtOut = $db->prepare(
        "SELECT cc.callee_name, cc.callee_object, cc.line, cc.file_id, pf.path AS file_path
         FROM code_calls cc
         JOIN project_files pf ON pf.id = cc.file_id
         WHERE cc.project_id = ? AND cc.caller_symbol_id = ?
         ORDER BY cc.line ASC
         LIMIT 40"
    );
    $stmtOut->execute([$projectId, $symbolId]);
    $outgoing = $stmtOut->fetchAll() ?: [];

    // Also include symbol_edges outgoing if populated
    try {
        $stmtOutEdges = $db->prepare(
            "SELECT se.edge_type, cs.id AS target_id, cs.name AS callee_name, cs.file_id, cs.start_line AS line, pf.path AS file_path
             FROM symbol_edges se
             JOIN code_symbols cs ON cs.id = se.target_symbol_id
             JOIN project_files pf ON pf.id = cs.file_id
             WHERE se.project_id = ? AND se.source_symbol_id = ?
             LIMIT 30"
        );
        $stmtOutEdges->execute([$projectId, $symbolId]);
        $outEdges = $stmtOutEdges->fetchAll() ?: [];
    } catch (Throwable) {
        $outEdges = [];
    }

    // 2. Incoming callers (places that call this symbol name or target_symbol_id)
    $stmtIn = $db->prepare(
        "SELECT cc.line, cc.file_id, pf.path AS file_path,
                cs.id AS caller_id, cs.name AS caller_name, cs.kind AS caller_kind
         FROM code_calls cc
         JOIN project_files pf ON pf.id = cc.file_id
         LEFT JOIN code_symbols cs ON cs.id = cc.caller_symbol_id
         WHERE cc.project_id = ? AND cc.callee_name = ?
         ORDER BY pf.path ASC, cc.line ASC
         LIMIT 50"
    );
    $stmtIn->execute([$projectId, $sym['name']]);
    $incoming = $stmtIn->fetchAll() ?: [];

    try {
        $stmtInEdges = $db->prepare(
            "SELECT se.edge_type, cs.id AS caller_id, cs.name AS caller_name, cs.kind AS caller_kind,
                    cs.file_id, cs.start_line AS line, pf.path AS file_path
             FROM symbol_edges se
             JOIN code_symbols cs ON cs.id = se.source_symbol_id
             JOIN project_files pf ON pf.id = cs.file_id
             WHERE se.project_id = ? AND se.target_symbol_id = ?
             LIMIT 30"
        );
        $stmtInEdges->execute([$projectId, $symbolId]);
        $inEdges = $stmtInEdges->fetchAll() ?: [];
    } catch (Throwable) {
        $inEdges = [];
    }

    json_response([
        'ok'   => true,
        'data' => [
            'symbol'    => $sym,
            'outgoing'  => $outgoing,
            'out_edges' => $outEdges,
            'incoming'  => $incoming,
            'in_edges'  => $inEdges,
        ],
    ]);
} catch (Throwable $e) {
    json_response(['ok' => false, 'error' => $e->getMessage()], 500);
}
