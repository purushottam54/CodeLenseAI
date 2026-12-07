<?php
/**
 * Module: Ask AI
 * Contextual chat with Gemini AI over the parsed codebase repository.
 */
?>
<div class="space-y-6">
  <div class="neu-card flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
    <div class="flex items-center gap-4">
      <?php component('icon-well', ['icon' => '🤖', 'size' => 'lg']); ?>
      <div>
        <h2 class="text-2xl font-display font-extrabold text-neu-fg">Ask AI (Gemini Code Assistant)</h2>
        <p class="text-sm text-neu-muted mt-1">Chat contextually with Gemini 2.0 regarding repository logic, design decisions, and bugs.</p>
      </div>
    </div>
    <div>
      <?php component('badge', ['label' => 'Intelligence Layer', 'variant' => 'accent']); ?>
    </div>
  </div>

  <div class="neu-card">
    <?php component('empty-state', [
      'icon'        => '💬',
      'title'       => 'Coming Soon: Contextual AI Assistant',
      'description' => 'Prompt Gemini with full codebase AST context, ask architectural questions, explain functions, or draft unit tests.',
      'action'      => '<button class="neu-btn neu-btn--primary" disabled>Start AI Session</button>',
    ]); ?>
  </div>
</div>
