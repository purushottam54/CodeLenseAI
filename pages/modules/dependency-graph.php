<?php
/**
 * Module: Dependency Graph
 *
 * Interactive directed graph showing file, module, and package dependencies,
 * cycle detection, hub identification, and NetworkX graph metrics.
 */

$projectService = new ProjectService();
$graphService   = new GraphService();

$projectId = isset($_GET['id']) ? (int)$_GET['id'] : 1;
$project   = $projectService->getProject($projectId);

if (!$project):
?>
  <div class="neu-card">
    <?php component('empty-state', [
      'icon'        => '📂',
      'title'       => 'Project Not Found',
      'description' => "Could not locate project #{$projectId}.",
      'action'      => '<a href="' . url('projects.php') . '" class="neu-btn neu-btn--primary">View Projects</a>',
    ]); ?>
  </div>
<?php
  return;
endif;

$parseStatus = $project['parse_status'] ?? 'not_started';
$graphStatus = $project['graph_status'] ?? 'not_started';
$edgeCount   = (int)($project['edge_count'] ?? 0);
$cycleCount  = (int)($project['cycle_count'] ?? 0);
$unresolvedCount = (int)($project['unresolved_import_count'] ?? 0);

// If parsing is not done yet, show friendly required state
if ($parseStatus !== 'done'):
?>
  <div class="neu-card p-8 text-center space-y-6 max-w-2xl mx-auto">
    <div class="neu-icon-well neu-icon-well--lg text-3xl mx-auto" aria-hidden="true">🌳</div>
    <div>
      <h3 class="text-2xl font-display font-extrabold text-neu-fg">Code Parsing Required</h3>
      <p class="text-sm text-neu-muted mt-2 max-w-md mx-auto">
        The dependency graph resolves relations from AST extraction data (imports, calls, and inheritance).
        Please complete parsing in the Code Explorer before generating the graph.
      </p>
    </div>
    <div class="pt-2">
      <a href="<?= url('project.php?id=' . $projectId . '&module=explorer') ?>" class="neu-btn neu-btn--primary">
        Go to Code Explorer &rarr;
      </a>
    </div>
  </div>
<?php
  return;
endif;
?>

<div class="space-y-5 min-w-0" id="graph-module-root" data-project-id="<?= $projectId ?>" data-graph-status="<?= e($graphStatus) ?>">
  <!-- Aria-live region for accessibility announcements -->
  <div id="graph-live-region" class="sr-only" aria-live="polite" aria-atomic="true"></div>

  <!-- Header Card: Title, Status, and Main Actions -->
  <div class="neu-card p-6 flex flex-col md:flex-row items-start md:items-center justify-between gap-6">
    <div class="flex items-center gap-4">
      <div class="neu-icon-well neu-icon-well--lg text-2xl flex-shrink-0" aria-hidden="true">🕸️</div>
      <div>
        <div class="flex items-center gap-3 flex-wrap">
          <h2 class="text-2xl font-display font-extrabold text-neu-fg">Dependency Graph</h2>
          <span id="graph-status-badge">
            <?php
            $variant = match ($graphStatus) {
                'done'       => 'success',
                'running'    => 'warning',
                'failed'     => 'danger',
                default      => 'default',
            };
            component('badge', [
                'label'   => ucfirst($graphStatus),
                'variant' => $variant,
            ]);
            ?>
          </span>
        </div>
        <p class="text-xs text-neu-muted mt-1">
          Interactive network graph resolving imports, function calls, class inheritance, and circular dependencies.
        </p>
      </div>
    </div>

    <!-- Action Buttons -->
    <div class="flex items-center gap-3 flex-wrap">
      <button id="btn-build-graph" class="neu-btn neu-btn--primary flex items-center gap-2">
        <span class="btn-spinner hidden animate-spin" aria-hidden="true">⏳</span>
        <span class="btn-icon" aria-hidden="true">⚡</span>
        <span class="btn-text"><?= ($graphStatus === 'done') ? 'Rebuild Graph' : 'Build Graph' ?></span>
      </button>
      <button id="btn-export-png" class="neu-btn neu-btn--secondary flex items-center gap-1 text-xs" title="Export graph as PNG image">
        <span aria-hidden="true">📷</span>
        <span>Export PNG</span>
      </button>
    </div>
  </div>

  <!-- Inset Progress Bar (Active while job is running) -->
  <div id="graph-progress-container" class="<?= ($graphStatus === 'running') ? '' : 'hidden' ?> neu-card p-5 space-y-3" role="region" aria-label="Graph Analysis Progress">
    <div class="flex items-center justify-between text-xs">
      <div class="flex items-center gap-2 font-semibold text-neu-fg">
        <span class="animate-spin" aria-hidden="true">🔄</span>
        <span id="graph-progress-stage">Initializing graph analysis...</span>
      </div>
      <span id="graph-progress-percent" class="font-mono text-neu-accent font-bold">0%</span>
    </div>
    <div class="w-full h-3 neu-inset rounded-full overflow-hidden p-0.5">
      <div id="graph-progress-bar"
           class="h-full bg-gradient-to-r from-neu-accent to-neu-accent-lt rounded-full transition-all duration-300"
           style="width: 0%;"
           role="progressbar"
           aria-valuenow="0"
           aria-valuemin="0"
           aria-valuemax="100"></div>
    </div>
  </div>

  <!-- Build Error Card -->
  <div id="graph-error-card" class="hidden neu-card p-4 border-l-4 border-neu-danger bg-red-500/10 flex items-center justify-between gap-4">
    <div class="text-xs min-w-0">
      <div class="font-display font-bold text-neu-danger">Dependency Graph Error</div>
      <div id="graph-error-msg" class="text-neu-fg break-words"></div>
    </div>
    <button id="btn-retry-build" type="button" class="neu-btn neu-btn--secondary text-xs py-1 px-3 flex-shrink-0">Retry</button>
  </div>

  <!-- Outdated Graph Notice (if code was re-parsed after graph build) -->
  <div id="graph-outdated-banner" class="hidden neu-card p-4 border-l-4 border-neu-warning bg-amber-500/10 flex items-center justify-between gap-4">
    <div class="flex items-center gap-3 text-xs text-neu-fg">
      <span class="text-base" aria-hidden="true">⚠️</span>
      <span><strong>Graph is outdated:</strong> The codebase was recently re-parsed. Please rebuild the dependency graph to sync changes.</span>
    </div>
    <button id="btn-rebuild-outdated" class="neu-btn neu-btn--primary text-xs py-1 px-3">Rebuild Now</button>
  </div>

  <!-- Stat Tiles Grid -->
  <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4" id="graph-stats-bar">
    <div class="neu-card p-4 flex items-center gap-3">
      <div class="neu-icon-well neu-icon-well--sm text-lg flex-shrink-0" aria-hidden="true">📌</div>
      <div>
        <div class="text-[11px] font-semibold text-neu-muted uppercase tracking-wider">Nodes</div>
        <div class="text-lg font-display font-extrabold text-neu-fg" id="stat-nodes">-</div>
      </div>
    </div>
    <div class="neu-card p-4 flex items-center gap-3">
      <div class="neu-icon-well neu-icon-well--sm text-lg flex-shrink-0" aria-hidden="true">🕸️</div>
      <div>
        <div class="text-[11px] font-semibold text-neu-muted uppercase tracking-wider">Edges</div>
        <div class="text-lg font-display font-extrabold text-neu-fg" id="stat-edges"><?= number_format($edgeCount) ?></div>
      </div>
    </div>
    <div class="neu-card p-4 flex items-center gap-3">
      <div class="neu-icon-well neu-icon-well--sm text-lg flex-shrink-0" aria-hidden="true">📦</div>
      <div>
        <div class="text-[11px] font-semibold text-neu-muted uppercase tracking-wider">External Libs</div>
        <div class="text-lg font-display font-extrabold text-neu-fg" id="stat-external">-</div>
      </div>
    </div>
    <div class="neu-card p-4 flex items-center gap-3">
      <div class="neu-icon-well neu-icon-well--sm text-lg flex-shrink-0" aria-hidden="true">🔄</div>
      <div>
        <div class="text-[11px] font-semibold text-neu-muted uppercase tracking-wider">Cycles</div>
        <div class="text-lg font-display font-extrabold text-neu-fg <?= ($cycleCount > 0) ? 'text-neu-danger' : '' ?>" id="stat-cycles"><?= number_format($cycleCount) ?></div>
      </div>
    </div>
    <div class="neu-card p-4 flex items-center gap-3">
      <div class="neu-icon-well neu-icon-well--sm text-lg flex-shrink-0" aria-hidden="true">❓</div>
      <div>
        <div class="text-[11px] font-semibold text-neu-muted uppercase tracking-wider">Unresolved</div>
        <div class="text-lg font-display font-extrabold text-neu-fg" id="stat-unresolved"><?= number_format($unresolvedCount) ?></div>
      </div>
    </div>
  </div>

  <!-- Graph Controls & Filters Toolbar -->
  <div class="neu-card p-5 space-y-4">
    <div class="flex flex-col lg:flex-row items-start lg:items-center justify-between gap-4">
      <!-- View Switcher (Segmented Control) -->
      <div class="flex items-center gap-2">
        <span class="text-xs font-bold text-neu-muted uppercase tracking-wider mr-1">View:</span>
        <div class="neu-segmented p-1 rounded-neu-inner flex items-center gap-1" role="radiogroup" aria-label="Graph View Type">
          <button type="button" class="view-btn px-3 py-1.5 text-xs font-semibold rounded-lg transition-all active bg-neu-accent text-white" data-view="file">Files</button>
          <button type="button" class="view-btn px-3 py-1.5 text-xs font-semibold rounded-lg transition-all text-neu-muted hover:text-neu-fg" data-view="folder">Folders</button>
          <button type="button" class="view-btn px-3 py-1.5 text-xs font-semibold rounded-lg transition-all text-neu-muted hover:text-neu-fg" data-view="class">Classes</button>
        </div>
      </div>

      <!-- Quick Canvas Actions -->
      <div class="flex items-center gap-2 flex-wrap text-xs">
        <label for="layout-select" class="font-semibold text-neu-muted">Layout:</label>
        <select id="layout-select" class="neu-input py-1 px-2 text-xs rounded-lg">
          <option value="cose" selected>Force-directed (COSE)</option>
          <option value="concentric">Concentric (by PageRank)</option>
          <option value="breadthfirst">Hierarchical (Breadthfirst)</option>
          <option value="circle">Circle</option>
        </select>

        <div class="flex items-center gap-1 ml-2">
          <button id="btn-zoom-in" class="neu-btn neu-btn--secondary py-1 px-2 text-xs font-bold" title="Zoom in">+</button>
          <button id="btn-zoom-out" class="neu-btn neu-btn--secondary py-1 px-2 text-xs font-bold" title="Zoom out">−</button>
          <button id="btn-fit" class="neu-btn neu-btn--secondary py-1 px-2.5 text-xs" title="Fit to screen">Fit</button>
          <button id="btn-reset-focus" class="neu-btn neu-btn--secondary py-1 px-2 text-xs hidden text-neu-accent font-semibold" title="Reset focus to all nodes">Reset Focus</button>
        </div>
      </div>
    </div>

    <!-- Second Filter Row: Language Chips, Folder Filter, Toggles, Search -->
    <div class="flex flex-col xl:flex-row items-start xl:items-center justify-between gap-4 pt-2 border-t border-black/5">
      <!-- Search Input -->
      <div class="relative w-full xl:w-72">
        <input type="text"
               id="graph-search-input"
               class="neu-input w-full text-xs py-2 pl-8 pr-7"
               placeholder="Search nodes by name or path...">
        <span class="absolute left-2.5 top-2.5 text-xs text-neu-muted" aria-hidden="true">🔍</span>
        <button id="btn-clear-search" class="absolute right-2.5 top-2.5 text-xs text-neu-muted hover:text-neu-fg hidden" title="Clear search">&times;</button>
      </div>

      <!-- Filter Toggles -->
      <div class="flex items-center gap-4 flex-wrap text-xs">
        <label class="flex items-center gap-2 cursor-pointer select-none">
          <input type="checkbox" id="toggle-external" checked class="rounded border-gray-300 text-neu-accent focus:ring-neu-accent">
          <span class="text-neu-fg font-medium">External Libs</span>
        </label>
        <label class="flex items-center gap-2 cursor-pointer select-none">
          <input type="checkbox" id="toggle-cycles" class="rounded border-gray-300 text-neu-danger focus:ring-neu-danger">
          <span class="text-neu-fg font-medium">Cycles Only</span>
        </label>
        <label class="flex items-center gap-2 cursor-pointer select-none">
          <input type="checkbox" id="toggle-hubs" class="rounded border-gray-300 text-neu-accent focus:ring-neu-accent">
          <span class="text-neu-fg font-medium">Hubs Only</span>
        </label>

        <!-- Min weight slider -->
        <div class="flex items-center gap-2">
          <span class="text-neu-muted font-medium">Min Weight:</span>
          <input type="range" id="min-weight-slider" min="1" max="10" value="1" class="w-20 accent-neu-accent">
          <span id="min-weight-val" class="font-mono text-[11px] font-bold text-neu-fg">1</span>
        </div>
      </div>
    </div>
  </div>

  <!-- Truncation / Large Graph Notice -->
  <div id="truncation-notice" class="hidden neu-card p-3 border-l-4 border-neu-accent bg-blue-50/10 text-xs flex items-center justify-between gap-3">
    <div class="flex items-center gap-2 text-neu-fg min-w-0">
      <span aria-hidden="true">ℹ️</span>
      <span id="truncation-msg">Showing top 300 of N nodes. Use filters to narrow down.</span>
    </div>
    <button id="btn-show-files" type="button" class="hidden neu-btn neu-btn--secondary py-1 px-3 text-xs flex-shrink-0">Show files</button>
  </div>

  <!-- Zero Edges Notice -->
  <div id="no-edges-notice" class="hidden neu-card p-3 border-l-4 border-neu-warning bg-amber-500/10 text-xs flex items-center gap-2 text-neu-fg">
    <span aria-hidden="true">ℹ️</span>
    <span>No dependencies were found between files. This project may have no imports or script/link references.</span>
  </div>

  <!-- Main Visual Area: Canvas Well + Right Side Inspector -->
  <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start min-w-0">
    <!-- Cytoscape Graph Canvas Well (8 cols on desktop) -->
    <div class="lg:col-span-8 xl:col-span-8 flex flex-col space-y-3 min-w-0">
      <!-- Focus Mode Bar -->
      <div id="focus-banner" class="hidden neu-card p-3 bg-neu-accent/10 border-l-4 border-neu-accent flex items-center justify-between text-xs">
        <div class="flex items-center gap-2 text-neu-fg font-medium">
          <span aria-hidden="true">🎯</span>
          <span>Focus mode: Showing <strong id="focus-node-name" class="font-bold"></strong> and direct neighbours</span>
        </div>
        <button id="btn-exit-focus" class="neu-btn neu-btn--secondary py-0.5 px-2.5 text-xs font-semibold">Back to full graph</button>
      </div>

      <!-- Inset Canvas Container -->
      <div class="relative w-full neu-card p-2 overflow-hidden" style="min-height: 480px; height: clamp(480px, calc(100vh - 240px), 840px);" id="canvas-card">
        <div id="cy-container" class="w-full h-full rounded-2xl bg-neu-bg/40 neu-inset-deep"></div>

        <!-- Canvas Loading Overlay -->
        <div id="cy-loader" class="hidden pointer-events-none absolute inset-0 bg-neu-bg/80 backdrop-blur-xs flex flex-col items-center justify-center gap-3 z-10 transition-opacity duration-300">
          <div class="w-10 h-10 border-4 border-neu-accent/30 border-t-neu-accent rounded-full animate-spin"></div>
          <span class="text-xs font-semibold text-neu-fg">Rendering layout...</span>
        </div>

        <!-- Canvas Empty / Error State -->
        <div id="cy-empty" class="hidden absolute inset-0 bg-neu-bg/95 flex flex-col items-center justify-center p-6 text-center z-10 gap-2">
          <div class="neu-icon-well neu-icon-well--lg text-2xl mb-1" aria-hidden="true">🕸️</div>
          <h4 class="font-display font-bold text-base text-neu-fg" id="cy-empty-title">Graph Not Built Yet</h4>
          <p class="text-xs text-neu-muted max-w-sm" id="cy-empty-desc">
            Click "Build Graph" above to resolve imports and relationships for this codebase.
          </p>
          <button id="btn-retry-graph" type="button" class="hidden neu-btn neu-btn--secondary text-xs py-1.5 px-3 mt-1">Retry</button>
        </div>
      </div>

      <!-- Legend Footer -->
      <div class="flex items-center justify-between text-[11px] text-neu-muted px-2 flex-wrap gap-2">
        <div class="flex items-center gap-4 flex-wrap">
          <div class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-[#6C63FF]"></span><span>Python</span></div>
          <div class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-[#ED8936]"></span><span>JavaScript</span></div>
          <div class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-[#8B84FF]"></span><span>TypeScript</span></div>
          <div class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-[#38B2AC]"></span><span>PHP</span></div>
          <div class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rotate-45 bg-[#718096]"></span><span>External</span></div>
          <div class="flex items-center gap-1.5"><span class="w-4 border-t-2 border-dashed border-[#E53E3E]"></span><span>Cycle Edge</span></div>
          <div class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full border-2 border-neu-accent bg-transparent"></span><span>Hub</span></div>
        </div>
        <div class="text-neu-muted italic">Scroll to zoom • Drag to pan • Click to inspect</div>
      </div>
    </div>

    <!-- Right Side Details / Inspector Panel -->
    <div class="lg:col-span-4 xl:col-span-4 min-w-0">
      <div class="neu-card p-5 space-y-4 overflow-y-auto scrollbar-thin" style="max-height: clamp(480px, calc(100vh - 240px), 840px);" id="node-inspector">
        <div class="flex items-center justify-between pb-3 border-b border-black/5">
          <h3 class="text-sm font-display font-bold text-neu-fg uppercase tracking-wider">Node Details</h3>
          <span id="inspector-badge-container"></span>
        </div>

        <!-- Empty selection placeholder -->
        <div id="inspector-empty" class="py-12 text-center text-neu-muted space-y-2">
          <div class="text-3xl opacity-40">👆</div>
          <p class="text-xs">Click any node on the graph to inspect its dependencies, metrics, and symbols.</p>
        </div>

        <!-- Node Details Content Container -->
        <div id="inspector-content" class="hidden space-y-4">
          <!-- Title & Badges -->
          <div>
            <h4 class="text-base font-display font-bold text-neu-fg break-all" id="insp-name">-</h4>
            <div class="text-xs font-mono text-neu-muted break-all mt-0.5" id="insp-path">-</div>
          </div>

          <!-- Flags & Badges -->
          <div class="flex items-center gap-2 flex-wrap" id="insp-flags"></div>

          <!-- Network Metrics Grid -->
          <div class="grid grid-cols-2 gap-2 text-xs">
            <div class="neu-card p-2.5">
              <span class="text-[10px] uppercase font-semibold text-neu-muted block">PageRank</span>
              <span class="font-mono font-bold text-neu-fg text-sm" id="insp-pagerank">0.0000</span>
            </div>
            <div class="neu-card p-2.5">
              <span class="text-[10px] uppercase font-semibold text-neu-muted block">Depth</span>
              <span class="font-mono font-bold text-neu-fg text-sm" id="insp-depth">0</span>
            </div>
            <div class="neu-card p-2.5">
              <span class="text-[10px] uppercase font-semibold text-neu-muted block">Fan-In (Imported by)</span>
              <span class="font-mono font-bold text-neu-accent text-sm" id="insp-fanin">0</span>
            </div>
            <div class="neu-card p-2.5">
              <span class="text-[10px] uppercase font-semibold text-neu-muted block">Fan-Out (Imports)</span>
              <span class="font-mono font-bold text-neu-warning text-sm" id="insp-fanout">0</span>
            </div>
            <div class="neu-card p-2.5 col-span-2">
              <span class="text-[10px] uppercase font-semibold text-neu-muted block">Instability (Ce / (Ca + Ce))</span>
              <span class="font-mono font-bold text-neu-fg text-sm" id="insp-instability">0.00</span>
            </div>
          </div>

          <!-- Outgoing Imports List -->
          <div>
            <div class="flex items-center justify-between text-xs font-bold text-neu-muted uppercase mb-1.5">
              <span>Imports (Outgoing)</span>
              <span id="insp-outgoing-count" class="text-[11px] font-mono">0</span>
            </div>
            <ul id="insp-outgoing-list" class="space-y-1 max-h-36 overflow-y-auto text-xs pr-1 scrollbar-thin"></ul>
          </div>

          <!-- Incoming Imported-By List -->
          <div>
            <div class="flex items-center justify-between text-xs font-bold text-neu-muted uppercase mb-1.5">
              <span>Imported By (Incoming)</span>
              <span id="insp-incoming-count" class="text-[11px] font-mono">0</span>
            </div>
            <ul id="insp-incoming-list" class="space-y-1 max-h-36 overflow-y-auto text-xs pr-1 scrollbar-thin"></ul>
          </div>

          <!-- Defined Symbols (For File Node) -->
          <div id="insp-symbols-section" class="hidden">
            <div class="flex items-center justify-between text-xs font-bold text-neu-muted uppercase mb-1.5">
              <span>Symbols in File</span>
              <span id="insp-symbols-count" class="text-[11px] font-mono">0</span>
            </div>
            <ul id="insp-symbols-list" class="space-y-1 max-h-36 overflow-y-auto text-xs pr-1 scrollbar-thin"></ul>
          </div>

          <!-- Action Link -->
          <div class="pt-2 border-t border-black/5" id="insp-action-container">
            <a id="insp-open-explorer" href="#" class="neu-btn neu-btn--secondary w-full text-center text-xs py-2 block">
              Open in Code Explorer &rarr;
            </a>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Analytical Side Tabs Section: Cycles, Hubs, Unresolved, External Libraries -->
  <div class="neu-card p-6 space-y-5" id="analytics-tabs-container">
    <div class="flex items-center justify-between border-b border-black/5 pb-4 flex-wrap gap-3">
      <div class="flex items-center gap-2 overflow-x-auto scrollbar-thin pb-1" role="tablist" aria-label="Graph Analytics">
        <button type="button" class="analytics-tab-btn active px-4 py-2 text-xs font-bold rounded-lg transition-all bg-neu-accent text-white" data-tab="cycles">
          Circular Dependencies (<span id="tab-count-cycles"><?= $cycleCount ?></span>)
        </button>
        <button type="button" class="analytics-tab-btn px-4 py-2 text-xs font-bold rounded-lg transition-all text-neu-muted hover:text-neu-fg" data-tab="hubs">
          Top Hubs
        </button>
        <button type="button" class="analytics-tab-btn px-4 py-2 text-xs font-bold rounded-lg transition-all text-neu-muted hover:text-neu-fg" data-tab="unresolved">
          Unresolved Imports (<span id="tab-count-unresolved"><?= $unresolvedCount ?></span>)
        </button>
        <button type="button" class="analytics-tab-btn px-4 py-2 text-xs font-bold rounded-lg transition-all text-neu-muted hover:text-neu-fg" data-tab="external">
          External Libraries
        </button>
      </div>
    </div>

    <!-- Tab 1: Cycles -->
    <div id="tab-content-cycles" class="analytics-tab-panel space-y-3">
      <div id="cycles-list" class="space-y-2">
        <p class="text-xs text-neu-muted">Loading circular dependencies...</p>
      </div>
    </div>

    <!-- Tab 2: Top Hubs -->
    <div id="tab-content-hubs" class="analytics-tab-panel hidden space-y-3">
      <div class="overflow-x-auto scrollbar-thin">
        <table class="w-full text-left text-xs">
          <thead>
            <tr class="border-b border-black/5 text-neu-muted uppercase tracking-wider text-[11px]">
              <th class="py-2.5 px-3">Rank</th>
              <th class="py-2.5 px-3">File Path</th>
              <th class="py-2.5 px-3">Language</th>
              <th class="py-2.5 px-3">PageRank</th>
              <th class="py-2.5 px-3">Fan-In</th>
              <th class="py-2.5 px-3">Fan-Out</th>
              <th class="py-2.5 px-3">Action</th>
            </tr>
          </thead>
          <tbody id="hubs-table-body" class="divide-y divide-black/5 font-mono">
            <tr><td colspan="7" class="py-4 text-center text-neu-muted">Loading top hubs...</td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Tab 3: Unresolved Imports -->
    <div id="tab-content-unresolved" class="analytics-tab-panel hidden space-y-3">
      <div class="overflow-x-auto scrollbar-thin">
        <table class="w-full text-left text-xs">
          <thead>
            <tr class="border-b border-black/5 text-neu-muted uppercase tracking-wider text-[11px]">
              <th class="py-2.5 px-3">Source File</th>
              <th class="py-2.5 px-3">Language</th>
              <th class="py-2.5 px-3">Raw Import String</th>
              <th class="py-2.5 px-3">Type</th>
            </tr>
          </thead>
          <tbody id="unresolved-table-body" class="divide-y divide-black/5 font-mono">
            <tr><td colspan="4" class="py-4 text-center text-neu-muted">Loading unresolved imports...</td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Tab 4: External Libraries -->
    <div id="tab-content-external" class="analytics-tab-panel hidden space-y-3">
      <div class="overflow-x-auto scrollbar-thin">
        <table class="w-full text-left text-xs">
          <thead>
            <tr class="border-b border-black/5 text-neu-muted uppercase tracking-wider text-[11px]">
              <th class="py-2.5 px-3">Package / Library</th>
              <th class="py-2.5 px-3">Referencing Files Count</th>
            </tr>
          </thead>
          <tbody id="external-table-body" class="divide-y divide-black/5 font-mono">
            <tr><td colspan="2" class="py-4 text-center text-neu-muted">Loading external libraries...</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>
