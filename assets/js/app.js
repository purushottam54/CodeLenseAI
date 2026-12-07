/**
 * CodeLens AI — Core Application JavaScript
 * Handles: mobile menu, toasts, modal, tabs, and general UI init.
 */

document.addEventListener('DOMContentLoaded', () => {
  initMobileMenu();
  initTabs();
  initModals();
});


/* ── Mobile Sidebar Menu ─────────────────────────────────────── */

function initMobileMenu() {
  const toggle  = document.getElementById('sidebar-toggle');
  const sidebar = document.getElementById('app-sidebar');
  const overlay = document.getElementById('sidebar-overlay');

  if (!toggle || !sidebar) return;

  function openMenu() {
    sidebar.classList.add('is-open');
    overlay?.classList.add('is-open');
    toggle.setAttribute('aria-expanded', 'true');
    // Trap focus inside sidebar on mobile
    document.body.style.overflow = 'hidden';
  }

  function closeMenu() {
    sidebar.classList.remove('is-open');
    overlay?.classList.remove('is-open');
    toggle.setAttribute('aria-expanded', 'false');
    document.body.style.overflow = '';
  }

  toggle.addEventListener('click', () => {
    const isOpen = sidebar.classList.contains('is-open');
    isOpen ? closeMenu() : openMenu();
  });

  overlay?.addEventListener('click', closeMenu);

  // Close on Escape
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && sidebar.classList.contains('is-open')) {
      closeMenu();
      toggle.focus();
    }
  });
}


/* ── Toast Notifications ─────────────────────────────────────── */

/**
 * Show a toast notification.
 * @param {string} message  - Text to display
 * @param {'info'|'success'|'error'|'warning'} type - Toast variant
 * @param {number} duration - Auto-dismiss in ms (0 = manual)
 */
function showToast(message, type = 'info', duration = 4000) {
  const container = document.getElementById('toast-container');
  if (!container) return;

  const icons = {
    info:    '💡',
    success: '✓',
    error:   '✕',
    warning: '⚠',
  };

  const toast = document.createElement('div');
  toast.className = `neu-toast neu-toast--${type}`;
  toast.setAttribute('role', 'alert');
  toast.innerHTML = `
    <span aria-hidden="true">${icons[type] || '💡'}</span>
    <span>${message}</span>
  `;

  container.appendChild(toast);

  if (duration > 0) {
    setTimeout(() => dismissToast(toast), duration);
  }
}

function dismissToast(toast) {
  toast.classList.add('is-exiting');
  toast.addEventListener('animationend', () => toast.remove());
}


/* ── Modal ───────────────────────────────────────────────────── */

function initModals() {
  // Open modal: any element with data-modal-open="<modal-id>"
  document.querySelectorAll('[data-modal-open]').forEach(trigger => {
    trigger.addEventListener('click', () => {
      const id = trigger.getAttribute('data-modal-open');
      openModal(id);
    });
  });

  // Close modal: any element with data-modal-close
  document.querySelectorAll('[data-modal-close]').forEach(btn => {
    btn.addEventListener('click', () => {
      const overlay = btn.closest('.neu-modal-overlay');
      if (overlay) closeModal(overlay.id);
    });
  });
}

function openModal(id) {
  const overlay = document.getElementById(id);
  if (!overlay) return;
  overlay.classList.add('is-open');
  overlay.setAttribute('aria-hidden', 'false');
  // Close on overlay click
  overlay.addEventListener('click', (e) => {
    if (e.target === overlay) closeModal(id);
  });
  // Close on Escape
  const escHandler = (e) => {
    if (e.key === 'Escape') {
      closeModal(id);
      document.removeEventListener('keydown', escHandler);
    }
  };
  document.addEventListener('keydown', escHandler);
}

function closeModal(id) {
  const overlay = document.getElementById(id);
  if (!overlay) return;
  overlay.classList.remove('is-open');
  overlay.setAttribute('aria-hidden', 'true');
}


/* ── Tabs (vanilla, for non-module use) ──────────────────────── */

function initTabs() {
  document.querySelectorAll('[data-tabs]').forEach(container => {
    const tabs = container.querySelectorAll('[data-tab]');
    const panels = container.querySelectorAll('[data-tab-panel]');

    tabs.forEach(tab => {
      tab.addEventListener('click', (e) => {
        e.preventDefault();
        const target = tab.getAttribute('data-tab');

        // Deactivate all
        tabs.forEach(t => t.classList.remove('neu-tab--active', 'active'));
        panels.forEach(p => p.hidden = true);

        // Activate clicked
        tab.classList.add('neu-tab--active', 'active');
        const panel = container.querySelector(`[data-tab-panel="${target}"]`);
        if (panel) panel.hidden = false;
      });
    });
  });
}


/* ── Expose globally ─────────────────────────────────────────── */
window.CodeLens = {
  showToast,
  openModal,
  closeModal,
};
