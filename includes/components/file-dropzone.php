<?php
/**
 * File dropzone component (UI only — no upload logic).
 *
 * @param string $id        Dropzone ID
 * @param string $accept    Accepted file types
 * @param string $label     Main text
 * @param string $hint      Hint text below label
 * @param string $icon      Icon HTML
 * @param string $class     Extra CSS
 */
$id     = $id ?? 'file-dropzone';
$accept = $accept ?? '.zip,.tar.gz';
$label  = $label ?? 'Drag & drop your project here';
$hint   = $hint ?? 'or click to browse — .zip, .tar.gz up to 100 MB';
$icon   = $icon ?? '📁';
$class  = $class ?? '';
?>

<div class="neu-dropzone <?= e($class) ?>"
     id="<?= e($id) ?>"
     role="button"
     tabindex="0"
     aria-label="<?= e($label) ?>">
  <div class="neu-dropzone__icon" aria-hidden="true"><?= $icon ?></div>
  <div class="neu-dropzone__text"><?= e($label) ?></div>
  <div class="neu-dropzone__hint"><?= e($hint) ?></div>
  <input type="file"
         accept="<?= e($accept) ?>"
         class="sr-only"
         aria-hidden="true"
         tabindex="-1">
</div>
