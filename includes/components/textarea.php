<?php
/**
 * Textarea component.
 *
 * @param string $name, $placeholder, $value, $label, $id
 * @param int    $rows
 * @param bool   $required, $disabled
 * @param string $class
 */
$name        = $name ?? '';
$placeholder = $placeholder ?? '';
$value       = $value ?? '';
$label       = $label ?? '';
$id          = $id ?? $name;
$rows        = $rows ?? 4;
$required    = $required ?? false;
$disabled    = $disabled ?? false;
$class       = $class ?? '';
?>

<?php if ($label): ?>
<label for="<?= e($id) ?>" class="block font-display text-sm font-semibold mb-2" style="color: var(--fg);">
  <?= e($label) ?>
</label>
<?php endif; ?>

<textarea
  name="<?= e($name) ?>"
  id="<?= e($id) ?>"
  rows="<?= (int)$rows ?>"
  placeholder="<?= e($placeholder) ?>"
  class="neu-input neu-textarea <?= e($class) ?>"
  <?php if ($required): ?>required<?php endif; ?>
  <?php if ($disabled): ?>disabled<?php endif; ?>
><?= e($value) ?></textarea>
