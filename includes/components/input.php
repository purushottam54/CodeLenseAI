<?php
/**
 * Input component.
 *
 * @param string $name        Input name attribute
 * @param string $type        Input type (default: text)
 * @param string $placeholder Placeholder text
 * @param string $value       Current value
 * @param string $label       Associated label text
 * @param string $id          ID (defaults to name)
 * @param bool   $required    Required flag
 * @param bool   $disabled    Disabled flag
 * @param string $class       Extra CSS classes
 */
$name        = $name ?? '';
$type        = $type ?? 'text';
$placeholder = $placeholder ?? '';
$value       = $value ?? '';
$label       = $label ?? '';
$id          = $id ?? $name;
$required    = $required ?? false;
$disabled    = $disabled ?? false;
$class       = $class ?? '';
?>

<?php if ($label): ?>
<label for="<?= e($id) ?>" class="block font-display text-sm font-semibold mb-2" style="color: var(--fg);">
  <?= e($label) ?>
</label>
<?php endif; ?>

<input
  type="<?= e($type) ?>"
  name="<?= e($name) ?>"
  id="<?= e($id) ?>"
  value="<?= e($value) ?>"
  placeholder="<?= e($placeholder) ?>"
  class="neu-input <?= e($class) ?>"
  <?php if ($required): ?>required<?php endif; ?>
  <?php if ($disabled): ?>disabled<?php endif; ?>
>
