<?php
/**
 * Module: UML Diagrams
 * Class diagrams, sequence flows, and entity relationships.
 */
?>
<!-- Mermaid.js CDN for UML diagrams -->
<script src="https://cdn.jsdelivr.net/npm/mermaid@10/dist/mermaid.min.js"></script>

<div class="space-y-6">
  <div class="neu-card flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
    <div class="flex items-center gap-4">
      <?php component('icon-well', ['icon' => '📊', 'size' => 'lg']); ?>
      <div>
        <h2 class="text-2xl font-display font-extrabold text-neu-fg">UML Diagrams</h2>
        <p class="text-sm text-neu-muted mt-1">Class hierarchies, interface contracts, and call sequence flowcharts.</p>
      </div>
    </div>
    <div>
      <?php component('badge', ['label' => 'Structure Layer', 'variant' => 'accent']); ?>
    </div>
  </div>

  <div class="neu-card">
    <?php component('empty-state', [
      'icon'        => '📐',
      'title'       => 'Coming Soon: Automated UML Generation',
      'description' => 'Extract classes, methods, inheritance links, and interfaces into interactive Mermaid UML diagrams.',
      'action'      => '<button class="neu-btn neu-btn--secondary" disabled>Extract Class Models</button>',
    ]); ?>
  </div>
</div>
