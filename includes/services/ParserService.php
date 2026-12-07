<?php
/**
 * ParserService
 *
 * Coordinates AST extraction across codebase files:
 * - Manages asynchronous parsing jobs and locks
 * - Batches symbols, imports, and calls into MySQL with local-to-database ID resolution
 * - Provides query interfaces for Code Explorer (file tree, symbol hierarchy, source reader)
 */

class ParserService
{
    private PDO $db;
    private EngineRunner $runner;

    public function __construct(?PDO $db = null, ?EngineRunner $runner = null)
    {
        $this->db = $db ?? Database::connect();
        $this->runner = $runner ?? new EngineRunner($this->db);
    }

    /**
     * Start an asynchronous background parsing job for a project.
     */
    public function startParseJob(int $projectId): array
    {
        $stmtP = $this->db->prepare("SELECT id, name, parse_status, storage_path FROM projects WHERE id = ?");
        $stmtP->execute([$projectId]);
        $project = $stmtP->fetch();

        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/parse-progress.json';

        // Stale job & lock check
        if ($project['parse_status'] === 'running') {
            $isStale = true;
            if (file_exists($progressFile)) {
                $lastModified = filemtime($progressFile);
                if (time() - $lastModified < 600) { // 10 minutes active threshold
                    $isStale = false;
                }
            }

            if (!$isStale) {
                throw new RuntimeException("A parsing job is already running for this project.");
            } else {
                // Recover stale job
                $this->db->prepare("UPDATE projects SET parse_status = 'failed', error_message = 'Previous parse job timed out or went stale' WHERE id = ?")
                         ->execute([$projectId]);
            }
        }

        // Set status to running
        $this->db->prepare("UPDATE projects SET parse_status = 'running', error_message = NULL WHERE id = ?")
                 ->execute([$projectId]);

        // Initialize progress file
        $jobsDir = STORAGE_PATH . '/projects/' . $projectId . '/jobs';
        if (!is_dir($jobsDir)) {
            mkdir($jobsDir, 0755, true);
        }

        $initProgress = [
            'total'        => 0,
            'done'         => 0,
            'percent'      => 0,
            'current_file' => 'Starting parser engine...',
        ];
        file_put_contents($progressFile, json_encode($initProgress));

        // Spawn background worker CLI (PHP_BINARY is httpd.exe under Apache mod_php on Windows)
        $phpBin = PHP_BINARY ?: 'php';
        if (stripos(basename($phpBin), 'httpd') !== false || stripos(basename($phpBin), 'apache') !== false) {
            $cand = defined('PHP_BINDIR') ? PHP_BINDIR . DIRECTORY_SEPARATOR . (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' ? 'php.exe' : 'php') : '';
            if ($cand && file_exists($cand)) {
                $phpBin = $cand;
            } elseif (file_exists('D:\\xampp\\php\\php.exe')) {
                $phpBin = 'D:\\xampp\\php\\php.exe';
            } else {
                $phpBin = 'php';
            }
        }
        $workerScript = ROOT_PATH . '/bin/worker_parse.php';
        $logsDir = LOGS_PATH;
        if (!is_dir($logsDir)) mkdir($logsDir, 0755, true);
        $logFile = $logsDir . '/parse-' . $projectId . '.log';

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $psPhp = str_replace("'", "''", $phpBin);
            $psWorker = str_replace("'", "''", str_replace('/', '\\', $workerScript));
            $psLog = str_replace("'", "''", str_replace('/', '\\', $logFile));
            $psErr = str_replace("'", "''", str_replace('/', '\\', $logFile . '.err'));
            $cmd = 'powershell -NoProfile -NonInteractive -Command "Start-Process -WindowStyle Hidden -FilePath \''
                 . $psPhp . '\' -ArgumentList \'' . $psWorker . '\',\'' . (int)$projectId
                 . '\' -RedirectStandardOutput \'' . $psLog . '\' -RedirectStandardError \'' . $psErr . '\'"';
            @pclose(@popen($cmd, 'r'));
        } else {
            $cmd = escapeshellarg($phpBin) . ' '
                 . escapeshellarg($workerScript) . ' '
                 . (int)$projectId . ' > ' . escapeshellarg($logFile) . ' 2>&1 &';
            @exec($cmd);
        }

        return [
            'status'     => 'running',
            'project_id' => $projectId,
        ];
    }

    /**
     * Process project AST parsing synchronously (called by background worker or tests).
     */
    public function processProject(int $projectId): array
    {
        $stmtP = $this->db->prepare("SELECT id, name, storage_path FROM projects WHERE id = ?");
        $stmtP->execute([$projectId]);
        $project = $stmtP->fetch();

        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        // Gather files to parse from project_files
        $stmtFiles = $this->db->prepare(
            "SELECT id, path, language, category, size_bytes
             FROM project_files
             WHERE project_id = ? AND is_binary = 0"
        );
        $stmtFiles->execute([$projectId]);
        $allFiles = $stmtFiles->fetchAll() ?: [];

        $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/parse-progress.json';

        $options = [
            'progress_file'  => str_replace('\\', '/', $progressFile),
            'files_to_parse' => $allFiles,
        ];

        try {
            $result = $this->runner->run('code_parse', $projectId, $options);
            $this->saveResults($projectId, $result);

            // Mark projects done
            $summary = $result['summary'] ?? [];
            $parsedCount = (int)($summary['parsed'] ?? 0);
            $symCount = (int)($summary['symbols'] ?? 0);

            $stmtDone = $this->db->prepare(
                "UPDATE projects
                 SET parse_status = 'done', parsed_files = ?, symbol_count = ?,
                     graph_status = 'not_started', edge_count = 0, cycle_count = 0, unresolved_import_count = 0,
                     api_status = 'not_started', endpoint_count = 0, unmatched_call_count = 0,
                     arch_status = 'not_started', arch_component_count = 0, arch_violation_count = 0,
                     error_message = NULL, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $stmtDone->execute([$parsedCount, $symCount, $projectId]);

            return $summary;

        } catch (Throwable $e) {
            $stmtFail = $this->db->prepare(
                "UPDATE projects
                 SET parse_status = 'failed', error_message = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $stmtFail->execute([mb_substr($e->getMessage(), 0, 500), $projectId]);
            throw $e;
        }
    }

    /**
     * Atomically save parsed files, symbols, imports, and calls to MySQL.
     */
    public function saveResults(int $projectId, array $data): void
    {
        $filesData = $data['files'] ?? [];

        // Preload existing project_files ID map
        $stmtPF = $this->db->prepare("SELECT id, path FROM project_files WHERE project_id = ?");
        $stmtPF->execute([$projectId]);
        $fileMap = [];
        while ($row = $stmtPF->fetch()) {
            $norm = str_replace('\\', '/', $row['path']);
            $fileMap[$norm] = (int)$row['id'];
        }

        $this->db->beginTransaction();
        try {
            // 1. Delete previous symbols, imports, calls, and graph data
            $this->db->prepare("DELETE FROM code_symbols WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM code_imports WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM code_calls WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM dependency_edges WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM symbol_edges WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM graph_metrics WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM graph_cycles WHERE project_id = ?")->execute([$projectId]);

            // Prepared statements for inserts
            $stmtUpdateFile = $this->db->prepare(
                "UPDATE project_files SET parse_status = ?, parse_error = ? WHERE id = ?"
            );

            $stmtInsertSym = $this->db->prepare(
                "INSERT INTO code_symbols
                 (project_id, file_id, parent_id, kind, name, qualified_name, visibility, is_static, is_abstract, is_async,
                  return_type, params_json, decorators_json, docstring, extends_name, implements_json, start_line, end_line, loc)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );

            $allImportsToInsert = [];
            $allCallsToInsert = [];
            $localToReal = []; // [fileId . '_' . local_id] => realId

            foreach ($filesData as $f) {
                $relPath = str_replace('\\', '/', $f['path']);
                $fileId = $fileMap[$relPath] ?? null;

                if (!$fileId) {
                    continue;
                }

                $status = in_array($f['status'], ['pending', 'parsed', 'skipped', 'failed'], true) ? $f['status'] : 'failed';
                $err = !empty($f['error']) ? mb_substr((string)$f['error'], 0, 255) : null;
                $stmtUpdateFile->execute([$status, $err, $fileId]);

                $symbols = $f['symbols'] ?? [];
                $imports = $f['imports'] ?? [];
                $calls = $f['calls'] ?? [];

                // Sort symbols topologically: parent_local_id IS NULL first, then children
                $symbolsByLocal = [];
                foreach ($symbols as $sym) {
                    $symbolsByLocal[$sym['local_id']] = $sym;
                }

                $insertedLocals = [];
                $pendingSymbols = $symbols;
                $safetyLoops = 0;

                while (!empty($pendingSymbols) && $safetyLoops < 10) {
                    $safetyLoops++;
                    $remaining = [];

                    foreach ($pendingSymbols as $sym) {
                        $pLocal = $sym['parent_local_id'];

                        // If top-level OR parent already inserted
                        if ($pLocal === null || isset($insertedLocals[$pLocal])) {
                            $parentRealId = ($pLocal !== null) ? ($localToReal[$fileId . '_' . $pLocal] ?? null) : null;

                            $stmtInsertSym->execute([
                                $projectId,
                                $fileId,
                                $parentRealId,
                                $sym['kind'],
                                mb_substr($sym['name'], 0, 255),
                                !empty($sym['qualified_name']) ? mb_substr($sym['qualified_name'], 0, 500) : null,
                                $sym['visibility'] ?? 'none',
                                !empty($sym['is_static']) ? 1 : 0,
                                !empty($sym['is_abstract']) ? 1 : 0,
                                !empty($sym['is_async']) ? 1 : 0,
                                !empty($sym['return_type']) ? mb_substr($sym['return_type'], 0, 255) : null,
                                !empty($sym['params']) ? json_encode($sym['params']) : null,
                                !empty($sym['decorators']) ? json_encode($sym['decorators']) : null,
                                !empty($sym['docstring']) ? mb_substr($sym['docstring'], 0, 500) : null,
                                !empty($sym['extends']) ? mb_substr($sym['extends'], 0, 255) : null,
                                !empty($sym['implements']) ? json_encode($sym['implements']) : null,
                                (int)$sym['start_line'],
                                (int)$sym['end_line'],
                                (int)$sym['loc'],
                            ]);

                            $realId = (int)$this->db->lastInsertId();
                            $localToReal[$fileId . '_' . $sym['local_id']] = $realId;
                            $insertedLocals[$sym['local_id']] = true;
                        } else {
                            $remaining[] = $sym;
                        }
                    }

                    if (count($remaining) === count($pendingSymbols)) {
                        // Break circular/orphan parent reference
                        foreach ($remaining as $sym) {
                            $stmtInsertSym->execute([
                                $projectId,
                                $fileId,
                                null,
                                $sym['kind'],
                                mb_substr($sym['name'], 0, 255),
                                !empty($sym['qualified_name']) ? mb_substr($sym['qualified_name'], 0, 500) : null,
                                $sym['visibility'] ?? 'none',
                                !empty($sym['is_static']) ? 1 : 0,
                                !empty($sym['is_abstract']) ? 1 : 0,
                                !empty($sym['is_async']) ? 1 : 0,
                                !empty($sym['return_type']) ? mb_substr($sym['return_type'], 0, 255) : null,
                                !empty($sym['params']) ? json_encode($sym['params']) : null,
                                !empty($sym['decorators']) ? json_encode($sym['decorators']) : null,
                                !empty($sym['docstring']) ? mb_substr($sym['docstring'], 0, 500) : null,
                                !empty($sym['extends']) ? mb_substr($sym['extends'], 0, 255) : null,
                                !empty($sym['implements']) ? json_encode($sym['implements']) : null,
                                (int)$sym['start_line'],
                                (int)$sym['end_line'],
                                (int)$sym['loc'],
                            ]);
                            $realId = (int)$this->db->lastInsertId();
                            $localToReal[$fileId . '_' . $sym['local_id']] = $realId;
                        }
                        break;
                    }

                    $pendingSymbols = $remaining;
                }

                // Collect imports
                foreach ($imports as $imp) {
                    $allImportsToInsert[] = [
                        $projectId,
                        $fileId,
                        mb_substr($imp['module_path'], 0, 500),
                        !empty($imp['names']) ? json_encode($imp['names']) : null,
                        !empty($imp['alias']) ? mb_substr($imp['alias'], 0, 255) : null,
                        $imp['type'] ?? 'import',
                        !empty($imp['is_relative']) ? 1 : 0,
                        (int)($imp['line'] ?? 1),
                    ];
                }

                // Collect calls
                foreach ($calls as $call) {
                    $callerReal = !empty($call['caller_local_id'])
                        ? ($localToReal[$fileId . '_' . $call['caller_local_id']] ?? null)
                        : null;

                    $allCallsToInsert[] = [
                        $projectId,
                        $fileId,
                        $callerReal,
                        mb_substr($call['callee_name'], 0, 255),
                        !empty($call['callee_object']) ? mb_substr($call['callee_object'], 0, 255) : null,
                        (int)($call['line'] ?? 1),
                    ];
                }
            }

            // Batch insert imports in 250 chunks
            if (!empty($allImportsToInsert)) {
                $this->batchInsertRows(
                    'code_imports',
                    ['project_id', 'file_id', 'module_path', 'imported_names_json', 'alias', 'import_type', 'is_relative', 'line'],
                    $allImportsToInsert,
                    250
                );
            }

            // Batch insert calls in 250 chunks
            if (!empty($allCallsToInsert)) {
                $this->batchInsertRows(
                    'code_calls',
                    ['project_id', 'file_id', 'caller_symbol_id', 'callee_name', 'callee_object', 'line'],
                    $allCallsToInsert,
                    250
                );
            }

            $this->db->commit();

        } catch (Throwable $e) {
            $this->db->rollBack();
            throw new RuntimeException("Database error saving parse results: " . $e->getMessage(), 0, $e);
        }
    }

    private function batchInsertRows(string $table, array $columns, array $rows, int $chunkSize = 250): void
    {
        $colCount = count($columns);
        $colNames = '`' . implode('`, `', $columns) . '`';
        $rowPlaceholders = '(' . implode(', ', array_fill(0, $colCount, '?')) . ')';

        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            $sql = "INSERT INTO `{$table}` ({$colNames}) VALUES " . implode(', ', array_fill(0, count($chunk), $rowPlaceholders));
            $params = [];
            foreach ($chunk as $r) {
                foreach ($r as $val) {
                    $params[] = $val;
                }
            }
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
        }
    }

    /**
     * Get live parse status metrics for a project.
     */
    public function getParseStatus(int $projectId): array
    {
        $stmt = $this->db->prepare("SELECT parse_status, parsed_files, symbol_count, error_message FROM projects WHERE id = ?");
        $stmt->execute([$projectId]);
        $row = $stmt->fetch();

        if (!$row) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        // Count eligible source files
        $stmtTotal = $this->db->prepare(
            "SELECT COUNT(*) FROM project_files
             WHERE project_id = ? AND category = 'source' AND is_binary = 0"
        );
        $stmtTotal->execute([$projectId]);
        $totalSourceFiles = (int)$stmtTotal->fetchColumn();

        $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/parse-progress.json';
        $currentFile = '';
        $percent = 0;

        if (file_exists($progressFile)) {
            $pData = json_decode(file_get_contents($progressFile), true);
            if (is_array($pData)) {
                $currentFile = $pData['current_file'] ?? '';
                $percent = (int)($pData['percent'] ?? 0);
            }
        }

        if ($row['parse_status'] === 'done') {
            $percent = 100;
        }

        $classesCount = 0;
        $functionsCount = 0;
        $importsCount = 0;
        if ($row['parse_status'] === 'done') {
            try {
                $stmtCls = $this->db->prepare("SELECT COUNT(*) FROM code_symbols WHERE project_id = ? AND kind IN ('class', 'interface', 'trait', 'enum')");
                $stmtCls->execute([$projectId]);
                $classesCount = (int)$stmtCls->fetchColumn();

                $stmtFn = $this->db->prepare("SELECT COUNT(*) FROM code_symbols WHERE project_id = ? AND kind IN ('function', 'method', 'constructor')");
                $stmtFn->execute([$projectId]);
                $functionsCount = (int)$stmtFn->fetchColumn();

                $stmtImp = $this->db->prepare("SELECT COUNT(*) FROM code_imports WHERE project_id = ?");
                $stmtImp->execute([$projectId]);
                $importsCount = (int)$stmtImp->fetchColumn();
            } catch (Throwable) {}
        }

        return [
            'status'          => $row['parse_status'],
            'parsed_files'    => (int)$row['parsed_files'],
            'total_files'     => $totalSourceFiles,
            'symbol_count'    => (int)$row['symbol_count'],
            'classes_count'   => $classesCount,
            'functions_count' => $functionsCount,
            'imports_count'   => $importsCount,
            'current_file'    => $currentFile,
            'percent'         => $percent,
            'error'           => $row['error_message'],
        ];
    }

    /**
     * Build nested file and folder tree for the Code Explorer sidebar.
     */
    public function getFileTree(int $projectId): array
    {
        $stmt = $this->db->prepare(
            "SELECT pf.id, pf.path, pf.language, pf.category, pf.parse_status, pf.parse_error, pf.size_bytes, pf.lines, pf.is_binary,
                    COUNT(cs.id) as symbol_count
             FROM project_files pf
             LEFT JOIN code_symbols cs ON cs.file_id = pf.id
             WHERE pf.project_id = ?
             GROUP BY pf.id
             ORDER BY pf.path ASC"
        );
        $stmt->execute([$projectId]);
        $files = $stmt->fetchAll() ?: [];

        // Build hierarchical tree
        $tree = [];

        foreach ($files as $f) {
            $path = str_replace('\\', '/', $f['path']);
            $segments = explode('/', $path);
            $filename = array_pop($segments);

            $current = &$tree;
            $currentPath = '';

            foreach ($segments as $seg) {
                $currentPath .= ($currentPath === '' ? '' : '/') . $seg;
                if (!isset($current[$seg])) {
                    $current[$seg] = [
                        'name'     => $seg,
                        'path'     => $currentPath,
                        'type'     => 'directory',
                        'children' => [],
                    ];
                }
                $current = &$current[$seg]['children'];
            }

            $current[$filename] = [
                'id'           => (int)$f['id'],
                'name'         => $filename,
                'path'         => $path,
                'type'         => 'file',
                'language'     => $f['language'] ?? 'Unknown',
                'category'     => $f['category'],
                'parse_status' => $f['parse_status'],
                'parse_error'  => $f['parse_error'],
                'size_bytes'   => (int)$f['size_bytes'],
                'lines'        => (int)$f['lines'],
                'is_binary'    => (bool)$f['is_binary'],
                'symbol_count' => (int)$f['symbol_count'],
            ];
        }

        return $this->formatTreeForJson($tree);
    }

    private function formatTreeForJson(array $nodes): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if ($node['type'] === 'directory') {
                $node['children'] = $this->formatTreeForJson($node['children']);
            }
            $result[] = $node;
        }

        // Sort: directories first, then alphabetical
        usort($result, function ($a, $b) {
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'directory' ? -1 : 1;
            }
            return strcasecmp($a['name'], $b['name']);
        });

        return $result;
    }

    /**
     * Get paginated symbols for Code Explorer.
     */
    public function getSymbols(
        int $projectId,
        ?int $fileId = null,
        ?string $kind = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 50
    ): array {
        $where = ["cs.project_id = ?"];
        $params = [$projectId];

        if ($fileId !== null && $fileId > 0) {
            $where[] = "cs.file_id = ?";
            $params[] = $fileId;
        }

        if (!empty($kind)) {
            $where[] = "cs.kind = ?";
            $params[] = $kind;
        }

        if (!empty($search)) {
            $where[] = "(cs.name LIKE ? OR cs.qualified_name LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        $whereClause = implode(" AND ", $where);

        // Count total
        $stmtCount = $this->db->prepare("SELECT COUNT(*) FROM code_symbols cs WHERE {$whereClause}");
        $stmtCount->execute($params);
        $total = (int)$stmtCount->fetchColumn();

        $page = max(1, $page);
        $perPage = max(1, min(200, $perPage));
        $offset = ($page - 1) * $perPage;

        $stmt = $this->db->prepare(
            "SELECT cs.*, pf.path as file_path, pf.language as file_language
             FROM code_symbols cs
             JOIN project_files pf ON pf.id = cs.file_id
             WHERE {$whereClause}
             ORDER BY cs.file_id ASC, cs.start_line ASC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll() ?: [];

        // Parse JSON fields
        foreach ($rows as &$r) {
            $r['params'] = !empty($r['params_json']) ? json_decode($r['params_json'], true) : [];
            $r['decorators'] = !empty($r['decorators_json']) ? json_decode($r['decorators_json'], true) : [];
            $r['implements'] = !empty($r['implements_json']) ? json_decode($r['implements_json'], true) : [];
            unset($r['params_json'], $r['decorators_json'], $r['implements_json']);
        }

        return [
            'symbols'    => $rows,
            'total'      => $total,
            'page'       => $page,
            'per_page'   => $perPage,
            'total_pages'=> ceil($total / $perPage),
        ];
    }

    /**
     * Get safe source text, symbols, imports, and calls for a single file.
     * Enforces path resolution inside project directory to prevent tampering.
     */
    public function getFileDetails(int $projectId, int $fileId): array
    {
        $stmt = $this->db->prepare(
            "SELECT pf.*, p.storage_path as proj_storage
             FROM project_files pf
             JOIN projects p ON p.id = pf.project_id
             WHERE pf.id = ? AND pf.project_id = ?"
        );
        $stmt->execute([$fileId, $projectId]);
        $file = $stmt->fetch();

        if (!$file) {
            throw new RuntimeException("File not found in project #{$projectId}.");
        }

        if (!empty($file['is_binary'])) {
            throw new RuntimeException("Cannot view binary file content.");
        }

        if ((int)$file['size_bytes'] > 1024 * 1024) {
            throw new RuntimeException("File exceeds 1 MB viewer limit.");
        }

        // Secure path resolution
        $sourceDir = STORAGE_PATH . '/projects/' . $projectId . '/source';
        if (!is_dir($sourceDir) && !empty($file['proj_storage'])) {
            $cand = (strpos($file['proj_storage'], ':') !== false || str_starts_with($file['proj_storage'], '/'))
                ? $file['proj_storage']
                : ROOT_PATH . '/' . ltrim($file['proj_storage'], '/\\');
            if (is_dir($cand . '/source')) $sourceDir = $cand . '/source';
            elseif (is_dir($cand)) $sourceDir = $cand;
        }

        $realSourceDir = realpath($sourceDir);
        $filePath = $sourceDir . '/' . ltrim($file['path'], '/\\');
        $realFilePath = realpath($filePath);

        if (!$realSourceDir || !$realFilePath || !str_starts_with($realFilePath, rtrim($realSourceDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException("Security violation: path traversal detected.");
        }

        $content = @file_get_contents($realFilePath);
        if ($content === false) {
            throw new RuntimeException("Failed to read file from storage.");
        }
        if (strpos($content, "\0") !== false) {
            throw new RuntimeException("Cannot view binary file content.");
        }

        // Fetch symbols
        $stmtSym = $this->db->prepare(
            "SELECT * FROM code_symbols WHERE file_id = ? ORDER BY start_line ASC"
        );
        $stmtSym->execute([$fileId]);
        $symbols = $stmtSym->fetchAll() ?: [];
        foreach ($symbols as &$s) {
            $s['params'] = !empty($s['params_json']) ? json_decode($s['params_json'], true) : [];
            $s['decorators'] = !empty($s['decorators_json']) ? json_decode($s['decorators_json'], true) : [];
            $s['implements'] = !empty($s['implements_json']) ? json_decode($s['implements_json'], true) : [];
            unset($s['params_json'], $s['decorators_json'], $s['implements_json']);
        }

        // Fetch imports
        $stmtImp = $this->db->prepare(
            "SELECT * FROM code_imports WHERE file_id = ? ORDER BY line ASC"
        );
        $stmtImp->execute([$fileId]);
        $imports = $stmtImp->fetchAll() ?: [];
        foreach ($imports as &$i) {
            $i['names'] = !empty($i['imported_names_json']) ? json_decode($i['imported_names_json'], true) : [];
            unset($i['imported_names_json']);
        }

        // Fetch calls
        $stmtCalls = $this->db->prepare(
            "SELECT * FROM code_calls WHERE file_id = ? ORDER BY line ASC"
        );
        $stmtCalls->execute([$fileId]);
        $calls = $stmtCalls->fetchAll() ?: [];

        return [
            'file'    => $file,
            'content' => $content,
            'symbols' => $symbols,
            'imports' => $imports,
            'calls'   => $calls,
        ];
    }
}
