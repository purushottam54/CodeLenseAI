<?php
/**
 * Module: Architecture Recovery
 * Recovers components, layers, architectural style, dependencies, and findings.
 */
require_once INCLUDES_PATH . '/services/ArchitectureService.php';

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
$archStatus  = $project['arch_status'] ?? 'not_started';
$graphStatus = $project['graph_status'] ?? 'not_started';
?>
<link rel="stylesheet" href="<?= asset('css/modules/architecture.css') ?>?v=<?= @filemtime(ASSETS_PATH . '/css/modules/architecture.css') ?: '1' ?>">
<script src="https://cdnjs.cloudflare.com/ajax/libs/cytoscape/3.28.1/cytoscape.min.js"></script>

<?php if ($parseStatus !== 'done'): ?>
  <div class="neu-card p-8 text-center space-y-5 max-w-2xl mx-auto">
    <div class="neu-icon-well neu-icon-well--lg text-3xl mx-auto" aria-hidden="true">🏛️</div>
    <div>
      <h3 class="text-xl font-display font-extrabold text-neu-fg">Code Parsing Required</h3>
      <p class="text-xs text-neu-muted mt-2 max-w-md mx-auto">
        Architecture recovery uses AST symbols and imports from MySQL. Please parse the codebase in Code Explorer first.
      </p>
    </div>
    <a href="<?= url('project.php?id=' . $projectId . '&module=explorer') ?>" class="neu-btn neu-btn--primary text-xs">
      Go to Code Explorer &rarr;
    </a>
  </div>
  <?php return; ?>
<?php endif; ?>

<div class="arch-root space-y-5" id="arch-module-root" data-project-id="<?= $projectId ?>" data-arch-status="<?= e($archStatus) ?>" data-graph-status="<?= e($graphStatus) ?>">
  <div id="arch-live-region" class="sr-only" aria-live="polite" aria-atomic="true"></div>

  <!-- Top Header & Actions -->
  <div class="neu-card p-5 flex flex-col lg:flex-row items-start lg:items-center justify-between gap-4">
    <div class="flex items-center gap-3 min-w-0">
      <div class="neu-icon-well neu-icon-well--lg text-2xl flex-shrink-0" aria-hidden="true">🏛️</div>
      <div class="min-w-0">
        <div class="flex items-center gap-2 flex-wrap">
          <h2 class="text-xl font-display font-extrabold text-neu-fg">Architecture Recovery</h2>
          <span id="arch-status-badge" class="neu-badge <?= $archStatus === 'done' ? 'neu-badge--success' : ($archStatus === 'running' ? 'neu-badge--warning' : ($archStatus === 'failed' ? 'neu-badge--danger' : 'neu-badge--default')) ?> text-xs">
            <?= ucfirst(str_replace('_', ' ', $archStatus)) ?>
          </span>
        </div>
        <p class="text-xs text-neu-muted mt-0.5">Recovers components, layers, architectural style, dependencies, and violations from indexed data.</p>
      </div>
    </div>

    <div class="flex items-center gap-2 flex-wrap">
      <button id="btn-run-arch" type="button" class="neu-btn neu-btn--primary flex items-center gap-2 text-xs" <?= $archStatus === 'running' ? 'disabled' : '' ?>>
        <span id="arch-btn-spinner" class="<?= $archStatus === 'running' ? '' : 'hidden' ?> animate-spin" aria-hidden="true">🔄</span>
        <span id="arch-btn-label"><?= $archStatus === 'done' ? 'Re-run' : ($archStatus === 'running' ? 'Recovering...' : 'Recover Architecture') ?></span>
      </button>
      <a href="<?= url('api/arch-export.php?project_id=' . $projectId . '&format=markdown') ?>" class="neu-btn neu-btn--secondary text-xs py-2 px-3">MD</a>
      <a href="<?= url('api/arch-export.php?project_id=' . $projectId . '&format=mermaid') ?>" class="neu-btn neu-btn--secondary text-xs py-2 px-3">Mermaid</a>
      <a href="<?= url('api/arch-export.php?project_id=' . $projectId . '&format=json') ?>" class="neu-btn neu-btn--secondary text-xs py-2 px-3">JSON</a>
      <a href="<?= url('api/arch-export.php?project_id=' . $projectId . '&format=csv') ?>" class="neu-btn neu-btn--secondary text-xs py-2 px-3">CSV</a>
      <button id="btn-arch-png" type="button" class="neu-btn neu-btn--secondary text-xs py-2 px-3">PNG</button>
    </div>
  </div>

  <!-- Progress Bar -->
  <div id="arch-progress-container" class="<?= $archStatus === 'running' ? '' : 'hidden' ?> neu-card p-4 space-y-2">
    <div class="flex items-center justify-between text-xs gap-2">
      <span id="arch-progress-stage" class="font-semibold text-neu-fg truncate">Preparing architecture input...</span>
      <span id="arch-progress-percent" class="font-mono font-bold text-neu-accent">0%</span>
    </div>
    <div class="neu-progress w-full h-3">
      <div id="arch-progress-bar" class="neu-progress__bar" style="width: 0%;"></div>
    </div>
  </div>

  <!-- Error Card -->
  <div id="arch-error-card" class="<?= $archStatus === 'failed' ? '' : 'hidden' ?> neu-card p-4 border-l-4 border-neu-danger bg-red-500/10 flex items-center justify-between gap-4">
    <div class="text-xs min-w-0">
      <div class="font-display font-bold text-neu-danger">Architecture Recovery Failed</div>
      <div id="arch-error-msg" class="text-neu-fg break-words"><?= e($project['error_message'] ?? '') ?></div>
    </div>
    <button id="btn-retry-arch" type="button" class="neu-btn neu-btn--secondary text-xs py-1 px-3 flex-shrink-0">Retry</button>
  </div>

  <!-- Approximate Mode Banner -->
  <div id="arch-approx-banner" class="hidden neu-card p-3 border-l-4 border-neu-warning bg-amber-500/10 flex items-center justify-between gap-3 text-xs">
    <span class="text-neu-fg"><strong>Approximate dependencies:</strong> The Dependency Graph has not been built yet, so edges were matched conservatively from imports.</span>
    <a href="<?= url('project.php?id=' . $projectId . '&module=dependency-graph') ?>" class="neu-btn neu-btn--secondary py-1 px-3 text-xs flex-shrink-0">Build Graph &rarr;</a>
  </div>

  <!-- Style Card + Stat Tiles -->
  <div id="arch-summary-section" class="<?= $archStatus === 'done' ? '' : 'hidden' ?> space-y-4">
    <div class="neu-card p-5 space-y-3" id="arch-style-card">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div class="flex items-center gap-2 flex-wrap">
          <span class="text-xs font-bold uppercase tracking-wider text-neu-muted">Detected Style:</span>
          <h3 id="arch-style-name" class="text-lg font-display font-extrabold text-neu-fg">-</h3>
          <span id="arch-style-conf" class="neu-badge neu-badge--accent text-[11px]">-</span>
        </div>
      </div>
      <p id="arch-style-summary" class="text-xs text-neu-muted"></p>
      <div id="arch-style-candidates" class="grid grid-cols-1 md:grid-cols-3 gap-2.5 text-xs"></div>
    </div>

    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
      <div class="neu-card p-3.5 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Components</div>
        <div id="arch-stat-components" class="text-lg font-display font-extrabold text-neu-fg">0</div>
      </div>
      <div class="neu-card p-3.5 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Layers</div>
        <div id="arch-stat-layers" class="text-lg font-display font-extrabold text-neu-fg">0</div>
      </div>
      <div class="neu-card p-3.5 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Dependencies</div>
        <div id="arch-stat-deps" class="text-lg font-display font-extrabold text-neu-accent">0</div>
      </div>
      <div class="neu-card p-3.5 text-center">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Violations</div>
        <div id="arch-stat-violations" class="text-lg font-display font-extrabold text-neu-danger">0</div>
      </div>
      <div class="neu-card p-3.5 text-center col-span-2 sm:col-span-1">
        <div class="text-[10px] uppercase font-bold text-neu-muted">Modularity</div>
        <div id="arch-stat-modularity" class="text-lg font-display font-extrabold text-neu-success">N/A</div>
      </div>
    </div>
  </div>

  <!-- Diagram Controls & Workbench -->
  <div class="neu-card p-4 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
    <div class="flex items-center gap-2">
      <button type="button" class="arch-view-btn neu-tab neu-tab--active active text-xs" data-view="layers">Layered</button>
      <button type="button" class="arch-view-btn neu-tab text-xs" data-view="components">Component Graph</button>
    </div>
    <div class="flex items-center gap-1.5 text-xs">
      <button id="arch-zoom-in" type="button" class="neu-btn neu-btn--secondary py-1 px-2.5 min-h-[30px]">+</button>
      <button id="arch-zoom-out" type="button" class="neu-btn neu-btn--secondary py-1 px-2.5 min-h-[30px]">−</button>
      <button id="arch-fit" type="button" class="neu-btn neu-btn--secondary py-1 px-3 min-h-[30px]">Fit</button>
    </div>
  </div>

  <div id="arch-truncation-notice" class="hidden neu-card p-3 border-l-4 border-neu-accent text-xs text-neu-fg"></div>

  <div class="arch-workbench">
    <div class="space-y-2 min-w-0">
      <div class="neu-card p-2 arch-canvas-card overflow-hidden">
        <div id="arch-cy" class="arch-cy-surface neu-inset-deep"></div>
        <div id="arch-loader" class="hidden pointer-events-none absolute inset-0 bg-neu-bg/80 flex flex-col items-center justify-center gap-2 z-10">
          <div class="w-9 h-9 border-4 border-neu-accent/30 border-t-neu-accent rounded-full animate-spin"></div>
          <span class="text-xs font-semibold text-neu-fg">Rendering architecture...</span>
        </div>
        <div id="arch-empty" class="hidden absolute inset-0 bg-neu-bg/95 flex flex-col items-center justify-center p-6 text-center z-10 gap-2">
          <span class="text-3xl" aria-hidden="true">🏛️</span>
          <h4 id="arch-empty-title" class="text-sm font-display font-bold text-neu-fg">Architecture Not Recovered Yet</h4>
          <p id="arch-empty-desc" class="text-xs text-neu-muted max-w-sm">Click "Recover Architecture" above to group files into components and layers.</p>
          <button id="arch-empty-retry" type="button" class="hidden neu-btn neu-btn--secondary text-xs py-1 px-3">Retry</button>
        </div>
      </div>

      <!-- Legend -->
      <div class="flex items-center gap-3 flex-wrap text-[11px] text-neu-muted px-1">
        <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#6C63FF]"></span>Presentation</span>
        <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#38B2AC]"></span>API</span>
        <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#ED8936]"></span>Business</span>
        <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#3182CE]"></span>Data</span>
        <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#718096]"></span>Infrastructure</span>
        <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-full bg-[#9F7AEA]"></span>Tests</span>
        <span class="flex items-center gap-1"><span class="w-4 border-t-2 border-dashed border-[#E53E3E]"></span>Violation</span>
      </div>
    </div>

    <!-- Detail Panel -->
    <aside id="arch-detail-panel" class="neu-card p-4 arch-detail-panel arch-scroll space-y-3">
      <div class="flex items-center justify-between border-b border-black/5 pb-2">
        <h3 class="text-xs font-display font-bold uppercase tracking-wider text-neu-fg">Component Details</h3>
        <button id="arch-close-detail" type="button" class="md:hidden text-xs text-neu-muted">✕</button>
      </div>
      <div id="arch-detail-empty" class="py-10 text-center text-xs text-neu-muted">Click a component node to inspect metrics, evidence, dependencies, findings, and files.</div>
      <div id="arch-detail-body" class="hidden space-y-3 text-xs"></div>
    </aside>
  </div>

  <!-- Tabs: Components, Dependencies, Findings -->
  <div class="neu-card p-5 space-y-4">
    <div class="flex items-center gap-2 overflow-x-auto arch-scroll pb-1" role="tablist">
      <button type="button" class="arch-tab-btn neu-tab neu-tab--active active text-xs" data-tab="components">Components</button>
      <button type="button" class="arch-tab-btn neu-tab text-xs" data-tab="dependencies">Dependencies</button>
      <button type="button" class="arch-tab-btn neu-tab text-xs" data-tab="findings">Findings</button>
    </div>

    <div id="arch-tab-components" class="arch-tab-panel overflow-x-auto arch-scroll"></div>
    <div id="arch-tab-dependencies" class="arch-tab-panel hidden overflow-x-auto arch-scroll"></div>
    <div id="arch-tab-findings" class="arch-tab-panel hidden space-y-2"></div>
  </div>
</div>
