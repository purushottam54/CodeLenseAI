<?php
/**
 * Toggle switch component.
 *
 * @param string $name     Input name
 * @param bool   $checked  Initial state
 * @param string $label    Accessible label
 * @param string $id       Element ID
 * @param bool   $disabled
 * @param string $class
 */
$name     = $name ?? '';
$checked  = $checked ?? false;
$label    = $label ?? '';
$id       = $id ?? $name;
$disabled = $disabled ?? false;
$class    = $class ?? '';
?>

<label class="neu-toggle <?= e($class) ?>" for="<?= e($id) ?>">
  <input type="checkbox"
         name="<?= e($name) ?>"
         id="<?= e($id) ?>"
         <?= $checked ? 'checked' : '' ?>
         <?= $disabled ? 'disabled' : '' ?>
         aria-label="<?= e($label) ?>">
  <span class="neu-toggle__knob"></span>
  <span class="sr-only"><?= e($label) ?></span>
</label>
