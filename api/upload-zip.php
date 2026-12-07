<?php
/**
 * API: upload-zip.php
 * Handles multipart ZIP file upload, validation, extraction, and file inventory indexing.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Method not allowed. POST required.'], 405);
}

// 1. Security: CSRF & Rate limit
csrf_check();
check_import_rate_limit();

// 2. Validate Project Name
$projectName = trim($_POST['name'] ?? '');
if (mb_strlen($projectName) < 3 || mb_strlen($projectName) > 60) {
    json_response(['ok' => false, 'error' => 'Project name must be between 3 and 60 characters.'], 400);
}

// 3. Validate Uploaded File
if (empty($_FILES['zip_file']) || !is_array($_FILES['zip_file'])) {
    json_response(['ok' => false, 'error' => 'No ZIP file was uploaded.'], 400);
}

$file = $_FILES['zip_file'];

if ($file['error'] !== UPLOAD_ERR_OK) {
    $uploadErrors = [
        UPLOAD_ERR_INI_SIZE   => 'Uploaded file exceeds PHP upload_max_filesize limit.',
        UPLOAD_ERR_FORM_SIZE  => 'Uploaded file exceeds HTML form MAX_FILE_SIZE directive.',
        UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded.',
        UPLOAD_ERR_NO_FILE    => 'No file was uploaded.',
        UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder on server.',
        UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
        UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the file upload.',
    ];
    $msg = $uploadErrors[$file['error']] ?? 'File upload error (' . $file['error'] . ')';
    json_response(['ok' => false, 'error' => $msg], 400);
}

// Check filename extension
$originalName = $file['name'];
$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
if ($ext !== 'zip') {
    json_response(['ok' => false, 'error' => 'Only .zip files are accepted.'], 400);
}

// Check size limit
$maxBytes = MAX_ZIP_SIZE_MB * 1024 * 1024;
if ($file['size'] > $maxBytes || filesize($file['tmp_name']) > $maxBytes) {
    json_response(['ok' => false, 'error' => 'Uploaded archive exceeds the maximum limit of ' . MAX_ZIP_SIZE_MB . ' MB.'], 400);
}

// Check magic bytes for ZIP: starts with PK\x03\x04 or PK\x05\x06 (empty) or PK\x07\x08
$handle = @fopen($file['tmp_name'], 'rb');
if (!$handle) {
    json_response(['ok' => false, 'error' => 'Unable to read uploaded file.'], 500);
}
$magic = fread($handle, 4);
fclose($handle);
if (!str_starts_with($magic, "PK\x03\x04") && !str_starts_with($magic, "PK\x05\x06")) {
    json_response(['ok' => false, 'error' => 'The uploaded file is not a valid ZIP archive.'], 400);
}

$projectService = null;
$projectId = 0;
$targetDir = '';

try {
    $projectService = new ProjectService();
    // 4. Create project row
    $projectId = $projectService->createProject($projectName, 'zip', $originalName);

    // Target directory: storage/projects/{id}/source/
    $targetDir = STORAGE_PATH . '/projects/' . $projectId . '/source';
    $tempZip = STORAGE_PATH . '/uploads/upload_' . $projectId . '_' . uniqid() . '.zip';

    if (!move_uploaded_file($file['tmp_name'], $tempZip)) {
        throw new RuntimeException('Failed to store temporary upload archive.');
    }

    // 5. Extract safely
    $projectService->updateStatus($projectId, 'analyzing');
    $importer = new ZipImporter($tempZip, $targetDir);
    $sourceRoot = $importer->extract();
    @unlink($tempZip);

    // 6. Scan files and insert inventory
    $db = Database::connect();
    $scanner = new FileScanner($db, $projectId, $sourceRoot);
    $metrics = $scanner->scanAndIndex();

    // 7. Update project metrics and status
    $relStoragePath = 'storage/projects/' . $projectId . '/source';
    $projectService->updateMetrics(
        $projectId,
        $metrics['file_count'],
        $metrics['total_lines'],
        $metrics['total_size_bytes'],
        $relStoragePath,
        null,
        'uploaded'
    );

    // 8. Module 2: Language & Framework Detection
    $langDetected = true;
    $langError = null;
    try {
        $langService = new LanguageService($db);
        $langService->detect($projectId);
    } catch (Throwable $langEx) {
        $langDetected = false;
        $langError = $langEx->getMessage();
        error_log("Language detection failed for project #{$projectId}: {$langError}");
    }

    // Refresh project details
    $updatedProject = $projectService->getProject($projectId);

    json_response([
        'ok'   => true,
        'data' => [
            'project_id'                => $projectId,
            'name'                      => $projectName,
            'primary_language'          => $updatedProject['primary_language'] ?? 'Unknown',
            'file_count'                => $metrics['file_count'],
            'total_lines'               => $metrics['total_lines'],
            'total_size_bytes'          => $metrics['total_size_bytes'],
            'language_detected'         => $langDetected,
            'language_error'            => $langError,
            'redirect_url'              => url('project.php?id=' . $projectId),
        ],
    ]);

} catch (Throwable $e) {
    if ($projectId > 0) {
        $cleanError = $e->getMessage();
        $projectService->updateStatus($projectId, 'failed', $cleanError);
        // Clean up partial storage directory
        if ($targetDir && is_dir($targetDir)) {
            $projectService->deleteDirectory(dirname($targetDir));
        }
    }

    json_response([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 400);
}
