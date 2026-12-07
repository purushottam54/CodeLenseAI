<?php
/**
 * Loader / skeleton component.
 *
 * @param string $width   CSS width (default: 100%)
 * @param string $height  CSS height (default: 1rem)
 * @param string $class   Extra CSS
 * @param string $variant 'line' | 'circle' | 'card'
 */
$width   = $width ?? '100%';
$height  = $height ?? '1rem';
$class   = $class ?? '';
$variant = $variant ?? 'line';

$radius = match($variant) {
    'circle' => '50%',
    'card'   => 'var(--radius-container)',
    default  => 'var(--radius-inner)',
};
?>

<div class="neu-skeleton <?= e($class) ?>"
     style="width: <?= e($width) ?>; height: <?= e($height) ?>; border-radius: <?= $radius ?>;"
     aria-hidden="true">
</div>
