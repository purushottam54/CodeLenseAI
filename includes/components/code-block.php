<?php
/**
 * Code block component — wraps Highlight.js-ready <pre><code>.
 *
 * @param string $code      The source code
 * @param string $language  Language for syntax highlighting
 * @param string $class     Extra CSS
 */
$code     = $code ?? '';
$language = $language ?? 'plaintext';
$class    = $class ?? '';
?>

<div class="neu-code <?= e($class) ?>">
  <pre><code class="language-<?= e($language) ?>"><?= e($code) ?></code></pre>
</div>
