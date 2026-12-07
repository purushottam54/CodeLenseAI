<?php
/**
 * Card component.
 *
 * @param string $class   Extra CSS classes
 * @param string $id      Optional ID
 * @param string $tag     HTML tag (default: div)
 * @param string $content Inner HTML content (alternative to slot pattern)
 */
$class   = $class ?? '';
$id      = $id ?? '';
$tag     = $tag ?? 'div';
$content = $content ?? '';
?>

<<?= e($tag) ?>
  class="neu-card <?= e($class) ?>"
  <?php if ($id): ?>id="<?= e($id) ?>"<?php endif; ?>
>
  <?= $content ?>
</<?= e($tag) ?>>
