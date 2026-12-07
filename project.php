<?php
/**
 * Project Workspace Shell
 * Displays project header, grouped module tabs, and includes the selected module file.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$projectId = isset($_GET['id']) ? (int)$_GET['id'] : 1;
$currentModule = $_GET['module'] ?? 'overview';

// Whitelist of valid module slugs mapped to metadata
$availableModules = [
    'overview' => [
        'label' => 'Overview',
        'group' => 'General',
        'icon'  => '🧭',
        'file'  => 'overview.php',
    ],
    // Input Group
    'upload' => [
        'label' => 'Upload',
        'group' => 'Input',
        'icon'  => '📦',
        'file'  => 'upload.php',
    ],
    'explorer' => [
        'label' => 'Explorer',
        'group' => 'Input',
        'icon'  => '📂',
        'file'  => 'explorer.php',
    ],
    // Structure Group
    'architecture' => [
        'label' => 'Architecture',
        'group' => 'Structure',
        'icon'  => '🏛️',
        'file'  => 'architecture.php',
    ],
    'dependency-graph' => [
        'label' => 'Dependency Graph',
        'group' => 'Structure',
        'icon'  => '🕸️',
        'file'  => 'dependency-graph.php',
    ],
    'uml' => [
        'label' => 'UML',
        'group' => 'Structure',
        'icon'  => '📊',
        'file'  => 'uml.php',
    ],
    'api-discovery' => [
        'label' => 'API Discovery',
        'group' => 'Structure',
        'icon'  => '🔌',
        'file'  => 'api-discovery.php',
    ],
    'database' => [
        'label' => 'Database',
        'group' => 'Structure',
        'icon'  => '🗄️',
        'file'  => 'database.php',
    ],
    // Intelligence Group
    'ask-ai' => [
        'label' => 'Ask AI',
        'group' => 'Intelligence',
        'icon'  => '🤖',
        'file'  => 'ask-ai.php',
    ],
    'tech-debt' => [
        'label' => 'Tech Debt',
        'group' => 'Intelligence',
        'icon'  => '💳',
        'file'  => 'tech-debt.php',
    ],
    'performance' => [
        'label' => 'Performance',
        'group' => 'Intelligence',
        'icon'  => '⚡',
        'file'  => 'performance.php',
    ],
    'security' => [
        'label' => 'Security',
        'group' => 'Intelligence',
        'icon'  => '🛡️',
        'file'  => 'security.php',
    ],
    'quality-score' => [
        'label' => 'Quality Score',
        'group' => 'Intelligence',
        'icon'  => '🏆',
        'file'  => 'quality-score.php',
    ],
    'refactoring' => [
        'label' => 'Refactoring',
        'group' => 'Intelligence',
        'icon'  => '🔄',
        'file'  => 'refactoring.php',
    ],
    'timeline' => [
        'label' => 'Timeline',
        'group' => 'Intelligence',
        'icon'  => '⏳',
        'file'  => 'timeline.php',
    ],
];

// Fallback to overview if invalid
if (!array_key_exists($currentModule, $availableModules)) {
    $currentModule = 'overview';
}

$activeModuleData = $availableModules[$currentModule];

$isNewProject = ($currentModule === 'upload' && !isset($_GET['id']));

if ($isNewProject) {
    $projectName = 'New Project';
    $pageTitle = 'New Project — Ingest Codebase';
} else {
    // Try to fetch project from database if DB is configured and table exists
    $projectName = "Project #{$projectId}";
    $projectLanguage = "Polyglot";
    $projectStatus = "ready";

    try {
        $pdo = Database::connect();
        $stmt = $pdo->prepare("SELECT * FROM projects WHERE id = ?");
        $stmt->execute([$projectId]);
        $proj = $stmt->fetch();
        if ($proj) {
            $projectName = $proj['name'];
            $projectLanguage = $proj['primary_language'] ?? 'Polyglot';
            $projectStatus = $proj['status'];
        }
    } catch (Throwable) {
        // Graceful fallback when DB not yet configured
    }

    $pageTitle = "{$projectName} — " . $activeModuleData['label'];
}

if ($currentModule === 'overview') {
    $headExtra = '<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>';
} elseif ($currentModule === 'explorer') {
    $headExtra = '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/styles/github.min.css">'
               . '<script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/highlight.min.js"></script>';
} elseif ($currentModule === 'dependency-graph') {
    $headExtra = '<script src="https://cdnjs.cloudflare.com/ajax/libs/cytoscape/3.28.1/cytoscape.min.js"></script>';
}
?>
<?php include INCLUDES_PATH . '/layout/head.php'; ?>

<div class="app-layout">
  <?php include INCLUDES_PATH . '/layout/sidebar.php'; ?>

  <div class="app-main">
    <?php include INCLUDES_PATH . '/layout/header.php'; ?>

    <main class="app-content" id="main-content">
      <!-- Breadcrumb and Project Title Header -->
      <?php if (!$isNewProject): ?>
        <?php
        ob_start();
        ?>
          <div class="flex items-center gap-2">
            <?php component('badge', ['label' => strtoupper($projectLanguage), 'variant' => 'accent']); ?>
            <?php component('badge', ['label' => ucfirst($projectStatus), 'variant' => 'success']); ?>
            <a href="<?= url('projects.php') ?>" class="neu-btn neu-btn--secondary neu-btn--icon" aria-label="Back to projects" title="Back to projects">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <line x1="19" y1="12" x2="5" y2="12"></line>
                <polyline points="12 19 5 12 12 5"></polyline>
              </svg>
            </a>
          </div>
        <?php
        $actionsHtml = ob_get_clean();

        component('page-header', [
          'title' => $projectName,
          'breadcrumbs' => [
            ['label' => 'Home', 'url' => url('/')],
            ['label' => 'Projects', 'url' => url('projects.php')],
            ['label' => $projectName],
          ],
          'actions' => $actionsHtml,
        ]);
        ?>
      <?php endif; ?>

      <!-- Horizontal Scrollable Tab Bar for 15 Modules with Group Badges -->
      <?php if (!$isNewProject): ?>
      <div class="module-tabs-wrapper mb-6">
        <div class="neu-card p-3 overflow-hidden">
          <div class="neu-tabs-fade-wrap" id="module-tabs-fade-wrap">
            <div class="flex items-center gap-2 overflow-x-auto pb-1.5 scrollbar-thin" id="module-tabs-scroller" role="tablist" aria-label="Project Modules">
              <?php foreach ($availableModules as $slug => $mod): ?>
                <?php $isActive = ($currentModule === $slug); ?>
                <a href="<?= url('project.php?id=' . $projectId . '&module=' . $slug) ?>"
                   role="tab"
                   aria-selected="<?= $isActive ? 'true' : 'false' ?>"
                   class="neu-tab <?= $isActive ? 'neu-tab--active active' : '' ?> flex items-center gap-2 px-3 py-2 text-xs font-semibold rounded-neu-inner transition-all flex-shrink-0"
                   title="<?= e($mod['group'] . ': ' . $mod['label']) ?>">
                  <span aria-hidden="true"><?= $mod['icon'] ?></span>
                  <span><?= e($mod['label']) ?></span>
                  <?php if ($mod['group'] !== 'General'): ?>
                    <span class="text-[9px] uppercase px-1 py-0.5 rounded opacity-60 bg-black/5"><?= e(substr($mod['group'], 0, 3)) ?></span>
                  <?php endif; ?>
                </a>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>
      <script>
        (function () {
          const wrap = document.getElementById('module-tabs-fade-wrap');
          const scroller = document.getElementById('module-tabs-scroller');
          if (!wrap || !scroller) return;
          function updateFades() {
            const sl = scroller.scrollLeft;
            const max = scroller.scrollWidth - scroller.clientWidth;
            wrap.classList.toggle('has-fade-left', sl > 4);
            wrap.classList.toggle('has-fade-right', max - sl > 4);
          }
          scroller.addEventListener('scroll', updateFades, { passive: true });
          window.addEventListener('resize', updateFades);
          const activeTab = scroller.querySelector('.neu-tab--active');
          if (activeTab && activeTab.scrollIntoView) {
            activeTab.scrollIntoView({ inline: 'nearest', block: 'nearest' });
          }
          updateFades();
        })();
      </script>
      <?php endif; ?>

      <!-- Active Module Content Slot -->
      <div id="module-container" class="neu-fade-in" data-module="<?= e($currentModule) ?>">
        <?php
        $modulePath = ROOT_PATH . '/pages/modules/' . $activeModuleData['file'];
        if (file_exists($modulePath)) {
            include $modulePath;
        } else {
            component('empty-state', [
                'icon'        => '⚠️',
                'title'       => 'Module file not found',
                'description' => "Could not locate `{$activeModuleData['file']}` in pages/modules/",
            ]);
        }
        ?>
      </div>

<?php include INCLUDES_PATH . '/layout/footer.php'; ?>

<!-- Load corresponding module JS stub if exists -->
<?php
$chartJsCdn = '';
if ($currentModule === 'api-discovery') {
    $chartJsCdn = '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.2/dist/chart.umd.min.js"></script>' . "\n";
}
$moduleJsFile = ROOT_PATH . '/assets/js/modules/' . $currentModule . '.js';
$moduleJs = asset('js/modules/' . $currentModule . '.js') . (file_exists($moduleJsFile) ? '?v=' . filemtime($moduleJsFile) : '');
$scriptsExtra = <<<HTML
{$chartJsCdn}<script type="module">
  import { init } from '{$moduleJs}';
  if (typeof init === 'function') {
    init();
  }
</script>
HTML;
?>
<?php include INCLUDES_PATH . '/layout/scripts.php'; ?>
