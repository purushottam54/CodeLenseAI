<?php
/**
 * GraphService
 *
 * Manages dependency graph extraction, metrics persistence, and Cytoscape.js data querying.
 */

class GraphService
{
    private PDO $db;
    private EngineRunner $runner;

    public function __construct(?PDO $db = null, ?EngineRunner $runner = null)
    {
        $this->db = $db ?? Database::connect();
        $this->runner = $runner ?? new EngineRunner($this->db);
    }

    /**
     * Start background dependency graph job.
     *
     * @param int $projectId
     * @return array
     * @throws RuntimeException
     */
    public function startGraphJob(int $projectId): array
    {
        // 1. Check project status
        $stmt = $this->db->prepare("SELECT id, name, parse_status, graph_status FROM projects WHERE id = ?");
        $stmt->execute([$projectId]);
        $project = $stmt->fetch();

        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        if ($project['parse_status'] !== 'done') {
            throw new RuntimeException("Code parsing must be completed before building the dependency graph. Please visit the Code Explorer first.");
        }

        $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/graph-progress.json';

        // 2. Concurrency lock & stale job protection (10 minutes)
        if ($project['graph_status'] === 'running') {
            $isStale = true;
            if (file_exists($progressFile)) {
                $lastModified = filemtime($progressFile);
                if (time() - $lastModified < 600) {
                    $isStale = false;
                }
            }

            if (!$isStale) {
                throw new RuntimeException("A dependency graph analysis job is already running for this project.");
            } else {
                // Stale job recovery
                $this->db->prepare("UPDATE projects SET graph_status = 'failed', error_message = 'Previous graph job timed out or went stale' WHERE id = ?")
                         ->execute([$projectId]);
            }
        }

        // Set status to running
        $this->db->prepare("UPDATE projects SET graph_status = 'running', error_message = NULL WHERE id = ?")
                 ->execute([$projectId]);

        // Initialize progress file
        $jobsDir = STORAGE_PATH . '/projects/' . $projectId . '/jobs';
        if (!is_dir($jobsDir)) {
            mkdir($jobsDir, 0755, true);
        }

        $initProgress = [
            'stage'   => 'Exporting database records...',
            'percent' => 5,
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
        $workerScript = ROOT_PATH . '/bin/worker_graph.php';
        $logsDir = LOGS_PATH;
        if (!is_dir($logsDir)) mkdir($logsDir, 0755, true);
        $logFile = $logsDir . '/graph-' . $projectId . '.log';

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
     * Process graph generation synchronously (called by worker or tests).
     */
    public function processProject(int $projectId): array
    {
        $stmtP = $this->db->prepare("SELECT id, name, storage_path, parse_status FROM projects WHERE id = ?");
        $stmtP->execute([$projectId]);
        $project = $stmtP->fetch();

        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        if ($project['parse_status'] !== 'done') {
            throw new RuntimeException("Code parsing must be completed before building the dependency graph.");
        }

        $sourcePath = STORAGE_PATH . '/projects/' . $projectId . '/source';
        if (!is_dir($sourcePath) && !empty($project['storage_path'])) {
            $dbPath = $project['storage_path'];
            $candidate = (strpos($dbPath, ':') !== false || str_starts_with($dbPath, '/'))
                ? $dbPath
                : ROOT_PATH . '/' . ltrim($dbPath, '/\\');
            if (is_dir($candidate)) {
                $sourcePath = $candidate;
            } elseif (is_dir($candidate . '/source')) {
                $sourcePath = $candidate . '/source';
            }
        }

        $jobsDir = STORAGE_PATH . '/projects/' . $projectId . '/jobs';
        if (!is_dir($jobsDir)) {
            mkdir($jobsDir, 0755, true);
        }
        $progressFile = $jobsDir . '/graph-progress.json';

        // 1. Export database data into job input payload
        file_put_contents($progressFile, json_encode(['stage' => 'Exporting database records...', 'percent' => 10]));

        // Files
        $stmtFiles = $this->db->prepare("SELECT id, path, language, category FROM project_files WHERE project_id = ?");
        $stmtFiles->execute([$projectId]);
        $files = $stmtFiles->fetchAll() ?: [];

        // Symbols
        $stmtSyms = $this->db->prepare(
            "SELECT id, file_id, parent_id, kind, name, qualified_name, extends_name, implements_json, decorators_json
             FROM code_symbols WHERE project_id = ?"
        );
        $stmtSyms->execute([$projectId]);
        $symbols = $stmtSyms->fetchAll() ?: [];

        // Imports
        $stmtImps = $this->db->prepare(
            "SELECT id, file_id, module_path, imported_names_json, alias, import_type, is_relative, line
             FROM code_imports WHERE project_id = ?"
        );
        $stmtImps->execute([$projectId]);
        $imports = $stmtImps->fetchAll() ?: [];

        // Calls
        $stmtCalls = $this->db->prepare(
            "SELECT id, file_id, caller_symbol_id, callee_name, callee_object, line
             FROM code_calls WHERE project_id = ?"
        );
        $stmtCalls->execute([$projectId]);
        $calls = $stmtCalls->fetchAll() ?: [];

        // Read configuration files safely (< 256KB, never .env)
        $configs = $this->readProjectConfigFiles($sourcePath);

        $jobPayload = [
            'project_id'    => $projectId,
            'source_path'   => str_replace('\\', '/', realpath($sourcePath) ?: $sourcePath),
            'progress_file' => str_replace('\\', '/', $progressFile),
            'files'         => $files,
            'symbols'       => $symbols,
            'imports'       => $imports,
            'calls'         => $calls,
            'configs'       => $configs,
        ];

        try {
            $result = $this->runner->run('dependency_graph', $projectId, $jobPayload);
            $this->saveResults($projectId, $result);

            // Mark project done
            $summary = $result['summary'] ?? [];
            $totalEdges = (int)($summary['total_edges'] ?? 0);
            $cycleCount = (int)($summary['cycle_count'] ?? 0);
            $unresolvedCount = (int)($summary['unresolved_imports'] ?? 0);

            $stmtDone = $this->db->prepare(
                "UPDATE projects
                 SET graph_status = 'done', edge_count = ?, cycle_count = ?, unresolved_import_count = ?,
                     arch_status = 'not_started',
                     error_message = NULL, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $stmtDone->execute([$totalEdges, $cycleCount, $unresolvedCount, $projectId]);

            file_put_contents($progressFile, json_encode(['stage' => 'Done', 'percent' => 100]));

            return $summary;

        } catch (Throwable $e) {
            $stmtFail = $this->db->prepare(
                "UPDATE projects
                 SET graph_status = 'failed', error_message = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $stmtFail->execute([mb_substr($e->getMessage(), 0, 500), $projectId]);

            file_put_contents($progressFile, json_encode([
                'stage'   => 'Failed: ' . $e->getMessage(),
                'percent' => 0,
                'error'   => $e->getMessage(),
            ]));

            throw $e;
        }
    }

    /**
     * Atomically save graph edges, metrics, and cycles in one transaction.
     */
    public function saveResults(int $projectId, array $data): void
    {
        $fileEdges   = $data['file_edges'] ?? [];
        $symbolEdges = $data['symbol_edges'] ?? [];
        $metrics     = $data['metrics'] ?? [];
        $cycles      = $data['cycles'] ?? [];

        $this->db->beginTransaction();
        try {
            // Delete old graph data
            $this->db->prepare("DELETE FROM dependency_edges WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM symbol_edges WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM graph_metrics WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM graph_cycles WHERE project_id = ?")->execute([$projectId]);

            // 1. Insert dependency_edges
            $depRows = [];
            foreach ($fileEdges as $e) {
                $depRows[] = [
                    $projectId,
                    $e['source_file_id'],
                    $e['target_file_id'] ?: null,
                    !empty($e['target_external']) ? mb_substr((string)$e['target_external'], 0, 255) : null,
                    $e['edge_type'] ?? 'import',
                    (int)($e['weight'] ?? 1),
                    !empty($e['is_resolved']) ? 1 : 0,
                    !empty($e['raw_module_path']) ? mb_substr((string)$e['raw_module_path'], 0, 500) : null,
                ];
            }
            if (!empty($depRows)) {
                $this->batchInsertRows(
                    'dependency_edges',
                    ['project_id', 'source_file_id', 'target_file_id', 'target_external', 'edge_type', 'weight', 'is_resolved', 'raw_module_path'],
                    $depRows,
                    500
                );
            }

            // 2. Insert symbol_edges
            $symRows = [];
            foreach ($symbolEdges as $se) {
                $symRows[] = [
                    $projectId,
                    $se['source_symbol_id'],
                    $se['target_symbol_id'],
                    $se['edge_type'] ?? 'calls',
                    (int)($se['weight'] ?? 1),
                    $se['confidence'] ?? 'high',
                ];
            }
            if (!empty($symRows)) {
                $this->batchInsertRows(
                    'symbol_edges',
                    ['project_id', 'source_symbol_id', 'target_symbol_id', 'edge_type', 'weight', 'confidence'],
                    $symRows,
                    500
                );
            }

            // 3. Insert graph_metrics
            $metricRows = [];
            foreach ($metrics as $m) {
                $metricRows[] = [
                    $projectId,
                    $m['node_type'] ?? 'file',
                    mb_substr((string)($m['node_ref'] ?? ''), 0, 500),
                    (int)($m['fan_in'] ?? 0),
                    (int)($m['fan_out'] ?? 0),
                    (float)($m['pagerank'] ?? 0),
                    isset($m['instability']) ? (float)$m['instability'] : null,
                    isset($m['depth']) ? (int)$m['depth'] : null,
                    !empty($m['in_cycle']) ? 1 : 0,
                    !empty($m['is_hub']) ? 1 : 0,
                    !empty($m['is_orphan']) ? 1 : 0,
                ];
            }
            if (!empty($metricRows)) {
                $this->batchInsertRows(
                    'graph_metrics',
                    ['project_id', 'node_type', 'node_ref', 'fan_in', 'fan_out', 'pagerank', 'instability', 'depth', 'in_cycle', 'is_hub', 'is_orphan'],
                    $metricRows,
                    500
                );
            }

            // 4. Insert graph_cycles
            $cycleRows = [];
            foreach ($cycles as $c) {
                $cycleRows[] = [
                    $projectId,
                    $c['cycle_type'] ?? 'file',
                    (int)($c['size'] ?? count($c['nodes'] ?? [])),
                    json_encode($c['nodes'] ?? []),
                    $c['severity'] ?? 'low',
                ];
            }
            if (!empty($cycleRows)) {
                $this->batchInsertRows(
                    'graph_cycles',
                    ['project_id', 'cycle_type', 'size', 'nodes_json', 'severity'],
                    $cycleRows,
                    500
                );
            }

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw new RuntimeException("Database error saving graph results: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Query Cytoscape-formatted graph data with filters and node capping.
     */
    public function getGraphData(int $projectId, array $filters = []): array
    {
        $view            = $filters['view'] ?? 'file'; // file, folder, class
        $language        = $filters['language'] ?? null;
        $folderPrefix    = $filters['folder'] ?? null;
        $includeExternal = isset($filters['include_external']) ? (bool)$filters['include_external'] : true;
        $minWeight       = max(1, (int)($filters['min_weight'] ?? 1));
        $cyclesOnly      = !empty($filters['cycles_only']);
        $hubsOnly        = !empty($filters['hubs_only']);
        $maxNodes        = min(800, max(1, (int)($filters['max_nodes'] ?? 300)));
        $search          = trim($filters['search'] ?? '');

        if ($view === 'folder') {
            return $this->getFolderGraphData($projectId, $minWeight, $maxNodes, $search);
        } elseif ($view === 'class') {
            return $this->getClassGraphData($projectId, $minWeight, $maxNodes, $search);
        }

        // ── Default: File View ──────────────────────────────────────
        // Query all files for project with their metrics
        $sqlNodes = "
            SELECT pf.id, pf.path, pf.language, pf.category,
                   COALESCE(gm.fan_in, 0) AS fan_in,
                   COALESCE(gm.fan_out, 0) AS fan_out,
                   COALESCE(gm.pagerank, 0.0) AS pagerank,
                   gm.instability,
                   gm.depth,
                   COALESCE(gm.in_cycle, 0) AS in_cycle,
                   COALESCE(gm.is_hub, 0) AS is_hub,
                   COALESCE(gm.is_orphan, 0) AS is_orphan
            FROM project_files pf
            LEFT JOIN graph_metrics gm
                   ON gm.project_id = pf.project_id
                  AND gm.node_type = 'file'
                  AND CAST(gm.node_ref AS UNSIGNED) = pf.id
            WHERE pf.project_id = ?
        ";
        $paramsNodes = [$projectId];

        if ($language) {
            $sqlNodes .= " AND pf.language = ?";
            $paramsNodes[] = $language;
        }
        if ($folderPrefix) {
            $sqlNodes .= " AND pf.path LIKE ?";
            $paramsNodes[] = rtrim($folderPrefix, '/') . '/%';
        }
        if ($cyclesOnly) {
            $sqlNodes .= " AND gm.in_cycle = 1";
        }
        if ($hubsOnly) {
            $sqlNodes .= " AND gm.is_hub = 1";
        }

        $stmtN = $this->db->prepare($sqlNodes);
        $stmtN->execute($paramsNodes);
        $allFileNodes = $stmtN->fetchAll() ?: [];

        // Also fetch external libraries if included and not in cycles-only
        $externalNodes = [];
        if ($includeExternal && !$cyclesOnly && !$hubsOnly) {
            $sqlExt = "
                SELECT de.target_external, COUNT(DISTINCT de.source_file_id) AS ref_count
                FROM dependency_edges de
                WHERE de.project_id = ? AND de.target_external IS NOT NULL
                GROUP BY de.target_external
            ";
            $stmtExt = $this->db->prepare($sqlExt);
            $stmtExt->execute([$projectId]);
            while ($row = $stmtExt->fetch()) {
                $extPkg = $row['target_external'];
                $externalNodes[$extPkg] = [
                    'id'        => 'x:' . $extPkg,
                    'label'     => $extPkg,
                    'type'      => 'external',
                    'language'  => 'Package',
                    'folder'    => 'external',
                    'pagerank'  => 0.0,
                    'fan_in'    => (int)$row['ref_count'],
                    'fan_out'   => 0,
                    'in_cycle'  => 0,
                    'is_hub'    => 0,
                    'is_orphan' => 0,
                    'size'      => 32,
                ];
            }
        }

        $totalFileCount = count($allFileNodes);
        $totalNodes = $totalFileCount + count($externalNodes);

        // Sort file nodes: prioritize cycle nodes, then by PageRank descending
        usort($allFileNodes, function ($a, $b) {
            if ($a['in_cycle'] !== $b['in_cycle']) {
                return $b['in_cycle'] <=> $a['in_cycle'];
            }
            return $b['pagerank'] <=> $a['pagerank'];
        });

        $truncated = false;
        if (count($allFileNodes) > $maxNodes) {
            $allFileNodes = array_slice($allFileNodes, 0, $maxNodes);
            $truncated = true;
        }

        $keptNodeIds = [];
        $nodesList = [];

        foreach ($allFileNodes as $fn) {
            $nodeId = 'f:' . $fn['id'];
            $keptNodeIds[$nodeId] = true;
            $path = str_replace('\\', '/', $fn['path']);
            $folder = dirname($path);
            if ($folder === '.') $folder = '/';

            // Size scaling with PageRank
            $pr = (float)$fn['pagerank'];
            $nodeSize = max(28, min(70, 28 + (int)($pr * 500)));

            $nodesList[] = [
                'data' => [
                    'id'        => $nodeId,
                    'file_id'   => (int)$fn['id'],
                    'label'     => basename($path),
                    'path'      => $path,
                    'folder'    => $folder,
                    'type'      => 'file',
                    'language'  => $fn['language'] ?: 'Other',
                    'pagerank'  => $pr,
                    'fan_in'    => (int)$fn['fan_in'],
                    'fan_out'   => (int)$fn['fan_out'],
                    'instability' => $fn['instability'] !== null ? (float)$fn['instability'] : null,
                    'depth'     => $fn['depth'] !== null ? (int)$fn['depth'] : null,
                    'in_cycle'  => (int)$fn['in_cycle'],
                    'is_hub'    => (int)$fn['is_hub'],
                    'is_orphan' => (int)$fn['is_orphan'],
                    'size'      => $nodeSize,
                ]
            ];
        }

        // Fetch dependency edges
        $sqlEdges = "
            SELECT de.source_file_id, de.target_file_id, de.target_external, de.edge_type, de.weight
            FROM dependency_edges de
            WHERE de.project_id = ? AND de.weight >= ?
        ";
        $stmtE = $this->db->prepare($sqlEdges);
        $stmtE->execute([$projectId, $minWeight]);
        $allEdges = $stmtE->fetchAll() ?: [];

        $edgesList = [];
        $edgeIdx = 0;
        $connectedExternals = [];

        foreach ($allEdges as $e) {
            $srcId = 'f:' . $e['source_file_id'];
            $tgtId = null;

            if ($e['target_file_id']) {
                $tgtId = 'f:' . $e['target_file_id'];
            } elseif ($includeExternal && !empty($e['target_external'])) {
                $tgtId = 'x:' . $e['target_external'];
            }

            if (!$tgtId) continue;

            // Edge must connect to kept nodes
            $srcKept = isset($keptNodeIds[$srcId]);
            $tgtKept = isset($keptNodeIds[$tgtId]) || (str_starts_with($tgtId, 'x:') && isset($externalNodes[$e['target_external']]));

            if ($srcKept && $tgtKept) {
                if (str_starts_with($tgtId, 'x:')) {
                    $connectedExternals[$e['target_external']] = true;
                }

                $edgesList[] = [
                    'data' => [
                        'id'       => 'e:' . (++$edgeIdx),
                        'source'   => $srcId,
                        'target'   => $tgtId,
                        'type'     => $e['edge_type'],
                        'weight'   => (int)$e['weight'],
                        'in_cycle' => 0,
                    ]
                ];
            }
        }

        // Add connected external library nodes
        foreach ($connectedExternals as $extPkg => $v) {
            if (isset($externalNodes[$extPkg])) {
                $nodesList[] = ['data' => $externalNodes[$extPkg]];
            }
        }

        return [
            'nodes'       => $nodesList,
            'edges'       => $edgesList,
            'truncated'   => $truncated,
            'total_nodes' => $totalNodes,
            'view'        => 'file',
        ];
    }

    /**
     * Folder view aggregation.
     */
    private function getFolderGraphData(int $projectId, int $minWeight, int $maxNodes, string $search): array
    {
        $stmtM = $this->db->prepare("SELECT node_ref, fan_in, fan_out, pagerank, in_cycle, is_hub FROM graph_metrics WHERE project_id = ? AND node_type = 'folder'");
        $stmtM->execute([$projectId]);
        $folderMetrics = [];
        while ($row = $stmtM->fetch()) {
            $folderMetrics[$row['node_ref']] = $row;
        }

        // Query file edges and aggregate by folder
        $sql = "
            SELECT pf1.path AS src_path, pf2.path AS tgt_path, de.weight
            FROM dependency_edges de
            JOIN project_files pf1 ON pf1.id = de.source_file_id
            JOIN project_files pf2 ON pf2.id = de.target_file_id
            WHERE de.project_id = ?
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$projectId]);

        $folderEdges = [];
        $foldersSet = [];

        // Seed folders from graph_metrics and project_files so single-folder / zero-cross-edge projects still render
        foreach (array_keys($folderMetrics) as $fRef) {
            $foldersSet[$fRef] = true;
        }
        $stmtPf = $this->db->prepare("SELECT path FROM project_files WHERE project_id = ?");
        $stmtPf->execute([$projectId]);
        while ($pfRow = $stmtPf->fetch()) {
            $dir = dirname(str_replace('\\', '/', $pfRow['path']));
            if ($dir === '.') $dir = '/';
            $foldersSet[$dir] = true;
        }

        while ($r = $stmt->fetch()) {
            $srcDir = dirname(str_replace('\\', '/', $r['src_path']));
            $tgtDir = dirname(str_replace('\\', '/', $r['tgt_path']));
            if ($srcDir === '.') $srcDir = '/';
            if ($tgtDir === '.') $tgtDir = '/';

            if ($srcDir === $tgtDir) continue;

            $foldersSet[$srcDir] = true;
            $foldersSet[$tgtDir] = true;

            $key = $srcDir . '->' . $tgtDir;
            if (!isset($folderEdges[$key])) {
                $folderEdges[$key] = ['source' => $srcDir, 'target' => $tgtDir, 'weight' => 0];
            }
            $folderEdges[$key]['weight'] += (int)$r['weight'];
        }

        $nodesList = [];
        foreach (array_keys($foldersSet) as $f) {
            $nodeId = 'd:' . $f;
            $m = $folderMetrics[$f] ?? [];
            $nodesList[] = [
                'data' => [
                    'id'       => $nodeId,
                    'label'    => $f,
                    'path'     => $f,
                    'folder'   => $f,
                    'type'     => 'folder',
                    'language' => 'Folder',
                    'pagerank' => (float)($m['pagerank'] ?? 0.0),
                    'fan_in'   => (int)($m['fan_in'] ?? 0),
                    'fan_out'  => (int)($m['fan_out'] ?? 0),
                    'in_cycle' => (int)($m['in_cycle'] ?? 0),
                    'is_hub'   => (int)($m['is_hub'] ?? 0),
                    'size'     => 36,
                ]
            ];
        }

        $edgesList = [];
        $eIdx = 0;
        foreach ($folderEdges as $fe) {
            if ($fe['weight'] < $minWeight) continue;
            $edgesList[] = [
                'data' => [
                    'id'       => 'fe:' . (++$eIdx),
                    'source'   => 'd:' . $fe['source'],
                    'target'   => 'd:' . $fe['target'],
                    'type'     => 'folder_import',
                    'weight'   => $fe['weight'],
                    'in_cycle' => 0,
                ]
            ];
        }

        return [
            'nodes'       => $nodesList,
            'edges'       => $edgesList,
            'truncated'   => false,
            'total_nodes' => count($nodesList),
            'view'        => 'folder',
        ];
    }

    /**
     * Class view aggregation.
     */
    private function getClassGraphData(int $projectId, int $minWeight, int $maxNodes, string $search): array
    {
        // Query symbols of kind class/interface
        $sql = "
            SELECT cs.id, cs.name, cs.qualified_name, cs.kind, pf.language, pf.path,
                   COALESCE(gm.fan_in, 0) AS fan_in,
                   COALESCE(gm.fan_out, 0) AS fan_out,
                   COALESCE(gm.pagerank, 0.0) AS pagerank,
                   COALESCE(gm.in_cycle, 0) AS in_cycle,
                   COALESCE(gm.is_hub, 0) AS is_hub
            FROM code_symbols cs
            JOIN project_files pf ON pf.id = cs.file_id
            LEFT JOIN graph_metrics gm
                   ON gm.project_id = cs.project_id
                  AND gm.node_type = 'symbol'
                  AND CAST(gm.node_ref AS UNSIGNED) = cs.id
            WHERE cs.project_id = ? AND cs.kind IN ('class', 'interface', 'trait', 'enum')
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$projectId]);
        $classes = $stmt->fetchAll() ?: [];

        // Fallback to top-level functions/exports when project has no classes
        if (empty($classes)) {
            $sqlFallback = str_replace(
                "cs.kind IN ('class', 'interface', 'trait', 'enum')",
                "cs.kind IN ('function', 'variable_export') AND cs.parent_id IS NULL",
                $sql
            );
            $stmtFb = $this->db->prepare($sqlFallback);
            $stmtFb->execute([$projectId]);
            $classes = $stmtFb->fetchAll() ?: [];
        }

        $totalNodes = count($classes);
        $truncated = false;
        if ($totalNodes > $maxNodes) {
            usort($classes, fn($a, $b) => $b['pagerank'] <=> $a['pagerank']);
            $classes = array_slice($classes, 0, $maxNodes);
            $truncated = true;
        }

        $keptIds = [];
        $nodesList = [];
        foreach ($classes as $c) {
            $nodeId = 'c:' . $c['id'];
            $keptIds[$c['id']] = $nodeId;
            $nodesList[] = [
                'data' => [
                    'id'        => $nodeId,
                    'symbol_id' => (int)$c['id'],
                    'label'     => $c['name'],
                    'path'      => $c['qualified_name'] ?: $c['name'],
                    'folder'    => dirname(str_replace('\\', '/', $c['path'])),
                    'type'      => 'symbol',
                    'kind'      => $c['kind'],
                    'language'  => $c['language'],
                    'pagerank'  => (float)$c['pagerank'],
                    'fan_in'    => (int)$c['fan_in'],
                    'fan_out'   => (int)$c['fan_out'],
                    'in_cycle'  => (int)$c['in_cycle'],
                    'is_hub'    => (int)$c['is_hub'],
                    'size'      => 32,
                ]
            ];
        }

        // Symbol edges
        $sqlEdges = "
            SELECT se.source_symbol_id, se.target_symbol_id, se.edge_type, se.weight, se.confidence
            FROM symbol_edges se
            WHERE se.project_id = ? AND se.weight >= ?
        ";
        $stmtE = $this->db->prepare($sqlEdges);
        $stmtE->execute([$projectId, $minWeight]);
        $symEdges = $stmtE->fetchAll() ?: [];

        $edgesList = [];
        $eIdx = 0;
        foreach ($symEdges as $se) {
            $srcNode = $keptIds[$se['source_symbol_id']] ?? null;
            $tgtNode = $keptIds[$se['target_symbol_id']] ?? null;
            if ($srcNode && $tgtNode && $srcNode !== $tgtNode) {
                $edgesList[] = [
                    'data' => [
                        'id'       => 'se:' . (++$eIdx),
                        'source'   => $srcNode,
                        'target'   => $tgtNode,
                        'type'     => $se['edge_type'],
                        'weight'   => (int)$se['weight'],
                        'in_cycle' => 0,
                    ]
                ];
            }
        }

        return [
            'nodes'       => $nodesList,
            'edges'       => $edgesList,
            'truncated'   => $truncated,
            'total_nodes' => $totalNodes,
            'view'        => 'class',
        ];
    }

    /**
     * Get detailed node inspector payload.
     */
    public function getNodeDetails(int $projectId, string $nodeType, string $nodeRef): array
    {
        // 1. Fetch metrics
        $stmtM = $this->db->prepare(
            "SELECT * FROM graph_metrics WHERE project_id = ? AND node_type = ? AND node_ref = ?"
        );
        $stmtM->execute([$projectId, $nodeType, $nodeRef]);
        $metric = $stmtM->fetch() ?: [
            'fan_in'      => 0,
            'fan_out'     => 0,
            'pagerank'    => 0.0,
            'instability' => null,
            'depth'       => 0,
            'in_cycle'    => 0,
            'is_hub'      => 0,
            'is_orphan'   => 0,
        ];

        $details = [
            'node_type' => $nodeType,
            'node_ref'  => $nodeRef,
            'metrics'   => $metric,
            'incoming'  => [],
            'outgoing'  => [],
            'symbols'   => [],
        ];

        if ($nodeType === 'file') {
            $fileId = (int)$nodeRef;
            $stmtF = $this->db->prepare("SELECT id, path, language, category, `lines`, size_bytes FROM project_files WHERE id = ? AND project_id = ?");
            $stmtF->execute([$fileId, $projectId]);
            $file = $stmtF->fetch();
            if (!$file) {
                throw new RuntimeException("File not found or does not belong to project.");
            }

            $details['file'] = $file;
            $details['name'] = basename($file['path']);
            $details['path'] = str_replace('\\', '/', $file['path']);
            $details['language'] = $file['language'];

            // Outgoing edges (what this file imports)
            $stmtOut = $this->db->prepare("
                SELECT de.edge_type, de.weight, de.target_external, pf.id AS target_file_id, pf.path AS target_path
                FROM dependency_edges de
                LEFT JOIN project_files pf ON pf.id = de.target_file_id
                WHERE de.project_id = ? AND de.source_file_id = ?
            ");
            $stmtOut->execute([$projectId, $fileId]);
            while ($row = $stmtOut->fetch()) {
                if ($row['target_file_id']) {
                    $details['outgoing'][] = [
                        'id'     => 'f:' . $row['target_file_id'],
                        'label'  => basename($row['target_path']),
                        'path'   => str_replace('\\', '/', $row['target_path']),
                        'type'   => 'file',
                        'weight' => (int)$row['weight'],
                    ];
                } elseif (!empty($row['target_external'])) {
                    $details['outgoing'][] = [
                        'id'     => 'x:' . $row['target_external'],
                        'label'  => $row['target_external'],
                        'path'   => $row['target_external'],
                        'type'   => 'external',
                        'weight' => (int)$row['weight'],
                    ];
                }
            }

            // Incoming edges (what imports this file)
            $stmtIn = $this->db->prepare("
                SELECT de.edge_type, de.weight, pf.id AS source_file_id, pf.path AS source_path
                FROM dependency_edges de
                JOIN project_files pf ON pf.id = de.source_file_id
                WHERE de.project_id = ? AND de.target_file_id = ?
            ");
            $stmtIn->execute([$projectId, $fileId]);
            while ($row = $stmtIn->fetch()) {
                $details['incoming'][] = [
                    'id'     => 'f:' . $row['source_file_id'],
                    'label'  => basename($row['source_path']),
                    'path'   => str_replace('\\', '/', $row['source_path']),
                    'type'   => 'file',
                    'weight' => (int)$row['weight'],
                ];
            }

            // Symbols defined in this file
            $stmtSym = $this->db->prepare("
                SELECT id, name, kind, visibility, start_line, end_line
                FROM code_symbols WHERE project_id = ? AND file_id = ?
                ORDER BY start_line ASC LIMIT 100
            ");
            $stmtSym->execute([$projectId, $fileId]);
            $details['symbols'] = $stmtSym->fetchAll() ?: [];

        } elseif ($nodeType === 'external') {
            $details['name'] = $nodeRef;
            $details['path'] = $nodeRef;
            $details['language'] = 'Package';

            // Incoming: files that import this external package
            $stmtIn = $this->db->prepare("
                SELECT pf.id AS source_file_id, pf.path AS source_path, de.weight
                FROM dependency_edges de
                JOIN project_files pf ON pf.id = de.source_file_id
                WHERE de.project_id = ? AND de.target_external = ?
            ");
            $stmtIn->execute([$projectId, $nodeRef]);
            while ($row = $stmtIn->fetch()) {
                $details['incoming'][] = [
                    'id'     => 'f:' . $row['source_file_id'],
                    'label'  => basename($row['source_path']),
                    'path'   => str_replace('\\', '/', $row['source_path']),
                    'type'   => 'file',
                    'weight' => (int)$row['weight'],
                ];
            }
        } elseif ($nodeType === 'folder') {
            $details['name'] = $nodeRef;
            $details['path'] = $nodeRef;
            $details['language'] = 'Folder';
        }

        return $details;
    }

    /**
     * Get circular dependencies.
     */
    public function getCycles(int $projectId, string $type = 'file'): array
    {
        $stmt = $this->db->prepare("SELECT id, cycle_type, size, nodes_json, severity FROM graph_cycles WHERE project_id = ? AND cycle_type = ? ORDER BY size DESC");
        $stmt->execute([$projectId, $type]);
        $rows = $stmt->fetchAll() ?: [];

        $result = [];
        foreach ($rows as $r) {
            $result[] = [
                'id'         => (int)$r['id'],
                'cycle_type' => $r['cycle_type'],
                'size'       => (int)$r['size'],
                'severity'   => $r['severity'],
                'nodes'      => json_decode($r['nodes_json'], true) ?: [],
            ];
        }
        return $result;
    }

    /**
     * Get top hubs.
     */
    public function getTopHubs(int $projectId, int $limit = 10): array
    {
        $stmt = $this->db->prepare("
            SELECT gm.node_ref, gm.pagerank, gm.fan_in, gm.fan_out, pf.path, pf.language
            FROM graph_metrics gm
            JOIN project_files pf ON pf.id = CAST(gm.node_ref AS UNSIGNED)
            WHERE gm.project_id = ? AND gm.node_type = 'file'
            ORDER BY gm.pagerank DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, $projectId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Get unresolved imports list.
     */
    public function getUnresolvedImports(int $projectId, int $page = 1, int $perPage = 50): array
    {
        $offset = max(0, ($page - 1) * $perPage);
        $stmtCount = $this->db->prepare("SELECT COUNT(*) FROM dependency_edges WHERE project_id = ? AND is_resolved = 0");
        $stmtCount->execute([$projectId]);
        $total = (int)$stmtCount->fetchColumn();

        $stmt = $this->db->prepare("
            SELECT de.id, de.raw_module_path, de.edge_type, de.created_at, pf.path AS file_path, pf.language
            FROM dependency_edges de
            JOIN project_files pf ON pf.id = de.source_file_id
            WHERE de.project_id = ? AND de.is_resolved = 0
            ORDER BY de.id DESC
            LIMIT ? OFFSET ?
        ");
        $stmt->bindValue(1, $projectId, PDO::PARAM_INT);
        $stmt->bindValue(2, $perPage, PDO::PARAM_INT);
        $stmt->bindValue(3, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $items = $stmt->fetchAll() ?: [];

        return [
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'items'    => $items,
        ];
    }

    /**
     * Get external libraries list.
     */
    public function getExternalLibraries(int $projectId): array
    {
        $stmt = $this->db->prepare("
            SELECT target_external AS name, COUNT(DISTINCT source_file_id) AS file_count
            FROM dependency_edges
            WHERE project_id = ? AND target_external IS NOT NULL
            GROUP BY target_external
            ORDER BY file_count DESC, name ASC
        ");
        $stmt->execute([$projectId]);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Status poll payload.
     */
    public function getGraphStatus(int $projectId): array
    {
        $stmt = $this->db->prepare(
            "SELECT id, name, parse_status, graph_status, edge_count, cycle_count, unresolved_import_count
             FROM projects WHERE id = ?"
        );
        $stmt->execute([$projectId]);
        $project = $stmt->fetch();

        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/graph-progress.json';
        $progress = [
            'stage'   => 'Idle',
            'percent' => ($project['graph_status'] === 'done') ? 100 : 0,
        ];

        if (file_exists($progressFile)) {
            $data = json_decode(file_get_contents($progressFile), true);
            if (is_array($data)) {
                $progress = $data;
            }
        }

        // Count external libs
        $stmtExt = $this->db->prepare("SELECT COUNT(DISTINCT target_external) FROM dependency_edges WHERE project_id = ? AND target_external IS NOT NULL");
        $stmtExt->execute([$projectId]);
        $externalCount = (int)$stmtExt->fetchColumn();

        return [
            'project_id'              => (int)$project['id'],
            'parse_status'            => $project['parse_status'],
            'graph_status'            => $project['graph_status'],
            'edge_count'              => (int)$project['edge_count'],
            'cycle_count'             => (int)$project['cycle_count'],
            'unresolved_import_count' => (int)$project['unresolved_import_count'],
            'external_count'          => $externalCount,
            'stage'                   => $progress['stage'] ?? 'Ready',
            'percent'                 => (int)($progress['percent'] ?? 0),
        ];
    }

    private function readProjectConfigFiles(string $sourcePath): array
    {
        $configs = [
            'composer' => null,
            'package'  => null,
            'tsconfig' => null,
            'requirements' => [],
        ];

        $maxSize = 256 * 1024; // 256 KB max

        // composer.json
        $compFile = $sourcePath . '/composer.json';
        if (file_exists($compFile) && filesize($compFile) <= $maxSize) {
            $configs['composer'] = json_decode(file_get_contents($compFile), true);
        }

        // package.json
        $pkgFile = $sourcePath . '/package.json';
        if (file_exists($pkgFile) && filesize($pkgFile) <= $maxSize) {
            $configs['package'] = json_decode(file_get_contents($pkgFile), true);
        }

        // tsconfig.json
        $tsFile = $sourcePath . '/tsconfig.json';
        if (file_exists($tsFile) && filesize($tsFile) <= $maxSize) {
            $raw = file_get_contents($tsFile);
            // Strip comments from tsconfig.json
            $clean = preg_replace('#/\*.*?\*/#s', '', $raw);
            $clean = preg_replace('#//.*$#m', '', $clean);
            $configs['tsconfig'] = json_decode($clean, true);
        }

        // requirements.txt
        $reqFile = $sourcePath . '/requirements.txt';
        if (file_exists($reqFile) && filesize($reqFile) <= $maxSize) {
            $lines = file($reqFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                $line = trim(explode('#', $line)[0]);
                if ($line) {
                    $pkg = preg_split('/[=><~]/', $line)[0];
                    if ($pkg) $configs['requirements'][] = trim($pkg);
                }
            }
        }

        return $configs;
    }

    private function batchInsertRows(string $table, array $columns, array $rows, int $chunkSize = 500): void
    {
        $colCount = count($columns);
        $colNames = '`' . implode('`, `', $columns) . '`';
        $rowPlaceholders = '(' . implode(', ', array_fill(0, $colCount, '?')) . ')';

        $chunks = array_chunk($rows, $chunkSize);
        foreach ($chunks as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), $rowPlaceholders));
            $sql = "INSERT IGNORE INTO `{$table}` ({$colNames}) VALUES {$placeholders}";
            $params = [];
            foreach ($chunk as $row) {
                foreach ($row as $val) {
                    $params[] = $val;
                }
            }
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
        }
    }
}
