<?php
/**
 * Module: Database Schema Discovery
 * Models, migrations, ORM entities, and relational ERD mapping.
 */
?>
<!-- Mermaid.js CDN for ERD diagrams -->
<script src="https://cdn.jsdelivr.net/npm/mermaid@10/dist/mermaid.min.js"></script>

<div class="space-y-6">
  <div class="neu-card flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
    <div class="flex items-center gap-4">
      <?php component('icon-well', ['icon' => '🗄️', 'size' => 'lg']); ?>
      <div>
        <h2 class="text-2xl font-display font-extrabold text-neu-fg">Database Schema & Models</h2>
        <p class="text-sm text-neu-muted mt-1">Discovered SQL tables, ORM entities, relationships, foreign keys, and migration flows.</p>
      </div>
    </div>
    <div>
      <?php component('badge', ['label' => 'Structure Layer', 'variant' => 'accent']); ?>
    </div>
  </div>

  <div class="neu-card">
    <?php component('empty-state', [
      'icon'        => '💾',
      'title'       => 'Coming Soon: ERD & ORM Discovery',
      'description' => 'Inspect models, schemas, and relational links to construct visual Entity-Relationship Diagrams (ERD).',
      'action'      => '<button class="neu-btn neu-btn--secondary" disabled>Reverse-Engineer Schema</button>',
    ]); ?>
  </div>
</div>
