<?php
/**
 * Module: Code Explorer (AST Extraction & Source Browser)
 *
 * Three-pane layout:
 * - Left: Virtual hierarchical file tree with language badges and symbol counts
 * - Middle: Symbol list with kind filtering and qualified names
 * - Right: Syntax-highlighted code viewer with imports and line-range highlighting
 */

$projectId = isset($_GET['id']) ? (int)$_GET['id'] : 1;
$projectService = new ProjectService();
$parserService = new ParserService();

$project = $projectService->getProject($projectId);
if (!$project) {
    component('empty-state', [
        'icon'        => '📂',
        'title'       => 'Project Not Found',
        'description' => "Could not locate project #{$projectId}.",
    ]);
    return;
}

$parseStatus = $project['parse_status'] ?? 'not_started';
$parsedFiles = (int)($project['parsed_files'] ?? 0);
$symbolCount = (int)($project['symbol_count'] ?? 0);

// Get summary metrics
$db = Database::connect();
$classesCount = 0;
$functionsCount = 0;
$importsCount = 0;
$failedFilesCount = 0;
$skippedFilesCount = 0;

if ($parseStatus === 'done' || $symbolCount > 0) {
    try {
        $stmtCls = $db->prepare("SELECT COUNT(*) FROM code_symbols WHERE project_id = ? AND kind IN ('class', 'interface', 'trait', 'enum')");
        $stmtCls->execute([$projectId]);
        $classesCount = (int)$stmtCls->fetchColumn();

        $stmtFn = $db->prepare("SELECT COUNT(*) FROM code_symbols WHERE project_id = ? AND kind IN ('function', 'method', 'constructor')");
        $stmtFn->execute([$projectId]);
        $functionsCount = (int)$stmtFn->fetchColumn();

        $stmtImp = $db->prepare("SELECT COUNT(*) FROM code_imports WHERE project_id = ?");
        $stmtImp->execute([$projectId]);
        $importsCount = (int)$stmtImp->fetchColumn();

        $stmtFail = $db->prepare("SELECT COUNT(*) FROM project_files WHERE project_id = ? AND parse_status = 'failed'");
        $stmtFail->execute([$projectId]);
        $failedFilesCount = (int)$stmtFail->fetchColumn();

        $stmtSkip = $db->prepare("SELECT COUNT(*) FROM project_files WHERE project_id = ? AND parse_status = 'skipped'");
        $stmtSkip->execute([$projectId]);
        $skippedFilesCount = (int)$stmtSkip->fetchColumn();
    } catch (Throwable) {}
}
?>

<div class="space-y-6" id="explorer-module-root" data-project-id="<?= $projectId ?>" data-parse-status="<?= e($parseStatus) ?>">
  <!-- Accessibility Live Region -->
  <div id="explorer-live-region" class="sr-only" aria-live="polite" aria-atomic="true"></div>

  <!-- Top Action & Statistics Bar -->
  <div class="neu-card space-y-4">
    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
      <div class="flex items-center gap-4">
        <div class="neu-icon-well neu-icon-well--lg flex-shrink-0" aria-hidden="true">🌳</div>
        <div>
          <div class="flex items-center gap-2 flex-wrap">
            <h2 class="text-xl font-display font-extrabold text-neu-fg">Code Explorer & AST Structure</h2>
            <span id="explorer-status-badge" class="neu-badge <?= ($parseStatus === 'done') ? 'neu-badge--success' : (($parseStatus === 'running') ? 'neu-badge--warning' : 'neu-badge--default') ?> text-xs">
              <?= ($parseStatus === 'done') ? 'Parsed' : (($parseStatus === 'running') ? 'Parsing...' : 'Not Parsed') ?>
            </span>
          </div>
          <p class="text-xs text-neu-muted mt-0.5">Deep syntactic analysis of classes, functions, calls, and imports across codebases.</p>
        </div>
      </div>

      <div class="flex items-center gap-3">
        <button id="btn-start-parse"
                type="button"
                class="neu-btn neu-btn--primary flex items-center gap-2 text-xs focus:ring-2 focus:ring-neu-accent"
                <?= ($parseStatus === 'running') ? 'disabled' : '' ?>>
          <span id="parse-btn-spinner" class="<?= ($parseStatus === 'running') ? '' : 'hidden' ?> inline-block animate-spin" aria-hidden="true">🔄</span>
          <span id="parse-btn-icon" class="<?= ($parseStatus === 'running') ? 'hidden' : '' ?>" aria-hidden="true">⚡</span>
          <span id="parse-btn-label"><?= ($parseStatus === 'done') ? 'Re-run Parsing' : (($parseStatus === 'running') ? 'Parsing...' : 'Parse Codebase') ?></span>
        </button>
      </div>
    </div>

    <!-- Active Parsing Progress Bar (Shown while running) -->
    <div id="parse-progress-container" class="<?= ($parseStatus === 'running') ? '' : 'hidden' ?> space-y-2 pt-2 border-t border-black/5">
      <div class="flex items-center justify-between text-xs">
        <span id="parse-progress-file" class="font-mono text-neu-fg truncate max-w-md">Initializing parser...</span>
        <span id="parse-progress-percent" class="font-bold text-neu-accent">0%</span>
      </div>
      <div class="neu-progress w-full h-3">
        <div id="parse-progress-bar" class="neu-progress__bar" style="width: 0%;"></div>
      </div>
    </div>

    <!-- Metrics Stat Tiles (Shown after parsing) -->
    <div id="explorer-stats-grid" class="<?= ($parseStatus === 'done' || $symbolCount > 0) ? '' : 'hidden' ?> grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 pt-2 border-t border-black/5">
      <div class="neu-card-sm p-3 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Parsed Files</div>
        <div id="stat-parsed-files" class="text-lg font-display font-extrabold text-neu-fg"><?= number_format($parsedFiles) ?></div>
      </div>
      <div class="neu-card-sm p-3 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Symbols</div>
        <div id="stat-total-symbols" class="text-lg font-display font-extrabold text-neu-accent"><?= number_format($symbolCount) ?></div>
      </div>
      <div class="neu-card-sm p-3 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Classes & Types</div>
        <div id="stat-classes" class="text-lg font-display font-extrabold text-neu-fg"><?= number_format($classesCount) ?></div>
      </div>
      <div class="neu-card-sm p-3 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Functions & Methods</div>
        <div id="stat-functions" class="text-lg font-display font-extrabold text-neu-fg"><?= number_format($functionsCount) ?></div>
      </div>
      <div class="neu-card-sm p-3 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Import Statements</div>
        <div id="stat-imports" class="text-lg font-display font-extrabold text-neu-fg"><?= number_format($importsCount) ?></div>
      </div>
      <div class="neu-card-sm p-3 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Failed / Skipped</div>
        <div id="stat-failed-skipped" class="text-lg font-display font-extrabold <?= $failedFilesCount > 0 ? 'text-neu-danger' : 'text-neu-muted' ?>">
          <?= number_format($failedFilesCount) ?> / <?= number_format($skippedFilesCount) ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Mobile View Switcher (Files | Symbols | Code) -->
  <div class="lg:hidden flex items-center justify-between neu-card p-2" role="tablist" aria-label="Explorer Pane Tabs">
    <button class="mobile-pane-tab neu-tab neu-tab--active active flex-1 py-1.5 text-xs font-bold" data-pane="tree">Files</button>
    <button class="mobile-pane-tab neu-tab flex-1 py-1.5 text-xs font-bold" data-pane="symbols">Symbols</button>
    <button class="mobile-pane-tab neu-tab flex-1 py-1.5 text-xs font-bold" data-pane="code">Source</button>
  </div>

  <!-- Three-Pane Desktop Layout -->
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">

    <!-- ── PANE 1: File Tree (Left, 3 Cols) ────────────────────────── -->
    <div id="pane-tree" class="mobile-pane lg:col-span-3 space-y-4">
      <div class="neu-card p-4 space-y-3">
        <div class="flex items-center justify-between">
          <h3 class="font-display font-bold text-sm text-neu-fg flex items-center gap-1.5">
            <span>📁</span>
            <span>File Hierarchy</span>
          </h3>
          <span id="tree-files-count" class="text-[11px] font-mono font-semibold text-neu-muted">Loading...</span>
        </div>

        <!-- Filter Input -->
        <div class="relative">
          <input type="text"
                 id="tree-search-input"
                 placeholder="Search files..."
                 class="neu-input w-full text-xs py-2 px-3 pr-8 focus:ring-2 focus:ring-neu-accent"
                 aria-label="Filter files">
          <span class="absolute right-2.5 top-2.5 text-xs text-neu-muted pointer-events-none" aria-hidden="true">🔍</span>
        </div>

        <!-- Tree View Container -->
        <div id="file-tree-container"
             class="neu-icon-well neu-icon-well--sm p-2 overflow-y-auto max-h-[640px] rounded-neu-inner scrollbar-thin text-xs font-mono space-y-1"
             role="tree"
             aria-label="Codebase Directory Tree">
          <div class="text-center py-6 text-neu-muted text-xs">Loading file hierarchy...</div>
        </div>
      </div>
    </div>

    <!-- ── PANE 2: Symbol List (Middle, 4 Cols) ─────────────────────── -->
    <div id="pane-symbols" class="mobile-pane lg:col-span-4 hidden lg:block space-y-4">
      <div class="neu-card p-4 space-y-3">
        <div class="flex items-center justify-between">
          <div>
            <h3 class="font-display font-bold text-sm text-neu-fg flex items-center gap-1.5">
              <span>🧩</span>
              <span>AST Symbols</span>
            </h3>
            <p id="symbols-target-file" class="text-[11px] font-mono text-neu-muted truncate max-w-[220px]">All project symbols</p>
          </div>
          <span id="symbols-count-badge" class="neu-badge neu-badge--accent text-[11px]">0</span>
        </div>

        <!-- Filter Chips (All, Class, Function, Method, Property, Constant) -->
        <div class="flex items-center gap-1.5 overflow-x-auto pb-1 scrollbar-thin text-[11px]">
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--accent cursor-pointer" data-kind="">All</button>
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--default cursor-pointer" data-kind="class">Classes</button>
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--default cursor-pointer" data-kind="function">Functions</button>
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--default cursor-pointer" data-kind="method">Methods</button>
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--default cursor-pointer" data-kind="property">Props</button>
        </div>

        <!-- Symbol Search -->
        <div class="relative">
          <input type="text"
                 id="symbol-search-input"
                 placeholder="Search symbols..."
                 class="neu-input w-full text-xs py-2 px-3 pr-8 focus:ring-2 focus:ring-neu-accent"
                 aria-label="Filter symbols">
          <span class="absolute right-2.5 top-2.5 text-xs text-neu-muted pointer-events-none" aria-hidden="true">🔍</span>
        </div>

        <!-- Symbols List Container -->
        <div id="symbol-list-container"
             class="space-y-2 overflow-y-auto max-h-[600px] pr-1 scrollbar-thin text-xs"
             role="list"
             aria-label="Extracted Symbols List">
          <div class="text-center py-8 text-neu-muted">Select a file to inspect its symbols or search across the project.</div>
        </div>
      </div>
    </div>

    <!-- ── PANE 3: Source Code Viewer (Right, 5 Cols) ────────────────── -->
    <div id="pane-code" class="mobile-pane lg:col-span-5 hidden lg:block space-y-4">
      <div class="neu-card p-4 space-y-3">
        <!-- File Header -->
        <div class="flex items-center justify-between gap-2 border-b border-black/5 pb-3">
          <div class="flex items-center gap-2 min-w-0">
            <span id="viewer-file-icon" class="text-lg flex-shrink-0">📄</span>
            <div class="min-w-0">
              <h4 id="viewer-file-path" class="font-mono font-bold text-xs text-neu-fg truncate">No file selected</h4>
              <p id="viewer-file-meta" class="text-[10px] text-neu-muted font-mono">Select a file from the tree to view source</p>
            </div>
          </div>
          <div class="flex items-center gap-2 flex-shrink-0">
            <span id="viewer-lang-badge" class="neu-badge neu-badge--default text-[10px]">Plain</span>
          </div>
        </div>

        <!-- Error Alert (If file parse failed or had syntax error) -->
        <div id="viewer-error-alert" class="hidden neu-card-sm p-2.5 border-l-4 border-neu-warning bg-amber-500/10 text-xs text-neu-fg">
          <span id="viewer-error-text">File had syntax warnings during parsing.</span>
        </div>

        <!-- Imports Collapsible Section -->
        <details id="viewer-imports-accordion" class="hidden neu-card-sm p-3 group cursor-pointer text-xs">
          <summary class="font-display font-bold text-neu-fg flex items-center justify-between list-none select-none">
            <div class="flex items-center gap-1.5">
              <span>📦</span>
              <span>Imports & Dependencies</span>
              <span id="viewer-imports-count" class="neu-badge neu-badge--default text-[10px]">0</span>
            </div>
            <span class="text-neu-muted text-[10px] transition-transform group-open:rotate-180">▼</span>
          </summary>
          <div id="viewer-imports-list" class="mt-2.5 pt-2 border-t border-black/5 font-mono text-[11px] space-y-1.5 max-h-36 overflow-y-auto scrollbar-thin"></div>
        </details>

        <!-- Code Viewer Body -->
        <div class="relative neu-icon-well neu-icon-well--sm p-0 rounded-neu-inner overflow-hidden">
          <div id="code-viewer-empty" class="text-center py-16 text-neu-muted text-xs">
            Select a source file to display its syntax-highlighted code.
          </div>

          <div id="code-viewer-wrapper" class="hidden relative max-h-[560px] overflow-auto scrollbar-thin">
            <div class="flex font-mono text-xs leading-relaxed">
              <!-- Line Numbers Gutter -->
              <div id="code-line-numbers" class="select-none py-3 px-2 text-right text-neu-muted/50 bg-black/5 font-mono text-[11px] border-r border-black/5 min-w-[40px]"></div>
              <!-- Code Content Container -->
              <pre class="m-0 p-3 flex-1 overflow-x-auto bg-transparent"><code id="code-content" class="hljs font-mono text-xs" tabindex="0"></code></pre>
            </div>
          </div>
        </div>
      </div>
    </div>

  </div>
</div>
