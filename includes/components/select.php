<?php
/**
 * Select dropdown component.
 *
 * @param string $name
 * @param array  $options   Associative array: value => label
 * @param string $selected  Currently selected value
 * @param string $label     Label text
 * @param string $id
 * @param bool   $required, $disabled
 * @param string $class, $placeholder
 */
$name        = $name ?? '';
$options     = $options ?? [];
$selected    = $selected ?? '';
$label       = $label ?? '';
$id          = $id ?? $name;
$required    = $required ?? false;
$disabled    = $disabled ?? false;
$class       = $class ?? '';
$placeholder = $placeholder ?? 'Select an option…';
?>

<?php if ($label): ?>
<label for="<?= e($id) ?>" class="block font-display text-sm font-semibold mb-2" style="color: var(--fg);">
  <?= e($label) ?>
</label>
<?php endif; ?>

<select
  name="<?= e($name) ?>"
  id="<?= e($id) ?>"
  class="neu-input neu-select <?= e($class) ?>"
  <?php if ($required): ?>required<?php endif; ?>
  <?php if ($disabled): ?>disabled<?php endif; ?>
>
  <?php if ($placeholder): ?>
    <option value="" disabled <?= $selected === '' ? 'selected' : '' ?>>
      <?= e($placeholder) ?>
    </option>
  <?php endif; ?>
  <?php foreach ($options as $val => $lbl): ?>
    <option value="<?= e($val) ?>" <?= $selected === (string)$val ? 'selected' : '' ?>>
      <?= e($lbl) ?>
    </option>
  <?php endforeach; ?>
</select>
