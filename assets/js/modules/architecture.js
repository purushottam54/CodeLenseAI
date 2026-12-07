/**
 * CodeLens AI — Module 6: Architecture Recovery Frontend
 * Uses textContent for all project-derived data.
 */

const LAYER_COLORS = {
  presentation: '#6C63FF',
  api: '#38B2AC',
  business: '#ED8936',
  data: '#3182CE',
  infrastructure: '#718096',
  tests: '#9F7AEA',
  unclassified: '#A0AEC0',
};

let cy = null;
let projectId = 0;
let activeView = 'layers';
let activeTab = 'components';
let pollTimer = null;
let loaderTimer = null;

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined && text !== null) node.textContent = String(text);
  return node;
}

function loadValidatedPrefs() {
  try {
    const raw = localStorage.getItem('codelense_arch_prefs');
    if (!raw) return;
    const p = JSON.parse(raw);
    if (p.view === 'layers' || p.view === 'components') activeView = p.view;
    if (['components', 'dependencies', 'findings'].includes(p.tab)) activeTab = p.tab;
  } catch {}
}

function savePrefs() {
  try {
    localStorage.setItem('codelense_arch_prefs', JSON.stringify({ view: activeView, tab: activeTab }));
  } catch {}
}

export function init() {
  const root = document.getElementById('arch-module-root');
  if (!root) return;
  projectId = parseInt(root.dataset.projectId || '0', 10);
  if (!projectId) return;

  loadValidatedPrefs();
  bindControls();
  setActiveView(activeView, false);
  setActiveTab(activeTab);

  const st = root.dataset.archStatus;
  if (st === 'running') {
    startPolling();
  } else if (st === 'done') {
    loadAllData();
  } else {
    showEmpty('Architecture Not Recovered Yet', 'Click "Recover Architecture" above to group files into components and layers.');
  }
}

function bindControls() {
  document.getElementById('btn-run-arch')?.addEventListener('click', startArch);
  document.getElementById('btn-retry-arch')?.addEventListener('click', startArch);
  document.getElementById('arch-empty-retry')?.addEventListener('click', loadAllData);
  document.getElementById('btn-arch-png')?.addEventListener('click', exportPng);
  document.getElementById('arch-zoom-in')?.addEventListener('click', () => cy && cy.zoom(cy.zoom() * 1.25));
  document.getElementById('arch-zoom-out')?.addEventListener('click', () => cy && cy.zoom(cy.zoom() * 0.8));
  document.getElementById('arch-fit')?.addEventListener('click', () => cy && cy.fit(undefined, 40));
  document.getElementById('arch-close-detail')?.addEventListener('click', () => {
    document.getElementById('arch-detail-panel')?.classList.remove('arch-sheet-open');
  });

  document.querySelectorAll('.arch-view-btn').forEach(b => {
    b.addEventListener('click', () => {
      setActiveView(b.dataset.view, true);
    });
  });

  document.querySelectorAll('.arch-tab-btn').forEach(b => {
    b.addEventListener('click', () => setActiveTab(b.dataset.tab));
  });
}

function setActiveView(view, reload) {
  activeView = view === 'components' ? 'components' : 'layers';
  savePrefs();
  document.querySelectorAll('.arch-view-btn').forEach(b => {
    const act = b.dataset.view === activeView;
    b.classList.toggle('neu-tab--active', act);
    b.classList.toggle('active', act);
  });
  if (reload) loadDiagram();
}

function setActiveTab(tab) {
  activeTab = ['components', 'dependencies', 'findings'].includes(tab) ? tab : 'components';
  savePrefs();
  document.querySelectorAll('.arch-tab-btn').forEach(b => {
    const act = b.dataset.tab === activeTab;
    b.classList.toggle('neu-tab--active', act);
    b.classList.toggle('active', act);
  });
  document.querySelectorAll('.arch-tab-panel').forEach(p => p.classList.add('hidden'));
  document.getElementById(`arch-tab-${activeTab}`)?.classList.remove('hidden');
}

async function startArch() {
  const btn = document.getElementById('btn-run-arch');
  const spinner = document.getElementById('arch-btn-spinner');
  const label = document.getElementById('arch-btn-label');
  document.getElementById('arch-error-card')?.classList.add('hidden');
  if (btn) btn.disabled = true;
  spinner?.classList.remove('hidden');
  if (label) label.textContent = 'Recovering...';

  try {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const res = await fetch('api/arch-start.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
      body: JSON.stringify({ project_id: projectId, _csrf_token: csrf }),
    });
    const json = await res.json();
    if (!res.ok || !json.ok) throw new Error(json.error || `HTTP ${res.status}`);
    document.getElementById('arch-progress-container')?.classList.remove('hidden');
    updateBadge('running');
    startPolling();
  } catch (err) {
    if (btn) btn.disabled = false;
    spinner?.classList.add('hidden');
    if (label) label.textContent = 'Recover Architecture';
    showBuildError(err.message);
  }
}

function startPolling() {
  if (pollTimer) clearInterval(pollTimer);
  pollTimer = setInterval(pollStatus, 1500);
  pollStatus();
}

async function pollStatus() {
  try {
    const res = await fetch(`api/arch-status.php?project_id=${projectId}`);
    const json = await res.json();
    if (!res.ok || !json.ok || !json.data) return;
    const d = json.data;
    const bar = document.getElementById('arch-progress-bar');
    const pct = document.getElementById('arch-progress-percent');
    const stg = document.getElementById('arch-progress-stage');
    if (bar) bar.style.width = `${d.percent || 0}%`;
    if (pct) pct.textContent = `${d.percent || 0}%`;
    if (stg) stg.textContent = d.stage || 'Processing...';

    if (d.arch_status === 'done') {
      clearInterval(pollTimer);
      pollTimer = null;
      document.getElementById('arch-progress-container')?.classList.add('hidden');
      const btn = document.getElementById('btn-run-arch');
      if (btn) btn.disabled = false;
      document.getElementById('arch-btn-spinner')?.classList.add('hidden');
      const lbl = document.getElementById('arch-btn-label');
      if (lbl) lbl.textContent = 'Re-run';
      updateBadge('done');
      await loadAllData();
      window.CodeLens?.showToast('Architecture recovery completed!', 'success');
    } else if (d.arch_status === 'failed') {
      clearInterval(pollTimer);
      pollTimer = null;
      document.getElementById('arch-progress-container')?.classList.add('hidden');
      const btn = document.getElementById('btn-run-arch');
      if (btn) btn.disabled = false;
      document.getElementById('arch-btn-spinner')?.classList.add('hidden');
      const lbl = document.getElementById('arch-btn-label');
      if (lbl) lbl.textContent = 'Re-run';
      updateBadge('failed');
      showBuildError(d.error || 'Architecture recovery failed.');
    }
  } catch {}
}

function updateBadge(status) {
  const b = document.getElementById('arch-status-badge');
  if (!b) return;
  b.textContent = status.replace('_', ' ');
  b.className = 'neu-badge text-xs ' + (status === 'done' ? 'neu-badge--success' : (status === 'running' ? 'neu-badge--warning' : (status === 'failed' ? 'neu-badge--danger' : 'neu-badge--default')));
}

function showBuildError(msg) {
  const card = document.getElementById('arch-error-card');
  const m = document.getElementById('arch-error-msg');
  if (m) m.textContent = msg;
  card?.classList.remove('hidden');
  window.CodeLens?.showToast(msg, 'error');
}

async function loadAllData() {
  await Promise.all([loadOverview(), loadDiagram(), loadComponentsTab(), loadFindingsTab()]);
}

async function loadOverview() {
  try {
    const res = await fetch(`api/arch-overview.php?project_id=${projectId}`);
    const json = await res.json();
    if (!res.ok || !json.ok) throw new Error(json.error || `HTTP ${res.status}`);
    const d = json.data;
    document.getElementById('arch-summary-section')?.classList.remove('hidden');
    document.getElementById('arch-approx-banner')?.classList.toggle('hidden', !d.approximate);

    document.getElementById('arch-style-name').textContent = d.style || 'Unclear / mixed';
    document.getElementById('arch-style-conf').textContent = `${d.confidence || 'low'} confidence`;
    document.getElementById('arch-style-summary').textContent =
      `Recovered ${d.component_count} component(s) across ${d.layer_count} layer(s) with ${d.dependency_count} inter-component edge(s) and ${d.violation_count} violation(s).`;

    const candWrap = document.getElementById('arch-style-candidates');
    if (candWrap) {
      candWrap.textContent = '';
      (d.candidates || []).slice(0, 3).forEach(c => {
        const box = el('div', 'neu-card-sm p-2.5 space-y-1');
        box.appendChild(el('div', 'font-bold text-neu-fg', `${c.style} (${c.confidence})`));
        box.appendChild(el('div', 'text-[11px] text-neu-muted', c.evidence || ''));
        candWrap.appendChild(box);
      });
    }

    document.getElementById('arch-stat-components').textContent = String(d.component_count ?? 0);
    document.getElementById('arch-stat-layers').textContent = String(d.layer_count ?? 0);
    document.getElementById('arch-stat-deps').textContent = String(d.dependency_count ?? 0);
    document.getElementById('arch-stat-violations').textContent = String(d.violation_count ?? 0);
    document.getElementById('arch-stat-modularity').textContent = d.modularity !== null && d.modularity !== undefined ? `${d.modularity}%` : 'N/A';
  } catch (err) {
    showBuildError(err.message);
  }
}

async function loadDiagram() {
  showLoader(true);
  hideEmpty();
  try {
    const res = await fetch(`api/arch-diagram.php?project_id=${projectId}&view=${activeView}&max_nodes=150`);
    const json = await res.json();
    if (!res.ok || !json.ok) throw new Error(json.error || `HTTP ${res.status}`);
    const d = json.data;
    const trunc = document.getElementById('arch-truncation-notice');
    if (trunc) {
      trunc.classList.toggle('hidden', !d.truncated);
      if (d.truncated) trunc.textContent = `Showing top ${d.nodes.length} of ${d.total_nodes} components by LOC.`;
    }
    if (!d.nodes || d.nodes.length === 0) {
      showLoader(false);
      showEmpty('No Components Found', 'Recover architecture after parsing the codebase.');
      return;
    }
    renderCytoscape(d.nodes, d.edges || []);
  } catch (err) {
    showLoader(false);
    showEmpty('Diagram Error', err.message, true);
  }
}

function renderCytoscape(nodes, edges, retry = 0) {
  if (typeof cytoscape === 'undefined') {
    showLoader(false);
    showEmpty('Cytoscape Missing', 'Could not load Cytoscape.js.');
    return;
  }
  const container = document.getElementById('arch-cy');
  if (!container) { showLoader(false); return; }
  if ((container.clientWidth === 0 || container.clientHeight === 0) && retry < 20) {
    requestAnimationFrame(() => renderCytoscape(nodes, edges, retry + 1));
    return;
  }
  if (cy) { cy.destroy(); cy = null; }

  const layout = activeView === 'layers'
    ? { name: 'preset', fit: true, padding: 40 }
    : (edges.length === 0 || nodes.length < 4
        ? { name: 'grid', padding: 40, animate: false }
        : { name: 'cose', animate: false, padding: 40, nodeRepulsion: 5000 });

  try {
    cy = cytoscape({
      container,
      elements: { nodes, edges },
      minZoom: 0.2,
      maxZoom: 2.0,
      style: [
        {
          selector: 'node',
          style: {
            label: 'data(label)',
            'font-size': '11px',
            'min-zoomed-font-size': 8,
            color: '#3D4852',
            'text-valign': 'bottom',
            'text-margin-y': 6,
            'text-wrap': 'ellipsis',
            'text-max-width': '120px',
            width: 'mapData(loc, 0, 2000, 28, 56)',
            height: 'mapData(loc, 0, 2000, 28, 56)',
            'background-color': ele => LAYER_COLORS[ele.data('layer')] || '#A0AEC0',
            'border-width': 2,
            'border-color': '#ffffff',
          },
        },
        {
          selector: 'edge',
          style: {
            'curve-style': 'bezier',
            'target-arrow-shape': 'triangle',
            'line-color': '#A0AEC0',
            'target-arrow-color': '#A0AEC0',
            width: 'mapData(weight, 1, 20, 1.5, 5)',
          },
        },
        {
          selector: 'edge[is_violation = 1]',
          style: {
            'line-color': '#E53E3E',
            'target-arrow-color': '#E53E3E',
            'line-style': 'dashed',
            width: 2.5,
          },
        },
        { selector: '.dimmed', style: { opacity: 0.15 } },
        { selector: '.highlighted', style: { opacity: 1, 'border-color': '#6C63FF', 'border-width': 3.5 } },
      ],
      layout,
    });

    cy.one('layoutstop', () => {
      try {
        cy.resize();
        cy.fit(undefined, 40);
        if (cy.zoom() > 1.5) { cy.zoom(1.5); cy.center(); }
      } finally {
        showLoader(false);
      }
    });

    cy.on('tap', 'node', evt => {
      const n = evt.target;
      const nb = n.neighborhood().add(n);
      cy.elements().removeClass('highlighted dimmed');
      cy.elements().difference(nb).addClass('dimmed');
      nb.addClass('highlighted');
      loadComponentDetail(n.data('comp_id'));
    });

    cy.on('tap', evt => {
      if (evt.target === cy) cy.elements().removeClass('highlighted dimmed');
    });
  } catch (err) {
    showLoader(false);
    showEmpty('Render Error', err.message, true);
  }
}

async function loadComponentDetail(compId) {
  const panel = document.getElementById('arch-detail-panel');
  const empty = document.getElementById('arch-detail-empty');
  const body = document.getElementById('arch-detail-body');
  if (!panel || !body) return;
  panel.classList.add('arch-sheet-open');
  empty?.classList.add('hidden');
  body.classList.remove('hidden');
  body.textContent = 'Loading component details...';

  try {
    const res = await fetch(`api/arch-component.php?project_id=${projectId}&component_id=${compId}`);
    const json = await res.json();
    if (!res.ok || !json.ok) throw new Error(json.error || `HTTP ${res.status}`);
    const d = json.data;
    const c = d.component;
    body.textContent = '';

    body.appendChild(el('div', 'font-display font-bold text-sm text-neu-fg', c.name));
    body.appendChild(el('div', 'font-mono text-[11px] text-neu-muted', `${c.path_prefix} · ${c.layer} (${c.confidence})`));
    if (c.evidence) body.appendChild(el('div', 'text-[11px] text-neu-fg bg-black/5 rounded p-2', `Evidence: ${c.evidence}`));

    const metrics = el('div', 'grid grid-cols-2 gap-2');
    [
      ['Files', c.file_count],
      ['Symbols', c.symbol_count],
      ['LOC', c.loc],
      ['Fan-In / Out', `${c.fan_in} / ${c.fan_out}`],
      ['Instability', c.instability !== null ? Number(c.instability).toFixed(2) : 'N/A'],
      ['Cohesion', c.cohesion !== null ? Number(c.cohesion).toFixed(2) : 'N/A'],
    ].forEach(([k, v]) => {
      const card = el('div', 'neu-card-sm p-2');
      card.appendChild(el('div', 'text-[10px] uppercase text-neu-muted', k));
      card.appendChild(el('div', 'font-mono font-bold text-neu-fg', String(v)));
      metrics.appendChild(card);
    });
    body.appendChild(metrics);

    if ((d.files || []).length > 0) {
      body.appendChild(el('div', 'font-bold text-neu-muted uppercase text-[10px] pt-1', `Files (${d.files.length})`));
      const ul = el('div', 'space-y-1 max-h-40 overflow-y-auto arch-scroll');
      d.files.forEach(f => {
        const a = el('a', 'block font-mono text-[11px] text-neu-accent hover:underline truncate', `${f.path} (${f.lines}L)`);
        a.href = `project.php?id=${projectId}&module=explorer&file=${f.id}`;
        ul.appendChild(a);
      });
      body.appendChild(ul);
    }

    if ((d.findings || []).length > 0) {
      body.appendChild(el('div', 'font-bold text-neu-danger uppercase text-[10px] pt-1', `Findings (${d.findings.length})`));
      d.findings.forEach(f => body.appendChild(el('div', 'text-[11px] p-1.5 rounded bg-red-500/10 text-neu-fg', `[${f.severity}] ${f.message}`)));
    }
  } catch (err) {
    body.textContent = err.message;
  }
}

async function loadComponentsTab() {
  const compWrap = document.getElementById('arch-tab-components');
  const depWrap = document.getElementById('arch-tab-dependencies');
  try {
    const res = await fetch(`api/arch-components.php?project_id=${projectId}`);
    const json = await res.json();
    if (!res.ok || !json.ok) throw new Error(json.error || `HTTP ${res.status}`);
    const { components, edges } = json.data;

    if (compWrap) {
      compWrap.textContent = '';
      if (!components.length) {
        compWrap.appendChild(el('p', 'text-xs text-neu-muted py-4', 'No components recovered yet.'));
      } else {
        const tbl = el('table', 'w-full text-left text-xs');
        const thead = el('thead');
        const hr = el('tr', 'border-b border-black/5 text-neu-muted text-[11px] uppercase');
        ['Name', 'Layer', 'Files', 'LOC', 'Fan-In', 'Fan-Out', 'Instability', 'Cohesion'].forEach(h => hr.appendChild(el('th', 'py-2 px-2', h)));
        thead.appendChild(hr);
        tbl.appendChild(thead);
        const tb = el('tbody', 'divide-y divide-black/5 font-mono');
        components.forEach(c => {
          const tr = el('tr', 'hover:bg-black/5 cursor-pointer');
          tr.appendChild(el('td', 'py-2 px-2 font-bold text-neu-fg', c.name));
          tr.appendChild(el('td', 'py-2 px-2', c.layer));
          tr.appendChild(el('td', 'py-2 px-2', c.file_count));
          tr.appendChild(el('td', 'py-2 px-2', c.loc));
          tr.appendChild(el('td', 'py-2 px-2', c.fan_in));
          tr.appendChild(el('td', 'py-2 px-2', c.fan_out));
          tr.appendChild(el('td', 'py-2 px-2', c.instability !== null ? Number(c.instability).toFixed(2) : 'N/A'));
          tr.appendChild(el('td', 'py-2 px-2', c.cohesion !== null ? Number(c.cohesion).toFixed(2) : 'N/A'));
          tr.addEventListener('click', () => loadComponentDetail(c.id));
          tb.appendChild(tr);
        });
        tbl.appendChild(tb);
        compWrap.appendChild(tbl);
      }
    }

    if (depWrap) {
      depWrap.textContent = '';
      if (!edges.length) {
        depWrap.appendChild(el('p', 'text-xs text-neu-muted py-4', 'No inter-component dependencies found.'));
      } else {
        const tbl = el('table', 'w-full text-left text-xs');
        const thead = el('thead');
        const hr = el('tr', 'border-b border-black/5 text-neu-muted text-[11px] uppercase');
        ['From', 'To', 'Weight', 'Status'].forEach(h => hr.appendChild(el('th', 'py-2 px-2', h)));
        thead.appendChild(hr);
        tbl.appendChild(thead);
        const tb = el('tbody', 'divide-y divide-black/5 font-mono');
        edges.forEach(e => {
          const tr = el('tr');
          tr.appendChild(el('td', 'py-2 px-2 text-neu-fg', `${e.from_name} (${e.from_layer})`));
          tr.appendChild(el('td', 'py-2 px-2 text-neu-fg', `${e.to_name} (${e.to_layer})`));
          tr.appendChild(el('td', 'py-2 px-2', e.weight));
          tr.appendChild(el('td', `py-2 px-2 ${e.is_violation ? 'text-neu-danger font-bold' : 'text-neu-success'}`, e.is_violation ? (e.violation_reason || 'Violation') : 'OK'));
          tb.appendChild(tr);
        });
        tbl.appendChild(tb);
        depWrap.appendChild(tbl);
      }
    }
  } catch (err) {
    if (compWrap) compWrap.textContent = err.message;
  }
}

async function loadFindingsTab() {
  const wrap = document.getElementById('arch-tab-findings');
  if (!wrap) return;
  try {
    const res = await fetch(`api/arch-findings.php?project_id=${projectId}`);
    const json = await res.json();
    if (!res.ok || !json.ok) throw new Error(json.error || `HTTP ${res.status}`);
    const list = json.data?.findings || [];
    wrap.textContent = '';
    if (!list.length) {
      wrap.appendChild(el('p', 'text-xs text-neu-success py-4', 'No architectural findings or violations detected.'));
      return;
    }
    list.forEach(f => {
      const card = el('div', 'neu-card-sm p-3 border-l-4 text-xs ' + (f.severity === 'high' ? 'border-neu-danger' : (f.severity === 'medium' ? 'border-neu-warning' : 'border-neu-accent')));
      card.appendChild(el('div', 'font-bold uppercase text-[10px] text-neu-muted', `${f.severity} · ${f.finding_type}`));
      card.appendChild(el('div', 'text-neu-fg mt-0.5', f.message));
      wrap.appendChild(card);
    });
  } catch (err) {
    wrap.textContent = err.message;
  }
}

function exportPng() {
  if (!cy) return;
  const a = document.createElement('a');
  a.href = cy.png({ bg: '#E0E5EC', full: true, scale: 2 });
  a.download = `architecture-project-${projectId}.png`;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
}

function showLoader(v) {
  document.getElementById('arch-loader')?.classList.toggle('hidden', !v);
  if (loaderTimer) { clearTimeout(loaderTimer); loaderTimer = null; }
  if (v) loaderTimer = setTimeout(() => document.getElementById('arch-loader')?.classList.add('hidden'), 8000);
}

function showEmpty(title, desc, retry = false) {
  const e = document.getElementById('arch-empty');
  if (!e) return;
  e.classList.remove('hidden');
  document.getElementById('arch-empty-title').textContent = title;
  document.getElementById('arch-empty-desc').textContent = desc;
  document.getElementById('arch-empty-retry')?.classList.toggle('hidden', !retry);
}

function hideEmpty() {
  document.getElementById('arch-empty')?.classList.add('hidden');
}
