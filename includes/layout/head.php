<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="description" content="<?= e($metaDescription ?? 'AI-powered codebase understanding platform. Analyze architecture, dependencies, security, and more.') ?>">
  <meta name="base-url" content="<?= e(url()) ?>">
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <title><?= page_title($pageTitle ?? null) ?></title>

  <!-- Google Fonts: Plus Jakarta Sans + DM Sans -->
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">

  <!-- Tailwind CSS via CDN -->
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    // Extend Tailwind with our neumorphism tokens
    tailwind.config = {
      theme: {
        extend: {
          colors: {
            'neu-bg':          '#E0E5EC',
            'neu-bg-dark':     '#D1D9E6',
            'neu-fg':          '#3D4852',
            'neu-muted':       '#6B7280',
            'neu-placeholder': '#A0AEC0',
            'neu-accent':      '#6C63FF',
            'neu-accent-lt':   '#8B84FF',
            'neu-success':     '#38B2AC',
            'neu-danger':      '#E53E3E',
            'neu-warning':     '#ED8936',
          },
          fontFamily: {
            'display': ['"Plus Jakarta Sans"', 'sans-serif'],
            'body':    ['"DM Sans"', 'sans-serif'],
          },
          borderRadius: {
            'neu-container': '32px',
            'neu-button':    '16px',
            'neu-inner':     '12px',
          },
          boxShadow: {
            'neu-extruded':      '9px 9px 16px rgba(163,177,198,.6), -9px -9px 16px rgba(255,255,255,.5)',
            'neu-extruded-hover':'12px 12px 20px rgba(163,177,198,.7), -12px -12px 20px rgba(255,255,255,.6)',
            'neu-extruded-sm':   '5px 5px 10px rgba(163,177,198,.6), -5px -5px 10px rgba(255,255,255,.5)',
            'neu-inset':         'inset 6px 6px 10px rgba(163,177,198,.6), inset -6px -6px 10px rgba(255,255,255,.5)',
            'neu-inset-deep':    'inset 10px 10px 20px rgba(163,177,198,.7), inset -10px -10px 20px rgba(255,255,255,.6)',
            'neu-inset-sm':      'inset 3px 3px 6px rgba(163,177,198,.6), inset -3px -3px 6px rgba(255,255,255,.5)',
          },
          transitionDuration: {
            'ui':    '300ms',
            'large': '500ms',
          },
        },
      },
    };
  </script>

  <!-- Design system + page styles -->
  <link rel="stylesheet" href="<?= asset('css/neumorphism.css') ?>?v=<?= @filemtime(ASSETS_PATH . '/css/neumorphism.css') ?: '1' ?>">
  <link rel="stylesheet" href="<?= asset('css/app.css') ?>?v=<?= @filemtime(ASSETS_PATH . '/css/app.css') ?: '1' ?>">

  <?php // Page-specific head content (optional CDN libs etc.)
  if (!empty($headExtra)) echo $headExtra;
  ?>
</head>
<body>
  <!-- Accessibility: skip-to-content -->
  <a href="#main-content" class="skip-link">Skip to main content</a>
