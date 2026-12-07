<?php
/**
 * Toast component (rendered server-side for flash messages).
 * JS toasts are created dynamically via showToast() in app.js.
 *
 * @param string $message  Toast text
 * @param string $type     'info' | 'success' | 'error' | 'warning'
 */
$message = $message ?? '';
$type    = $type ?? 'info';
$icons   = ['info' => '💡', 'success' => '✓', 'error' => '✕', 'warning' => '⚠'];
?>

<div class="neu-toast neu-toast--<?= e($type) ?>" role="alert">
  <span aria-hidden="true"><?= $icons[$type] ?? '💡' ?></span>
  <span><?= e($message) ?></span>
</div>
