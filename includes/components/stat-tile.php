<?php
/**
 * Stat tile component — shows a single KPI value.
 *
 * @param string $value  The number/metric
 * @param string $label  Description text
 * @param string $icon   Optional icon HTML
 * @param string $class  Extra CSS
 */
$value = $value ?? '0';
$label = $label ?? '';
$icon  = $icon ?? '';
$class = $class ?? '';
?>

<div class="neu-stat <?= e($class) ?>">
  <?php if ($icon): ?>
    <div class="neu-icon-well neu-icon-well--sm" aria-hidden="true"><?= $icon ?></div>
  <?php endif; ?>
  <div class="neu-stat__value"><?= e($value) ?></div>
  <div class="neu-stat__label"><?= e($label) ?></div>
</div>
