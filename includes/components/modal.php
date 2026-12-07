<?php
/**
 * Modal component.
 *
 * @param string $id      Modal overlay ID (used by openModal/closeModal)
 * @param string $title   Modal heading
 * @param string $content Inner HTML
 * @param string $footer  Footer HTML (buttons etc.)
 * @param string $class   Extra CSS
 */
$id      = $id ?? 'modal';
$title   = $title ?? '';
$content = $content ?? '';
$footer  = $footer ?? '';
$class   = $class ?? '';
?>

<div class="neu-modal-overlay <?= e($class) ?>"
     id="<?= e($id) ?>"
     aria-hidden="true"
     role="dialog"
     aria-modal="true"
     aria-labelledby="<?= e($id) ?>-title">

  <div class="neu-modal">
    <?php if ($title): ?>
      <h3 id="<?= e($id) ?>-title" class="text-xl font-display font-bold mb-4" style="color: var(--fg);">
        <?= e($title) ?>
      </h3>
    <?php endif; ?>

    <div class="mb-4"><?= $content ?></div>

    <?php if ($footer): ?>
      <div class="flex justify-end gap-3 mt-4"><?= $footer ?></div>
    <?php else: ?>
      <div class="flex justify-end mt-4">
        <button class="neu-btn neu-btn--secondary" data-modal-close>Close</button>
      </div>
    <?php endif; ?>
  </div>
</div>
