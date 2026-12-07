<?php
/**
 * Dashboard — overview, recent projects, real-time KPI metrics.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pageTitle = 'Dashboard';
$projectService = new ProjectService();

$totalProjects = 0;
$totalFiles = 0;

try {
    $db = Database::connect();
    $pCount = $db->query("SELECT COUNT(*) FROM projects")->fetchColumn();
    $totalProjects = (int)$pCount;

    $fCount = $db->query("SELECT COUNT(*) FROM project_files")->fetchColumn();
    $totalFiles = (int)$fCount;
} catch (Throwable) {}

$recentProjects = $projectService->getRecentProjects(5);
?>
<?php include INCLUDES_PATH . '/layout/head.php'; ?>

<div class="app-layout">
  <?php include INCLUDES_PATH . '/layout/sidebar.php'; ?>

  <div class="app-main">
    <?php include INCLUDES_PATH . '/layout/header.php'; ?>

    <main class="app-content" id="main-content">
      <?php component('page-header', [
        'title' => 'Dashboard',
        'breadcrumbs' => [
          ['label' => 'Home', 'url' => url('/')],
          ['label' => 'Dashboard'],
        ],
        'actions' => '<a href="' . url('project.php?module=upload') . '" class="neu-btn neu-btn--primary">+ Ingest Codebase</a>',
      ]); ?>

      <!-- Stats row -->
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 mb-10">
        <?php component('stat-tile', ['value' => number_format($totalProjects), 'label' => 'Projects',       'icon' => '📁']); ?>
        <?php component('stat-tile', ['value' => number_format($totalFiles),    'label' => 'Files Analyzed',  'icon' => '📄']); ?>
        <?php component('stat-tile', ['value' => '0',                          'label' => 'AI Queries',      'icon' => '🤖']); ?>
        <?php component('stat-tile', ['value' => '—',                          'label' => 'Avg. Quality',    'icon' => '⭐']); ?>
      </div>

      <!-- Recent projects -->
      <div class="space-y-4">
        <div class="flex items-center justify-between">
          <h2 class="text-xl font-display font-bold">Recent Projects</h2>
          <?php if (!empty($recentProjects)): ?>
            <a href="<?= url('projects.php') ?>" class="text-xs text-neu-accent font-semibold hover:underline">
              View All &rarr;
            </a>
          <?php endif; ?>
        </div>

        <?php if (empty($recentProjects)): ?>
          <div class="neu-card">
            <?php component('empty-state', [
              'icon'        => '📂',
              'title'       => 'No projects yet',
              'description' => 'Upload your first codebase or connect a GitHub repo to get started.',
              'action'      => '<a href="' . url('project.php?module=upload') . '" class="neu-btn neu-btn--primary">Create Project</a>',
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
                  <th class="text-right">Action</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($recentProjects as $p): ?>
                  <tr>
                    <td class="font-display font-bold text-sm text-neu-fg">
                      <a href="<?= url('project.php?id=' . (int)$p['id']) ?>" class="hover:text-neu-accent transition-colors">
                        <?= e($p['name']) ?>
                      </a>
                    </td>
                    <td>
                      <?php if ($p['source_type'] === 'github'): ?>
                        <span class="neu-badge neu-badge--accent text-[11px]">
                          🐙 <?= e($p['branch'] ?? 'main') ?>
                        </span>
                      <?php else: ?>
                        <span class="neu-badge neu-badge--default text-[11px]">
                          🗜️ ZIP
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
                    <td class="text-right">
                      <a
                        href="<?= url('project.php?id=' . (int)$p['id']) ?>"
                        class="neu-btn neu-btn--secondary neu-btn--sm py-1 px-3 text-xs"
                      >
                        Open
                      </a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>

<?php include INCLUDES_PATH . '/layout/footer.php'; ?>
<?php include INCLUDES_PATH . '/layout/scripts.php'; ?>
