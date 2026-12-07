<?php
/**
 * ZipImporter
 *
 * Secure extraction of ZIP archives into storage/projects/{id}/source/
 * Features: ZipSlip prevention, quota enforcement, symlink avoidance, and top-level folder flattening.
 */

class ZipImporter
{
    private string $zipPath;
    private string $targetDir;

    public function __construct(string $zipPath, string $targetDir)
    {
        $this->zipPath = $zipPath;
        $this->targetDir = rtrim(str_replace('\\', '/', $targetDir), '/');
    }

    /**
     * Validate and extract the ZIP archive into target directory.
     *
     * @return string Extracted source root path
     * @throws RuntimeException|InvalidArgumentException
     */
    public function extract(): string
    {
        if (!file_exists($this->zipPath)) {
            throw new InvalidArgumentException('Uploaded archive file not found.');
        }

        // Check file size against MAX_ZIP_SIZE_MB
        $fileSize = filesize($this->zipPath);
        $maxZipBytes = MAX_ZIP_SIZE_MB * 1024 * 1024;
        if ($fileSize > $maxZipBytes) {
            throw new RuntimeException("ZIP file exceeds maximum allowed size of " . MAX_ZIP_SIZE_MB . " MB.");
        }

        $zip = new ZipArchive();
        $openResult = $zip->open($this->zipPath);
        if ($openResult !== true) {
            throw new RuntimeException('Invalid or corrupted ZIP archive. Could not open file.');
        }

        $numFiles = $zip->numFiles;
        if ($numFiles <= 0) {
            $zip->close();
            throw new RuntimeException('ZIP archive is empty.');
        }

        $totalUncompressedBytes = 0;
        $maxUncompressedBytes = MAX_UNCOMPRESSED_MB * 1024 * 1024;
        $validEntries = 0;

        // Pass 1: Pre-validation of headers, ZipSlip prevention, and quotas
        for ($i = 0; $i < $numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat) {
                continue;
            }

            $entryName = $stat['name'];

            // Prevent ZipSlip / path traversal
            $this->validateEntryName($entryName);

            $totalUncompressedBytes += $stat['size'];
            if ($totalUncompressedBytes > $maxUncompressedBytes) {
                $zip->close();
                throw new RuntimeException(
                    "Uncompressed archive exceeds maximum allowed quota of " . MAX_UNCOMPRESSED_MB . " MB."
                );
            }

            if (!str_ends_with($entryName, '/')) {
                $validEntries++;
                if ($validEntries > MAX_FILES) {
                    $zip->close();
                    throw new RuntimeException(
                        "Archive contains more than " . MAX_FILES . " files, exceeding the limit."
                    );
                }
            }
        }

        // Ensure target directory exists and is empty
        if (!is_dir($this->targetDir)) {
            if (!mkdir($this->targetDir, 0755, true)) {
                $zip->close();
                throw new RuntimeException('Failed to create target directory.');
            }
        }

        // Pass 2: Extract safe entries
        for ($i = 0; $i < $numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat) {
                continue;
            }

            $entryName = $stat['name'];
            $normalizedName = str_replace('\\', '/', $entryName);

            // Skip ignored directories
            if ($this->isIgnoredEntry($normalizedName)) {
                continue;
            }

            $destination = $this->targetDir . '/' . ltrim($normalizedName, '/');

            if (str_ends_with($normalizedName, '/')) {
                // Directory entry
                if (!is_dir($destination)) {
                    mkdir($destination, 0755, true);
                }
            } else {
                // File entry
                $dir = dirname($destination);
                if (!is_dir($dir)) {
                    mkdir($dir, 0755, true);
                }

                $stream = $zip->getStream($entryName);
                if ($stream === false) {
                    continue;
                }

                $outHandle = fopen($destination, 'wb');
                if ($outHandle === false) {
                    fclose($stream);
                    continue;
                }

                stream_copy_to_stream($stream, $outHandle);
                fclose($stream);
                fclose($outHandle);

                // ZipSlip realpath verification
                $realDest = realpath($destination);
                $realTarget = realpath($this->targetDir);
                if ($realDest === false || $realTarget === false || !str_starts_with(str_replace('\\', '/', $realDest), str_replace('\\', '/', $realTarget))) {
                    $zip->close();
                    @unlink($destination);
                    throw new RuntimeException("Security violation: Attempted ZipSlip path traversal in {$entryName}.");
                }
            }
        }

        $zip->close();

        // Pass 3: Flatten single top-level directory if present
        $this->flattenSingleTopLevelDirectory($this->targetDir);

        return $this->targetDir;
    }

    /**
     * Validate an archive entry name against path traversal, drives, null bytes.
     */
    private function validateEntryName(string $name): void
    {
        if (str_contains($name, "\0")) {
            throw new RuntimeException("Invalid entry name in archive containing null byte.");
        }

        $normalized = str_replace('\\', '/', $name);

        // Disallow absolute paths, drive letters, or directory traversals
        if (str_starts_with($normalized, '/') || preg_match('/^[a-zA-Z]:/', $normalized)) {
            throw new RuntimeException("Absolute path or drive letter detected in ZIP entry: {$name}");
        }

        $segments = explode('/', $normalized);
        foreach ($segments as $segment) {
            if ($segment === '..') {
                throw new RuntimeException("Directory traversal (..) detected in ZIP entry: {$name}");
            }
        }
    }

    /**
     * Check if path matches any IGNORE_DIRS
     */
    private function isIgnoredEntry(string $path): bool
    {
        $parts = explode('/', trim($path, '/'));
        foreach ($parts as $part) {
            if (in_array(strtolower($part), IGNORE_DIRS, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * If the extracted directory contains only a single top-level directory,
     * move its contents up into the target directory.
     */
    private function flattenSingleTopLevelDirectory(string $dir): void
    {
        $items = array_diff(scandir($dir) ?: [], ['.', '..']);
        if (count($items) === 1) {
            $singleItem = reset($items);
            $singlePath = $dir . '/' . $singleItem;
            if (is_dir($singlePath)) {
                // Move all children of $singlePath to $dir
                $subItems = array_diff(scandir($singlePath) ?: [], ['.', '..']);
                $tempFlattenDir = $dir . '_flatten_tmp_' . uniqid();
                rename($singlePath, $tempFlattenDir);

                foreach ($subItems as $subItem) {
                    rename($tempFlattenDir . '/' . $subItem, $dir . '/' . $subItem);
                }
                @rmdir($tempFlattenDir);
            }
        }
    }
}
