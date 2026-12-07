<?php
/**
 * Tabs component.
 *
 * @param array  $tabs     Array of ['slug' => ..., 'label' => ..., 'icon' => ...]
 * @param string $active   Currently active slug
 * @param string $baseUrl  Base URL for tab links (slug appended as ?module=)
 * @param string $class    Extra CSS classes
 * @param string $id       Container ID
 */
$tabs    = $tabs ?? [];
$active  = $active ?? '';
$baseUrl = $baseUrl ?? '';
$class   = $class ?? '';
$id      = $id ?? 'module-tabs';
?>

<div class="neu-tabs <?= e($class) ?>" id="<?= e($id) ?>" role="tablist">
  <?php foreach ($tabs as $tab): ?>
    <a href="<?= e($baseUrl) ?>?module=<?= e($tab['slug']) ?><?= isset($_GET['id']) ? '&id=' . e($_GET['id']) : '' ?>"
       class="neu-tab <?= ($active === $tab['slug']) ? 'neu-tab--active active' : '' ?>"
       role="tab"
       aria-selected="<?= ($active === $tab['slug']) ? 'true' : 'false' ?>"
       aria-label="<?= e($tab['label']) ?>">
      <?php if (!empty($tab['icon'])): ?>
        <span aria-hidden="true"><?= $tab['icon'] ?></span>
      <?php endif; ?>
      <?= e($tab['label']) ?>
    </a>
  <?php endforeach; ?>
</div>
