<?php
/**
 * Module: Architecture Analysis
 * Component hierarchy, system boundaries, and architectural patterns.
 */
?>
<!-- Mermaid.js CDN for architecture diagrams -->
<script src="https://cdn.jsdelivr.net/npm/mermaid@10/dist/mermaid.min.js"></script>

<div class="space-y-6">
  <div class="neu-card flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
    <div class="flex items-center gap-4">
      <?php component('icon-well', ['icon' => '🏛️', 'size' => 'lg']); ?>
      <div>
        <h2 class="text-2xl font-display font-extrabold text-neu-fg">System Architecture</h2>
        <p class="text-sm text-neu-muted mt-1">Component hierarchies, layered abstraction boundaries, and architectural topologies.</p>
      </div>
    </div>
    <div>
      <?php component('badge', ['label' => 'Structure Layer', 'variant' => 'accent']); ?>
    </div>
  </div>

  <div class="neu-card">
    <?php component('empty-state', [
      'icon'        => '📐',
      'title'       => 'Coming Soon: Architecture Mapping',
      'description' => 'Automated architectural pattern recognition (MVC, Clean Architecture, Microservices) and Mermaid diagrams will be generated here.',
      'action'      => '<button class="neu-btn neu-btn--secondary" disabled>Generate Architecture Map</button>',
    ]); ?>
  </div>
</div>
