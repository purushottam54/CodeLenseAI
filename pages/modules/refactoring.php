<?php
/**
 * Module: Refactoring Advisor
 * Actionable AI recommendations for decoupling, simplifying complex methods, and modernizing syntax.
 */
?>
<div class="space-y-6">
  <div class="neu-card flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
    <div class="flex items-center gap-4">
      <?php component('icon-well', ['icon' => '🔄', 'size' => 'lg']); ?>
      <div>
        <h2 class="text-2xl font-display font-extrabold text-neu-fg">Refactoring Advisor</h2>
        <p class="text-sm text-neu-muted mt-1">Targeted refactoring opportunities, automated diff suggestions, and design pattern upgrades.</p>
      </div>
    </div>
    <div>
      <?php component('badge', ['label' => 'Intelligence Layer', 'variant' => 'accent']); ?>
    </div>
  </div>

  <div class="neu-card">
    <?php component('empty-state', [
      'icon'        => '💡',
      'title'       => 'Coming Soon: AI-Generated Refactoring Plans',
      'description' => 'Suggested pull-requests, automated function extraction, and AST transforms will be offered here.',
      'action'      => '<button class="neu-btn neu-btn--secondary" disabled>Find Refactor Targets</button>',
    ]); ?>
  </div>
</div>
