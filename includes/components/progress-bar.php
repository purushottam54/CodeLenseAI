git push -u origin main<?php
/**
 * Progress bar component — inset track with gradient fill.
 *
 * @param int    $value   Percentage (0-100)
 * @param string $label   Accessible label
 * @param string $class   Extra CSS
 */
$value = $value ?? 0;
$label = $label ?? 'Progress';
$class = $class ?? '';
?>

<div class="neu-progress <?= e($class) ?>"
     role="progressbar"
     aria-valuenow="<?= (int)$value ?>"
     aria-valuemin="0"
     aria-valuemax="100"
     aria-label="<?= e($label) ?>">
  <div class="neu-progress__bar" style="width: <?= (int)$value ?>%;"></div>
</div>
