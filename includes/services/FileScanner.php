<?php
/**
 * FileScanner
 *
 * Traverses a project source directory, ignores excluded directories,
 * detects binary files, counts lines, and batch-inserts records into project_files.
 */

class FileScanner
{
    private PDO $db;
    private int $projectId;
    private string $sourceRoot;
    private int $batchSize;

    public function __construct(PDO $db, int $projectId, string $sourceRoot, int $batchSize = 500)
    {
        $this->db = $db;
        $this->projectId = $projectId;
        $this->sourceRoot = rtrim(str_replace('\\', '/', $sourceRoot), '/');
        $this->batchSize = $batchSize;
    }

    /**
     * Scan the directory and populate project_files.
     *
     * @return array [file_count, total_lines, total_size_bytes]
     * @throws RuntimeException
     */
    public function scanAndIndex(): array
    {
        if (!is_dir($this->sourceRoot)) {
            throw new RuntimeException("Source root does not exist: {$this->sourceRoot}");
        }

        $fileCount = 0;
        $totalLines = 0;
        $totalSizeBytes = 0;

        $batch = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator(
                    $this->sourceRoot,
                    FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS
                ),
                function (SplFileInfo $current, $key, $iterator) {
                    $filename = $current->getFilename();
                    if ($current->isDir()) {
                        // Skip ignored directories
                        if (in_array(strtolower($filename), IGNORE_DIRS, true)) {
                            return false;
                        }
                    }
                    return true;
                }
            ),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        $maxSingleFileBytes = MAX_SINGLE_FILE_MB * 1024 * 1024;

        foreach ($iterator as $splFile) {
            if (!$splFile->isFile()) {
                continue;
            }

            $realPath = str_replace('\\', '/', $splFile->getRealPath());
            $relPath = ltrim(substr($realPath, strlen($this->sourceRoot)), '/');

            // Double-check ignored segments in relative path
            $parts = explode('/', $relPath);
            $skip = false;
            foreach ($parts as $part) {
                if (in_array(strtolower($part), IGNORE_DIRS, true)) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }

            $size = (int)$splFile->getSize();
            $ext = strtolower(pathinfo($splFile->getFilename(), PATHINFO_EXTENSION));

            // Binary detection
            $isBinary = $this->isBinaryFile($realPath, $ext);

            // Line count
            $lines = 0;
            if (!$isBinary && $size <= $maxSingleFileBytes) {
                $lines = $this->countFileLines($realPath);
            }

            $batch[] = [
                'project_id' => $this->projectId,
                'path'       => $relPath,
                'language'   => null,
                'size_bytes' => $size,
                'lines'      => $lines,
                'extension'  => $ext,
                'is_binary'  => $isBinary ? 1 : 0,
            ];

            $fileCount++;
            $totalLines += $lines;
            $totalSizeBytes += $size;

            if (count($batch) >= $this->batchSize) {
                $this->insertBatch($batch);
                $batch = [];
            }
        }

        if (!empty($batch)) {
            $this->insertBatch($batch);
        }

        return [
            'file_count'       => $fileCount,
            'total_lines'      => $totalLines,
            'total_size_bytes' => $totalSizeBytes,
        ];
    }

    /**
     * Determine if a file is binary via extension check or null-byte scanning in first 8KB.
     */
    private function isBinaryFile(string $filePath, string $extension): bool
    {
        if (in_array($extension, BINARY_EXTENSIONS, true)) {
            return true;
        }

        // Check first 8192 bytes for null bytes
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return false;
        }

        $chunk = fread($handle, 8192);
        fclose($handle);

        if ($chunk === false || $chunk === '') {
            return false;
        }

        return str_contains($chunk, "\0");
    }

    /**
     * Efficiently count lines in a file.
     */
    private function countFileLines(string $filePath): int
    {
        $lines = 0;
        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return 0;
        }

        while (!feof($handle)) {
            $buffer = fread($handle, 65536);
            if ($buffer === false) {
                break;
            }
            $lines += substr_count($buffer, "\n");
        }

        fclose($handle);
        return $lines;
    }

    /**
     * Insert a batch of records into project_files.
     */
    private function insertBatch(array $rows): void
    {
        if (empty($rows)) {
            return;
        }

        $sql = "INSERT INTO `project_files` (`project_id`, `path`, `language`, `size_bytes`, `lines`, `extension`, `is_binary`) VALUES ";
        $placeholders = [];
        $params = [];

        foreach ($rows as $i => $row) {
            $placeholders[] = "(?, ?, ?, ?, ?, ?, ?)";
            $params[] = $row['project_id'];
            $params[] = $row['path'];
            $params[] = $row['language'];
            $params[] = $row['size_bytes'];
            $params[] = $row['lines'];
            $params[] = $row['extension'];
            $params[] = $row['is_binary'];
        }

        $sql .= implode(', ', $placeholders);

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
    }
}
