<?php
/**
 * Module: Project Overview
 *
 * Displays codebase metadata, source origin (ZIP vs Git branch/commit),
 * live stat tiles (files, lines, size), language detection profile (primary language card,
 * Chart.js doughnut chart, legend list, unsupported warning banner),
 * framework and build tool badges, other file types, and extension breakdown.
 */

$projectService = new ProjectService();
$languageService = new LanguageService();

$projectId = isset($_GET['id']) ? (int)$_GET['id'] : 1;
$project = $projectService->getProject($projectId);

if (!$project):
?>
  <div class="neu-card">
    <?php component('empty-state', [
      'icon'        => '📂',
      'title'       => 'Project Not Found',
      'description' => "Could not locate project #{$projectId} in the database. It may have been deleted.",
      'action'      => '<a href="' . url('project.php?module=upload') . '" class="neu-btn neu-btn--primary">Create New Project</a>',
    ]); ?>
  </div>
<?php
else:
  $fileCount = (int)$project['file_count'];
  $totalLines = (int)$project['total_lines'];
  $totalBytes = (int)$project['total_size_bytes'];
  $status = $project['status'];
  $errorMessage = $project['error_message'];
  $sourceType = $project['source_type'];
  $commitHash = $project['commit_hash'];

  // Format bytes helper
  function format_size(int $bytes): string {
      if ($bytes === 0) return '0 B';
      $units = ['B', 'KB', 'MB', 'GB'];
      $i = floor(log($bytes, 1024));
      return round($bytes / pow(1024, $i), 1) . ' ' . ($units[$i] ?? 'B');
  }

  $extensions = $projectService->getExtensionBreakdown($projectId);

  // AST Parsing Metrics
  $parseStatus = $project['parse_status'] ?? 'not_started';
  $symbolCount = (int)($project['symbol_count'] ?? 0);
  $totalClasses = 0;
  if ($parseStatus === 'done') {
      try {
          $stmtCls = Database::connect()->prepare("SELECT COUNT(*) FROM code_symbols WHERE project_id = ? AND kind IN ('class', 'interface', 'trait')");
          $stmtCls->execute([$projectId]);
          $totalClasses = (int)$stmtCls->fetchColumn();
      } catch (Throwable) {}
  }

  // Dependency Graph Metrics (Module 4)
  $graphStatus = $project['graph_status'] ?? 'not_started';
  $edgeCount = (int)($project['edge_count'] ?? 0);
  $cycleCount = (int)($project['cycle_count'] ?? 0);

  // API Discovery Metrics (Module 5)
  $apiStatus = $project['api_status'] ?? 'not_started';
  $endpointCount = (int)($project['endpoint_count'] ?? 0);
  $unprotectedWriteCount = 0;

  // Architecture Recovery Metrics (Module 6)
  $archStatus = $project['arch_status'] ?? 'not_started';
  $archComponentCount = (int)($project['arch_component_count'] ?? 0);
  $archStyle = $project['arch_style'] ?? null;
  if ($apiStatus === 'done') {
      try {
          $stmtW = Database::connect()->prepare("SELECT COUNT(*) FROM api_endpoints WHERE project_id = ? AND auth_required = 'no' AND http_method IN ('POST','PUT','PATCH','DELETE')");
          $stmtW->execute([$projectId]);
          $unprotectedWriteCount = (int)$stmtW->fetchColumn();
      } catch (Throwable) {}
  }

  // Fetch Language & Framework Data
  $langSummary = null;
  $langError = null;
  try {
      $langSummary = $languageService->getLanguageSummary($projectId);
  } catch (Throwable $e) {
      $langError = $e->getMessage();
  }

  $primaryLang = $langSummary['primary_language'] ?? ($project['primary_language'] ?? 'Unknown');
  $isSupported = $langSummary['is_supported'] ?? is_language_supported($primaryLang);
  $sourceLanguages = $langSummary['source_languages'] ?? [];
  $otherLanguages = $langSummary['other_languages'] ?? [];
  $groupedFrameworks = $langSummary['grouped_frameworks'] ?? [];
  $hasLanguages = !empty($langSummary['languages']);

  // Find primary language row stats
  $primaryRow = null;
  foreach ($sourceLanguages as $sl) {
      if (!empty($sl['is_primary'])) {
          $primaryRow = $sl;
          break;
      }
  }
  if (!$primaryRow && !empty($sourceLanguages)) {
      $primaryRow = $sourceLanguages[0];
  }
?>

<div class="space-y-8" id="overview-module-root" data-project-id="<?= $projectId ?>">
  <!-- Aria-live region for accessibility notifications -->
  <div id="overview-live-region" class="sr-only" aria-live="polite" aria-atomic="true"></div>

  <!-- Status Failure Banner (if project ingestion failed) -->
  <?php if ($status === 'failed' && $errorMessage): ?>
    <div class="neu-card p-5 border-l-4 border-neu-danger bg-red-50/20" role="alert">
      <div class="flex items-start gap-4">
        <div class="neu-icon-well neu-icon-well--sm text-neu-danger flex-shrink-0" aria-hidden="true">✕</div>
        <div>
          <h3 class="font-display font-bold text-base text-neu-danger">Ingestion / Analysis Failed</h3>
          <p class="text-sm text-neu-fg mt-1"><?= e($errorMessage) ?></p>
          <div class="mt-3">
            <a href="<?= url('project.php?id=' . $projectId . '&module=upload') ?>" class="neu-btn neu-btn--secondary text-xs">
              Retry Upload
            </a>
          </div>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <!-- Top Overview Card: Name, Source Origin, and Status -->
  <div class="neu-card flex flex-col md:flex-row items-start md:items-center justify-between gap-6">
    <div class="flex items-center gap-4">
      <div class="neu-icon-well neu-icon-well--lg flex-shrink-0" aria-hidden="true">
        <?= ($sourceType === 'github') ? '🐙' : '🗜️' ?>
      </div>
      <div>
        <div class="flex items-center gap-2 flex-wrap">
          <h2 class="text-2xl font-display font-extrabold text-neu-fg"><?= e($project['name']) ?></h2>
          <?php
          $statusVariant = match ($status) {
              'uploaded', 'ready' => 'success',
              'failed'            => 'danger',
              'analyzing'         => 'warning',
              default             => 'default',
          };
          component('badge', [
              'label'   => ucfirst($status),
              'variant' => $statusVariant,
          ]);
          ?>
        </div>

        <!-- Source Origin Details -->
        <div class="flex items-center gap-3 text-xs text-neu-muted mt-2 flex-wrap">
          <?php if ($sourceType === 'github'): ?>
            <span>Source:</span>
            <a href="<?= e($project['source_url']) ?>" target="_blank" rel="noopener noreferrer" class="text-neu-accent font-semibold hover:underline">
              <?= e($project['source_url']) ?>
            </a>
            <span>•</span>
            <span class="font-semibold text-neu-fg">Branch: <?= e($project['branch'] ?? 'main') ?></span>
            <?php if ($commitHash): ?>
              <span>•</span>
              <span class="font-mono bg-black/5 px-2 py-0.5 rounded text-[11px]" title="Git commit SHA">
                <?= e(substr($commitHash, 0, 8)) ?>
              </span>
            <?php endif; ?>
          <?php else: ?>
            <span>Source: ZIP Archive</span>
            <?php if (!empty($project['source_url'])): ?>
              <span class="font-mono bg-black/5 px-2 py-0.5 rounded text-[11px]"><?= e($project['source_url']) ?></span>
            <?php endif; ?>
          <?php endif; ?>
          <span>•</span>
          <span>Created <?= date('M j, Y H:i', strtotime($project['created_at'])) ?></span>
        </div>
      </div>
    </div>

    <!-- Quick action links -->
    <div class="flex items-center gap-3 flex-wrap">
      <a href="<?= url('project.php?id=' . $projectId . '&module=explorer') ?>" class="neu-btn neu-btn--primary">
        Explore Code
      </a>
      <a href="<?= url('project.php?id=' . $projectId . '&module=upload') ?>" class="neu-btn neu-btn--secondary" title="Re-upload or re-clone">
        Re-import
      </a>
    </div>
  </div>

  <!-- Stat Tiles Grid -->
  <div class="grid grid-cols-1 sm:grid-cols-2 <?= ($graphStatus === 'done') ? 'lg:grid-cols-4' : (($parseStatus === 'done') ? 'lg:grid-cols-6' : 'lg:grid-cols-4') ?> gap-6">
    <?php component('stat-tile', [
      'value' => number_format($fileCount),
      'label' => 'Total Files',
      'icon'  => '📄',
    ]); ?>
    <?php component('stat-tile', [
      'value' => number_format($totalLines),
      'label' => 'Total Lines',
      'icon'  => '📜',
    ]); ?>
    <?php component('stat-tile', [
      'value' => format_size($totalBytes),
      'label' => 'Uncompressed Size',
      'icon'  => '💾',
    ]); ?>
    <?php component('stat-tile', [
      'value' => count($extensions) . ' types',
      'label' => 'Detected Extensions',
      'icon'  => '🏷️',
    ]); ?>
    <?php if ($parseStatus === 'done'): ?>
      <?php component('stat-tile', [
        'value' => number_format($symbolCount),
        'label' => 'Total Symbols',
        'icon'  => '🧩',
      ]); ?>
      <?php component('stat-tile', [
        'value' => number_format($totalClasses),
        'label' => 'Total Classes',
        'icon'  => '🏛️',
      ]); ?>
    <?php endif; ?>
    <?php if ($graphStatus === 'done'): ?>
      <?php component('stat-tile', [
        'value' => number_format($edgeCount),
        'label' => 'Dependency Edges',
        'icon'  => '🕸️',
      ]); ?>
      <?php component('stat-tile', [
        'value' => number_format($cycleCount),
        'label' => 'Circular Dependencies',
        'icon'  => '🔄',
      ]); ?>
    <?php endif; ?>
    <?php if ($apiStatus === 'done'): ?>
      <?php component('stat-tile', [
        'value' => number_format($endpointCount),
        'label' => 'Discovered Endpoints',
        'icon'  => '🔌',
      ]); ?>
      <?php component('stat-tile', [
        'value' => number_format($unprotectedWriteCount),
        'label' => 'Unprotected Write APIs',
        'icon'  => '⚠️',
      ]); ?>
    <?php endif; ?>
    <?php if ($archStatus === 'done'): ?>
      <?php component('stat-tile', [
        'value' => $archComponentCount . ' (' . ($archStyle ?: 'Mixed') . ')',
        'label' => 'Architecture',
        'icon'  => '🏛️',
      ]); ?>
    <?php endif; ?>
  </div>

  <!-- Code Parsing CTA Banner (Module 3) -->
  <?php if ($parseStatus === 'not_started'): ?>
    <div class="neu-card p-6 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 border-l-4 border-neu-accent">
      <div class="flex items-center gap-4">
        <div class="neu-icon-well neu-icon-well--lg text-2xl flex-shrink-0" aria-hidden="true">🌳</div>
        <div>
          <h4 class="text-base font-display font-bold text-neu-fg">Code Structure AST Parsing Ready</h4>
          <p class="text-xs text-neu-muted mt-0.5">Extract classes, methods, functions, call sites, and imports with Tree-sitter for detailed codebase understanding.</p>
        </div>
      </div>
      <a href="<?= url('project.php?id=' . $projectId . '&module=explorer') ?>" class="neu-btn neu-btn--primary flex-shrink-0 text-xs">
        Parse Codebase in Explorer &rarr;
      </a>
    </div>
  <?php endif; ?>

  <!-- Dependency Graph CTA Banner (Module 4) -->
  <?php if ($parseStatus === 'done' && $graphStatus === 'not_started'): ?>
    <div class="neu-card p-6 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 border-l-4 border-neu-accent">
      <div class="flex items-center gap-4">
        <div class="neu-icon-well neu-icon-well--lg text-2xl flex-shrink-0" aria-hidden="true">🕸️</div>
        <div>
          <h4 class="text-base font-display font-bold text-neu-fg">Build Dependency Graph</h4>
          <p class="text-xs text-neu-muted mt-0.5">Resolve import and call relationships, detect circular dependencies, external libraries, and compute network metrics.</p>
        </div>
      </div>
      <a href="<?= url('project.php?id=' . $projectId . '&module=dependency-graph') ?>" class="neu-btn neu-btn--primary flex-shrink-0 text-xs">
        Build Graph in Dependency Graph &rarr;
      </a>
    </div>
  <?php endif; ?>

  <!-- API Discovery CTA Banner (Module 5) -->
  <?php if ($parseStatus === 'done' && $apiStatus === 'not_started'): ?>
    <div class="neu-card p-6 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 border-l-4 border-neu-accent">
      <div class="flex items-center gap-4">
        <div class="neu-icon-well neu-icon-well--lg text-2xl flex-shrink-0" aria-hidden="true">🔌</div>
        <div>
          <h4 class="text-base font-display font-bold text-neu-fg">Discover API Endpoints</h4>
          <p class="text-xs text-neu-muted mt-0.5">Automatically discover HTTP routes, controllers, request payloads, auth requirements, and frontend consumers.</p>
        </div>
      </div>
      <a href="<?= url('project.php?id=' . $projectId . '&module=api-discovery') ?>" class="neu-btn neu-btn--primary flex-shrink-0 text-xs">
        Discover APIs in API Explorer &rarr;
      </a>
    </div>
  <?php endif; ?>

  <!-- Architecture Recovery CTA Banner (Module 6) -->
  <?php if ($parseStatus === 'done' && $archStatus === 'not_started'): ?>
    <div class="neu-card p-6 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 border-l-4 border-neu-accent">
      <div class="flex items-center gap-4">
        <div class="neu-icon-well neu-icon-well--lg text-2xl flex-shrink-0" aria-hidden="true">🏛️</div>
        <div>
          <h4 class="text-base font-display font-bold text-neu-fg">Recover System Architecture</h4>
          <p class="text-xs text-neu-muted mt-0.5">Group modules into architectural layers, detect style (MVC, Layered, SPA+API), and flag boundary violations.</p>
        </div>
      </div>
      <a href="<?= url('project.php?id=' . $projectId . '&module=architecture') ?>" class="neu-btn neu-btn--primary flex-shrink-0 text-xs">
        Recover Architecture &rarr;
      </a>
    </div>
  <?php endif; ?>

  <!-- ── MODULE 2: LANGUAGE & FRAMEWORK DETECTION ────────────────── -->

  <!-- Unsupported Warning Banner (if primary language is detected but not fully supported) -->
  <div id="unsupported-language-banner" class="<?= ($primaryLang !== 'Unknown' && !$isSupported) ? '' : 'hidden' ?> neu-card p-4 border-l-4 border-neu-warning bg-amber-500/10" role="alert">
    <div class="flex items-center gap-3">
      <div class="neu-icon-well neu-icon-well--sm text-neu-warning flex-shrink-0" aria-hidden="true">⚠️</div>
      <div class="text-sm text-neu-fg">
        <strong class="font-display font-bold">Limited Analysis Notice:</strong>
        Full analysis is currently available for Python, JavaScript, TypeScript and PHP.
        <span id="unsupported-lang-name" class="font-semibold text-neu-fg"><?= e($primaryLang) ?></span> is detected in preview mode.
      </div>
    </div>
  </div>

  <!-- Section Header with Re-Run Action -->
  <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 pt-2">
    <div>
      <h3 class="text-xl font-display font-extrabold text-neu-fg flex items-center gap-2">
        <span>Languages & Frameworks</span>
        <span class="neu-badge neu-badge--accent text-xs">Module 2</span>
      </h3>
      <p class="text-xs text-neu-muted mt-1">Automatic detection of programming languages, lines distribution, and frameworks.</p>
    </div>

    <div>
      <button id="btn-rerun-detection"
              type="button"
              class="neu-btn neu-btn--secondary flex items-center gap-2 text-xs focus:ring-2 focus:ring-neu-accent"
              title="Re-run language and framework detection engine">
        <span id="rerun-spinner" class="hidden inline-block animate-spin" aria-hidden="true">🔄</span>
        <span id="rerun-icon" aria-hidden="true">⚡</span>
        <span id="rerun-label">Re-run Detection</span>
      </button>
    </div>
  </div>

  <!-- Detection Error / Empty State -->
  <?php if (!$hasLanguages): ?>
    <div id="language-empty-state" class="neu-card p-8 text-center space-y-4">
      <div class="neu-icon-well neu-icon-well--lg mx-auto text-3xl" aria-hidden="true">🔍</div>
      <div class="max-w-md mx-auto">
        <h4 class="font-display font-bold text-lg text-neu-fg">No Languages Detected Yet</h4>
        <p class="text-sm text-neu-muted mt-1">
          <?= $langError ? "Detection encountered an issue: " . e($langError) : "The codebase has not been analyzed for languages and frameworks yet." ?>
        </p>
      </div>
      <div>
        <button id="btn-initial-detection" type="button" class="neu-btn neu-btn--primary text-sm">
          Run Language Detection
        </button>
      </div>
    </div>
  <?php endif; ?>

  <div id="language-content-wrapper" class="<?= $hasLanguages ? '' : 'hidden' ?> space-y-8">
    <!-- Primary Language Card (Big Extruded Card) -->
    <div class="neu-card flex flex-col md:flex-row items-start md:items-center justify-between gap-6 p-6">
      <div class="flex items-center gap-5">
        <div id="primary-lang-icon"
             class="neu-icon-well neu-icon-well--lg flex-shrink-0 font-display font-extrabold text-2xl text-neu-accent shadow-neu-inset-deep"
             aria-hidden="true">
          <?= e(strtoupper(substr($primaryLang, 0, 2))) ?>
        </div>
        <div>
          <div class="text-xs uppercase tracking-wider text-neu-muted font-bold">Primary Language</div>
          <div class="flex items-center gap-3 mt-1 flex-wrap">
            <h3 id="primary-lang-name" class="text-2xl font-display font-extrabold text-neu-fg">
              <?= e($primaryLang) ?>
            </h3>
            <span id="primary-lang-badge" class="neu-badge <?= $isSupported ? 'neu-badge--accent' : 'neu-badge--default' ?> text-xs">
              <?= $isSupported ? 'Full Support' : 'Detected Only' ?>
            </span>
          </div>
          <p id="primary-lang-stats" class="text-xs text-neu-muted mt-1">
            <?= number_format((int)($primaryRow['total_lines'] ?? 0)) ?> source lines • <?= number_format((int)($primaryRow['file_count'] ?? 0)) ?> files
          </p>
        </div>
      </div>
      <div class="text-left md:text-right flex flex-col items-start md:items-end">
        <span id="primary-lang-percentage" class="text-3xl font-display font-extrabold text-neu-accent">
          <?= number_format((float)($primaryRow['percentage'] ?? 0), 1) ?>%
        </span>
        <span class="text-xs text-neu-muted">of source codebase lines</span>
      </div>
    </div>

    <!-- Language Breakdown Card (Doughnut Chart + Legend Table) -->
    <div class="neu-card space-y-6">
      <div class="flex items-center justify-between">
        <div>
          <h4 class="text-lg font-display font-bold text-neu-fg">Source Language Breakdown</h4>
          <p class="text-xs text-neu-muted mt-0.5">Calculated by lines of code across source languages only.</p>
        </div>
        <span id="source-lang-count-badge" class="text-xs font-semibold text-neu-muted">
          <?= count($sourceLanguages) ?> source language<?= count($sourceLanguages) === 1 ? '' : 's' ?>
        </span>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-center">
        <!-- Chart.js Doughnut Container inside Extruded Card -->
        <div class="lg:col-span-5 flex flex-col items-center justify-center p-4">
          <div class="relative w-56 h-56 max-w-full">
            <canvas id="language-donut-chart" role="img" aria-label="Language distribution doughnut chart"></canvas>
          </div>
        </div>

        <!-- Legend Table (Accessible Text Alternative) -->
        <div class="lg:col-span-7">
          <div class="neu-table-wrap">
            <table class="neu-table" aria-label="Source Language Breakdown Table" id="source-languages-table">
              <thead>
                <tr>
                  <th>Language</th>
                  <th>Files</th>
                  <th>Lines</th>
                  <th>Share</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody id="source-languages-tbody">
                <?php foreach ($sourceLanguages as $row): ?>
                  <?php
                  $langName = $row['language'];
                  $pct = (float)$row['percentage'];
                  $isSupp = !empty($row['is_supported']);
                  $isPrim = !empty($row['is_primary']);
                  ?>
                  <tr>
                    <td class="font-display font-bold text-sm text-neu-fg">
                      <div class="flex items-center gap-2">
                        <span><?= e($langName) ?></span>
                        <?php if ($isPrim): ?>
                          <span class="text-[10px] uppercase font-bold px-1.5 py-0.5 rounded bg-neu-accent/10 text-neu-accent">Primary</span>
                        <?php endif; ?>
                      </div>
                    </td>
                    <td class="font-mono text-sm"><?= number_format((int)$row['file_count']) ?></td>
                    <td class="font-mono text-xs text-neu-muted"><?= number_format((int)$row['total_lines']) ?></td>
                    <td>
                      <div class="flex items-center gap-2">
                        <div class="neu-progress w-20 h-2">
                          <div class="neu-progress__bar" style="width: <?= min(100, $pct) ?>%;"></div>
                        </div>
                        <span class="text-xs font-mono font-semibold text-neu-fg"><?= number_format($pct, 1) ?>%</span>
                      </div>
                    </td>
                    <td>
                      <?php if ($isSupp): ?>
                        <span class="neu-badge neu-badge--accent text-[11px]">Full Support</span>
                      <?php else: ?>
                        <span class="neu-badge neu-badge--default text-[11px]">Detected Only</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

    <!-- Non-source files (markup/config/data/docs) collapsed section -->
    <details id="other-files-details" class="neu-card group p-5 cursor-pointer <?= empty($otherLanguages) ? 'hidden' : '' ?>">
      <summary class="flex items-center justify-between font-display font-bold text-base text-neu-fg list-none select-none">
        <div class="flex items-center gap-2">
          <span>📄</span>
          <span>Other File Types (Config, Markup, Styles, Docs)</span>
          <span id="other-lang-count" class="neu-badge neu-badge--default text-xs"><?= count($otherLanguages) ?></span>
        </div>
        <span class="text-neu-muted transition-transform group-open:rotate-180">▼</span>
      </summary>
      <div class="mt-4 pt-4 border-t border-black/5 neu-table-wrap">
        <p class="text-xs text-neu-muted mb-3">These file types are tracked for inventory and build configuration, but excluded from primary source language calculation.</p>
        <table class="neu-table" aria-label="Non-Source File Types Table">
          <thead>
            <tr>
              <th>Format / Type</th>
              <th>Files</th>
              <th>Total Lines</th>
              <th>Total Size</th>
            </tr>
          </thead>
          <tbody id="other-languages-tbody">
            <?php foreach ($otherLanguages as $row): ?>
              <tr>
                <td class="font-display font-semibold text-sm text-neu-fg">
                  <?= e($row['language']) ?>
                </td>
                <td class="font-mono text-sm"><?= number_format((int)$row['file_count']) ?></td>
                <td class="font-mono text-xs text-neu-muted"><?= number_format((int)$row['total_lines']) ?></td>
                <td class="font-mono text-xs text-neu-muted"><?= format_size((int)$row['total_bytes']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </details>

    <!-- Frameworks & Tools Grid -->
    <div class="neu-card space-y-6">
      <div class="flex items-center justify-between">
        <div>
          <h4 class="text-lg font-display font-bold text-neu-fg">Frameworks & Build Tools</h4>
          <p class="text-xs text-neu-muted mt-0.5">Identified via project manifests, configuration trees, and build definitions.</p>
        </div>
        <span id="frameworks-total-count" class="text-xs font-semibold text-neu-muted">
          <?= count($langSummary['frameworks'] ?? []) ?> detected
        </span>
      </div>

      <div id="frameworks-container" class="space-y-6">
        <?php
        $typeLabels = [
            'framework'       => ['label' => 'Frameworks', 'icon' => '⚡'],
            'build_tool'      => ['label' => 'Build Tools & Bundlers', 'icon' => '🛠️'],
            'database'        => ['label' => 'Databases & ORM', 'icon' => '🗄️'],
            'testing'         => ['label' => 'Testing Suites', 'icon' => '🧪'],
            'package_manager' => ['label' => 'Package Managers & Containers', 'icon' => '📦'],
            'library'         => ['label' => 'Libraries & Utilities', 'icon' => '📚'],
        ];

        $hasAnyFramework = !empty($langSummary['frameworks']);
        ?>

        <?php if (!$hasAnyFramework): ?>
          <div id="no-frameworks-msg" class="text-center py-6 text-sm text-neu-muted">
            No specific frameworks or manifest configurations identified.
          </div>
        <?php else: ?>
          <?php foreach ($typeLabels as $typeKey => $meta): ?>
            <?php
            $items = $groupedFrameworks[$typeKey] ?? [];
            if (empty($items)) continue;
            ?>
            <div class="space-y-3">
              <h5 class="text-xs font-bold uppercase tracking-wider text-neu-muted flex items-center gap-1.5">
                <span><?= $meta['icon'] ?></span>
                <span><?= e($meta['label']) ?></span>
                <span class="text-[10px] font-normal text-neu-muted">(<?= count($items) ?>)</span>
              </h5>
              <div class="flex flex-wrap gap-3">
                <?php foreach ($items as $fw): ?>
                  <?php
                  $tooltip = 'Evidence: ' . $fw['evidence'];
                  if (!empty($fw['version'])) {
                      $tooltip .= ' (' . $fw['version'] . ')';
                  }
                  ?>
                  <div class="neu-card-sm flex items-center gap-2 px-3 py-2 rounded-neu-inner text-xs font-display font-bold text-neu-fg select-none transition-transform hover:-translate-y-0.5 cursor-help"
                       title="<?= e($tooltip) ?>"
                       tabindex="0"
                       role="note"
                       aria-label="<?= e($fw['name'] . ': ' . $tooltip) ?>">
                    <span><?= e($fw['name']) ?></span>
                    <?php if (!empty($fw['version'])): ?>
                      <span class="font-mono text-[10px] font-normal text-neu-muted px-1.5 py-0.5 rounded bg-black/5">
                        v<?= e($fw['version']) ?>
                      </span>
                    <?php endif; ?>
                    <span class="text-[10px] text-neu-accent font-mono ml-0.5 opacity-70">
                      <?= e($fw['evidence']) ?>
                    </span>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Extension Breakdown Section (From Module 1) -->
  <div class="neu-card space-y-6">
    <div class="flex items-center justify-between">
      <div>
        <h3 class="text-lg font-display font-bold text-neu-fg">File Extension Inventory</h3>
        <p class="text-xs text-neu-muted mt-0.5">Physical distribution of files and lines across file extensions.</p>
      </div>
      <span class="text-xs font-semibold text-neu-muted">
        <?= count($extensions) ?> unique extensions
      </span>
    </div>

    <?php if (empty($extensions)): ?>
      <div class="text-center py-8 text-sm text-neu-muted">
        No files indexed for this project yet.
      </div>
    <?php else: ?>
      <div class="neu-table-wrap">
        <table class="neu-table" aria-label="Extension Breakdown">
          <thead>
            <tr>
              <th>Extension</th>
              <th>Files</th>
              <th>Share</th>
              <th>Total Lines</th>
              <th>Total Size</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($extensions as $extRow): ?>
              <?php
              $extName = $extRow['ext'];
              $cnt = (int)$extRow['count'];
              $share = ($fileCount > 0) ? round(($cnt / $fileCount) * 100, 1) : 0;
              ?>
              <tr>
                <td class="font-mono font-bold text-sm text-neu-fg">
                  <span class="neu-badge neu-badge--default text-xs uppercase">
                    .<?= e($extName) ?>
                  </span>
                </td>
                <td class="font-mono text-sm font-semibold">
                  <?= number_format($cnt) ?>
                </td>
                <td>
                  <div class="flex items-center gap-3">
                    <div class="neu-progress w-28 sm:w-36 h-2">
                      <div class="neu-progress__bar" style="width: <?= min(100, $share) ?>%;"></div>
                    </div>
                    <span class="text-xs font-mono text-neu-muted"><?= $share ?>%</span>
                  </div>
                </td>
                <td class="font-mono text-xs text-neu-muted">
                  <?= number_format((int)$extRow['total_lines']) ?> lines
                </td>
                <td class="font-mono text-xs text-neu-muted">
                  <?= format_size((int)$extRow['total_size']) ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
