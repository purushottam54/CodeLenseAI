<?php
/**
 * Empty state component — shown when a module/section has no data.
 *
 * @param string $icon        Icon HTML or emoji
 * @param string $title       Heading text
 * @param string $description Body text
 * @param string $action      Optional action button HTML
 * @param string $class       Extra CSS
 */
$icon        = $icon ?? '📭';
$title       = $title ?? 'Nothing here yet';
$description = $description ?? 'This section will be populated once the module is implemented.';
$action      = $action ?? '';
$class       = $class ?? '';
?>

<div class="neu-empty <?= e($class) ?>">
  <div class="neu-empty__icon"><?= $icon ?></div>
  <div class="neu-empty__title"><?= e($title) ?></div>
  <div class="neu-empty__text"><?= e($description) ?></div>
  <?php if ($action): ?>
    <div class="mt-4"><?= $action ?></div>
  <?php endif; ?>
</div>
