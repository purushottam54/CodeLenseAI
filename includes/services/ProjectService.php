<?php
/**
 * ProjectService
 *
 * Handles creation, status management, metadata updates, and cascading deletion
 * of projects and their corresponding storage directories.
 */

class ProjectService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::connect();
    }

    /**
     * Create a new project record.
     *
     * @throws InvalidArgumentException
     */
    public function createProject(
        string $name,
        string $sourceType = 'zip',
        ?string $sourceUrl = null,
        ?string $branch = 'main'
    ): int {
        $name = trim($name);
        $len = mb_strlen($name);
        if ($len < 3 || $len > 60) {
            throw new InvalidArgumentException('Project name must be between 3 and 60 characters.');
        }

        if (!in_array($sourceType, ['zip', 'github'], true)) {
            throw new InvalidArgumentException('Invalid source type.');
        }

        $stmt = $this->db->prepare(
            "INSERT INTO projects (name, source_type, source_url, branch, status)
             VALUES (:name, :source_type, :source_url, :branch, 'created')"
        );
        $stmt->execute([
            ':name'        => $name,
            ':source_type' => $sourceType,
            ':source_url'  => $sourceUrl,
            ':branch'      => $branch,
        ]);

        return (int)$this->db->lastInsertId();
    }

    /**
     * Get a project by ID.
     */
    public function getProject(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM projects WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Get recent projects.
     */
    public function getRecentProjects(int $limit = 5): array
    {
        $limit = max(1, min(50, $limit));
        $stmt = $this->db->prepare(
            "SELECT * FROM projects ORDER BY created_at DESC LIMIT " . (int)$limit
        );
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Update project status and optional error message.
     */
    public function updateStatus(int $id, string $status, ?string $errorMessage = null): void
    {
        $stmt = $this->db->prepare(
            "UPDATE projects
             SET status = :status, error_message = :error_message, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id"
        );
        $stmt->execute([
            ':id'            => $id,
            ':status'        => $status,
            ':error_message' => $errorMessage,
        ]);
    }

    /**
     * Update project metrics after successful extraction and scan.
     */
    public function updateMetrics(
        int $id,
        int $fileCount,
        int $totalLines,
        int $totalSizeBytes,
        string $storagePath,
        ?string $commitHash = null,
        string $status = 'uploaded'
    ): void {
        $stmt = $this->db->prepare(
            "UPDATE projects
             SET file_count = :file_count,
                 total_lines = :total_lines,
                 total_size_bytes = :total_size_bytes,
                 storage_path = :storage_path,
                 commit_hash = :commit_hash,
                 status = :status,
                 error_message = NULL,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id"
        );
        $stmt->execute([
            ':id'               => $id,
            ':file_count'       => $fileCount,
            ':total_lines'      => $totalLines,
            ':total_size_bytes' => $totalSizeBytes,
            ':storage_path'     => $storagePath,
            ':commit_hash'      => $commitHash,
            ':status'           => $status,
        ]);
    }

    /**
     * Get extension breakdown for a project.
     */
    public function getExtensionBreakdown(int $projectId): array
    {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(NULLIF(extension, ''), '(no ext)') AS ext,
                    COUNT(*) AS count,
                    SUM(`lines`) AS total_lines,
                    SUM(size_bytes) AS total_size
             FROM project_files
             WHERE project_id = :id
             GROUP BY ext
             ORDER BY count DESC, ext ASC"
        );
        $stmt->execute([':id' => $projectId]);
        return $stmt->fetchAll() ?: [];
    }

    /**
     * Delete a project and its filesystem storage.
     */
    public function deleteProject(int $id): bool
    {
        $project = $this->getProject($id);
        if (!$project) {
            return false;
        }

        // Delete from database (foreign keys CASCADE deletes project_files and jobs)
        $stmt = $this->db->prepare("DELETE FROM projects WHERE id = :id");
        $stmt->execute([':id' => $id]);

        // Clean up project storage folder on disk
        $projectDir = STORAGE_PATH . '/projects/' . $id;
        if (is_dir($projectDir)) {
            $this->deleteDirectory($projectDir);
        }

        return true;
    }

    /**
     * Recursively delete a directory and its contents.
     */
    public function deleteDirectory(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }

        $items = scandir($dir);
        if ($items === false) {
            return false;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }

        return @rmdir($dir);
    }
}
