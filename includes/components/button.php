<?php
/**
 * Button component.
 *
 * @param string $label       Button text
 * @param string $variant     'primary' | 'secondary' | 'icon' (default: primary)
 * @param string $type        HTML type: 'button' | 'submit' | 'reset'
 * @param string $href        If set, renders as <a> instead of <button>
 * @param string $icon        Optional SVG/icon HTML
 * @param bool   $disabled    Disabled state
 * @param string $class       Extra CSS classes
 * @param string $ariaLabel   Accessible label (required for icon buttons)
 * @param string $id          Optional ID attribute
 * @param array  $attrs       Additional HTML attributes as key=>value
 */

$variant  = $variant ?? 'primary';
$type     = $type ?? 'button';
$tag      = !empty($href) ? 'a' : 'button';
$disabled = $disabled ?? false;
$class    = $class ?? '';
$id       = $id ?? '';
$attrs    = $attrs ?? [];
$icon     = $icon ?? '';
$label    = $label ?? '';

$variantClass = match($variant) {
    'secondary' => 'neu-btn--secondary',
    'icon'      => 'neu-btn--icon',
    default     => 'neu-btn--primary',
};

$attrStr = '';
foreach ($attrs as $k => $v) {
    $attrStr .= ' ' . e($k) . '="' . e($v) . '"';
}
?>

<<?= $tag ?>
  class="neu-btn <?= $variantClass ?> <?= e($class) ?>"
  <?php if ($tag === 'button'): ?>type="<?= e($type) ?>"<?php endif; ?>
  <?php if ($tag === 'a' && !empty($href)): ?>href="<?= e($href) ?>"<?php endif; ?>
  <?php if ($disabled): ?>disabled aria-disabled="true"<?php endif; ?>
  <?php if (!empty($ariaLabel)): ?>aria-label="<?= e($ariaLabel) ?>"<?php endif; ?>
  <?php if (!empty($id)): ?>id="<?= e($id) ?>"<?php endif; ?>
  <?= $attrStr ?>
>
  <?php if ($icon): ?><span aria-hidden="true"><?= $icon ?></span><?php endif; ?>
  <?php if ($label && $variant !== 'icon'): ?><?= e($label) ?><?php endif; ?>
</<?= $tag ?>>
