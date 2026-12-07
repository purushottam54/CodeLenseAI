<?php
/**
 * Module: UML Diagrams
 * Class, Sequence, and Package diagrams generated from indexed MySQL data.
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
?>
<link rel="stylesheet" href="<?= asset('css/modules/uml.css') ?>?v=<?= @filemtime(ASSETS_PATH . '/css/modules/uml.css') ?: '1' ?>">
<script src="https://cdn.jsdelivr.net/npm/mermaid@10/dist/mermaid.min.js"></script>

<?php if ($parseStatus !== 'done'): ?>
  <div class="neu-card p-8 text-center space-y-5 max-w-2xl mx-auto">
    <div class="neu-icon-well neu-icon-well--lg text-3xl mx-auto" aria-hidden="true">📊</div>
    <div>
      <h3 class="text-xl font-display font-extrabold text-neu-fg">Code Parsing Required</h3>
      <p class="text-xs text-neu-muted mt-2 max-w-md mx-auto">
        UML diagrams are generated from extracted classes, methods, and calls. Please parse the codebase in Code Explorer first.
      </p>
    </div>
    <a href="<?= url('project.php?id=' . $projectId . '&module=explorer') ?>" class="neu-btn neu-btn--primary text-xs">
      Go to Code Explorer &rarr;
    </a>
  </div>
  <?php return; ?>
<?php endif; ?>

<div class="uml-root space-y-5" id="uml-module-root" data-project-id="<?= $projectId ?>">
  <!-- Header & Exports -->
  <div class="neu-card p-5 flex flex-col lg:flex-row items-start lg:items-center justify-between gap-4">
    <div class="flex items-center gap-3 min-w-0">
      <div class="neu-icon-well neu-icon-well--lg text-2xl flex-shrink-0" aria-hidden="true">📊</div>
      <div class="min-w-0">
        <h2 class="text-xl font-display font-extrabold text-neu-fg">UML Diagrams</h2>
        <p class="text-xs text-neu-muted mt-0.5">Class hierarchies, static call sequences, and package dependencies.</p>
      </div>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
      <button id="uml-copy-mmd" type="button" class="neu-btn neu-btn--secondary text-xs py-2 px-3">Copy Mermaid</button>
      <button id="uml-export-mmd" type="button" class="neu-btn neu-btn--secondary text-xs py-2 px-3">.mmd</button>
      <button id="uml-export-svg" type="button" class="neu-btn neu-btn--secondary text-xs py-2 px-3">SVG</button>
      <button id="uml-export-png" type="button" class="neu-btn neu-btn--secondary text-xs py-2 px-3">PNG</button>
    </div>
  </div>

  <!-- Diagram Switcher & Matching Filters -->
  <div class="neu-card p-4 space-y-3">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
      <div class="flex items-center gap-1.5" role="tablist" aria-label="UML Diagram Type">
        <button type="button" class="uml-type-btn neu-tab neu-tab--active active text-xs" data-type="class">Class</button>
        <button type="button" class="uml-type-btn neu-tab text-xs" data-type="sequence">Sequence</button>
        <button type="button" class="uml-type-btn neu-tab text-xs" data-type="package">Package</button>
      </div>

      <div class="flex items-center gap-1.5 text-xs">
        <button id="uml-zoom-in" type="button" class="neu-btn neu-btn--secondary py-1 px-2.5 min-h-[30px]" title="Zoom in">+</button>
        <button id="uml-zoom-out" type="button" class="neu-btn neu-btn--secondary py-1 px-2.5 min-h-[30px]" title="Zoom out">−</button>
        <button id="uml-fit" type="button" class="neu-btn neu-btn--secondary py-1 px-2.5 min-h-[30px]" title="Fit to viewport">Fit</button>
        <button id="uml-reset" type="button" class="neu-btn neu-btn--secondary py-1 px-2.5 min-h-[30px]" title="Reset pan/zoom">Reset</button>
      </div>
    </div>

    <!-- Class Filters -->
    <div id="uml-filters-class" class="flex items-center gap-3 flex-wrap pt-2 border-t border-black/5 text-xs">
      <select id="uml-filter-folder" class="neu-input py-1.5 px-2.5 text-xs min-w-[160px]" aria-label="Filter by folder">
        <option value="">All folders</option>
      </select>
      <select id="uml-filter-class" class="neu-input py-1.5 px-2.5 text-xs min-w-[180px]" aria-label="Focus on class">
        <option value="">All classes (top 30)</option>
      </select>
      <select id="uml-class-depth" class="neu-input py-1.5 px-2.5 text-xs" aria-label="Neighbour depth">
        <option value="1">Depth 1</option>
        <option value="2">Depth 2</option>
      </select>
      <label class="inline-flex items-center gap-1.5 cursor-pointer select-none">
        <input type="checkbox" id="uml-show-members" checked class="accent-[#6C63FF]">
        <span>Show members</span>
      </label>
    </div>

    <!-- Sequence Filters -->
    <div id="uml-filters-sequence" class="hidden flex items-center gap-3 flex-wrap pt-2 border-t border-black/5 text-xs">
      <select id="uml-seq-entry" class="neu-input py-1.5 px-2.5 text-xs min-w-[220px]" aria-label="Entry function">
        <option value="">Select entry function or method...</option>
      </select>
      <select id="uml-seq-depth" class="neu-input py-1.5 px-2.5 text-xs" aria-label="Call depth">
        <option value="1">Depth 1</option>
        <option value="2">Depth 2</option>
        <option value="3" selected>Depth 3</option>
        <option value="4">Depth 4</option>
      </select>
      <span class="text-[11px] text-neu-muted italic">Static approximation: loops and conditions are not shown</span>
    </div>

    <!-- Package Notice -->
    <div id="uml-filters-package" class="hidden pt-2 border-t border-black/5 text-xs text-neu-muted flex items-center justify-between gap-2 flex-wrap">
      <span>Folders are shown as packages; root files are grouped under <code>(root)</code>.</span>
      <span id="uml-pkg-graph-warning" class="hidden text-neu-warning font-semibold">Dependency Graph is not built yet — showing packages without edges.</span>
    </div>
  </div>

  <!-- Truncation / Info Banner -->
  <div id="uml-notice-banner" class="hidden neu-card p-3 border-l-4 border-neu-accent text-xs text-neu-fg"></div>

  <!-- Main Workbench -->
  <div class="uml-workbench">
    <div class="neu-card p-2 uml-stage-card">
      <div id="uml-viewport" class="uml-viewport neu-inset-deep">
        <div id="uml-canvas-inner" class="uml-canvas-inner"></div>
      </div>

      <!-- Loading -->
      <div id="uml-loader" class="hidden pointer-events-none absolute inset-0 bg-neu-bg/80 flex flex-col items-center justify-center gap-2 z-10">
        <div class="w-9 h-9 border-4 border-neu-accent/30 border-t-neu-accent rounded-full animate-spin"></div>
        <span class="text-xs font-semibold text-neu-fg">Generating UML diagram...</span>
      </div>

      <!-- Empty / Error State -->
      <div id="uml-empty" class="hidden absolute inset-0 bg-neu-bg/95 flex flex-col items-center justify-center p-6 text-center z-10 gap-2.5">
        <span class="text-3xl" aria-hidden="true">📐</span>
        <h4 id="uml-empty-title" class="text-sm font-display font-bold text-neu-fg">No Diagram</h4>
        <p id="uml-empty-desc" class="text-xs text-neu-muted max-w-sm"></p>
        <div class="flex items-center gap-2">
          <button id="uml-empty-pkg-btn" type="button" class="hidden neu-btn neu-btn--primary text-xs py-1.5 px-3">Switch to Package View</button>
          <button id="uml-empty-retry" type="button" class="hidden neu-btn neu-btn--secondary text-xs py-1.5 px-3">Retry</button>
        </div>
      </div>
    </div>

    <!-- Side Class List & Details -->
    <aside class="neu-card p-4 uml-side-panel space-y-3">
      <div class="flex items-center justify-between border-b border-black/5 pb-2">
        <h3 class="text-xs font-display font-bold uppercase tracking-wider text-neu-fg">Classes &amp; Details</h3>
        <span id="uml-counts-badge" class="neu-badge neu-badge--default text-[10px]">0</span>
      </div>

      <input id="uml-side-search" type="text" class="neu-input w-full text-xs py-1.5 px-3" placeholder="Filter classes...">

      <div id="uml-class-list" class="flex-1 min-h-0 overflow-y-auto uml-scroll space-y-1 text-xs"></div>

      <div id="uml-class-detail" class="hidden border-t border-black/5 pt-3 space-y-1.5 text-xs">
        <div id="uml-detail-name" class="font-display font-bold text-neu-fg"></div>
        <div id="uml-detail-meta" class="font-mono text-[11px] text-neu-muted"></div>
        <a id="uml-detail-explorer" href="#" class="neu-btn neu-btn--secondary w-full text-center text-xs py-1.5 block">Open in Explorer &rarr;</a>
      </div>
    </aside>
  </div>
</div>
