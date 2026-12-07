<?php
/**
 * Badge / status pill component.
 *
 * @param string $label   Badge text
 * @param string $variant 'default' | 'accent' | 'success' | 'warning' | 'danger'
 * @param string $class   Extra CSS
 */
$label   = $label ?? '';
$variant = $variant ?? 'default';
$class   = $class ?? '';
?>

<span class="neu-badge neu-badge--<?= e($variant) ?> <?= e($class) ?>">
  <?= e($label) ?>
</span>
