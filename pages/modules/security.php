<?php
/**
 * Module: Security Audit
 * OWASP Top 10 vulnerabilities, leaked secrets, and insecure dependencies.
 */
?>
<div class="space-y-6">
  <div class="neu-card flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
    <div class="flex items-center gap-4">
      <?php component('icon-well', ['icon' => '🛡️', 'size' => 'lg']); ?>
      <div>
        <h2 class="text-2xl font-display font-extrabold text-neu-fg">Security & Compliance Audit</h2>
        <p class="text-sm text-neu-muted mt-1">SAST scanning for OWASP Top 10 vulnerabilities, hardcoded secrets, and unsafe input handling.</p>
      </div>
    </div>
    <div>
      <?php component('badge', ['label' => 'Intelligence Layer', 'variant' => 'danger']); ?>
    </div>
  </div>

  <div class="neu-card">
    <?php component('empty-state', [
      'icon'        => '🔒',
      'title'       => 'Coming Soon: Vulnerability & Secret Audit',
      'description' => 'Static security AST analysis detecting SQLi, XSS, unvalidated redirects, leaked API tokens, and risky dependencies.',
      'action'      => '<button class="neu-btn neu-btn--secondary" disabled>Run Security Audit</button>',
    ]); ?>
  </div>
</div>
