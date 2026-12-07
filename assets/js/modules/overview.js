/**
 * CodeLens AI — Module 2: Project Overview & Language Profile Controller
 *
 * ES Module rendering Chart.js doughnut chart for language distribution,
 * managing real-time re-run detection triggers via api/language-detect.php,
 * and updating overview cards without page reloads.
 */

let donutChartInstance = null;

const THEME_PALETTE = [
  '#6C63FF', // Primary Accent
  '#38B2AC', // Secondary Success/Teal
  '#ED8936', // Warning Orange
  '#8B84FF', // Light Violet
  '#4FD1C5', // Light Teal
  '#F6AD55', // Soft Amber
  '#9F7AEA', // Soft Purple
  '#FC8181', // Coral Red
  '#A0AEC0', // Slate Grey
];

export function init() {
  const root = document.getElementById('overview-module-root');
  if (!root) return;

  const projectId = parseInt(root.dataset.projectId || '0', 10);
  if (!projectId) return;

  // Elements
  const btnRerun = document.getElementById('btn-rerun-detection');
  const btnInitial = document.getElementById('btn-initial-detection');
  const rerunSpinner = document.getElementById('rerun-spinner');
  const rerunIcon = document.getElementById('rerun-icon');
  const rerunLabel = document.getElementById('rerun-label');
  const liveRegion = document.getElementById('overview-live-region');

  function announce(msg) {
    if (liveRegion) {
      liveRegion.textContent = msg;
    }
  }

  function getCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
  }

  function formatBytes(bytes) {
    if (!bytes || bytes <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(1024));
    return (bytes / Math.pow(1024, i)).toFixed(1) + ' ' + (units[i] || 'B');
  }

  function formatNumber(num) {
    return (num || 0).toLocaleString();
  }

  function escapeHtml(str) {
    if (!str) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  // ── Chart.js Doughnut Initializer ─────────────────────────────
  function renderChart(sourceLanguages) {
    const canvas = document.getElementById('language-donut-chart');
    if (!canvas || typeof window.Chart === 'undefined') return;

    if (donutChartInstance) {
      donutChartInstance.destroy();
      donutChartInstance = null;
    }

    if (!sourceLanguages || sourceLanguages.length === 0) return;

    const labels = sourceLanguages.map(l => l.language);
    const data = sourceLanguages.map(l => parseFloat(l.percentage || 0));
    const lines = sourceLanguages.map(l => parseInt(l.total_lines || 0, 10));
    const backgroundColors = sourceLanguages.map((_, idx) => THEME_PALETTE[idx % THEME_PALETTE.length]);

    donutChartInstance = new window.Chart(canvas, {
      type: 'doughnut',
      data: {
        labels: labels,
        datasets: [{
          data: data,
          backgroundColor: backgroundColors,
          borderWidth: 3,
          borderColor: '#E0E5EC', // Matches neu-bg
          hoverOffset: 6,
        }]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '72%',
        plugins: {
          legend: {
            display: false // Text table below acts as full accessible legend
          },
          tooltip: {
            backgroundColor: 'rgba(61, 72, 82, 0.95)',
            titleColor: '#FFFFFF',
            bodyColor: '#E0E5EC',
            padding: 10,
            cornerRadius: 8,
            boxPadding: 4,
            callbacks: {
              label: function(context) {
                const idx = context.dataIndex;
                const pct = data[idx].toFixed(1);
                const lineCount = formatNumber(lines[idx]);
                return ` ${pct}% (${lineCount} lines)`;
              }
            }
          }
        },
        animation: {
          animateScale: true,
          animateRotate: true,
          duration: 600
        }
      }
    });
  }

  // ── Load & Refresh Data via GET api/language-result.php ────────
  async function loadLanguageData() {
    try {
      const res = await fetch(`api/language-result.php?project_id=${projectId}`, {
        headers: { 'Accept': 'application/json' }
      });
      const json = await res.json();
      if (res.ok && json.ok && json.data) {
        updateDOM(json.data);
      }
    } catch (e) {
      console.warn('CodeLens: unable to refresh language result via API:', e);
    }
  }

  // ── Update All Overview Sections In-Place ──────────────────────
  function updateDOM(data) {
    const primaryLang = data.primary_language || 'Unknown';
    const isSupported = Boolean(data.is_supported);
    const sourceLanguages = data.source_languages || [];
    const otherLanguages = data.other_languages || [];
    const frameworks = data.frameworks || [];
    const groupedFrameworks = data.grouped_frameworks || {};

    // 1. Unsupported Banner
    const banner = document.getElementById('unsupported-language-banner');
    const bannerLang = document.getElementById('unsupported-lang-name');
    if (banner) {
      if (primaryLang !== 'Unknown' && !isSupported) {
        if (bannerLang) bannerLang.textContent = primaryLang;
        banner.classList.remove('hidden');
      } else {
        banner.classList.add('hidden');
      }
    }

    // Toggle Empty State vs Content
    const emptyState = document.getElementById('language-empty-state');
    const contentWrapper = document.getElementById('language-content-wrapper');
    if (emptyState) emptyState.classList.add('hidden');
    if (contentWrapper) contentWrapper.classList.remove('hidden');

    // 2. Primary Language Card
    const primaryRow = sourceLanguages.find(l => Boolean(l.is_primary)) || sourceLanguages[0] || {};
    const iconEl = document.getElementById('primary-lang-icon');
    const nameEl = document.getElementById('primary-lang-name');
    const badgeEl = document.getElementById('primary-lang-badge');
    const statsEl = document.getElementById('primary-lang-stats');
    const pctEl = document.getElementById('primary-lang-percentage');

    if (iconEl) iconEl.textContent = primaryLang.substring(0, 2).toUpperCase();
    if (nameEl) nameEl.textContent = primaryLang;
    if (badgeEl) {
      badgeEl.textContent = isSupported ? 'Full Support' : 'Detected Only';
      badgeEl.className = `neu-badge ${isSupported ? 'neu-badge--accent' : 'neu-badge--default'} text-xs`;
    }
    if (statsEl) {
      statsEl.textContent = `${formatNumber(primaryRow.total_lines || 0)} source lines • ${formatNumber(primaryRow.file_count || 0)} files`;
    }
    if (pctEl) {
      pctEl.textContent = `${parseFloat(primaryRow.percentage || 0).toFixed(1)}%`;
    }

    // 3. Source Languages Count Badge & Table
    const countBadge = document.getElementById('source-lang-count-badge');
    if (countBadge) {
      countBadge.textContent = `${sourceLanguages.length} source language${sourceLanguages.length === 1 ? '' : 's'}`;
    }

    const sourceTbody = document.getElementById('source-languages-tbody');
    if (sourceTbody) {
      sourceTbody.innerHTML = sourceLanguages.map(l => {
        const pct = parseFloat(l.percentage || 0);
        return `
          <tr>
            <td class="font-display font-bold text-sm text-neu-fg">
              <div class="flex items-center gap-2">
                <span>${escapeHtml(l.language)}</span>
                ${l.is_primary ? '<span class="text-[10px] uppercase font-bold px-1.5 py-0.5 rounded bg-neu-accent/10 text-neu-accent">Primary</span>' : ''}
              </div>
            </td>
            <td class="font-mono text-sm">${formatNumber(l.file_count)}</td>
            <td class="font-mono text-xs text-neu-muted">${formatNumber(l.total_lines)}</td>
            <td>
              <div class="flex items-center gap-2">
                <div class="neu-progress w-20 h-2">
                  <div class="neu-progress__bar" style="width: ${Math.min(100, pct)}%;"></div>
                </div>
                <span class="text-xs font-mono font-semibold text-neu-fg">${pct.toFixed(1)}%</span>
              </div>
            </td>
            <td>
              <span class="neu-badge ${l.is_supported ? 'neu-badge--accent' : 'neu-badge--default'} text-[11px]">
                ${l.is_supported ? 'Full Support' : 'Detected Only'}
              </span>
            </td>
          </tr>
        `;
      }).join('');
    }

    // Render / update chart
    renderChart(sourceLanguages);

    // 4. Other File Types
    const otherDetails = document.getElementById('other-files-details');
    const otherCount = document.getElementById('other-lang-count');
    const otherTbody = document.getElementById('other-languages-tbody');
    if (otherDetails) {
      if (otherLanguages.length > 0) {
        otherDetails.classList.remove('hidden');
        if (otherCount) otherCount.textContent = String(otherLanguages.length);
        if (otherTbody) {
          otherTbody.innerHTML = otherLanguages.map(l => `
            <tr>
              <td class="font-display font-semibold text-sm text-neu-fg">${escapeHtml(l.language)}</td>
              <td class="font-mono text-sm">${formatNumber(l.file_count)}</td>
              <td class="font-mono text-xs text-neu-muted">${formatNumber(l.total_lines)}</td>
              <td class="font-mono text-xs text-neu-muted">${formatBytes(l.total_bytes)}</td>
            </tr>
          `).join('');
        }
      } else {
        otherDetails.classList.add('hidden');
      }
    }

    // 5. Frameworks & Tools
    const fwTotalCount = document.getElementById('frameworks-total-count');
    if (fwTotalCount) fwTotalCount.textContent = `${frameworks.length} detected`;

    const fwContainer = document.getElementById('frameworks-container');
    if (fwContainer) {
      if (frameworks.length === 0) {
        fwContainer.innerHTML = '<div class="text-center py-6 text-sm text-neu-muted">No specific frameworks or manifest configurations identified.</div>';
      } else {
        const typeMeta = {
          framework:       { label: 'Frameworks', icon: '⚡' },
          build_tool:      { label: 'Build Tools & Bundlers', icon: '🛠️' },
          database:        { label: 'Databases & ORM', icon: '🗄️' },
          testing:         { label: 'Testing Suites', icon: '🧪' },
          package_manager: { label: 'Package Managers & Containers', icon: '📦' },
          library:         { label: 'Libraries & Utilities', icon: '📚' },
        };

        let html = '';
        for (const [typeKey, meta] of Object.entries(typeMeta)) {
          const items = groupedFrameworks[typeKey] || [];
          if (items.length === 0) continue;

          html += `
            <div class="space-y-3">
              <h5 class="text-xs font-bold uppercase tracking-wider text-neu-muted flex items-center gap-1.5">
                <span>${meta.icon}</span>
                <span>${escapeHtml(meta.label)}</span>
                <span class="text-[10px] font-normal text-neu-muted">(${items.length})</span>
              </h5>
              <div class="flex flex-wrap gap-3">
          `;

          items.forEach(fw => {
            const verText = fw.version ? ` (v${escapeHtml(fw.version)})` : '';
            const tooltip = `Evidence: ${escapeHtml(fw.evidence)}${verText}`;
            html += `
              <div class="neu-card-sm flex items-center gap-2 px-3 py-2 rounded-neu-inner text-xs font-display font-bold text-neu-fg select-none transition-transform hover:-translate-y-0.5 cursor-help"
                   title="${tooltip}"
                   tabindex="0"
                   role="note"
                   aria-label="${escapeHtml(fw.name)}: ${tooltip}">
                <span>${escapeHtml(fw.name)}</span>
                ${fw.version ? `<span class="font-mono text-[10px] font-normal text-neu-muted px-1.5 py-0.5 rounded bg-black/5">v${escapeHtml(fw.version)}</span>` : ''}
                <span class="text-[10px] text-neu-accent font-mono ml-0.5 opacity-70">${escapeHtml(fw.evidence)}</span>
              </div>
            `;
          });

          html += `</div></div>`;
        }

        fwContainer.innerHTML = html;
      }
    }
  }

  // ── Trigger Detection Handler ──────────────────────────────────
  async function triggerDetection() {
    setLoading(true);
    announce('Detecting languages and frameworks across codebase...');

    try {
      const res = await fetch('api/language-detect.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': getCsrfToken(),
        },
        body: JSON.stringify({
          project_id: projectId,
          _csrf_token: getCsrfToken(),
        }),
      });

      const json = await res.json();
      if (!res.ok || !json.ok) {
        throw new Error(json.error || `Detection failed with HTTP ${res.status}`);
      }

      updateDOM(json.data);
      announce(`Detection complete. Primary language is ${json.data.primary_language}.`);
      window.CodeLens?.showToast('Languages and frameworks updated successfully!', 'success');
    } catch (err) {
      announce(`Detection failed: ${err.message}`);
      window.CodeLens?.showToast(err.message, 'danger');
    } finally {
      setLoading(false);
    }
  }

  function setLoading(loading) {
    if (btnRerun) btnRerun.disabled = loading;
    if (btnInitial) btnInitial.disabled = loading;
    if (rerunSpinner) rerunSpinner.classList.toggle('hidden', !loading);
    if (rerunIcon) rerunIcon.classList.toggle('hidden', loading);
    if (rerunLabel) rerunLabel.textContent = loading ? 'Analyzing...' : 'Re-run Detection';
  }

  // Attach event listeners
  btnRerun?.addEventListener('click', triggerDetection);
  btnInitial?.addEventListener('click', triggerDetection);

  // Initialize chart from existing API data
  loadLanguageData();
}
