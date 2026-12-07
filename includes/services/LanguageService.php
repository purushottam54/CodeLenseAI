<?php
/**
 * LanguageService
 *
 * Coordinates execution of language and framework detection,
 * batch-updates project_files (language, category),
 * persists language breakdown metrics and framework models,
 * and retrieves analysis summaries.
 */

class LanguageService
{
    private PDO $db;
    private EngineRunner $runner;

    public function __construct(?PDO $db = null, ?EngineRunner $runner = null)
    {
        $this->db = $db ?? Database::connect();
        $this->runner = $runner ?? new EngineRunner($this->db);
    }

    /**
     * Run language and framework detection and persist results.
     *
     * @param int $projectId Target project ID
     * @return array Detection summary
     * @throws RuntimeException
     */
    public function detect(int $projectId): array
    {
        // 1. Execute Python detection engine
        $data = $this->runner->run('language_and_frameworks', $projectId);

        $primaryLang = $data['primary_language'] ?? 'Unknown';
        $languages = $data['languages'] ?? [];
        $frameworks = $data['frameworks'] ?? [];
        $files = $data['files'] ?? [];

        // 2. Batch-update project_files (language and category)
        $this->batchUpdateFiles($projectId, $files);

        // 3. Atomically update project_languages, project_frameworks, and projects
        $this->db->beginTransaction();
        try {
            // Clear existing records for this project
            $stmtDelLang = $this->db->prepare("DELETE FROM project_languages WHERE project_id = ?");
            $stmtDelLang->execute([$projectId]);

            $stmtDelFrame = $this->db->prepare("DELETE FROM project_frameworks WHERE project_id = ?");
            $stmtDelFrame->execute([$projectId]);

            // Insert into project_languages
            if (!empty($languages)) {
                $sqlLang = "INSERT INTO project_languages
                    (project_id, language, file_count, total_lines, total_bytes, percentage, is_primary, is_supported)
                    VALUES ";
                $placeholders = [];
                $params = [];

                foreach ($languages as $l) {
                    $placeholders[] = "(?, ?, ?, ?, ?, ?, ?, ?)";
                    $params[] = $projectId;
                    $params[] = mb_substr($l['language'], 0, 40);
                    $params[] = (int)$l['file_count'];
                    $params[] = (int)$l['total_lines'];
                    $params[] = (int)$l['total_bytes'];
                    $params[] = (float)$l['percentage'];
                    $params[] = !empty($l['is_primary']) ? 1 : 0;
                    $params[] = !empty($l['is_supported']) ? 1 : 0;
                }

                $sqlLang .= implode(', ', $placeholders);
                $stmtInsertLang = $this->db->prepare($sqlLang);
                $stmtInsertLang->execute($params);
            }

            // Insert into project_frameworks
            if (!empty($frameworks)) {
                $sqlFrame = "INSERT INTO project_frameworks
                    (project_id, name, type, language, evidence, version)
                    VALUES ";
                $placeholders = [];
                $params = [];

                foreach ($frameworks as $f) {
                    $placeholders[] = "(?, ?, ?, ?, ?, ?)";
                    $params[] = $projectId;
                    $params[] = mb_substr($f['name'], 0, 60);
                    $params[] = $f['type'];
                    $params[] = mb_substr($f['language'], 0, 40);
                    $params[] = mb_substr($f['evidence'], 0, 255);
                    $params[] = !empty($f['version']) ? mb_substr($f['version'], 0, 40) : null;
                }

                $sqlFrame .= implode(', ', $placeholders);
                $stmtInsertFrame = $this->db->prepare($sqlFrame);
                $stmtInsertFrame->execute($params);
            }

            // Update projects table primary_language and language_count
            $stmtProj = $this->db->prepare(
                "UPDATE projects
                 SET primary_language = ?, language_count = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?"
            );
            $stmtProj->execute([
                $primaryLang,
                count($languages),
                $projectId,
            ]);

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw new RuntimeException("Database error saving language detection results: " . $e->getMessage(), 0, $e);
        }

        return [
            'project_id'         => $projectId,
            'primary_language'   => $primaryLang,
            'primary_percentage' => (float)($data['primary_percentage'] ?? ($languages[0]['percentage'] ?? 0.0)),
            'language_count'     => count($languages),
            'languages'          => $languages,
            'frameworks'         => $frameworks,
        ];
    }

    /**
     * Batch-update project_files with language and category in 500-file chunks.
     */
    private function batchUpdateFiles(int $projectId, array $files): void
    {
        if (empty($files)) {
            return;
        }

        $chunks = array_chunk($files, 500);

        foreach ($chunks as $chunk) {
            $langCases = [];
            $catCases = [];
            $paths = [];
            $params = [];

            foreach ($chunk as $f) {
                $langCases[] = "WHEN ? THEN ?";
                $params[] = $f['path'];
                $params[] = $f['language'];
            }

            foreach ($chunk as $f) {
                $catCases[] = "WHEN ? THEN ?";
                $params[] = $f['path'];
                $params[] = $f['category'];
            }

            $inPlaceholders = [];
            foreach ($chunk as $f) {
                $inPlaceholders[] = "?";
                $paths[] = $f['path'];
            }

            $allParams = array_merge($params, [$projectId], $paths);

            $sql = "UPDATE `project_files` SET
                `language` = CASE `path` " . implode(" ", $langCases) . " END,
                `category` = CASE `path` " . implode(" ", $catCases) . " END
                WHERE `project_id` = ? AND `path` IN (" . implode(", ", $inPlaceholders) . ")";

            $stmt = $this->db->prepare($sql);
            $stmt->execute($allParams);
        }
    }

    /**
     * Get detected languages for a project ordered by primary first, then lines DESC.
     */
    public function getLanguages(int $projectId): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM project_languages
             WHERE project_id = ?
             ORDER BY is_primary DESC, total_lines DESC, file_count DESC"
        );
        $stmt->execute([$projectId]);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Get detected frameworks and tools grouped by type.
     */
    public function getFrameworks(int $projectId): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM project_frameworks
             WHERE project_id = ?
             ORDER BY type ASC, name ASC"
        );
        $stmt->execute([$projectId]);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Get combined language and framework summary for API and UI rendering.
     */
    public function getLanguageSummary(int $projectId): array
    {
        $stmtP = $this->db->prepare("SELECT id, name, primary_language, language_count, status FROM projects WHERE id = ?");
        $stmtP->execute([$projectId]);
        $project = $stmtP->fetch();

        if (!$project) {
            throw new RuntimeException("Project #{$projectId} not found.");
        }

        $languages = $this->getLanguages($projectId);
        $frameworks = $this->getFrameworks($projectId);

        // Separate source vs non-source languages
        $sourceLanguages = [];
        $otherLanguages = [];

        foreach ($languages as $l) {
            if ((float)$l['percentage'] > 0 || $l['is_primary']) {
                $sourceLanguages[] = $l;
            } else {
                $otherLanguages[] = $l;
            }
        }

        // Group frameworks by type
        $groupedFrameworks = [
            'framework'       => [],
            'library'         => [],
            'build_tool'      => [],
            'package_manager' => [],
            'database'        => [],
            'testing'         => [],
        ];

        foreach ($frameworks as $f) {
            $t = $f['type'];
            if (isset($groupedFrameworks[$t])) {
                $groupedFrameworks[$t][] = $f;
            } else {
                $groupedFrameworks['library'][] = $f;
            }
        }

        return [
            'project_id'       => $projectId,
            'primary_language' => $project['primary_language'] ?? 'Unknown',
            'is_supported'     => is_language_supported($project['primary_language'] ?? null),
            'language_count'   => (int)($project['language_count'] ?? count($languages)),
            'languages'        => $languages,
            'source_languages' => $sourceLanguages,
            'other_languages'  => $otherLanguages,
            'frameworks'       => $frameworks,
            'grouped_frameworks' => $groupedFrameworks,
        ];
    }
}
