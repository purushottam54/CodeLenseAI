<?php
/**
 * Module: Tech Debt Tracker
 * Code smells, anti-patterns, duplicated logic, and remediation estimations.
 */
?>
<div class="space-y-6">
  <div class="neu-card flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
    <div class="flex items-center gap-4">
      <?php component('icon-well', ['icon' => '💳', 'size' => 'lg']); ?>
      <div>
        <h2 class="text-2xl font-display font-extrabold text-neu-fg">Technical Debt Tracker</h2>
        <p class="text-sm text-neu-muted mt-1">Identify code smells, legacy hotspots, TODO backlogs, and estimated refactoring hours.</p>
      </div>
    </div>
    <div>
      <?php component('badge', ['label' => 'Intelligence Layer', 'variant' => 'warning']); ?>
    </div>
  </div>

  <div class="neu-card">
    <?php component('empty-state', [
      'icon'        => '🛠️',
      'title'       => 'Coming Soon: Technical Debt Breakdown',
      'description' => 'Automated debt audits with remediation hour estimates, file hotspots, and priority matrix ranking.',
      'action'      => '<button class="neu-btn neu-btn--secondary" disabled>Estimate Debt Backlog</button>',
    ]); ?>
  </div>
</div>
