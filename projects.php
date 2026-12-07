<?php
/**
 * Projects list page.
 * Displays all created projects with real metrics, direct links, and delete options.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pageTitle = 'Projects';
$projectService = new ProjectService();
$projects = $projectService->getRecentProjects(100);
?>
<?php include INCLUDES_PATH . '/layout/head.php'; ?>

<div class="app-layout">
  <?php include INCLUDES_PATH . '/layout/sidebar.php'; ?>

  <div class="app-main">
    <?php include INCLUDES_PATH . '/layout/header.php'; ?>

    <main class="app-content" id="main-content">
      <?php
      ob_start();
      component('button', [
        'label'   => '+ New Project',
        'variant' => 'primary',
        'href'    => url('project.php?module=upload'),
      ]);
      $actionBtn = ob_get_clean();

      component('page-header', [
        'title' => 'Projects',
        'breadcrumbs' => [
          ['label' => 'Home', 'url' => url('/')],
          ['label' => 'Projects'],
        ],
        'actions' => $actionBtn,
      ]);
      ?>

      <!-- Projects table -->
      <?php if (empty($projects)): ?>
        <div class="neu-card">
          <?php component('empty-state', [
            'icon'        => '📂',
            'title'       => 'No projects found',
            'description' => 'You have not uploaded or imported any codebase projects yet.',
            'action'      => '<a href="' . url('project.php?module=upload') . '" class="neu-btn neu-btn--primary">Create Your First Project</a>',
          ]); ?>
        </div>
      <?php else: ?>
        <div class="neu-table-wrap">
          <table class="neu-table" aria-label="Projects List">
            <thead>
              <tr>
                <th>Project Name</th>
                <th>Source</th>
                <th>Files</th>
                <th>Lines</th>
                <th>Status</th>
                <th>Created</th>
                <th class="text-right">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($projects as $p): ?>
                <tr id="project-row-<?= (int)$p['id'] ?>">
                  <td class="font-display font-bold text-sm text-neu-fg">
                    <a href="<?= url('project.php?id=' . (int)$p['id']) ?>" class="hover:text-neu-accent transition-colors">
                      <?= e($p['name']) ?>
                    </a>
                  </td>
                  <td>
                    <?php if ($p['source_type'] === 'github'): ?>
                      <span class="neu-badge neu-badge--accent text-[11px]" title="<?= e($p['source_url']) ?>">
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
                  <td class="font-mono text-xs text-neu-muted">
                    <?= number_format((int)$p['total_lines']) ?>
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
                      title="Open Project"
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

<!-- Delete Confirmation Modal -->
<?php
ob_start();
?>
  <p class="text-sm text-neu-muted leading-relaxed">
    Are you sure you want to delete <strong id="delete-modal-project-name" class="text-neu-fg">this project</strong>?
    All file records and stored source files on disk will be deleted.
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

<?php include INCLUDES_PATH . '/layout/footer.php'; ?>

<?php
$scriptsExtra = <<<HTML
<script>
document.addEventListener('DOMContentLoaded', () => {
  let toDeleteId = null;
  const modalName = document.getElementById('delete-modal-project-name');
  const confirmBtn = document.getElementById('btn-confirm-delete');

  document.querySelectorAll('.btn-delete-project').forEach(btn => {
    btn.addEventListener('click', (e) => {
      e.preventDefault();
      toDeleteId = btn.getAttribute('data-project-id');
      const name = btn.getAttribute('data-project-name');
      if (modalName) modalName.textContent = '"' + name + '"';
      window.CodeLens?.openModal('delete-project-modal');
    });
  });

  confirmBtn?.addEventListener('click', async () => {
    if (!toDeleteId) return;
    confirmBtn.disabled = true;
    confirmBtn.textContent = 'Deleting...';

    try {
      const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
      const res = await fetch('api/project-delete.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-TOKEN': csrf,
        },
        body: JSON.stringify({ id: toDeleteId, _csrf_token: csrf }),
      });
      const data = await res.json();
      if (!res.ok || !data.ok) throw new Error(data.error || 'Failed to delete');

      window.CodeLens?.closeModal('delete-project-modal');
      window.CodeLens?.showToast('Project deleted successfully', 'success');

      const row = document.getElementById('project-row-' + toDeleteId);
      if (row) {
        row.style.opacity = '0';
        row.style.transition = 'opacity 300ms';
        setTimeout(() => row.remove(), 300);
      } else {
        location.reload();
      }
    } catch (err) {
      window.CodeLens?.showToast(err.message, 'error');
    } finally {
      confirmBtn.disabled = false;
      confirmBtn.textContent = 'Delete Project';
      toDeleteId = null;
    }
  });
});
</script>
HTML;
?>
<?php include INCLUDES_PATH . '/layout/scripts.php'; ?>
