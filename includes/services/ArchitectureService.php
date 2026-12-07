<?php
/**
 * ArchitectureService
 *
 * Manages Architecture Recovery:
 * - Exports database inventory to arch-input.json
 * - Spawns CLI worker & Python engine (output written to file)
 * - Persists components, edges, findings, and file mappings transactionally
 * - Serves overview, diagram, component details, findings, and safe exports
 */

class ArchitectureService
{
    private PDO $db;
    private const STALE_TIMEOUT_SECONDS = 120; // 2 minutes

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    public function startArchJob(int $projectId): array
    {
        $stmt = $this->db->prepare("SELECT id, parse_status, arch_status FROM projects WHERE id = ?");
        $stmt->execute([$projectId]);
        $project = $stmt->fetch();

        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }
        if (($project['parse_status'] ?? 'not_started') !== 'done') {
            throw new RuntimeException("Code parsing must be completed before recovering architecture.");
        }

        $jobsDir = STORAGE_PATH . '/projects/' . $projectId . '/jobs';
        if (!is_dir($jobsDir)) {
            mkdir($jobsDir, 0755, true);
        }
        $progressFile = $jobsDir . '/arch-progress.json';

        if (($project['arch_status'] ?? 'not_started') === 'running') {
            $isStale = !file_exists($progressFile) || (time() - filemtime($progressFile) >= self::STALE_TIMEOUT_SECONDS);
            if (!$isStale) {
                throw new RuntimeException("An architecture recovery job is already running for this project.");
            }
            $this->db->prepare("UPDATE projects SET arch_status = 'failed', error_message = ? WHERE id = ?")
                     ->execute(['Architecture recovery timed out after 2 minutes without progress.', $projectId]);
        }

        $this->db->prepare("UPDATE projects SET arch_status = 'running', error_message = NULL WHERE id = ?")
                 ->execute([$projectId]);

        file_put_contents($progressFile, json_encode([
            'stage'   => 'Preparing architecture input...',
            'percent' => 5,
        ]));

        // Spawn CLI worker (resolve php.exe when running under Apache mod_php on Windows)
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

        $workerScript = ROOT_PATH . '/bin/worker_arch.php';
        if (!is_dir(LOGS_PATH)) mkdir(LOGS_PATH, 0755, true);
        $logFile = LOGS_PATH . '/arch-' . $projectId . '.log';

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

        return ['status' => 'running', 'project_id' => $projectId];
    }

    public function processProject(int $projectId): array
    {
        $stmtP = $this->db->prepare("SELECT id, parse_status FROM projects WHERE id = ?");
        $stmtP->execute([$projectId]);
        $project = $stmtP->fetch();
        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }
        if (($project['parse_status'] ?? 'not_started') !== 'done') {
            throw new RuntimeException("Code parsing must be completed before recovering architecture.");
        }

        $jobsDir = STORAGE_PATH . '/projects/' . $projectId . '/jobs';
        if (!is_dir($jobsDir)) mkdir($jobsDir, 0755, true);
        $progressFile = $jobsDir . '/arch-progress.json';
        $inputFile    = $jobsDir . '/arch-input.json';
        $outputFile   = $jobsDir . '/arch-output.json';

        file_put_contents($progressFile, json_encode(['stage' => 'Exporting database records...', 'percent' => 15]));

        try {
            $stmtFiles = $this->db->prepare("SELECT id, path, language, category, extension, `lines` FROM project_files WHERE project_id = ?");
            $stmtFiles->execute([$projectId]);
            $files = $stmtFiles->fetchAll() ?: [];

            $stmtSyms = $this->db->prepare("SELECT id, file_id, kind, name, parent_id FROM code_symbols WHERE project_id = ?");
            $stmtSyms->execute([$projectId]);
            $symbols = $stmtSyms->fetchAll() ?: [];

            $stmtImps = $this->db->prepare("SELECT id, file_id, module_path, import_type, is_relative FROM code_imports WHERE project_id = ?");
            $stmtImps->execute([$projectId]);
            $imports = $stmtImps->fetchAll() ?: [];

            $stmtDeps = $this->db->prepare(
                "SELECT source_file_id, target_file_id, weight FROM dependency_edges WHERE project_id = ? AND target_file_id IS NOT NULL AND is_resolved = 1"
            );
            $stmtDeps->execute([$projectId]);
            $depEdges = $stmtDeps->fetchAll() ?: [];

            $apiEndpoints = [];
            try {
                $stmtApi = $this->db->prepare("SELECT id, file_id, http_method, path, handler_name FROM api_endpoints WHERE project_id = ?");
                $stmtApi->execute([$projectId]);
                $apiEndpoints = $stmtApi->fetchAll() ?: [];
            } catch (Throwable) {}

            $dbTableUsage = [];
            try {
                $stmtDb = $this->db->prepare(
                    "SELECT u.file_id, t.name AS table_name FROM db_table_usage u JOIN db_tables t ON t.id = u.table_id WHERE u.project_id = ?"
                );
                $stmtDb->execute([$projectId]);
                $dbTableUsage = $stmtDb->fetchAll() ?: [];
            } catch (Throwable) {}

            $manifestNames = [];
            $knownManifests = ['package.json', 'composer.json', 'requirements.txt', 'pyproject.toml', 'setup.py', 'docker-compose.yml', 'docker-compose.yaml'];
            foreach ($files as $f) {
                $base = strtolower(basename(str_replace('\\', '/', $f['path'])));
                if ($base !== '.env' && in_array($base, $knownManifests, true)) {
                    $manifestNames[] = $base;
                }
            }

            $payload = [
                'project_id'       => $projectId,
                'progress_file'    => str_replace('\\', '/', $progressFile),
                'files'            => $files,
                'symbols'          => $symbols,
                'code_imports'     => $imports,
                'dependency_edges' => $depEdges,
                'api_endpoints'    => $apiEndpoints,
                'db_table_usage'   => $dbTableUsage,
                'manifest_names'   => array_values(array_unique($manifestNames)),
            ];
            file_put_contents($inputFile, json_encode($payload, JSON_UNESCAPED_UNICODE));

            // Execute Python engine with stdout redirected to arch-output.json
            $pythonBin = defined('PYTHON_BIN') ? PYTHON_BIN : 'python';
            $script = ENGINE_PATH . '/modules/architecture_recover.py';
            $cmd = escapeshellarg($pythonBin) . ' ' . escapeshellarg($script) . ' --job ' . escapeshellarg($inputFile);

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['file', $outputFile, 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open($cmd, $descriptors, $pipes, ROOT_PATH);
            if (!is_resource($proc)) {
                throw new RuntimeException('Failed to launch Python architecture recovery process.');
            }
            fclose($pipes[0]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);

            if (!file_exists($outputFile)) {
                throw new RuntimeException('Python engine produced no output. ' . trim($stderr));
            }
            $decoded = json_decode(file_get_contents($outputFile), true);
            if ($exitCode !== 0 || !is_array($decoded) || empty($decoded['ok']) || !isset($decoded['data'])) {
                $err = $decoded['error'] ?? trim($stderr) ?: "Engine exited with code {$exitCode}";
                throw new RuntimeException($err);
            }

            $data = $decoded['data'];
            $this->saveResults($projectId, $data);

            file_put_contents($progressFile, json_encode(['stage' => 'Completed', 'percent' => 100]));
            return $data;

        } catch (Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 500);
            $this->db->prepare("UPDATE projects SET arch_status = 'failed', error_message = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                     ->execute([$msg, $projectId]);
            file_put_contents($progressFile, json_encode(['stage' => 'Failed: ' . $msg, 'percent' => 0, 'error' => $msg]));
            throw $e;
        }
    }

    public function saveResults(int $projectId, array $data): void
    {
        $components = $data['components'] ?? [];
        $edges      = $data['edges'] ?? [];
        $findings   = $data['findings'] ?? [];

        $this->db->beginTransaction();
        try {
            $this->db->prepare("DELETE FROM arch_findings WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM arch_edges WHERE project_id = ?")->execute([$projectId]);
            $this->db->prepare("DELETE FROM arch_components WHERE project_id = ?")->execute([$projectId]);

            $stmtComp = $this->db->prepare(
                "INSERT INTO arch_components
                 (project_id, name, path_prefix, layer, component_type, file_count, symbol_count, loc, fan_in, fan_out, instability, cohesion, confidence, evidence)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmtFile = $this->db->prepare("INSERT IGNORE INTO arch_files (component_id, file_id) VALUES (?, ?)");

            $keyToId = [];
            foreach ($components as $c) {
                $stmtComp->execute([
                    $projectId,
                    mb_substr((string)$c['name'], 0, 255),
                    mb_substr((string)$c['path_prefix'], 0, 512),
                    $c['layer'] ?? 'unclassified',
                    mb_substr((string)($c['component_type'] ?? 'module'), 0, 64),
                    (int)($c['file_count'] ?? 0),
                    (int)($c['symbol_count'] ?? 0),
                    (int)($c['loc'] ?? 0),
                    (int)($c['fan_in'] ?? 0),
                    (int)($c['fan_out'] ?? 0),
                    $c['instability'] !== null ? (float)$c['instability'] : null,
                    $c['cohesion'] !== null ? (float)$c['cohesion'] : null,
                    $c['confidence'] ?? 'low',
                    $c['evidence'] ?? null,
                ]);
                $compId = (int)$this->db->lastInsertId();
                $keyToId[$c['key']] = $compId;

                foreach (($c['file_ids'] ?? []) as $fid) {
                    $stmtFile->execute([$compId, (int)$fid]);
                }
            }

            $stmtEdge = $this->db->prepare(
                "INSERT INTO arch_edges (project_id, from_component_id, to_component_id, weight, is_violation, violation_reason)
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            foreach ($edges as $e) {
                $fromId = $keyToId[$e['from_key']] ?? null;
                $toId   = $keyToId[$e['to_key']] ?? null;
                if ($fromId && $toId) {
                    $stmtEdge->execute([
                        $projectId,
                        $fromId,
                        $toId,
                        (int)($e['weight'] ?? 1),
                        !empty($e['is_violation']) ? 1 : 0,
                        $e['violation_reason'] ?? null,
                    ]);
                }
            }

            $stmtFind = $this->db->prepare(
                "INSERT INTO arch_findings (project_id, finding_type, severity, component_id, message, details_json)
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            foreach (array_slice($findings, 0, 200) as $f) {
                $cid = !empty($f['component_key']) ? ($keyToId[$f['component_key']] ?? null) : null;
                $stmtFind->execute([
                    $projectId,
                    mb_substr((string)$f['finding_type'], 0, 64),
                    $f['severity'] ?? 'info',
                    $cid,
                    (string)$f['message'],
                    !empty($f['details']) ? json_encode($f['details']) : null,
                ]);
            }

            $stmtProj = $this->db->prepare(
                "UPDATE projects
                 SET arch_status = 'done',
                     arch_style = ?,
                     arch_style_confidence = ?,
                     arch_candidates_json = ?,
                     arch_modularity = ?,
                     arch_approximate = ?,
                     arch_component_count = ?,
                     arch_violation_count = ?,
                     error_message = NULL,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $stmtProj->execute([
                $data['arch_style'] ?? 'Unclear / mixed',
                $data['arch_style_confidence'] ?? 'low',
                json_encode($data['arch_candidates'] ?? []),
                $data['arch_modularity'] !== null ? (int)$data['arch_modularity'] : null,
                !empty($data['arch_approximate']) ? 1 : 0,
                (int)($data['component_count'] ?? count($components)),
                (int)($data['violation_count'] ?? 0),
                $projectId,
            ]);

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function getStatus(int $projectId): array
    {
        $stmt = $this->db->prepare(
            "SELECT arch_status, arch_style, arch_style_confidence, arch_modularity, arch_approximate,
                    arch_component_count, arch_violation_count, parse_status, graph_status, error_message
             FROM projects WHERE id = ?"
        );
        $stmt->execute([$projectId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        $progressFile = STORAGE_PATH . '/projects/' . $projectId . '/jobs/arch-progress.json';
        $stage = '';
        $percent = 0;

        if ($row['arch_status'] === 'running') {
            $isStale = !file_exists($progressFile) || (time() - filemtime($progressFile) >= self::STALE_TIMEOUT_SECONDS);
            if ($isStale) {
                $reason = 'Architecture recovery timed out after 2 minutes without progress.';
                $this->db->prepare("UPDATE projects SET arch_status = 'failed', error_message = ? WHERE id = ?")
                         ->execute([$reason, $projectId]);
                $row['arch_status'] = 'failed';
                $row['error_message'] = $reason;
            }
        }

        if (file_exists($progressFile)) {
            $p = json_decode(file_get_contents($progressFile), true);
            if (is_array($p)) {
                $stage = $p['stage'] ?? '';
                $percent = (int)($p['percent'] ?? 0);
            }
        }
        if ($row['arch_status'] === 'done') $percent = 100;

        return [
            'arch_status'           => $row['arch_status'],
            'parse_status'          => $row['parse_status'],
            'graph_status'          => $row['graph_status'],
            'arch_style'            => $row['arch_style'],
            'arch_style_confidence' => $row['arch_style_confidence'],
            'arch_modularity'       => $row['arch_modularity'] !== null ? (int)$row['arch_modularity'] : null,
            'arch_approximate'      => (bool)$row['arch_approximate'],
            'component_count'       => (int)$row['arch_component_count'],
            'violation_count'       => (int)$row['arch_violation_count'],
            'stage'                 => $stage,
            'percent'               => $percent,
            'error'                 => $row['error_message'],
        ];
    }

    public function getOverview(int $projectId): array
    {
        $stmt = $this->db->prepare(
            "SELECT arch_status, arch_style, arch_style_confidence, arch_candidates_json, arch_modularity,
                    arch_approximate, arch_component_count, arch_violation_count, parse_status, graph_status, error_message
             FROM projects WHERE id = ?"
        );
        $stmt->execute([$projectId]);
        $proj = $stmt->fetch();
        if (!$proj) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        $stmtLayers = $this->db->prepare("SELECT COUNT(DISTINCT layer) FROM arch_components WHERE project_id = ?");
        $stmtLayers->execute([$projectId]);
        $layerCount = (int)$stmtLayers->fetchColumn();

        $stmtEdges = $this->db->prepare("SELECT COUNT(*) FROM arch_edges WHERE project_id = ?");
        $stmtEdges->execute([$projectId]);
        $edgeCount = (int)$stmtEdges->fetchColumn();

        return [
            'arch_status'      => $proj['arch_status'],
            'parse_status'     => $proj['parse_status'],
            'graph_status'     => $proj['graph_status'],
            'style'            => $proj['arch_style'] ?? 'Unclear / mixed',
            'confidence'       => $proj['arch_style_confidence'] ?? 'low',
            'candidates'       => !empty($proj['arch_candidates_json']) ? (json_decode($proj['arch_candidates_json'], true) ?: []) : [],
            'modularity'       => $proj['arch_modularity'] !== null ? (int)$proj['arch_modularity'] : null,
            'approximate'      => (bool)$proj['arch_approximate'],
            'component_count'  => (int)$proj['arch_component_count'],
            'layer_count'      => $layerCount,
            'dependency_count' => $edgeCount,
            'violation_count'  => (int)$proj['arch_violation_count'],
            'error'            => $proj['error_message'],
        ];
    }

    public function getComponents(int $projectId, ?string $layer = null, ?string $search = null): array
    {
        $where = ["project_id = ?"];
        $params = [$projectId];

        if ($layer) {
            $where[] = "layer = ?";
            $params[] = $layer;
        }
        if ($search) {
            $where[] = "(name LIKE ? OR path_prefix LIKE ?)";
            $params[] = "%{$search}%";
            $params[] = "%{$search}%";
        }

        $stmt = $this->db->prepare("SELECT * FROM arch_components WHERE " . implode(' AND ', $where) . " ORDER BY loc DESC, name ASC");
        $stmt->execute($params);
        $components = $stmt->fetchAll() ?: [];

        $stmtE = $this->db->prepare(
            "SELECT ae.*, c1.name AS from_name, c1.layer AS from_layer, c2.name AS to_name, c2.layer AS to_layer
             FROM arch_edges ae
             JOIN arch_components c1 ON c1.id = ae.from_component_id
             JOIN arch_components c2 ON c2.id = ae.to_component_id
             WHERE ae.project_id = ?
             ORDER BY ae.is_violation DESC, ae.weight DESC"
        );
        $stmtE->execute([$projectId]);
        $edges = $stmtE->fetchAll() ?: [];

        return ['components' => $components, 'edges' => $edges];
    }

    public function getComponentDetails(int $projectId, int $componentId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM arch_components WHERE id = ? AND project_id = ?");
        $stmt->execute([$componentId, $projectId]);
        $comp = $stmt->fetch();
        if (!$comp) {
            throw new RuntimeException("Component #{$componentId} not found in project #{$projectId}.");
        }

        $stmtOut = $this->db->prepare(
            "SELECT ae.to_component_id AS id, c.name, c.layer, ae.weight, ae.is_violation, ae.violation_reason
             FROM arch_edges ae JOIN arch_components c ON c.id = ae.to_component_id
             WHERE ae.project_id = ? AND ae.from_component_id = ? ORDER BY ae.weight DESC"
        );
        $stmtOut->execute([$projectId, $componentId]);

        $stmtIn = $this->db->prepare(
            "SELECT ae.from_component_id AS id, c.name, c.layer, ae.weight, ae.is_violation, ae.violation_reason
             FROM arch_edges ae JOIN arch_components c ON c.id = ae.from_component_id
             WHERE ae.project_id = ? AND ae.to_component_id = ? ORDER BY ae.weight DESC"
        );
        $stmtIn->execute([$projectId, $componentId]);

        $stmtFind = $this->db->prepare("SELECT * FROM arch_findings WHERE project_id = ? AND component_id = ? ORDER BY severity DESC");
        $stmtFind->execute([$projectId, $componentId]);

        $stmtFiles = $this->db->prepare(
            "SELECT pf.id, pf.path, pf.language, pf.`lines`
             FROM arch_files af JOIN project_files pf ON pf.id = af.file_id
             WHERE af.component_id = ? AND pf.project_id = ?
             ORDER BY pf.`lines` DESC, pf.path ASC"
        );
        $stmtFiles->execute([$componentId, $projectId]);
        $files = $stmtFiles->fetchAll() ?: [];

        $endpoints = [];
        try {
            $stmtEp = $this->db->prepare(
                "SELECT ep.id, ep.http_method, ep.path, ep.file_id
                 FROM api_endpoints ep JOIN arch_files af ON af.file_id = ep.file_id
                 WHERE af.component_id = ? AND ep.project_id = ? LIMIT 40"
            );
            $stmtEp->execute([$componentId, $projectId]);
            $endpoints = $stmtEp->fetchAll() ?: [];
        } catch (Throwable) {}

        $tables = [];
        try {
            $stmtTb = $this->db->prepare(
                "SELECT DISTINCT t.name, u.operation
                 FROM db_table_usage u JOIN db_tables t ON t.id = u.table_id JOIN arch_files af ON af.file_id = u.file_id
                 WHERE af.component_id = ? AND u.project_id = ? LIMIT 40"
            );
            $stmtTb->execute([$componentId, $projectId]);
            $tables = $stmtTb->fetchAll() ?: [];
        } catch (Throwable) {}

        return [
            'component'    => $comp,
            'outgoing'     => $stmtOut->fetchAll() ?: [],
            'incoming'     => $stmtIn->fetchAll() ?: [],
            'findings'     => $stmtFind->fetchAll() ?: [],
            'files'        => $files,
            'endpoints'    => $endpoints,
            'tables'       => $tables,
        ];
    }

    public function getDiagram(int $projectId, string $view = 'layers', int $maxNodes = 150): array
    {
        $maxNodes = max(10, min(150, $maxNodes));
        $stmtTotal = $this->db->prepare("SELECT COUNT(*) FROM arch_components WHERE project_id = ?");
        $stmtTotal->execute([$projectId]);
        $totalNodes = (int)$stmtTotal->fetchColumn();

        $stmt = $this->db->prepare("SELECT * FROM arch_components WHERE project_id = ? ORDER BY loc DESC, name ASC LIMIT {$maxNodes}");
        $stmt->execute([$projectId]);
        $comps = $stmt->fetchAll() ?: [];
        $truncated = $totalNodes > count($comps);

        $keptIds = [];
        $layerOrder = ['presentation' => 0, 'api' => 1, 'business' => 2, 'data' => 3, 'infrastructure' => 4, 'tests' => 5, 'unclassified' => 6];
        $byLayer = [];
        foreach ($comps as $c) {
            $keptIds[(int)$c['id']] = true;
            $byLayer[$c['layer']][] = $c;
        }

        $nodes = [];
        foreach ($byLayer as $layer => $list) {
            $rowIdx = $layerOrder[$layer] ?? 6;
            $countInBand = count($list);
            foreach ($list as $colIdx => $c) {
                $x = ($colIdx - ($countInBand - 1) / 2) * 170;
                $y = $rowIdx * 120;
                $nodes[] = [
                    'data' => [
                        'id'         => 'comp_' . $c['id'],
                        'comp_id'    => (int)$c['id'],
                        'label'      => $c['name'],
                        'layer'      => $c['layer'],
                        'loc'        => (int)$c['loc'],
                        'file_count' => (int)$c['file_count'],
                        'fan_in'     => (int)$c['fan_in'],
                        'fan_out'    => (int)$c['fan_out'],
                    ],
                    'position' => ['x' => $x, 'y' => $y],
                ];
            }
        }

        $stmtE = $this->db->prepare("SELECT * FROM arch_edges WHERE project_id = ?");
        $stmtE->execute([$projectId]);
        $edges = [];
        foreach ($stmtE->fetchAll() ?: [] as $e) {
            $from = (int)$e['from_component_id'];
            $to   = (int)$e['to_component_id'];
            if (isset($keptIds[$from], $keptIds[$to])) {
                $edges[] = [
                    'data' => [
                        'id'           => 'ae_' . $e['id'],
                        'source'       => 'comp_' . $from,
                        'target'       => 'comp_' . $to,
                        'weight'       => (int)$e['weight'],
                        'is_violation' => (int)$e['is_violation'],
                        'reason'       => $e['violation_reason'],
                    ],
                ];
            }
        }

        return [
            'view'        => $view === 'components' ? 'components' : 'layers',
            'nodes'       => $nodes,
            'edges'       => $edges,
            'truncated'   => $truncated,
            'total_nodes' => $totalNodes,
        ];
    }

    public function getFindings(int $projectId, ?string $severity = null, ?string $type = null): array
    {
        $where = ["af.project_id = ?"];
        $params = [$projectId];
        if ($severity) {
            $where[] = "af.severity = ?";
            $params[] = $severity;
        }
        if ($type) {
            $where[] = "af.finding_type = ?";
            $params[] = $type;
        }
        $stmt = $this->db->prepare(
            "SELECT af.*, ac.name AS component_name, ac.layer AS component_layer
             FROM arch_findings af
             LEFT JOIN arch_components ac ON ac.id = af.component_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY FIELD(af.severity, 'high', 'medium', 'low', 'info'), af.id ASC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll() ?: [];
    }

    public function exportArchitecture(int $projectId, string $format): array
    {
        $overview = $this->getOverview($projectId);
        $compData = $this->getComponents($projectId);
        $findings = $this->getFindings($projectId);
        $comps    = $compData['components'];
        $edges    = $compData['edges'];

        if ($format === 'json') {
            return [
                'mime'     => 'application/json; charset=utf-8',
                'filename' => "architecture-project-{$projectId}.json",
                'body'     => json_encode(['overview' => $overview, 'components' => $comps, 'edges' => $edges, 'findings' => $findings], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            ];
        }

        if ($format === 'mermaid') {
            $lines = ['flowchart TD'];
            foreach ($comps as $c) {
                $id = 'C' . (int)$c['id'];
                $label = preg_replace('/["`\[\]{}()<>|\\\\]/', '', (string)$c['name']) . ' [' . $c['layer'] . ']';
                $lines[] = "  {$id}[\"{$label}\"]";
            }
            foreach ($edges as $e) {
                $arrow = !empty($e['is_violation']) ? '-. violation .->' : '-->';
                $lines[] = '  C' . (int)$e['from_component_id'] . " {$arrow} C" . (int)$e['to_component_id'];
            }
            return [
                'mime'     => 'text/plain; charset=utf-8',
                'filename' => "architecture-project-{$projectId}.mmd",
                'body'     => implode("\n", $lines) . "\n",
            ];
        }

        if ($format === 'csv') {
            $csvCell = static function (mixed $v): string {
                $s = (string)$v;
                if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    $s = "'" . $s;
                }
                return '"' . str_replace('"', '""', $s) . '"';
            };
            $rows = ["Name,Path Prefix,Layer,Files,Symbols,LOC,Fan-In,Fan-Out,Instability,Cohesion,Confidence"];
            foreach ($comps as $c) {
                $rows[] = implode(',', [
                    $csvCell($c['name']),
                    $csvCell($c['path_prefix']),
                    $csvCell($c['layer']),
                    (int)$c['file_count'],
                    (int)$c['symbol_count'],
                    (int)$c['loc'],
                    (int)$c['fan_in'],
                    (int)$c['fan_out'],
                    $c['instability'] ?? '',
                    $c['cohesion'] ?? '',
                    $csvCell($c['confidence']),
                ]);
            }
            return [
                'mime'     => 'text/csv; charset=utf-8',
                'filename' => "architecture-project-{$projectId}.csv",
                'body'     => implode("\n", $rows) . "\n",
            ];
        }

        // Default: markdown
        $md = [];
        $md[] = "# Architecture Report — Project #{$projectId}";
        $md[] = "- **Style:** {$overview['style']} (Confidence: {$overview['confidence']})";
        $md[] = "- **Components:** {$overview['component_count']} | **Layers:** {$overview['layer_count']} | **Dependencies:** {$overview['dependency_count']} | **Violations:** {$overview['violation_count']}";
        $md[] = "";
        $md[] = "## Components";
        foreach ($comps as $c) {
            $md[] = "- **{$c['name']}** (`{$c['path_prefix']}`) — layer: `{$c['layer']}`, files: {$c['file_count']}, LOC: {$c['loc']}, confidence: {$c['confidence']}";
        }
        $md[] = "";
        $md[] = "## Findings";
        foreach ($findings as $f) {
            $md[] = "- **[{$f['severity']}]** {$f['message']}";
        }
        return [
            'mime'     => 'text/markdown; charset=utf-8',
            'filename' => "architecture-project-{$projectId}.md",
            'body'     => implode("\n", $md) . "\n",
        ];
    }
}
