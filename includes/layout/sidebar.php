  <!-- Sidebar Overlay (mobile) -->
  <div class="app-sidebar-overlay" id="sidebar-overlay" aria-hidden="true"></div>

  <!-- Sidebar Navigation -->
  <aside class="app-sidebar" id="app-sidebar" role="navigation" aria-label="Main navigation">
    <!-- Logo -->
    <a href="<?= url('dashboard.php') ?>" class="app-sidebar__logo">
      <div class="app-sidebar__logo-icon" aria-hidden="true">⟨/⟩</div>
      <div class="app-sidebar__logo-text">Code<span>Lens</span> AI</div>
    </a>

    <!-- Navigation links -->
    <nav class="app-sidebar__nav">
      <span class="app-sidebar__section-label">Main</span>

      <a href="<?= url('dashboard.php') ?>"
         class="app-sidebar__link <?= is_active('dashboard.php') ? 'app-sidebar__link--active' : '' ?>"
         aria-current="<?= is_active('dashboard.php') ? 'page' : 'false' ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <rect x="3" y="3" width="7" height="7" rx="1"/>
          <rect x="14" y="3" width="7" height="7" rx="1"/>
          <rect x="3" y="14" width="7" height="7" rx="1"/>
          <rect x="14" y="14" width="7" height="7" rx="1"/>
        </svg>
        Dashboard
      </a>

      <a href="<?= url('projects.php') ?>"
         class="app-sidebar__link <?= is_active('projects.php') || is_active('project.php') ? 'app-sidebar__link--active' : '' ?>"
         aria-current="<?= is_active('projects.php') ? 'page' : 'false' ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>
        </svg>
        Projects
      </a>

      <span class="app-sidebar__section-label">Account</span>

      <a href="<?= url('settings.php') ?>"
         class="app-sidebar__link <?= is_active('settings.php') ? 'app-sidebar__link--active' : '' ?>"
         aria-current="<?= is_active('settings.php') ? 'page' : 'false' ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="3"/>
          <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>
        </svg>
        Settings
      </a>

      <span class="app-sidebar__section-label">System</span>

      <a href="<?= url('design-system.php') ?>"
         class="app-sidebar__link <?= is_active('design-system.php') ? 'app-sidebar__link--active' : '' ?>"
         aria-current="<?= is_active('design-system.php') ? 'page' : 'false' ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <polygon points="12 2 2 7 12 12 22 7 12 2"/>
          <polyline points="2 17 12 22 22 17"/>
          <polyline points="2 12 12 17 22 12"/>
        </svg>
        Design System
      </a>
    </nav>

    <!-- Sidebar footer -->
    <div style="padding: 1rem; font-size: 0.75rem; color: var(--fg-placeholder); text-align: center;">
      v<?= APP_VERSION ?>
    </div>
  </aside>
