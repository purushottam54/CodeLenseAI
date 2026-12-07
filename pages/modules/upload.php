<?php
/**
 * Module 1: Project Upload & Ingestion UI
 *
 * Supports ZIP file drag-and-drop and GitHub repository cloning with branch discovery,
 * real progress tracking, and recent project management.
 */

$projectService = new ProjectService();
$recentProjects = $projectService->getRecentProjects(5);
?>

<div class="space-y-10 max-w-5xl mx-auto" id="upload-module-root">
  <!-- Page Header -->
  <?php component('page-header', [
    'title' => 'New Project',
    'breadcrumbs' => [
      ['label' => 'Home', 'url' => url('/')],
      ['label' => 'Projects', 'url' => url('projects.php')],
      ['label' => 'New Project'],
    ],
  ]); ?>

  <!-- Main Creation Form Card -->
  <div class="neu-card space-y-8" id="creation-card">
    <!-- Form intro -->
    <div class="flex items-center gap-4">
      <?php component('icon-well', ['icon' => '📦', 'size' => 'lg']); ?>
      <div>
        <h2 class="text-xl font-display font-bold text-neu-fg">Ingest Codebase</h2>
        <p class="text-sm text-neu-muted mt-1">Upload a ZIP archive or clone a public GitHub repository for AI static analysis.</p>
      </div>
    </div>

    <!-- Project Name Input -->
    <div class="space-y-2">
      <label for="project-name-input" class="block font-display text-sm font-semibold text-neu-fg">
        Project Name <span class="text-neu-danger">*</span>
      </label>
      <input
        type="text"
        id="project-name-input"
        name="project_name"
        class="neu-input"
        placeholder="e.g. Acme Backend Core (3-60 chars)"
        minlength="3"
        maxlength="60"
        required
        autocomplete="off"
      >
      <div class="flex justify-between text-xs text-neu-muted px-1">
        <span>A clear, descriptive name for your codebase repository.</span>
        <span id="name-char-counter">0 / 60</span>
      </div>
    </div>

    <!-- Segmented Mode Toggle (Inset Track with Extruded Active Pill) -->
    <div class="space-y-2">
      <label class="block font-display text-sm font-semibold text-neu-fg">
        Source Method
      </label>
      <div class="neu-tabs p-1 inline-flex w-full sm:w-auto" role="tablist" aria-label="Ingestion Source Mode">
        <button
          type="button"
          id="toggle-mode-zip"
          role="tab"
          aria-selected="true"
          class="neu-tab neu-tab--active active flex-1 sm:flex-initial flex items-center justify-center gap-2 py-2 px-6 text-sm font-bold rounded-neu-button transition-all"
        >
          <span aria-hidden="true">🗜️</span>
          <span>Upload ZIP</span>
        </button>
        <button
          type="button"
          id="toggle-mode-github"
          role="tab"
          aria-selected="false"
          class="neu-tab flex-1 sm:flex-initial flex items-center justify-center gap-2 py-2 px-6 text-sm font-bold rounded-neu-button transition-all"
        >
          <span aria-hidden="true">🐙</span>
          <span>GitHub Repository</span>
        </button>
      </div>
    </div>

    <!-- ── Mode 1: ZIP File Upload Panel ───────────────────────── -->
    <div id="panel-zip" class="space-y-4" role="tabpanel" aria-labelledby="toggle-mode-zip">
      <!-- File Dropzone -->
      <div
        id="zip-dropzone"
        class="neu-dropzone p-8 sm:p-12 text-center cursor-pointer transition-all"
        role="button"
        tabindex="0"
        aria-label="Upload ZIP archive file dropzone"
      >
        <div class="neu-icon-well neu-icon-well--lg mb-2" aria-hidden="true">📁</div>
        <div class="font-display font-bold text-base text-neu-fg">
          Drag & drop your codebase <code class="text-neu-accent">.zip</code> archive here
        </div>
        <div class="text-sm text-neu-muted mt-1">
          or click anywhere to browse from your computer
        </div>
        <div class="text-xs text-neu-placeholder mt-2">
          Maximum file size: <?= MAX_ZIP_SIZE_MB ?> MB • Only .zip format accepted
        </div>
        <input
          type="file"
          id="zip-file-input"
          accept=".zip,application/zip"
          class="sr-only"
          tabindex="-1"
          aria-hidden="true"
        >
      </div>

      <!-- File Details Card (Shown when file is selected) -->
      <div id="zip-file-details" class="neu-card p-4 flex items-center justify-between gap-4 hidden">
        <div class="flex items-center gap-3 overflow-hidden">
          <div class="neu-icon-well neu-icon-well--sm flex-shrink-0" aria-hidden="true">🗜️</div>
          <div class="truncate">
            <span id="selected-file-name" class="font-display font-semibold text-sm text-neu-fg block truncate">archive.zip</span>
            <span id="selected-file-size" class="text-xs text-neu-muted block">0.0 MB</span>
          </div>
        </div>
        <button
          type="button"
          id="btn-remove-zip"
          class="neu-btn neu-btn--secondary neu-btn--icon flex-shrink-0"
          aria-label="Remove selected file"
          title="Remove file"
        >
          ✕
        </button>
      </div>
    </div>

    <!-- ── Mode 2: GitHub Repository Panel ─────────────────────── -->
    <div id="panel-github" class="space-y-5 hidden" role="tabpanel" aria-labelledby="toggle-mode-github">
      <!-- GitHub URL input + Fetch Branches button -->
      <div class="space-y-2">
        <label for="github-url-input" class="block font-display text-sm font-semibold text-neu-fg">
          GitHub Repository URL <span class="text-neu-danger">*</span>
        </label>
        <div class="flex flex-col sm:flex-row gap-3">
          <div class="flex-1">
            <input
              type="url"
              id="github-url-input"
              class="neu-input"
              placeholder="https://github.com/owner/repository"
              autocomplete="off"
            >
          </div>
          <button
            type="button"
            id="btn-fetch-branches"
            class="neu-btn neu-btn--secondary whitespace-nowrap flex items-center justify-center gap-2"
          >
            <span id="fetch-branches-icon">🌿</span>
            <span>Fetch Branches</span>
          </button>
        </div>
        <p class="text-xs text-neu-muted px-1">
          Must be a publicly accessible GitHub repository (e.g., https://github.com/expressjs/express).
        </p>
      </div>

      <!-- Branch Selection (Populated after fetching) -->
      <div id="branch-selection-wrapper" class="space-y-2 hidden">
        <label for="github-branch-select" class="block font-display text-sm font-semibold text-neu-fg">
          Select Branch
        </label>
        <div class="relative">
          <select id="github-branch-select" class="neu-input neu-select">
            <option value="" disabled selected>Select a branch...</option>
          </select>
        </div>
        <p class="text-xs text-neu-muted px-1">
          The shallow clone will pull only the latest commit from this branch.
        </p>
      </div>
    </div>

    <!-- ── Stepper / Progress Area (Active during upload/import) ── -->
    <div id="progress-container" class="neu-card p-6 space-y-4 hidden" aria-live="polite">
      <div class="flex items-center justify-between text-sm">
        <span id="progress-status-title" class="font-display font-bold text-neu-fg">Preparing ingestion...</span>
        <span id="progress-percent" class="font-mono text-xs font-semibold text-neu-accent">0%</span>
      </div>

      <!-- Inset Progress Bar -->
      <div class="neu-progress" role="progressbar" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100" id="import-progress-bar">
        <div id="import-progress-inner" class="neu-progress__bar" style="width: 0%;"></div>
      </div>

      <!-- Stepper Badges (5 Stages: Ingest -> Extract -> Scan -> Languages -> Done) -->
      <div class="grid grid-cols-2 sm:grid-cols-5 gap-2 pt-2">
        <div id="step-1" class="text-center p-2 rounded-neu-inner bg-neu-bg opacity-40 transition-opacity">
          <span class="text-xs font-bold block text-neu-fg">1. Ingesting</span>
          <span class="text-[10px] text-neu-muted">Upload / Clone</span>
        </div>
        <div id="step-2" class="text-center p-2 rounded-neu-inner bg-neu-bg opacity-40 transition-opacity">
          <span class="text-xs font-bold block text-neu-fg">2. Extracting</span>
          <span class="text-[10px] text-neu-muted">Verify & Unpack</span>
        </div>
        <div id="step-3" class="text-center p-2 rounded-neu-inner bg-neu-bg opacity-40 transition-opacity">
          <span class="text-xs font-bold block text-neu-fg">3. Scanning</span>
          <span class="text-[10px] text-neu-muted">File Inventory</span>
        </div>
        <div id="step-4" class="text-center p-2 rounded-neu-inner bg-neu-bg opacity-40 transition-opacity">
          <span class="text-xs font-bold block text-neu-fg">4. Languages</span>
          <span class="text-[10px] text-neu-muted">Detect & Classify</span>
        </div>
        <div id="step-5" class="text-center p-2 rounded-neu-inner bg-neu-bg opacity-40 transition-opacity">
          <span class="text-xs font-bold block text-neu-fg">5. Done</span>
          <span class="text-[10px] text-neu-muted">Workspace Setup</span>
        </div>
      </div>
    </div>

    <!-- ── Inline Error Alert Card ─────────────────────────────── -->
    <div id="error-card" class="neu-card p-4 border-l-4 border-neu-danger hidden" role="alert" aria-live="assertive">
      <div class="flex items-start gap-3">
        <div class="neu-icon-well neu-icon-well--sm text-neu-danger flex-shrink-0" aria-hidden="true">✕</div>
        <div class="flex-1">
          <h3 class="font-display font-bold text-sm text-neu-danger">Ingestion Error</h3>
          <p id="error-message-text" class="text-xs text-neu-muted mt-1">An error occurred during import.</p>
        </div>
        <button type="button" id="btn-try-again" class="neu-btn neu-btn--secondary text-xs px-3 py-1.5 flex-shrink-0">
          Try Again
        </button>
      </div>
    </div>

    <!-- ── Action Submit Button ────────────────────────────────── -->
    <div class="pt-2 flex flex-col sm:flex-row items-center justify-between gap-4 border-t border-black/5">
      <span class="text-xs text-neu-muted order-2 sm:order-1">
        Code will be indexed in safe isolated storage. No files are executed.
      </span>
      <button
        type="button"
        id="btn-create-project"
        class="neu-btn neu-btn--primary w-full sm:w-auto px-8 py-3 order-1 sm:order-2 flex items-center justify-center gap-2"
        disabled
      >
        <span id="btn-spinner" class="hidden">⏳</span>
        <span id="btn-create-label">Create Project</span>
      </button>
    </div>
  </div>

  <!-- ── Recent Projects Section ──────────────────────────────── -->
  <div class="space-y-4 pt-4">
    <div class="flex items-center justify-between">
      <h2 class="text-lg font-display font-bold text-neu-fg">Recent Projects</h2>
      <a href="<?= url('projects.php') ?>" class="text-xs text-neu-accent font-semibold hover:underline">
        View All Projects &rarr;
      </a>
    </div>

    <?php if (empty($recentProjects)): ?>
      <div class="neu-card">
        <?php component('empty-state', [
          'icon'        => '📁',
          'title'       => 'No Projects Created Yet',
          'description' => 'Your recent codebases will appear here once you upload or import a repository.',
        ]); ?>
      </div>
    <?php else: ?>
      <div class="neu-table-wrap">
        <table class="neu-table" aria-label="Recent Projects">
          <thead>
            <tr>
              <th>Project Name</th>
              <th>Source</th>
              <th>Files</th>
              <th>Status</th>
              <th>Created</th>
              <th class="text-right">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($recentProjects as $p): ?>
              <tr id="recent-project-row-<?= (int)$p['id'] ?>">
                <td class="font-display font-bold text-sm text-neu-fg">
                  <a href="<?= url('project.php?id=' . (int)$p['id']) ?>" class="hover:text-neu-accent transition-colors">
                    <?= e($p['name']) ?>
                  </a>
                </td>
                <td>
                  <?php if ($p['source_type'] === 'github'): ?>
                    <span class="neu-badge neu-badge--accent text-[11px]" title="<?= e($p['source_url']) ?>">
                      🐙 GitHub: <?= e($p['branch'] ?? 'main') ?>
                    </span>
                  <?php else: ?>
                    <span class="neu-badge neu-badge--default text-[11px]">
                      🗜️ ZIP Archive
                    </span>
                  <?php endif; ?>
                </td>
                <td class="font-mono text-xs">
                  <?= number_format((int)$p['file_count']) ?>
                </td>
                <td>
                  <?php
                  $variant = match ($p['status']) {
                      'uploaded', 'ready' => 'success',
                      'failed'            => 'danger',
                      'analyzing'         => 'warning',
                      default             => 'default',
                  };
                  component('badge', [
                      'label'   => ucfirst($p['status']),
                      'variant' => $variant,
                      'class'   => 'text-[11px]',
                  ]);
                  ?>
                </td>
                <td class="text-xs text-neu-muted">
                  <?= date('M j, Y', strtotime($p['created_at'])) ?>
                </td>
                <td class="text-right space-x-2">
                  <a
                    href="<?= url('project.php?id=' . (int)$p['id']) ?>"
                    class="neu-btn neu-btn--secondary neu-btn--sm py-1 px-3 text-xs"
                    title="Open Workspace"
                  >
                    Open
                  </a>
                  <button
                    type="button"
                    class="neu-btn neu-btn--secondary neu-btn--icon text-xs py-1 px-2.5 text-neu-danger hover:text-neu-danger btn-delete-project"
                    data-project-id="<?= (int)$p['id'] ?>"
                    data-project-name="<?= e($p['name']) ?>"
                    aria-label="Delete <?= e($p['name']) ?>"
                    title="Delete Project"
                  >
                    🗑️
                  </button>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- Delete Confirmation Modal -->
<?php
ob_start();
?>
  <p class="text-sm text-neu-muted leading-relaxed">
    Are you sure you want to delete <strong id="delete-modal-project-name" class="text-neu-fg">this project</strong>?
    This will permanently remove all file inventory records and source code from disk. This action cannot be undone.
  </p>
<?php
$deleteContent = ob_get_clean();

ob_start();
?>
  <button type="button" class="neu-btn neu-btn--secondary text-xs" data-modal-close>Cancel</button>
  <button type="button" id="btn-confirm-delete" class="neu-btn neu-btn--primary bg-neu-danger text-white text-xs">
    Delete Project
  </button>
<?php
$deleteFooter = ob_get_clean();

component('modal', [
  'id'      => 'delete-project-modal',
  'title'   => 'Confirm Project Deletion',
  'content' => $deleteContent,
  'footer'  => $deleteFooter,
]);
?>
