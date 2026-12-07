<?php
/**
 * Icon well component — inset container for icons inside cards.
 *
 * @param string $icon   Icon HTML (SVG or emoji)
 * @param string $size   'sm' | 'md' | 'lg' (default: md)
 * @param string $class  Extra CSS classes
 */
$icon  = $icon ?? '⚡';
$size  = $size ?? 'md';
$class = $class ?? '';

$sizeClass = match($size) {
    'sm' => 'neu-icon-well--sm',
    'lg' => 'neu-icon-well--lg',
    default => '',
};
?>

<div class="neu-icon-well <?= $sizeClass ?> <?= e($class) ?>" aria-hidden="true">
  <?= $icon ?>
</div>
