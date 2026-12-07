<?php
/**
 * Module: Code Explorer (AST Extraction & Source Browser)
 *
 * Responsive three-pane workbench:
 * - Desktop (>=1280px): Resizable File Tree | AST Symbols | Source Viewer
 * - Tablet (768-1279px): File Tree + Source Viewer, Symbols as collapsible drawer
 * - Mobile (<768px): Single active pane with sticky bottom segmented bar
 */

$projectId = isset($_GET['id']) ? (int)$_GET['id'] : 1;
$projectService = new ProjectService();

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

$db = Database::connect();
$classesCount = 0;
$functionsCount = 0;
$importsCount = 0;
$failedFilesCount = 0;
$skippedFilesCount = 0;
$totalLines = 0;

try {
    $stmtLines = $db->prepare("SELECT COALESCE(SUM(`lines`), 0) FROM project_files WHERE project_id = ?");
    $stmtLines->execute([$projectId]);
    $totalLines = (int)$stmtLines->fetchColumn();
} catch (Throwable) {}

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

<div class="explorer-root" id="explorer-module-root" data-project-id="<?= $projectId ?>" data-parse-status="<?= e($parseStatus) ?>">
  <!-- Accessibility Live Region -->
  <div id="explorer-live-region" class="sr-only" aria-live="polite" aria-atomic="true"></div>

  <!-- Top Action, Progress, Stats & Insights Bar -->
  <div class="neu-card p-4 space-y-3 min-w-0 overflow-hidden">
    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 min-w-0">
      <div class="flex items-center gap-3 min-w-0 w-full sm:w-auto">
        <div class="neu-icon-well neu-icon-well--sm flex-shrink-0" aria-hidden="true">🌳</div>
        <div class="min-w-0 flex-1">
          <div class="flex items-center gap-2 flex-wrap">
            <h2 class="text-base sm:text-lg font-display font-extrabold text-neu-fg">Code Explorer</h2>
            <span id="explorer-status-badge" class="neu-badge <?= ($parseStatus === 'done') ? 'neu-badge--success' : (($parseStatus === 'running') ? 'neu-badge--warning' : (($parseStatus === 'failed') ? 'neu-badge--danger' : 'neu-badge--default')) ?> text-[11px]">
              <?= ($parseStatus === 'done') ? 'Parsed' : (($parseStatus === 'running') ? 'Parsing...' : (($parseStatus === 'failed') ? 'Failed' : 'Not Parsed')) ?>
            </span>
          </div>
          <p class="text-xs text-neu-muted truncate">Browse files, inspect syntax-highlighted source, and extract AST symbols.</p>
        </div>
      </div>

      <div class="flex items-center gap-2 flex-wrap w-full sm:w-auto justify-end">
        <button id="btn-quick-open-files" type="button" class="neu-btn neu-btn--secondary text-xs py-2 px-3 min-h-[36px]" title="Quick Open File (Ctrl+P)">
          <span>⌘</span>
          <span class="hidden md:inline">Quick Open</span>
          <kbd class="text-[10px] opacity-70 font-mono">Ctrl+P</kbd>
        </button>

        <button id="btn-quick-open-symbols" type="button" class="neu-btn neu-btn--secondary text-xs py-2 px-3 min-h-[36px]" title="Go to Symbol (Ctrl+Shift+O)">
          <span>🧩</span>
          <span class="hidden md:inline">Symbols</span>
          <kbd class="text-[10px] opacity-70 font-mono">Ctrl+⇧+O</kbd>
        </button>

        <!-- Tablet Symbols Drawer Toggle (768px - 1279px) -->
        <button id="btn-toggle-symbols-drawer" type="button" class="hidden md:inline-flex xl:hidden neu-btn neu-btn--secondary text-xs py-2 px-3 min-h-[36px]" aria-expanded="false" aria-controls="pane-symbols">
          <span>🧩</span>
          <span>Symbols Drawer</span>
        </button>

        <button id="btn-start-parse"
                type="button"
                class="neu-btn neu-btn--primary flex items-center gap-2 text-xs py-2 px-4 min-h-[36px] focus:ring-2 focus:ring-neu-accent"
                <?= ($parseStatus === 'running') ? 'disabled' : '' ?>>
          <span id="parse-btn-spinner" class="<?= ($parseStatus === 'running') ? '' : 'hidden' ?> inline-block animate-spin" aria-hidden="true">🔄</span>
          <span id="parse-btn-icon" class="<?= ($parseStatus === 'running') ? 'hidden' : '' ?>" aria-hidden="true">⚡</span>
          <span id="parse-btn-label"><?= ($parseStatus === 'done') ? 'Re-run Parsing' : (($parseStatus === 'running') ? 'Parsing...' : 'Parse Codebase') ?></span>
        </button>
      </div>
    </div>

    <!-- Active Parsing Progress Bar -->
    <div id="parse-progress-container" class="<?= ($parseStatus === 'running') ? '' : 'hidden' ?> space-y-1.5 pt-2 border-t border-black/5">
      <div class="flex items-center justify-between text-xs gap-2">
        <span id="parse-progress-file" class="font-mono text-neu-fg truncate min-w-0">Initializing parser...</span>
        <span id="parse-progress-percent" class="font-bold text-neu-accent flex-shrink-0">0%</span>
      </div>
      <div class="neu-progress w-full h-3">
        <div id="parse-progress-bar" class="neu-progress__bar" style="width: 0%;"></div>
      </div>
    </div>

    <!-- Parse Error Card (Shown if start or job fails) -->
    <div id="parse-error-card" class="hidden neu-card-sm p-3 border-l-4 border-neu-danger bg-red-500/10 flex items-center justify-between gap-3">
      <div class="min-w-0 text-xs">
        <div class="font-display font-bold text-neu-danger">Parsing Error</div>
        <div id="parse-error-card-msg" class="text-neu-fg break-words"></div>
      </div>
      <button id="btn-retry-parse" type="button" class="neu-btn neu-btn--secondary text-xs py-1.5 px-3 min-h-[32px] flex-shrink-0">Retry</button>
    </div>

    <!-- Metrics Stat Tiles (Shown after parsing) -->
    <div id="explorer-stats-grid" class="<?= ($parseStatus === 'done' || $symbolCount > 0) ? '' : 'hidden' ?> grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-2.5 pt-2 border-t border-black/5">
      <div class="neu-card-sm p-2.5 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Parsed</div>
        <div id="stat-parsed-files" class="text-base font-display font-extrabold text-neu-success"><?= number_format($parsedFiles) ?></div>
      </div>
      <div class="neu-card-sm p-2.5 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Failed</div>
        <div id="stat-failed-files" class="text-base font-display font-extrabold <?= $failedFilesCount > 0 ? 'text-neu-danger' : 'text-neu-fg' ?>"><?= number_format($failedFilesCount) ?></div>
      </div>
      <div class="neu-card-sm p-2.5 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Skipped</div>
        <div id="stat-skipped-files" class="text-base font-display font-extrabold text-neu-muted"><?= number_format($skippedFilesCount) ?></div>
      </div>
      <div class="neu-card-sm p-2.5 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Classes</div>
        <div id="stat-classes" class="text-base font-display font-extrabold text-neu-fg"><?= number_format($classesCount) ?></div>
      </div>
      <div class="neu-card-sm p-2.5 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Functions</div>
        <div id="stat-functions" class="text-base font-display font-extrabold text-neu-fg"><?= number_format($functionsCount) ?></div>
      </div>
      <div class="neu-card-sm p-2.5 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Imports</div>
        <div id="stat-imports" class="text-base font-display font-extrabold text-neu-fg"><?= number_format($importsCount) ?></div>
      </div>
      <div class="neu-card-sm p-2.5 text-center col-span-2 sm:col-span-1">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Total Lines</div>
        <div id="stat-total-lines" class="text-base font-display font-extrabold text-neu-accent"><?= number_format($totalLines) ?></div>
      </div>
    </div>

    <!-- Collapsible Insights Strip -->
    <details id="explorer-insights-strip" class="pt-2 border-t border-black/5 group">
      <summary class="text-xs font-display font-bold text-neu-fg flex items-center justify-between cursor-pointer select-none list-none py-1">
        <span class="flex items-center gap-2">
          <span>📊</span>
          <span>Codebase Insights</span>
          <span id="insights-summary-badge" class="neu-badge neu-badge--default text-[10px]">Loading...</span>
        </span>
        <span class="text-[10px] text-neu-muted transition-transform group-open:rotate-180">▼</span>
      </summary>
      <div id="insights-grid" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3 pt-2.5 text-xs">
        <div class="explorer-inset-box p-2.5 space-y-1.5">
          <div class="font-display font-bold text-[11px] text-neu-fg">📏 Largest Files</div>
          <div id="insight-largest-files" class="space-y-1 text-[11px]"></div>
        </div>
        <div class="explorer-inset-box p-2.5 space-y-1.5">
          <div class="font-display font-bold text-[11px] text-neu-fg">🧩 Most Symbols</div>
          <div id="insight-most-symbols" class="space-y-1 text-[11px]"></div>
        </div>
        <div class="explorer-inset-box p-2.5 space-y-1.5">
          <div class="font-display font-bold text-[11px] text-neu-danger">⚠️ Syntax Errors</div>
          <div id="insight-syntax-errors" class="space-y-1 text-[11px]"></div>
        </div>
        <div class="explorer-inset-box p-2.5 space-y-1.5">
          <div class="font-display font-bold text-[11px] text-neu-muted">📄 No Symbols (Parsed)</div>
          <div id="insight-no-symbols" class="space-y-1 text-[11px]"></div>
        </div>
      </div>
    </details>
  </div>

  <!-- Three-Pane Resizable Workbench -->
  <div id="explorer-workbench" class="explorer-workbench">

    <!-- ── PANE 1: File Tree ──────────────────────────────────────── -->
    <section id="pane-tree" class="explorer-pane explorer-pane--tree" aria-label="File Hierarchy">
      <div class="explorer-pane-card space-y-2.5">
        <div class="flex items-center justify-between gap-2 flex-shrink-0">
          <h3 class="font-display font-bold text-sm text-neu-fg flex items-center gap-1.5 min-w-0 truncate">
            <span aria-hidden="true">📁</span>
            <span class="truncate">File Hierarchy</span>
          </h3>
          <div class="flex items-center gap-1 flex-shrink-0">
            <span id="tree-files-count" class="text-[11px] font-mono font-semibold text-neu-muted mr-1">0</span>
            <button id="btn-expand-all" type="button" class="neu-btn neu-btn--secondary text-[10px] py-1 px-2 min-h-[26px] rounded-lg" title="Expand all folders">⊞</button>
            <button id="btn-collapse-all" type="button" class="neu-btn neu-btn--secondary text-[10px] py-1 px-2 min-h-[26px] rounded-lg" title="Collapse all folders">⊟</button>
          </div>
        </div>

        <!-- Search Input -->
        <div class="relative flex-shrink-0">
          <input type="text"
                 id="tree-search-input"
                 placeholder="Search name or path..."
                 class="neu-input w-full text-xs py-1.5 px-3 pr-14 focus:ring-2 focus:ring-neu-accent"
                 aria-label="Search files by name or path">
          <button id="btn-clear-tree-search" type="button" class="hidden absolute right-7 top-1/2 -translate-y-1/2 text-[11px] text-neu-muted hover:text-neu-fg px-1" title="Clear search" aria-label="Clear file search">✕</button>
          <span class="absolute right-2.5 top-1/2 -translate-y-1/2 text-xs text-neu-muted pointer-events-none" aria-hidden="true">🔍</span>
        </div>

        <!-- Filters Row -->
        <div class="space-y-1.5 flex-shrink-0">
          <div class="flex items-center gap-1.5 flex-wrap">
            <select id="tree-filter-status" class="neu-input text-[11px] py-1 px-2 flex-1 min-w-[90px]" aria-label="Filter by parse status">
              <option value="">Status: All</option>
              <option value="parsed">Parsed</option>
              <option value="pending">Pending</option>
              <option value="failed">Failed</option>
              <option value="skipped">Skipped</option>
            </select>
            <select id="tree-filter-category" class="neu-input text-[11px] py-1 px-2 flex-1 min-w-[90px]" aria-label="Filter by category">
              <option value="">Category: All</option>
              <option value="source">Source</option>
              <option value="test">Test</option>
              <option value="config">Config</option>
              <option value="docs">Docs</option>
              <option value="other">Other</option>
            </select>
          </div>

          <div class="flex items-center justify-between gap-2 text-[11px]">
            <label class="inline-flex items-center gap-1.5 cursor-pointer select-none text-neu-fg">
              <input type="checkbox" id="tree-filter-errors" class="accent-[#6C63FF] rounded">
              <span>Has syntax errors</span>
            </label>
            <button id="btn-clear-tree-filters" type="button" class="hidden text-[11px] font-semibold text-neu-accent hover:underline">Clear filters</button>
          </div>

          <!-- Language Chips -->
          <div id="tree-lang-chips" class="flex items-center gap-1 overflow-x-auto pb-1 scrollbar-thin text-[10px]" role="group" aria-label="Filter by language"></div>
        </div>

        <!-- Tree Viewport (Virtual Scroller + States) -->
        <div class="explorer-inset-box flex-1 min-h-0 flex flex-col overflow-hidden p-1.5">
          <!-- Loading Skeleton -->
          <div id="tree-loading-skeleton" class="space-y-2 p-2">
            <div class="explorer-skeleton h-5 w-3/4"></div>
            <div class="explorer-skeleton h-5 w-5/6 ml-3"></div>
            <div class="explorer-skeleton h-5 w-2/3 ml-3"></div>
            <div class="explorer-skeleton h-5 w-4/5"></div>
            <div class="explorer-skeleton h-5 w-3/5 ml-3"></div>
            <div class="explorer-skeleton h-5 w-3/4"></div>
          </div>

          <!-- Error State -->
          <div id="tree-error-state" class="hidden flex-1 flex flex-col items-center justify-center text-center p-4 gap-2">
            <span class="text-2xl" aria-hidden="true">⚠️</span>
            <p id="tree-error-msg" class="text-xs text-neu-danger font-medium">Failed to load file tree.</p>
            <button id="btn-retry-tree" type="button" class="neu-btn neu-btn--secondary text-xs py-1.5 px-3 min-h-[32px]">Retry</button>
          </div>

          <!-- Empty State -->
          <div id="tree-empty-state" class="hidden flex-1 flex flex-col items-center justify-center text-center p-4 gap-2">
            <span class="text-2xl" aria-hidden="true">🔍</span>
            <p class="text-xs text-neu-muted">No files match the current filters.</p>
            <button id="btn-empty-clear-filters" type="button" class="neu-btn neu-btn--secondary text-xs py-1.5 px-3 min-h-[32px]">Clear Filters</button>
          </div>

          <!-- Virtualized Tree Container -->
          <div id="file-tree-container"
               class="hidden explorer-tree-viewport scrollbar-thin font-mono"
               role="tree"
               tabindex="0"
               aria-label="Codebase Directory Tree">
            <div id="file-tree-spacer" style="position: relative; width: 100%; height: 0;"></div>
          </div>
        </div>
      </div>
    </section>

    <!-- Drag Resizer 1 -->
    <div id="resizer-tree" class="explorer-resizer" role="separator" aria-orientation="vertical" aria-label="Resize file tree pane" title="Drag to resize, double-click to reset"></div>

    <!-- ── PANE 2: AST Symbols ────────────────────────────────────── -->
    <section id="pane-symbols" class="explorer-pane explorer-pane--symbols is-mobile-hidden" aria-label="AST Symbols">
      <div class="explorer-pane-card space-y-2.5">
        <div class="flex items-center justify-between gap-2 flex-shrink-0">
          <div class="min-w-0">
            <h3 class="font-display font-bold text-sm text-neu-fg flex items-center gap-1.5">
              <span aria-hidden="true">🧩</span>
              <span>AST Symbols</span>
            </h3>
            <p id="symbols-target-file" class="text-[11px] font-mono text-neu-muted truncate">Select a file</p>
          </div>
          <div class="flex items-center gap-1.5 flex-shrink-0">
            <span id="symbols-count-badge" class="neu-badge neu-badge--accent text-[11px]">0</span>
            <button id="btn-close-symbols-drawer" type="button" class="hidden md:inline-flex xl:hidden neu-btn neu-btn--secondary text-xs py-1 px-2 min-h-[28px]" aria-label="Close symbols drawer">✕</button>
          </div>
        </div>

        <!-- Scope Toggle (This file / Whole project) -->
        <div class="flex items-center gap-1 p-1 explorer-inset-box flex-shrink-0" role="group" aria-label="Symbol scope">
          <button type="button" id="btn-scope-file" class="neu-tab neu-tab--active active flex-1 justify-center py-1 text-[11px] min-h-[28px]" data-scope="file">This file</button>
          <button type="button" id="btn-scope-project" class="neu-tab flex-1 justify-center py-1 text-[11px] min-h-[28px]" data-scope="project">Whole project</button>
        </div>

        <!-- Kind Filter Chips -->
        <div class="flex items-center gap-1 overflow-x-auto pb-1 scrollbar-thin text-[10px] flex-shrink-0" role="group" aria-label="Filter symbols by kind">
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--accent cursor-pointer flex-shrink-0" data-kind="">All</button>
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--default cursor-pointer flex-shrink-0" data-kind="class">Class</button>
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--default cursor-pointer flex-shrink-0" data-kind="interface">Interface</button>
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--default cursor-pointer flex-shrink-0" data-kind="function">Function</button>
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--default cursor-pointer flex-shrink-0" data-kind="method">Method</button>
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--default cursor-pointer flex-shrink-0" data-kind="property">Prop</button>
          <button type="button" class="symbol-kind-filter neu-badge neu-badge--default cursor-pointer flex-shrink-0" data-kind="constant">Const</button>
        </div>

        <!-- Symbol Search -->
        <div class="relative flex-shrink-0">
          <input type="text"
                 id="symbol-search-input"
                 placeholder="Search symbols..."
                 class="neu-input w-full text-xs py-1.5 px-3 pr-8 focus:ring-2 focus:ring-neu-accent"
                 aria-label="Search symbols">
          <span class="absolute right-2.5 top-1/2 -translate-y-1/2 text-xs text-neu-muted pointer-events-none" aria-hidden="true">🔍</span>
        </div>

        <!-- Symbols List Container -->
        <div class="explorer-inset-box flex-1 min-h-0 flex flex-col overflow-hidden p-2">
          <!-- Loading Skeleton -->
          <div id="symbols-loading-skeleton" class="hidden space-y-2 p-1">
            <div class="explorer-skeleton h-10 w-full"></div>
            <div class="explorer-skeleton h-10 w-full"></div>
            <div class="explorer-skeleton h-10 w-full"></div>
          </div>

          <!-- Error State -->
          <div id="symbols-error-state" class="hidden flex-1 flex flex-col items-center justify-center text-center p-4 gap-2">
            <span class="text-2xl" aria-hidden="true">⚠️</span>
            <p id="symbols-error-msg" class="text-xs text-neu-danger">Failed to load symbols.</p>
            <button id="btn-retry-symbols" type="button" class="neu-btn neu-btn--secondary text-xs py-1.5 px-3 min-h-[32px]">Retry</button>
          </div>

          <!-- List -->
          <div id="symbol-list-container"
               class="flex-1 min-h-0 overflow-y-auto scrollbar-thin space-y-1.5 text-xs pr-0.5"
               role="list"
               aria-label="Extracted Symbols List">
            <div class="text-center py-8 text-neu-muted text-xs">Select a file to inspect its symbols or switch to Whole project.</div>
          </div>
        </div>

        <!-- Pagination (Whole Project Mode) -->
        <div id="symbols-pagination" class="hidden items-center justify-between text-[11px] flex-shrink-0 pt-1">
          <button id="btn-sym-prev" type="button" class="neu-btn neu-btn--secondary text-[11px] py-1 px-2.5 min-h-[28px]">← Prev</button>
          <span id="sym-page-info" class="font-mono text-neu-muted">Page 1 / 1</span>
          <button id="btn-sym-next" type="button" class="neu-btn neu-btn--secondary text-[11px] py-1 px-2.5 min-h-[28px]">Next →</button>
        </div>

        <!-- Selected Symbol References Box -->
        <div id="symbol-references-box" class="hidden explorer-inset-box p-2.5 space-y-1.5 flex-shrink-0 max-h-40 overflow-y-auto scrollbar-thin text-[11px]">
          <div class="flex items-center justify-between gap-2">
            <span id="ref-box-title" class="font-display font-bold text-neu-fg truncate">References</span>
            <button id="btn-close-refs" type="button" class="text-neu-muted hover:text-neu-fg" aria-label="Close references">✕</button>
          </div>
          <div id="ref-box-content" class="space-y-1.5"></div>
        </div>
      </div>
    </section>

    <!-- Drag Resizer 2 -->
    <div id="resizer-symbols" class="explorer-resizer" role="separator" aria-orientation="vertical" aria-label="Resize symbols pane" title="Drag to resize, double-click to reset"></div>

    <!-- ── PANE 3: Source Code Viewer ─────────────────────────────── -->
    <section id="pane-code" class="explorer-pane explorer-pane--code is-mobile-hidden" aria-label="Source Code Viewer">
      <div class="explorer-pane-card space-y-2.5">
        <!-- Open File Tabs -->
        <div id="open-file-tabs" class="explorer-file-tabs scrollbar-thin flex-shrink-0" role="tablist" aria-label="Open files"></div>

        <!-- File Header & Toolbar -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-black/5 pb-2 flex-shrink-0">
          <div class="min-w-0 space-y-0.5">
            <nav id="viewer-breadcrumbs" class="flex items-center gap-1 text-[11px] font-mono text-neu-fg truncate" aria-label="File path">
              <span class="text-neu-muted">No file selected</span>
            </nav>
            <div class="flex items-center gap-2 flex-wrap text-[10px] font-mono text-neu-muted">
              <span id="viewer-lang-badge" class="neu-badge neu-badge--default text-[10px]">Plain</span>
              <span id="viewer-status-pill" class="neu-badge neu-badge--default text-[10px]">—</span>
              <span id="viewer-file-meta">Select a file from the tree</span>
            </div>
          </div>

          <div class="flex items-center gap-1 flex-wrap flex-shrink-0">
            <button id="btn-copy-path" type="button" class="neu-btn neu-btn--secondary text-[11px] py-1 px-2 min-h-[28px] rounded-lg" title="Copy file path" disabled>Copy Path</button>
            <button id="btn-copy-code" type="button" class="neu-btn neu-btn--secondary text-[11px] py-1 px-2 min-h-[28px] rounded-lg" title="Copy source code" disabled>Copy Code</button>
            <button id="btn-toggle-wrap" type="button" class="neu-btn neu-btn--secondary text-[11px] py-1 px-2 min-h-[28px] rounded-lg" aria-pressed="false" title="Toggle word wrap">Wrap</button>
            <button id="btn-font-dec" type="button" class="neu-btn neu-btn--secondary text-[11px] py-1 px-2 min-h-[28px] rounded-lg" title="Decrease font size">A-</button>
            <button id="btn-font-inc" type="button" class="neu-btn neu-btn--secondary text-[11px] py-1 px-2 min-h-[28px] rounded-lg" title="Increase font size">A+</button>
          </div>
        </div>

        <!-- Parse Error / Unsupported Notice Banner -->
        <div id="viewer-error-alert" class="hidden neu-card-sm p-2.5 border-l-4 text-xs text-neu-fg flex-shrink-0">
          <span id="viewer-error-text"></span>
        </div>

        <!-- Outline Strip & Imports Collapsible -->
        <div id="viewer-parsed-extras" class="hidden space-y-1.5 flex-shrink-0">
          <div id="viewer-outline-strip" class="hidden flex items-center gap-1 overflow-x-auto pb-1 scrollbar-thin text-[11px]" aria-label="File symbol outline"></div>
          <details id="viewer-imports-accordion" class="hidden explorer-inset-box p-2 group text-xs">
            <summary class="font-display font-bold text-neu-fg flex items-center justify-between cursor-pointer list-none select-none">
              <span class="flex items-center gap-1.5">
                <span aria-hidden="true">📦</span>
                <span>Imports</span>
                <span id="viewer-imports-count" class="neu-badge neu-badge--default text-[10px]">0</span>
              </span>
              <span class="text-neu-muted text-[10px] transition-transform group-open:rotate-180">▼</span>
            </summary>
            <div id="viewer-imports-list" class="mt-2 pt-1.5 border-t border-black/5 font-mono text-[11px] space-y-1 max-h-28 overflow-y-auto scrollbar-thin"></div>
          </details>
        </div>

        <!-- Code Viewer Body -->
        <div class="explorer-inset-box flex-1 min-h-0 flex flex-col overflow-hidden">
          <!-- Loading Skeleton -->
          <div id="viewer-loading-skeleton" class="hidden p-4 space-y-2.5">
            <div class="explorer-skeleton h-4 w-2/3"></div>
            <div class="explorer-skeleton h-4 w-5/6"></div>
            <div class="explorer-skeleton h-4 w-1/2"></div>
            <div class="explorer-skeleton h-4 w-3/4"></div>
            <div class="explorer-skeleton h-4 w-4/5"></div>
          </div>

          <!-- Empty State -->
          <div id="code-viewer-empty" class="flex-1 flex flex-col items-center justify-center text-center p-6 gap-2 text-neu-muted">
            <span class="text-3xl" aria-hidden="true">📄</span>
            <p class="text-xs font-medium text-neu-fg">No file selected</p>
            <p class="text-xs max-w-xs">Select any file from the hierarchy or press <kbd class="px-1.5 py-0.5 rounded bg-black/5 font-mono text-[11px]">Ctrl+P</kbd> to view its syntax-highlighted source.</p>
          </div>

          <!-- Binary / Oversized / Error State -->
          <div id="viewer-message-state" class="hidden flex-1 flex flex-col items-center justify-center text-center p-6 gap-2.5">
            <span id="viewer-message-icon" class="text-3xl" aria-hidden="true">🔒</span>
            <h4 id="viewer-message-title" class="text-sm font-display font-bold text-neu-fg">Cannot display file</h4>
            <p id="viewer-message-desc" class="text-xs text-neu-muted max-w-sm"></p>
            <button id="btn-retry-viewer" type="button" class="hidden neu-btn neu-btn--secondary text-xs py-1.5 px-3 min-h-[32px]">Retry</button>
          </div>

          <!-- Code Scroller -->
          <div id="code-viewer-wrapper" class="hidden explorer-code-scroll scrollbar-thin">
            <div id="code-viewer-grid" class="explorer-code-grid" style="font-size: 12px;">
              <div id="code-line-numbers" class="explorer-code-gutter" aria-label="Line numbers"></div>
              <pre class="explorer-code-lines"><code id="code-content" class="hljs" tabindex="0"></code></pre>
            </div>
          </div>
        </div>
      </div>
    </section>
  </div>

  <!-- Mobile Sticky Bottom Segmented Bar (< 768px) -->
  <nav class="explorer-mobile-bar" role="tablist" aria-label="Explorer Mobile Panes">
    <button type="button" class="mobile-pane-tab neu-tab neu-tab--active active flex-1 justify-center py-2 text-xs font-bold" data-pane="tree" role="tab" aria-selected="true">📁 Files</button>
    <button type="button" class="mobile-pane-tab neu-tab flex-1 justify-center py-2 text-xs font-bold" data-pane="symbols" role="tab" aria-selected="false">🧩 Symbols</button>
    <button type="button" class="mobile-pane-tab neu-tab flex-1 justify-center py-2 text-xs font-bold" data-pane="code" role="tab" aria-selected="false">📄 Code</button>
  </nav>

  <!-- Quick-Open Palette Modal (Ctrl+P / Ctrl+Shift+O) -->
  <div id="explorer-palette-backdrop" class="explorer-palette-backdrop hidden" role="dialog" aria-modal="true" aria-labelledby="palette-title">
    <div class="explorer-palette">
      <div class="flex items-center justify-between gap-2">
        <h3 id="palette-title" class="text-sm font-display font-bold text-neu-fg">Quick Open File</h3>
        <button id="btn-close-palette" type="button" class="neu-btn neu-btn--secondary text-xs py-1 px-2 min-h-[28px]" aria-label="Close quick open">Esc</button>
      </div>
      <input type="text" id="palette-input" class="neu-input w-full text-xs py-2 px-3 focus:ring-2 focus:ring-neu-accent" placeholder="Type to search..." autocomplete="off">
      <div id="palette-results" class="explorer-inset-box p-1.5 overflow-y-auto scrollbar-thin max-h-72 space-y-1 text-xs" role="listbox"></div>
    </div>
  </div>
</div>
