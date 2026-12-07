<?php
/**
 * Landing Page — public-facing entry point for CodeLens AI.
 * Standalone layout (no sidebar/header).
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pageTitle = 'AI-Powered Codebase Understanding';
$metaDescription = 'Understand any codebase in minutes. Architecture, dependencies, security, and AI-powered analysis — all in one platform.';
?>
<?php include INCLUDES_PATH . '/layout/head.php'; ?>

<div class="landing-hero">
  <!-- Decorative floating icon -->
  <div class="neu-icon-well neu-icon-well--lg neu-float" style="margin-bottom: 1rem;">
    ⟨/⟩
  </div>

  <h1 class="landing-hero__title">
    Understand Any Codebase with <span style="color: var(--accent);">AI</span>
  </h1>

  <p class="landing-hero__sub">
    Upload a project or connect a repo. Get instant architecture maps, dependency graphs,
    security audits, and AI-powered insights — no setup required.
  </p>

  <div style="display: flex; gap: 1rem; flex-wrap: wrap; justify-content: center;">
    <?php component('button', [
      'label' => 'Get Started',
      'href'  => url('dashboard.php'),
      'variant' => 'primary',
    ]); ?>
    <?php component('button', [
      'label'   => 'View Demo',
      'href'    => '#features',
      'variant' => 'secondary',
    ]); ?>
  </div>
</div>

<!-- Feature Cards -->
<section id="features" class="landing-features" aria-label="Key features">
  <?php
  $features = [
    ['icon' => '🏗️', 'title' => 'Architecture Maps',    'desc' => 'Auto-generated diagrams of your system\'s structure, layers, and boundaries.'],
    ['icon' => '🕸️', 'title' => 'Dependency Graphs',    'desc' => 'Interactive dependency visualization powered by Cytoscape.js.'],
    ['icon' => '🤖', 'title' => 'AI Chat',              'desc' => 'Ask questions about your codebase and get answers from Gemini AI.'],
    ['icon' => '🛡️', 'title' => 'Security Scanner',     'desc' => 'Detect vulnerabilities, secrets, and insecure patterns automatically.'],
    ['icon' => '📊', 'title' => 'Quality Scores',        'desc' => 'Complexity, maintainability, and test coverage metrics at a glance.'],
    ['icon' => '📈', 'title' => 'Tech Debt Tracker',     'desc' => 'Quantify and prioritise technical debt across your entire project.'],
  ];

  foreach ($features as $f):
  ?>
    <div class="neu-card" style="text-align: center;">
      <div class="neu-icon-well" style="margin: 0 auto 1rem;"><?= $f['icon'] ?></div>
      <h3 class="text-lg font-display font-bold mb-2"><?= e($f['title']) ?></h3>
      <p style="color: var(--fg-muted); font-size: 0.9375rem;"><?= e($f['desc']) ?></p>
    </div>
  <?php endforeach; ?>
</section>

<!-- Footer -->
<footer class="app-footer" style="margin-left: 0; padding: 3rem 1rem;">
  <p>&copy; <?= date('Y') ?> <?= e(APP_NAME) ?>. AI-powered codebase understanding.</p>
</footer>

<?php include INCLUDES_PATH . '/layout/scripts.php'; ?>
