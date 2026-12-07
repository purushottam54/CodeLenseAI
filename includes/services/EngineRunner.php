<?php
/**
 * EngineRunner
 *
 * Bridge service between PHP and the Python analysis engine.
 * Dispatches analysis modules, manages job configuration payloads,
 * monitors execution timeouts, logs errors, and maintains audit trails in analysis_jobs.
 */

class EngineRunner
{
    private PDO $db;
    private string $pythonBin;
    private int $defaultTimeout;

    public function __construct(?PDO $db = null, ?string $pythonBin = null, int $defaultTimeout = 120)
    {
        $this->db = $db ?? Database::connect();
        $this->pythonBin = $pythonBin ?? (defined('PYTHON_BIN') ? PYTHON_BIN : 'python');
        $this->defaultTimeout = $defaultTimeout;
    }

    /**
     * Run an analysis module for a project.
     *
     * @param string $module    Module name (e.g. 'language_detect', 'framework_detect')
     * @param int    $projectId Target project ID
     * @param array  $options   Optional parameters
     * @return array Result data from Python engine
     * @throws RuntimeException
     */
    public function run(string $module, int $projectId, array $options = []): array
    {
        $sourcePath = STORAGE_PATH . '/projects/' . $projectId . '/source';
        if (!is_dir($sourcePath)) {
            // Also check if projects table has a custom storage_path
            $stmt = $this->db->prepare("SELECT storage_path FROM projects WHERE id = ?");
            $stmt->execute([$projectId]);
            $dbPath = $stmt->fetchColumn();
            if ($dbPath) {
                $candidate = (strpos($dbPath, ':') !== false || str_starts_with($dbPath, '/'))
                    ? $dbPath
                    : ROOT_PATH . '/' . ltrim($dbPath, '/\\');
                if (is_dir($candidate)) {
                    $sourcePath = $candidate;
                } elseif (is_dir($candidate . '/source')) {
                    $sourcePath = $candidate . '/source';
                }
            }
        }

        if (!is_dir($sourcePath)) {
            throw new RuntimeException("Project source code directory not found for project #{$projectId}.");
        }

        // 1. Create job configuration JSON file
        $jobsDir = STORAGE_PATH . '/projects/' . $projectId . '/jobs';
        if (!is_dir($jobsDir)) {
            mkdir($jobsDir, 0755, true);
        }

        $jobId = $this->createJobRecord($projectId, $module);
        $jobTimestamp = time();
        $jobFileName = sprintf('%s-%d-%s.json', $module, $jobTimestamp, uniqid());
        $jobFilePath = $jobsDir . '/' . $jobFileName;

        $ignoreDirs = defined('IGNORE_DIRS') ? IGNORE_DIRS : ['.git', 'node_modules', 'vendor'];
        $supportedLangs = defined('SUPPORTED_LANGUAGES') ? SUPPORTED_LANGUAGES : ['Python', 'JavaScript', 'TypeScript', 'PHP'];

        $jobPayload = [
            'job_id'              => $jobId,
            'module'              => $module,
            'project_id'          => $projectId,
            'source_path'         => str_replace('\\', '/', realpath($sourcePath)),
            'output_path'         => str_replace('\\', '/', $jobsDir),
            'ignore_dirs'         => array_values($ignoreDirs),
            'supported_languages' => array_values($supportedLangs),
            'options'             => $options,
            'created_at'          => date('c'),
        ];

        file_put_contents($jobFilePath, json_encode($jobPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // 2. Build command line
        $engineEntry = defined('ENGINE_ENTRY') ? ENGINE_ENTRY : ROOT_PATH . '/engine/main.py';
        if (!file_exists($engineEntry)) {
            $this->markJobFailed($jobId, "Engine entry file not found.");
            throw new RuntimeException("Python engine entry point missing: {$engineEntry}");
        }

        $cmd = escapeshellcmd($this->pythonBin)
            . ' ' . escapeshellarg($engineEntry)
            . ' --module ' . escapeshellarg($module)
            . ' --job ' . escapeshellarg($jobFilePath);

        // 3. Execute process with proc_open
        $this->updateJobStatus($jobId, 'running');

        $descriptors = [
            0 => ['pipe', 'r'], // stdin
            1 => ['pipe', 'w'], // stdout
            2 => ['pipe', 'w'], // stderr
        ];

        $process = proc_open($cmd, $descriptors, $pipes, ROOT_PATH);

        if (!is_resource($process)) {
            $this->markJobFailed($jobId, "Failed to start Python process.");
            $this->logEngineError($module, $projectId, $cmd, "Process could not be spawned", "");
            throw new RuntimeException("Failed to launch Python analysis process.");
        }

        // Close stdin immediately
        fclose($pipes[0]);

        // Non-blocking stream reads with timeout
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $startTime = time();
        $timedOut = false;

        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;

            $numChanged = @stream_select($read, $write, $except, 0, 200000); // 200ms

            if ($numChanged !== false && $numChanged > 0) {
                if (in_array($pipes[1], $read, true)) {
                    $chunk = fread($pipes[1], 8192);
                    if ($chunk !== false) $stdout .= $chunk;
                }
                if (in_array($pipes[2], $read, true)) {
                    $chunk = fread($pipes[2], 8192);
                    if ($chunk !== false) $stderr .= $chunk;
                }
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                // Read remaining buffers
                while ($chunk = fread($pipes[1], 8192)) $stdout .= $chunk;
                while ($chunk = fread($pipes[2], 8192)) $stderr .= $chunk;
                break;
            }

            if ((time() - $startTime) > $this->defaultTimeout) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }

            usleep(20000); // 20ms
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        // Clean up temporary job file
        @unlink($jobFilePath);

        // 4. Handle Timeout & Failure
        if ($timedOut) {
            $err = "Analysis timed out after {$this->defaultTimeout} seconds.";
            $this->markJobFailed($jobId, $err);
            $this->logEngineError($module, $projectId, $cmd, $err, $stderr);
            throw new RuntimeException($err);
        }

        $stdout = trim($stdout);
        $stderr = trim($stderr);

        // Parse JSON output
        $result = json_decode($stdout, true);

        if ($exitCode !== 0 || !is_array($result) || (isset($result['ok']) && $result['ok'] === false)) {
            $errMsg = $result['error'] ?? 'Engine execution failed with exit code ' . $exitCode;
            $this->markJobFailed($jobId, $errMsg);
            $this->logEngineError($module, $projectId, $cmd, $errMsg, "STDOUT: {$stdout}\nSTDERR: {$stderr}");

            // Sanitize message: never expose local server paths to user
            $cleanUserMsg = preg_replace('/[a-zA-Z]:[\\\\\/][a-zA-Z0-9_\- .\\\\\/]+/', '[path]', $errMsg);
            throw new RuntimeException("Analysis failed: " . $cleanUserMsg);
        }

        // 5. Success: record in analysis_jobs
        $this->markJobDone($jobId, $stdout);

        return $result;
    }

    /**
     * Diagnostic health check for Python and libraries.
     */
    public function getEngineHealth(): array
    {
        $health = [
            'python_bin'     => $this->pythonBin,
            'python_version' => null,
            'python_ok'      => false,
            'tree_sitter'    => false,
            'networkx'       => false,
            'radon'          => false,
            'grammars'       => [
                'python'     => false,
                'javascript' => false,
                'typescript' => false,
                'php'        => false,
            ],
            'all_ok'         => false,
            'error'          => null,
        ];

        // Execute engine/main.py with --health flag
        $cmd = escapeshellarg($this->pythonBin) . ' '
             . escapeshellarg(ENGINE_PATH . '/main.py') . ' --health 2>&1';
        $out = [];
        $code = 1;
        @exec($cmd, $out, $code);

        if ($code === 0 && !empty($out)) {
            $raw = trim(implode('', $out));
            $data = json_decode($raw, true);
            if (is_array($data)) {
                $health['python_version'] = 'Python ' . ($data['python_version'] ?? '3');
                $health['python_ok'] = true;
                $health['tree_sitter'] = !empty($data['tree_sitter']);
                $health['networkx']    = !empty($data['networkx']);
                $health['radon']       = !empty($data['radon']);
                if (isset($data['grammars']) && is_array($data['grammars'])) {
                    $health['grammars'] = $data['grammars'];
                }
            }
        } else {
            // Fallback: check python --version directly
            $cmdVer = escapeshellarg($this->pythonBin) . ' --version 2>&1';
            $outVer = [];
            $codeVer = 1;
            @exec($cmdVer, $outVer, $codeVer);
            if ($codeVer === 0 && !empty($outVer)) {
                $health['python_version'] = trim(implode(' ', $outVer));
                $health['python_ok'] = true;
            } else {
                $health['error'] = "Python binary '{$this->pythonBin}' not found or returned error.";
                return $health;
            }
        }

        $allGrammarsOk = !empty($health['grammars']['python'])
            && !empty($health['grammars']['javascript'])
            && !empty($health['grammars']['typescript'])
            && !empty($health['grammars']['php']);

        $health['all_ok'] = $health['python_ok']
            && $health['tree_sitter']
            && $health['networkx']
            && $health['radon']
            && $allGrammarsOk;

        return $health;
    }

    public function checkHealth(): array
    {
        return $this->getEngineHealth();
    }

    public function getPythonBinary(): string
    {
        return $this->pythonBin;
    }

    /**
     * Directly execute engine CLI with a custom job file (useful for standalone analysis / testing).
     */
    public function runCli(string $module, string $jobFilePath): array
    {
        $cmd = escapeshellarg($this->pythonBin) . ' '
             . escapeshellarg(ENGINE_PATH . '/main.py') . ' '
             . '--module ' . escapeshellarg($module) . ' '
             . '--job ' . escapeshellarg($jobFilePath);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes, ROOT_PATH);
        if (!is_resource($process)) {
            throw new RuntimeException("Failed to spawn process.");
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $data = json_decode(trim($stdout), true);
        if (!is_array($data) || (isset($data['ok']) && $data['ok'] === false)) {
            $msg = $data['error'] ?? trim($stderr) ?: 'Analysis error';
            throw new RuntimeException($msg);
        }
        return $data;
    }

    // ── Private Database & Log Helpers ─────────────────────────

    private function createJobRecord(int $projectId, string $module): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO analysis_jobs (project_id, module, status, started_at)
             VALUES (?, ?, 'queued', CURRENT_TIMESTAMP)"
        );
        $stmt->execute([$projectId, $module]);
        return (int)$this->db->lastInsertId();
    }

    private function updateJobStatus(int $jobId, string $status): void
    {
        $stmt = $this->db->prepare("UPDATE analysis_jobs SET status = ? WHERE id = ?");
        $stmt->execute([$status, $jobId]);
    }

    private function markJobDone(int $jobId, string $resultJson): void
    {
        $stmt = $this->db->prepare(
            "UPDATE analysis_jobs
             SET status = 'done', result_json = ?, finished_at = CURRENT_TIMESTAMP
             WHERE id = ?"
        );
        $stmt->execute([$resultJson, $jobId]);
    }

    private function markJobFailed(int $jobId, string $error): void
    {
        $stmt = $this->db->prepare(
            "UPDATE analysis_jobs
             SET status = 'failed', error = ?, finished_at = CURRENT_TIMESTAMP
             WHERE id = ?"
        );
        $stmt->execute([$error, $jobId]);
    }

    private function logEngineError(string $module, int $projectId, string $cmd, string $error, string $output): void
    {
        $logDir = LOGS_PATH;
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }

        $logFile = $logDir . '/engine.log';
        $entry = sprintf(
            "[%s] MODULE=%s PROJECT_ID=%d\nCMD: %s\nERROR: %s\nOUTPUT:\n%s\n----------------------------------------\n",
            date('Y-m-d H:i:s'),
            $module,
            $projectId,
            $cmd,
            $error,
            $output
        );

        @file_put_contents($logFile, $entry, FILE_APPEND);
    }
}
