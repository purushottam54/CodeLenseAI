<?php
/**
 * Module 5: API Discovery & Explorer
 *
 * Automatically catalogue every HTTP endpoint, parameters, authentication hints,
 * and frontend consumers across supported languages and frameworks.
 */

$projectService = new ProjectService();
$apiService     = new ApiDiscoveryService();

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

$parseStatus        = $project['parse_status'] ?? 'not_started';
$apiStatus          = $project['api_status'] ?? 'not_started';
$endpointCount      = (int)($project['endpoint_count'] ?? 0);
$unmatchedCallCount = (int)($project['unmatched_call_count'] ?? 0);

// If parsing is not done yet, show required state pointing to Explorer
if ($parseStatus !== 'done'):
?>
  <div class="neu-card p-8 text-center space-y-6 max-w-2xl mx-auto">
    <div class="neu-icon-well neu-icon-well--lg text-3xl mx-auto" aria-hidden="true">🌳</div>
    <div>
      <h3 class="text-2xl font-display font-extrabold text-neu-fg">Code Parsing Required</h3>
      <p class="text-sm text-neu-muted mt-2 max-w-md mx-auto">
        API Discovery relies on AST symbol extraction, imports, and file inventories.
        Please complete parsing in the Code Explorer before discovering APIs.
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

<div class="space-y-6" id="api-module-root" data-project-id="<?= $projectId ?>" data-api-status="<?= e($apiStatus) ?>">
  <!-- Aria-live region for screen readers -->
  <div id="api-live-region" class="sr-only" aria-live="polite" aria-atomic="true"></div>

  <!-- Top Header Card: Title, Status, Action Buttons -->
  <div class="neu-card flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
    <div class="flex items-center gap-4">
      <div class="neu-icon-well neu-icon-well--lg text-2xl flex-shrink-0" aria-hidden="true">🔌</div>
      <div>
        <div class="flex items-center gap-2">
          <h2 class="text-2xl font-display font-extrabold text-neu-fg">API Discovery</h2>
          <span id="api-status-badge" class="px-2 py-0.5 text-xs font-semibold rounded-full <?= $apiStatus === 'done' ? 'bg-emerald-500/10 text-emerald-600 border border-emerald-500/30' : ($apiStatus === 'running' ? 'bg-indigo-500/10 text-indigo-600 border border-indigo-500/30 animate-pulse' : 'bg-gray-500/10 text-gray-500 border border-gray-500/20') ?>">
            <?= ucfirst($apiStatus === 'not_started' ? 'Not Started' : $apiStatus) ?>
          </span>
        </div>
        <p class="text-xs text-neu-muted mt-1">Automatic catalogue of HTTP endpoints, parameters, authentication hints, and frontend callers.</p>
      </div>
    </div>

    <div class="flex flex-wrap items-center gap-3">
      <!-- Export Options -->
      <div class="flex items-center gap-1.5" id="export-btn-group">
        <a id="btn-export-openapi" href="<?= url('api/api-export.php?project_id=' . $projectId . '&format=openapi') ?>" download class="neu-btn text-xs px-3 py-1.5 flex items-center gap-1.5" title="Export OpenAPI 3.0 JSON">
          <span>📄</span>
          <span>OpenAPI</span>
        </a>
        <a id="btn-export-csv" href="<?= url('api/api-export.php?project_id=' . $projectId . '&format=csv') ?>" download class="neu-btn text-xs px-3 py-1.5 flex items-center gap-1.5" title="Export CSV Table">
          <span>📊</span>
          <span>CSV</span>
        </a>
        <a id="btn-export-markdown" href="<?= url('api/api-export.php?project_id=' . $projectId . '&format=markdown') ?>" download class="neu-btn text-xs px-3 py-1.5 flex items-center gap-1.5" title="Export Markdown Table">
          <span>📝</span>
          <span>Markdown</span>
        </a>
      </div>

      <!-- Trigger Discovery Button -->
      <button id="btn-start-api-discovery" class="neu-btn neu-btn--primary flex items-center gap-2 text-xs">
        <span id="btn-discovery-icon">⚡</span>
        <span id="btn-discovery-text"><?= $apiStatus === 'done' ? 'Re-run Discovery' : 'Discover APIs' ?></span>
      </button>
    </div>
  </div>

  <!-- Progress Bar (shown when running) -->
  <div id="api-progress-card" class="<?= $apiStatus === 'running' ? '' : 'hidden' ?> neu-card p-5 space-y-3 border-l-4 border-neu-accent">
    <div class="flex items-center justify-between text-xs">
      <span class="font-bold text-neu-fg flex items-center gap-2">
        <span class="inline-block w-2 h-2 rounded-full bg-neu-accent animate-ping"></span>
        <span id="api-progress-stage">Scanning files...</span>
      </span>
      <span id="api-progress-percent" class="font-mono text-neu-muted">0%</span>
    </div>
    <div class="w-full h-3 neu-progress-track rounded-full overflow-hidden" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
      <div id="api-progress-bar" class="h-full bg-gradient-to-r from-neu-accent to-purple-500 rounded-full transition-all duration-300" style="width: 0%"></div>
    </div>
    <p id="api-progress-message" class="text-xs text-neu-muted truncate"></p>
  </div>

  <!-- Security Warning Banner (for unprotected write endpoints) -->
  <div id="api-warning-banner" class="hidden neu-card p-4 border-l-4 border-amber-500 bg-amber-500/10 flex items-start gap-3" role="alert">
    <span class="text-xl flex-shrink-0" aria-hidden="true">⚠️</span>
    <div class="text-xs space-y-0.5">
      <p class="font-bold text-neu-fg" id="api-warning-text"></p>
      <p class="text-neu-muted">This indicates no session, token, or auth middleware was statically detected. This is a discovery hint, not a final security verdict.</p>
    </div>
  </div>

  <!-- Stat Tiles Row -->
  <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4">
    <?php component('stat-tile', [
      'value' => number_format($endpointCount),
      'label' => 'Total Endpoints',
      'icon'  => '🔌',
      'id'    => 'stat-total-endpoints',
    ]); ?>
    <?php component('stat-tile', [
      'value' => '—',
      'label' => 'Protected Endpoints',
      'icon'  => '🔒',
      'id'    => 'stat-protected-endpoints',
    ]); ?>
    <?php component('stat-tile', [
      'value' => '—',
      'label' => 'Unprotected Endpoints',
      'icon'  => '🔓',
      'id'    => 'stat-unprotected-endpoints',
    ]); ?>
    <?php component('stat-tile', [
      'value' => '—',
      'label' => 'Frameworks Detected',
      'icon'  => '📦',
      'id'    => 'stat-frameworks-count',
    ]); ?>
    <?php component('stat-tile', [
      'value' => '—',
      'label' => 'Frontend Calls',
      'icon'  => '📞',
      'id'    => 'stat-frontend-calls',
    ]); ?>
  </div>

  <!-- Method Distribution Doughnut & Analytics Card -->
  <div id="api-analytics-card" class="neu-card p-6 space-y-4 <?= $apiStatus === 'done' ? '' : 'hidden' ?>">
    <div class="flex items-center justify-between border-b border-neu-border pb-3">
      <h3 class="text-sm font-bold font-display text-neu-fg flex items-center gap-2">
        <span>📊</span>
        <span>HTTP Method Distribution & Overview</span>
      </h3>
      <span class="text-xs text-neu-muted font-mono" id="api-summary-total"></span>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-6 items-center">
      <!-- Chart.js Canvas -->
      <div class="relative w-full h-44 flex items-center justify-center">
        <canvas id="api-methods-chart" aria-label="HTTP Method Distribution Doughnut Chart" role="img"></canvas>
      </div>

      <!-- Text Legend -->
      <div id="api-methods-legend" class="space-y-1.5 text-xs col-span-2">
        <!-- Dynamically rendered legend chips -->
      </div>
    </div>
  </div>

  <!-- Filter & Search Toolbar -->
  <div class="neu-card p-4 space-y-4" id="api-filter-bar">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <!-- Method Filter Chips -->
      <div class="flex flex-wrap items-center gap-1.5" id="method-chips" role="radiogroup" aria-label="Filter by HTTP method">
        <button type="button" class="neu-tab active px-2.5 py-1 text-xs font-semibold rounded-neu-inner" data-method="ALL">ALL</button>
        <button type="button" class="neu-tab px-2.5 py-1 text-xs font-semibold rounded-neu-inner text-[#38B2AC]" data-method="GET">GET</button>
        <button type="button" class="neu-tab px-2.5 py-1 text-xs font-semibold rounded-neu-inner text-[#6C63FF]" data-method="POST">POST</button>
        <button type="button" class="neu-tab px-2.5 py-1 text-xs font-semibold rounded-neu-inner text-[#ED8936]" data-method="PUT">PUT</button>
        <button type="button" class="neu-tab px-2.5 py-1 text-xs font-semibold rounded-neu-inner text-[#ED8936]" data-method="PATCH">PATCH</button>
        <button type="button" class="neu-tab px-2.5 py-1 text-xs font-semibold rounded-neu-inner text-[#E53E3E]" data-method="DELETE">DELETE</button>
        <button type="button" class="neu-tab px-2.5 py-1 text-xs font-semibold rounded-neu-inner text-gray-500" data-method="ANY">ANY</button>
      </div>

      <!-- Group Toggle & Unused callers toggle -->
      <div class="flex items-center gap-3 text-xs">
        <label class="flex items-center gap-1.5 cursor-pointer">
          <input type="checkbox" id="chk-no-callers" class="rounded border-gray-300 text-neu-accent focus:ring-neu-accent">
          <span class="text-neu-muted">No frontend callers</span>
        </label>
        <div class="h-4 w-px bg-neu-border"></div>
        <div class="flex items-center gap-1" id="grouping-toggle">
          <button type="button" id="btn-group-resource" class="neu-tab active px-2 py-0.5 text-xs rounded-neu-inner" title="Group by URL resource prefix">By Resource</button>
          <button type="button" id="btn-group-file" class="neu-tab px-2 py-0.5 text-xs rounded-neu-inner" title="Group by source file">By File</button>
        </div>
      </div>
    </div>

    <!-- Inputs Row -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
      <!-- Search Input -->
      <div class="relative sm:col-span-2">
        <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-neu-muted text-xs">🔍</span>
        <input type="text" id="api-search-input" placeholder="Search by path, handler, symbol, or filename..." class="neu-input pl-8 pr-3 py-1.5 text-xs w-full">
      </div>

      <!-- Auth Filter Select -->
      <div>
        <select id="api-auth-filter" class="neu-select py-1.5 text-xs w-full">
          <option value="">All Auth Requirements</option>
          <option value="yes">🔒 Protected Only</option>
          <option value="no">🔓 Unprotected Only</option>
          <option value="unknown">❓ Unknown Auth</option>
        </select>
      </div>
    </div>
  </div>

  <!-- Navigation Tabs: Endpoints, Frontend Calls, By File, Unused Endpoints -->
  <div class="flex items-center gap-2 border-b border-neu-border pb-1 overflow-x-auto" role="tablist">
    <button type="button" role="tab" aria-selected="true" id="tab-btn-endpoints" class="neu-tab active px-4 py-2 text-xs font-bold rounded-t-neu-inner flex items-center gap-2">
      <span>🔌</span>
      <span>Endpoints</span>
      <span id="tab-count-endpoints" class="px-1.5 py-0.2 rounded-full text-[10px] bg-black/5 opacity-70">0</span>
    </button>
    <button type="button" role="tab" aria-selected="false" id="tab-btn-calls" class="neu-tab px-4 py-2 text-xs font-bold rounded-t-neu-inner flex items-center gap-2">
      <span>📞</span>
      <span>Frontend Calls</span>
      <span id="tab-count-calls" class="px-1.5 py-0.2 rounded-full text-[10px] bg-black/5 opacity-70">0</span>
    </button>
    <button type="button" role="tab" aria-selected="false" id="tab-btn-files" class="neu-tab px-4 py-2 text-xs font-bold rounded-t-neu-inner flex items-center gap-2">
      <span>📂</span>
      <span>By File</span>
    </button>
    <button type="button" role="tab" aria-selected="false" id="tab-btn-unused" class="neu-tab px-4 py-2 text-xs font-bold rounded-t-neu-inner flex items-center gap-2">
      <span>💤</span>
      <span>Unused Endpoints</span>
    </button>
  </div>

  <!-- ── Tab View 1: Main Endpoints & Detail Panel ──────────────────── -->
  <div id="view-endpoints" class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
    <!-- Left / Center: Endpoint List -->
    <div class="lg:col-span-7 xl:col-span-8 space-y-4">
      <div id="endpoints-list-container" class="space-y-4" role="region" aria-label="Discovered Endpoints List">
        <!-- Rendered by api-discovery.js -->
        <div class="neu-card p-8 text-center text-neu-muted text-xs">
          Loading endpoint catalogue...
        </div>
      </div>

      <!-- Pagination Controls -->
      <div id="api-pagination" class="hidden neu-card p-3 flex items-center justify-between text-xs">
        <span id="pagination-info" class="text-neu-muted"></span>
        <div class="flex items-center gap-2">
          <button type="button" id="btn-page-prev" class="neu-btn text-xs px-2.5 py-1">Previous</button>
          <button type="button" id="btn-page-next" class="neu-btn text-xs px-2.5 py-1">Next</button>
        </div>
      </div>
    </div>

    <!-- Right Side: Endpoint Detail Sheet -->
    <div class="lg:col-span-5 xl:col-span-4 sticky top-6">
      <div id="endpoint-detail-panel" class="neu-card p-6 space-y-5" role="region" aria-label="Endpoint Details">
        <div class="text-center py-8 text-neu-muted text-xs">
          <span class="text-2xl block mb-2" aria-hidden="true">👆</span>
          Select an endpoint to inspect parameters, caller sites, and copy cURL requests.
        </div>
      </div>
    </div>
  </div>

  <!-- ── Tab View 2: Frontend Calls ────────────────────────────────── -->
  <div id="view-calls" class="hidden space-y-6">
    <div class="neu-card p-5 space-y-4">
      <div class="flex items-center justify-between">
        <h3 class="font-bold font-display text-sm text-neu-fg flex items-center gap-2">
          <span>📞</span>
          <span>Detected Frontend Client Calls (fetch, axios, XHR, jQuery)</span>
        </h3>
        <div class="flex items-center gap-2 text-xs">
          <button type="button" class="neu-tab active px-2.5 py-1 rounded-neu-inner" data-call-filter="all">All Calls</button>
          <button type="button" class="neu-tab px-2.5 py-1 rounded-neu-inner" data-call-filter="matched">Matched</button>
          <button type="button" class="neu-tab px-2.5 py-1 rounded-neu-inner" data-call-filter="unmatched">Unmatched</button>
          <button type="button" class="neu-tab px-2.5 py-1 rounded-neu-inner" data-call-filter="external">External APIs</button>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full text-left text-xs border-collapse" role="table">
          <thead>
            <tr class="border-b border-neu-border text-neu-muted">
              <th class="py-2.5 px-3">Status</th>
              <th class="py-2.5 px-3">Client</th>
              <th class="py-2.5 px-3">Method</th>
              <th class="py-2.5 px-3">Raw Request URL</th>
              <th class="py-2.5 px-3">Matched Endpoint</th>
              <th class="py-2.5 px-3">Source Location</th>
            </tr>
          </thead>
          <tbody id="calls-table-body" class="divide-y divide-neu-border">
            <!-- Rendered by JS -->
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- ── Tab View 3: By File ───────────────────────────────────────── -->
  <div id="view-files" class="hidden space-y-4">
    <div class="neu-card p-5 space-y-4">
      <h3 class="font-bold font-display text-sm text-neu-fg flex items-center gap-2">
        <span>📂</span>
        <span>Endpoints Grouped by File</span>
      </h3>
      <div id="by-file-container" class="space-y-4">
        <!-- Rendered by JS -->
      </div>
    </div>
  </div>

  <!-- ── Tab View 4: Unused Endpoints ──────────────────────────────── -->
  <div id="view-unused" class="hidden space-y-4">
    <div class="neu-card p-5 space-y-4">
      <div class="border-b border-neu-border pb-3">
        <h3 class="font-bold font-display text-sm text-neu-fg flex items-center gap-2">
          <span>💤</span>
          <span>Uncalled Project Endpoints</span>
        </h3>
        <p class="text-xs text-neu-muted mt-1">
          These endpoints have no detected callers in the local frontend code. Note: they may still be actively consumed by external integrations, mobile clients, or cron jobs.
        </p>
      </div>
      <div id="unused-container" class="space-y-3">
        <!-- Rendered by JS -->
      </div>
    </div>
  </div>

</div>
