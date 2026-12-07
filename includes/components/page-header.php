<?php
/**
 * Page header component — title + breadcrumb + actions slot.
 *
 * @param string $title       Page title (h1)
 * @param array  $breadcrumbs Array of ['label' => ..., 'url' => ...] (last item = current page, no url)
 * @param string $actions     HTML for action buttons
 * @param string $class       Extra CSS
 */
$title       = $title ?? '';
$breadcrumbs = $breadcrumbs ?? [];
$actions     = $actions ?? '';
$class       = $class ?? '';
?>

<div class="neu-page-header <?= e($class) ?>">
  <?php if ($breadcrumbs): ?>
    <nav class="neu-page-header__breadcrumb" aria-label="Breadcrumb">
      <?php foreach ($breadcrumbs as $i => $crumb): ?>
        <?php if ($i > 0): ?><span aria-hidden="true">›</span><?php endif; ?>
        <?php if (!empty($crumb['url'])): ?>
          <a href="<?= e($crumb['url']) ?>"><?= e($crumb['label']) ?></a>
        <?php else: ?>
          <span aria-current="page"><?= e($crumb['label']) ?></span>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>

  <h1 class="neu-page-header__title"><?= e($title) ?></h1>

  <?php if ($actions): ?>
    <div class="neu-page-header__actions"><?= $actions ?></div>
  <?php endif; ?>
</div>
