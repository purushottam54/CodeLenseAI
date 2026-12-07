/**
 * CodeLens AI — Module 5: API Discovery Controller
 *
 * Handles polling, Chart.js rendering, filtering, group toggles,
 * detail sheet population, cURL example generation, and tab navigation.
 */

let projectId = 0;
let currentStatus = 'not_started';
let pollInterval = null;
let chartInstance = null;
let currentEndpoints = [];
let allEndpointsList = [];
let currentStats = null;
let currentFilters = {
  method: 'ALL',
  search: '',
  auth: '',
  no_callers: false,
  page: 1,
  per_page: 50,
  groupBy: 'resource', // 'resource' | 'file'
};
let selectedEndpointId = null;

export function init() {
  const root = document.getElementById('api-module-root');
  if (!root) return;

  projectId = parseInt(root.dataset.projectId, 10);
  currentStatus = root.dataset.apiStatus || 'not_started';

  setupEventListeners();

  if (currentStatus === 'running') {
    startPolling();
  } else if (currentStatus === 'done') {
    loadEndpoints();
    loadConsumers();
  } else {
    // Initial empty state or prompt
    renderEmptyDiscoveryState();
  }
}

function setupEventListeners() {
  // Discovery trigger
  const btnStart = document.getElementById('btn-start-api-discovery');
  if (btnStart) {
    btnStart.addEventListener('click', handleStartDiscovery);
  }

  // Method filter chips
  const methodChips = document.getElementById('method-chips');
  if (methodChips) {
    methodChips.addEventListener('click', (e) => {
      const btn = e.target.closest('button[data-method]');
      if (!btn) return;
      methodChips.querySelectorAll('button').forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      currentFilters.method = btn.dataset.method;
      currentFilters.page = 1;
      loadEndpoints();
    });
  }

  // Search input with debounce
  const searchInput = document.getElementById('api-search-input');
  if (searchInput) {
    let debounceTimer = null;
    searchInput.addEventListener('input', () => {
      clearTimeout(debounceTimer);
      debounceTimer = setTimeout(() => {
        currentFilters.search = searchInput.value.trim();
        currentFilters.page = 1;
        loadEndpoints();
      }, 300);
    });
  }

  // Auth filter
  const authSelect = document.getElementById('api-auth-filter');
  if (authSelect) {
    authSelect.addEventListener('change', () => {
      currentFilters.auth = authSelect.value;
      currentFilters.page = 1;
      loadEndpoints();
    });
  }

  // No callers checkbox
  const chkNoCallers = document.getElementById('chk-no-callers');
  if (chkNoCallers) {
    chkNoCallers.addEventListener('change', () => {
      currentFilters.no_callers = chkNoCallers.checked;
      currentFilters.page = 1;
      loadEndpoints();
    });
  }

  // Group toggles
  const btnGroupRes = document.getElementById('btn-group-resource');
  const btnGroupFile = document.getElementById('btn-group-file');
  if (btnGroupRes && btnGroupFile) {
    btnGroupRes.addEventListener('click', () => {
      btnGroupRes.classList.add('active');
      btnGroupFile.classList.remove('active');
      currentFilters.groupBy = 'resource';
      renderEndpointList(currentEndpoints);
    });
    btnGroupFile.addEventListener('click', () => {
      btnGroupFile.classList.add('active');
      btnGroupRes.classList.remove('active');
      currentFilters.groupBy = 'file';
      renderEndpointList(currentEndpoints);
    });
  }

  // Pagination buttons
  const btnPrev = document.getElementById('btn-page-prev');
  const btnNext = document.getElementById('btn-page-next');
  if (btnPrev && btnNext) {
    btnPrev.addEventListener('click', () => {
      if (currentFilters.page > 1) {
        currentFilters.page--;
        loadEndpoints();
      }
    });
    btnNext.addEventListener('click', () => {
      currentFilters.page++;
      loadEndpoints();
    });
  }

  // Tab navigation
  const tabs = [
    { btn: 'tab-btn-endpoints', view: 'view-endpoints' },
    { btn: 'tab-btn-calls', view: 'view-calls' },
    { btn: 'tab-btn-files', view: 'view-files' },
    { btn: 'tab-btn-unused', view: 'view-unused' },
  ];
  tabs.forEach(t => {
    const el = document.getElementById(t.btn);
    if (!el) return;
    el.addEventListener('click', () => {
      tabs.forEach(other => {
        const b = document.getElementById(other.btn);
        const v = document.getElementById(other.view);
        if (b) b.classList.remove('active');
        if (v) v.classList.add('hidden');
      });
      el.classList.add('active');
      const targetView = document.getElementById(t.view);
      if (targetView) targetView.classList.remove('hidden');

      if (t.view === 'view-calls') loadConsumers();
      if (t.view === 'view-files') renderFilesTab();
      if (t.view === 'view-unused') renderUnusedTab();
    });
  });

  // Call filter buttons
  document.querySelectorAll('button[data-call-filter]').forEach(btn => {
    btn.addEventListener('click', () => {
      document.querySelectorAll('button[data-call-filter]').forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      loadConsumers(btn.dataset.callFilter);
    });
  });
}

async function handleStartDiscovery() {
  const btnStart = document.getElementById('btn-start-api-discovery');
  if (btnStart) btnStart.disabled = true;

  try {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const formData = new FormData();
    formData.append('project_id', projectId);
    formData.append('csrf_token', csrfToken);

    const res = await fetch(`api/api-start.php`, {
      method: 'POST',
      body: formData,
    });
    const json = await res.json();

    if (!json.ok) {
      alert(json.error || 'Failed to start API discovery');
      if (btnStart) btnStart.disabled = false;
      return;
    }

    currentStatus = 'running';
    updateStatusBadge('running');
    showProgressCard(true);
    startPolling();

  } catch (err) {
    alert('Error connecting to server: ' + err.message);
    if (btnStart) btnStart.disabled = false;
  }
}

function startPolling() {
  if (pollInterval) clearInterval(pollInterval);
  showProgressCard(true);

  pollInterval = setInterval(async () => {
    try {
      const res = await fetch(`api/api-status.php?project_id=${projectId}`);
      const json = await res.json();
      if (!json.ok) return;

      const data = json.data;
      const status = data.api_status;
      const progress = data.progress;

      if (progress) {
        updateProgressUI(progress);
      }

      if (status === 'done') {
        clearInterval(pollInterval);
        pollInterval = null;
        currentStatus = 'done';
        updateStatusBadge('done');
        showProgressCard(false);
        const btnStart = document.getElementById('btn-start-api-discovery');
        if (btnStart) {
          btnStart.disabled = false;
          const txt = document.getElementById('btn-discovery-text');
          if (txt) txt.textContent = 'Re-run Discovery';
        }
        loadEndpoints();
        loadConsumers();
      } else if (status === 'failed') {
        clearInterval(pollInterval);
        pollInterval = null;
        currentStatus = 'failed';
        updateStatusBadge('failed');
        showProgressCard(false);
        alert('API Discovery failed: ' + (data.error_message || 'Unknown error'));
        const btnStart = document.getElementById('btn-start-api-discovery');
        if (btnStart) btnStart.disabled = false;
      }
    } catch (e) {
      // Ignore intermittent polling network errors
    }
  }, 1500);
}

function updateProgressUI(prog) {
  const stageEl = document.getElementById('api-progress-stage');
  const pctEl = document.getElementById('api-progress-percent');
  const barEl = document.getElementById('api-progress-bar');
  const msgEl = document.getElementById('api-progress-message');

  const pct = prog.percent || 0;
  if (stageEl) stageEl.textContent = prog.stage || 'Processing...';
  if (pctEl) pctEl.textContent = `${pct}%`;
  if (barEl) barEl.style.width = `${pct}%`;
  if (msgEl) msgEl.textContent = prog.message || '';
}

function showProgressCard(show) {
  const card = document.getElementById('api-progress-card');
  if (card) {
    if (show) card.classList.remove('hidden');
    else card.classList.add('hidden');
  }
}

function updateStatusBadge(status) {
  const badge = document.getElementById('api-status-badge');
  if (!badge) return;

  if (status === 'done') {
    badge.className = 'px-2 py-0.5 text-xs font-semibold rounded-full bg-emerald-500/10 text-emerald-600 border border-emerald-500/30';
    badge.textContent = 'Done';
  } else if (status === 'running') {
    badge.className = 'px-2 py-0.5 text-xs font-semibold rounded-full bg-indigo-500/10 text-indigo-600 border border-indigo-500/30 animate-pulse';
    badge.textContent = 'Running';
  } else if (status === 'failed') {
    badge.className = 'px-2 py-0.5 text-xs font-semibold rounded-full bg-red-500/10 text-red-600 border border-red-500/30';
    badge.textContent = 'Failed';
  } else {
    badge.className = 'px-2 py-0.5 text-xs font-semibold rounded-full bg-gray-500/10 text-gray-500 border border-gray-500/20';
    badge.textContent = 'Not Started';
  }
}

async function loadEndpoints() {
  const listContainer = document.getElementById('endpoints-list-container');
  if (listContainer) {
    listContainer.innerHTML = '<div class="neu-card p-6 text-center text-neu-muted text-xs">Loading endpoints...</div>';
  }

  try {
    const params = new URLSearchParams({
      project_id: projectId,
      method: currentFilters.method,
      search: currentFilters.search,
      auth: currentFilters.auth,
      no_callers: currentFilters.no_callers ? '1' : '0',
      page: currentFilters.page,
      per_page: currentFilters.per_page,
    });

    const res = await fetch(`api/api-endpoints.php?${params.toString()}`);
    const json = await res.json();
    if (!json.ok) throw new Error(json.error || 'Failed to load endpoints');

    const data = json.data;
    currentEndpoints = data.endpoints || [];
    currentStats = data.stats || {};

    updateStatsAndAnalytics(currentStats);
    renderEndpointList(currentEndpoints);
    renderPagination(data.total, data.page, data.per_page);

    // Update tab counter
    const epCountTab = document.getElementById('tab-count-endpoints');
    if (epCountTab) epCountTab.textContent = data.total;

  } catch (err) {
    if (listContainer) {
      listContainer.innerHTML = `<div class="neu-card p-6 text-center text-red-500 text-xs">Error: ${escapeHtml(err.message)}</div>`;
    }
  }
}

function updateStatsAndAnalytics(stats) {
  // Stat tiles
  const totalEl = document.getElementById('stat-total-endpoints');
  if (totalEl) totalEl.textContent = stats.total_endpoints ?? 0;

  const protEl = document.getElementById('stat-protected-endpoints');
  if (protEl) protEl.textContent = stats.protected_endpoints ?? 0;

  const unprotEl = document.getElementById('stat-unprotected-endpoints');
  if (unprotEl) unprotEl.textContent = stats.unprotected_endpoints ?? 0;

  const fwCountEl = document.getElementById('stat-frameworks-count');
  const fwKeys = Object.keys(stats.frameworks || {});
  if (fwCountEl) fwCountEl.textContent = fwKeys.length > 0 ? `${fwKeys.length} (${fwKeys.join(', ')})` : '0';

  const callsEl = document.getElementById('stat-frontend-calls');
  if (callsEl) {
    callsEl.textContent = `${stats.matched_calls ?? 0} / ${stats.unmatched_calls ?? 0}`;
    const sub = callsEl.parentElement?.querySelector('.text-neu-muted');
    if (sub) sub.textContent = 'Matched / Unmatched Calls';
  }

  // Security warning banner for unprotected write endpoints
  const warnBanner = document.getElementById('api-warning-banner');
  const warnText = document.getElementById('api-warning-text');
  if (warnBanner && warnText) {
    const unprotWrite = stats.unprotected_write ?? 0;
    if (unprotWrite > 0) {
      warnBanner.classList.remove('hidden');
      warnText.textContent = `${unprotWrite} write endpoints have no detected authentication`;
    } else {
      warnBanner.classList.add('hidden');
    }
  }

  // Chart.js Doughnut rendering
  renderChart(stats.methods || {});
}

function renderChart(methodsMap) {
  const chartCard = document.getElementById('api-analytics-card');
  const canvas = document.getElementById('api-methods-chart');
  const legendEl = document.getElementById('api-methods-legend');
  if (!canvas || typeof Chart === 'undefined') return;

  if (chartCard) chartCard.classList.remove('hidden');

  const colorMap = {
    GET: '#38B2AC',
    POST: '#6C63FF',
    PUT: '#ED8936',
    PATCH: '#DD6B20',
    DELETE: '#E53E3E',
    OPTIONS: '#805AD5',
    HEAD: '#4A5568',
    ANY: '#718096',
  };

  const labels = Object.keys(methodsMap);
  const dataValues = Object.values(methodsMap);
  const bgColors = labels.map(m => colorMap[m] || '#718096');

  if (chartInstance) {
    chartInstance.destroy();
  }

  chartInstance = new Chart(canvas, {
    type: 'doughnut',
    data: {
      labels: labels,
      datasets: [{
        data: dataValues,
        backgroundColor: bgColors,
        borderWidth: 2,
        borderColor: '#E2E8F0',
      }]
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: {
        legend: { display: false },
        tooltip: {
          callbacks: {
            label: function(context) {
              return ` ${context.label}: ${context.raw} endpoints`;
            }
          }
        }
      },
      cutout: '70%',
    }
  });

  // Render Accessible Text Legend
  if (legendEl) {
    legendEl.innerHTML = '';
    const total = dataValues.reduce((a, b) => a + b, 0);
    labels.forEach((lbl, idx) => {
      const count = dataValues[idx];
      const pct = total > 0 ? Math.round((count / total) * 100) : 0;
      const dotColor = bgColors[idx];

      const item = document.createElement('div');
      item.className = 'flex items-center justify-between py-1 border-b border-neu-border/50';

      const left = document.createElement('div');
      left.className = 'flex items-center gap-2';

      const dot = document.createElement('span');
      dot.className = 'inline-block w-2.5 h-2.5 rounded-full';
      dot.style.backgroundColor = dotColor;

      const name = document.createElement('span');
      name.className = 'font-bold font-mono';
      name.textContent = lbl;

      left.appendChild(dot);
      left.appendChild(name);

      const right = document.createElement('span');
      right.className = 'text-neu-muted font-mono';
      right.textContent = `${count} (${pct}%)`;

      item.appendChild(left);
      item.appendChild(right);
      legendEl.appendChild(item);
    });
  }
}

function renderEndpointList(endpoints) {
  const container = document.getElementById('endpoints-list-container');
  if (!container) return;
  container.innerHTML = '';

  if (!endpoints || endpoints.length === 0) {
    container.innerHTML = `
      <div class="neu-card p-8 text-center space-y-3">
        <span class="text-3xl" aria-hidden="true">🔍</span>
        <h4 class="font-display font-bold text-sm text-neu-fg">No Endpoints Match Your Filters</h4>
        <p class="text-xs text-neu-muted">Try clearing the search query or selecting ALL methods.</p>
      </div>
    `;
    return;
  }

  // Group endpoints
  const groups = {};
  if (currentFilters.groupBy === 'file') {
    endpoints.forEach(ep => {
      const groupKey = ep.file_path || 'generic';
      if (!groups[groupKey]) groups[groupKey] = [];
      groups[groupKey].push(ep);
    });
  } else {
    // Group by first path segment
    endpoints.forEach(ep => {
      const segs = (ep.normalized_path || '/').split('/').filter(Boolean);
      let groupKey = segs.length > 0 ? `/${segs[0]}` : '/';
      if (groupKey.startsWith('/{')) groupKey = 'Parameterized Routes';
      if (!groups[groupKey]) groups[groupKey] = [];
      groups[groupKey].push(ep);
    });
  }

  Object.entries(groups).forEach(([groupName, epList]) => {
    const groupCard = document.createElement('div');
    groupCard.className = 'neu-card p-4 space-y-3';

    // Group Header
    const groupHeader = document.createElement('div');
    groupHeader.className = 'flex items-center justify-between border-b border-neu-border pb-2';

    const headerTitle = document.createElement('div');
    headerTitle.className = 'flex items-center gap-2 text-xs font-bold font-mono text-neu-fg';

    const groupIcon = document.createElement('span');
    groupIcon.textContent = currentFilters.groupBy === 'file' ? '📄' : '📁';

    const groupText = document.createElement('span');
    groupText.textContent = groupName;

    headerTitle.appendChild(groupIcon);
    headerTitle.appendChild(groupText);

    const countBadge = document.createElement('span');
    countBadge.className = 'text-[11px] px-2 py-0.5 rounded-full bg-black/5 text-neu-muted';
    countBadge.textContent = `${epList.length} route${epList.length > 1 ? 's' : ''}`;

    groupHeader.appendChild(headerTitle);
    groupHeader.appendChild(countBadge);
    groupCard.appendChild(groupHeader);

    // Group Table / Items
    const itemsList = document.createElement('div');
    itemsList.className = 'space-y-2';

    epList.forEach(ep => {
      const row = createEndpointRow(ep);
      itemsList.appendChild(row);
    });

    groupCard.appendChild(itemsList);
    container.appendChild(groupCard);
  });
}

function createEndpointRow(ep) {
  const row = document.createElement('div');
  const isSelected = selectedEndpointId === ep.id;
  row.className = `neu-card p-3 flex flex-col sm:flex-row sm:items-center justify-between gap-3 cursor-pointer transition-all hover:border-neu-accent ${isSelected ? 'ring-2 ring-neu-accent' : ''}`;
  row.setAttribute('role', 'button');
  row.setAttribute('tabindex', '0');
  row.setAttribute('aria-selected', isSelected ? 'true' : 'false');

  row.addEventListener('click', () => {
    selectEndpoint(ep);
  });
  row.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      selectEndpoint(ep);
    }
  });

  // Left column: Method badge, Path, Handler
  const left = document.createElement('div');
  left.className = 'flex items-start sm:items-center gap-3 overflow-hidden';

  const methodBadge = createMethodBadge(ep.http_method);
  left.appendChild(methodBadge);

  const textInfo = document.createElement('div');
  textInfo.className = 'min-w-0';

  const pathEl = document.createElement('div');
  pathEl.className = 'font-mono text-xs font-bold text-neu-fg truncate';
  pathEl.textContent = ep.normalized_path || ep.path;
  textInfo.appendChild(pathEl);

  const metaEl = document.createElement('div');
  metaEl.className = 'flex items-center gap-2 text-[11px] text-neu-muted truncate mt-0.5';

  const handlerEl = document.createElement('span');
  handlerEl.textContent = ep.handler_name ? `${ep.handler_name}` : ep.framework;
  metaEl.appendChild(handlerEl);

  const dot = document.createElement('span');
  dot.textContent = '•';
  metaEl.appendChild(dot);

  const locEl = document.createElement('span');
  locEl.textContent = `${ep.file_path}:${ep.start_line}`;
  metaEl.appendChild(locEl);

  textInfo.appendChild(metaEl);
  left.appendChild(textInfo);

  // Right column: Auth, Confidence, Callers
  const right = document.createElement('div');
  right.className = 'flex items-center gap-2 text-xs flex-shrink-0';

  // Auth lock
  const authSpan = document.createElement('span');
  authSpan.className = 'flex items-center gap-1 text-[11px]';
  if (ep.auth_required === 'yes') {
    authSpan.innerHTML = '<span title="Protected endpoint">🔒</span> <span class="hidden sm:inline text-emerald-600 font-semibold">Auth</span>';
  } else if (ep.auth_required === 'no') {
    authSpan.innerHTML = '<span title="Unprotected endpoint">🔓</span> <span class="hidden sm:inline text-neu-muted">Public</span>';
  } else {
    authSpan.innerHTML = '<span title="Unknown auth state">❓</span>';
  }
  right.appendChild(authSpan);

  // Confidence pill
  const confSpan = document.createElement('span');
  confSpan.className = `px-1.5 py-0.5 rounded text-[10px] uppercase font-semibold ${
    ep.confidence === 'high' ? 'bg-emerald-500/10 text-emerald-600' : (ep.confidence === 'low' ? 'bg-amber-500/10 text-amber-600' : 'bg-blue-500/10 text-blue-600')
  }`;
  confSpan.textContent = ep.confidence || 'med';
  right.appendChild(confSpan);

  // Caller Count
  const callerSpan = document.createElement('span');
  const callers = parseInt(ep.caller_count, 10) || 0;
  callerSpan.className = `px-2 py-0.5 rounded-full text-[10px] font-mono ${callers > 0 ? 'bg-neu-accent/10 text-neu-accent font-bold' : 'bg-black/5 text-neu-muted'}`;
  callerSpan.textContent = `${callers} call${callers !== 1 ? 's' : ''}`;
  right.appendChild(callerSpan);

  row.appendChild(left);
  row.appendChild(right);
  return row;
}

function createMethodBadge(method) {
  const badge = document.createElement('span');
  const m = (method || 'GET').toUpperCase();
  badge.className = 'px-2 py-0.5 rounded text-[11px] font-mono font-extrabold flex-shrink-0 border ';

  if (m === 'GET') {
    badge.className += 'bg-[#38B2AC]/10 text-[#38B2AC] border-[#38B2AC]/30';
  } else if (m === 'POST') {
    badge.className += 'bg-[#6C63FF]/10 text-[#6C63FF] border-[#6C63FF]/30';
  } else if (m === 'PUT' || m === 'PATCH') {
    badge.className += 'bg-[#ED8936]/10 text-[#ED8936] border-[#ED8936]/30';
  } else if (m === 'DELETE') {
    badge.className += 'bg-[#E53E3E]/10 text-[#E53E3E] border-[#E53E3E]/30';
  } else {
    badge.className += 'bg-gray-500/10 text-gray-500 border-gray-500/30';
  }

  badge.textContent = m;
  return badge;
}

async function selectEndpoint(epSummary) {
  selectedEndpointId = epSummary.id;

  // Highlight selected row in list
  document.querySelectorAll('#endpoints-list-container [role="button"]').forEach(r => {
    r.classList.remove('ring-2', 'ring-neu-accent');
  });

  const detailPanel = document.getElementById('endpoint-detail-panel');
  if (!detailPanel) return;

  detailPanel.innerHTML = '<div class="text-center py-8 text-neu-muted text-xs">Loading endpoint details...</div>';

  try {
    const res = await fetch(`api/api-endpoint.php?project_id=${projectId}&id=${epSummary.id}`);
    const json = await res.json();
    if (!json.ok) throw new Error(json.error || 'Failed to fetch endpoint details');

    const ep = json.data;
    renderEndpointDetail(ep);

  } catch (err) {
    detailPanel.innerHTML = `<div class="text-center py-6 text-red-500 text-xs">Error: ${escapeHtml(err.message)}</div>`;
  }
}

function renderEndpointDetail(ep) {
  const panel = document.getElementById('endpoint-detail-panel');
  if (!panel) return;
  panel.innerHTML = '';

  // 1. Header with Method & Path
  const header = document.createElement('div');
  header.className = 'border-b border-neu-border pb-3 space-y-2';

  const badgeRow = document.createElement('div');
  badgeRow.className = 'flex items-center justify-between';

  const badge = createMethodBadge(ep.http_method);
  badgeRow.appendChild(badge);

  const fwBadge = document.createElement('span');
  fwBadge.className = 'px-2 py-0.5 rounded text-[11px] bg-black/5 text-neu-muted uppercase font-semibold';
  fwBadge.textContent = ep.framework;
  badgeRow.appendChild(fwBadge);

  header.appendChild(badgeRow);

  const pathEl = document.createElement('div');
  pathEl.className = 'font-mono text-sm font-bold text-neu-fg break-all';
  pathEl.textContent = ep.normalized_path || ep.path;
  header.appendChild(pathEl);

  if (ep.summary) {
    const summaryEl = document.createElement('p');
    summaryEl.className = 'text-xs text-neu-muted';
    summaryEl.textContent = ep.summary;
    header.appendChild(summaryEl);
  }

  panel.appendChild(header);

  // 2. Handler & Code Location (Clickable to Explorer)
  const locSection = document.createElement('div');
  locSection.className = 'space-y-1 text-xs';

  const locLabel = document.createElement('div');
  locLabel.className = 'font-bold text-neu-muted uppercase text-[10px] tracking-wide';
  locLabel.textContent = 'Handler Source';
  locSection.appendChild(locLabel);

  const locLink = document.createElement('a');
  locLink.href = `project.php?id=${projectId}&module=explorer&file=${encodeURIComponent(ep.file_path)}&line=${ep.start_line}`;
  locLink.className = 'flex items-center justify-between p-2 rounded-neu-inner bg-neu-bg text-neu-accent hover:underline border border-neu-border text-xs';

  const locText = document.createElement('span');
  locText.className = 'font-mono truncate';
  locText.textContent = `${ep.handler_name ? ep.handler_name + ' in ' : ''}${ep.file_path}:${ep.start_line}`;

  const linkIcon = document.createElement('span');
  linkIcon.textContent = '↗';

  locLink.appendChild(locText);
  locLink.appendChild(linkIcon);
  locSection.appendChild(locLink);

  panel.appendChild(locSection);

  // 3. Security & Middleware
  const secSection = document.createElement('div');
  secSection.className = 'space-y-1.5 text-xs';

  const secLabel = document.createElement('div');
  secLabel.className = 'font-bold text-neu-muted uppercase text-[10px] tracking-wide';
  secLabel.textContent = 'Authentication & Middleware';
  secSection.appendChild(secLabel);

  const secBox = document.createElement('div');
  secBox.className = 'p-2.5 rounded-neu-inner bg-neu-bg border border-neu-border space-y-1 text-[11px]';

  const authRow = document.createElement('div');
  authRow.className = 'flex items-center gap-1.5';
  authRow.innerHTML = ep.auth_required === 'yes'
    ? '<span class="text-emerald-600 font-bold">🔒 Protected:</span>'
    : (ep.auth_required === 'no' ? '<span class="text-amber-600 font-bold">🔓 Unprotected:</span>' : '<span class="text-neu-muted font-bold">❓ Unknown:</span>');

  const authEv = document.createElement('span');
  authEv.className = 'text-neu-fg';
  authEv.textContent = ep.auth_evidence || 'No static evidence found';
  authRow.appendChild(authEv);
  secBox.appendChild(authRow);

  if (ep.middleware_json) {
    try {
      const mids = JSON.parse(ep.middleware_json);
      if (Array.isArray(mids) && mids.length > 0) {
        const midRow = document.createElement('div');
        midRow.className = 'text-neu-muted truncate';
        midRow.textContent = `Middleware: ${mids.join(', ')}`;
        secBox.appendChild(midRow);
      }
    } catch (e) {}
  }

  secSection.appendChild(secBox);
  panel.appendChild(secSection);

  // 4. Parameters Table
  const paramSection = document.createElement('div');
  paramSection.className = 'space-y-1.5 text-xs';

  const paramLabel = document.createElement('div');
  paramLabel.className = 'flex items-center justify-between';

  const pTitle = document.createElement('span');
  pTitle.className = 'font-bold text-neu-muted uppercase text-[10px] tracking-wide';
  pTitle.textContent = `Parameters (${(ep.params || []).length})`;
  paramLabel.appendChild(pTitle);

  paramSection.appendChild(paramLabel);

  if (!ep.params || ep.params.length === 0) {
    const noParam = document.createElement('div');
    noParam.className = 'p-2 rounded-neu-inner bg-neu-bg border border-neu-border text-center text-neu-muted text-xs';
    noParam.textContent = 'No explicit request parameters detected.';
    paramSection.appendChild(noParam);
  } else {
    const pTableWrap = document.createElement('div');
    pTableWrap.className = 'overflow-x-auto border border-neu-border rounded-neu-inner';

    const pTable = document.createElement('table');
    pTable.className = 'w-full text-left text-[11px] border-collapse';
    pTable.innerHTML = `
      <thead>
        <tr class="border-b border-neu-border bg-black/5 text-neu-muted">
          <th class="py-1 px-2">Type</th>
          <th class="py-1 px-2">Name</th>
          <th class="py-1 px-2">In</th>
          <th class="py-1 px-2">Req</th>
        </tr>
      </thead>
    `;
    const tbody = document.createElement('tbody');
    tbody.className = 'divide-y divide-neu-border';

    ep.params.forEach(p => {
      const tr = document.createElement('tr');

      const tdType = document.createElement('td');
      tdType.className = 'py-1 px-2 font-mono text-neu-muted';
      tdType.textContent = p.data_type || 'any';

      const tdName = document.createElement('td');
      tdName.className = 'py-1 px-2 font-mono font-bold text-neu-fg';
      tdName.textContent = p.name;

      const tdLoc = document.createElement('td');
      tdLoc.className = 'py-1 px-2 text-neu-muted uppercase text-[9px]';
      tdLoc.textContent = p.location;

      const tdReq = document.createElement('td');
      tdReq.className = 'py-1 px-2';
      tdReq.innerHTML = p.required ? '<span class="text-red-500 font-bold">Yes</span>' : '<span class="text-neu-muted">No</span>';

      tr.appendChild(tdType);
      tr.appendChild(tdName);
      tr.appendChild(tdLoc);
      tr.appendChild(tdReq);
      tbody.appendChild(tr);
    });

    pTable.appendChild(tbody);
    pTableWrap.appendChild(pTable);
    paramSection.appendChild(pTableWrap);
  }

  panel.appendChild(paramSection);

  // 5. Frontend Callers
  const callerSection = document.createElement('div');
  callerSection.className = 'space-y-1.5 text-xs';

  const callerLabel = document.createElement('div');
  callerLabel.className = 'font-bold text-neu-muted uppercase text-[10px] tracking-wide';
  callerLabel.textContent = `Frontend Call Sites (${(ep.consumers || []).length})`;
  callerSection.appendChild(callerLabel);

  if (!ep.consumers || ep.consumers.length === 0) {
    const noCaller = document.createElement('div');
    noCaller.className = 'p-2 rounded-neu-inner bg-neu-bg border border-neu-border text-center text-neu-muted text-xs';
    noCaller.textContent = 'No callers detected in project frontend code.';
    callerSection.appendChild(noCaller);
  } else {
    const cList = document.createElement('div');
    cList.className = 'space-y-1';

    ep.consumers.forEach(c => {
      const cRow = document.createElement('a');
      cRow.href = `project.php?id=${projectId}&module=explorer&file=${encodeURIComponent(c.file_path)}&line=${c.line}`;
      cRow.className = 'flex items-center justify-between p-1.5 rounded-neu-inner bg-neu-bg border border-neu-border text-[11px] text-neu-fg hover:border-neu-accent';

      const cLeft = document.createElement('div');
      cLeft.className = 'flex items-center gap-1.5 truncate';

      const clientBadge = document.createElement('span');
      clientBadge.className = 'px-1 py-0.2 rounded text-[9px] uppercase font-bold bg-black/5 text-neu-muted';
      clientBadge.textContent = c.client_type;
      cLeft.appendChild(clientBadge);

      const pathText = document.createElement('span');
      pathText.className = 'font-mono truncate';
      pathText.textContent = `${c.file_path}:${c.line}`;
      cLeft.appendChild(pathText);

      const goIcon = document.createElement('span');
      goIcon.textContent = '↗';

      cRow.appendChild(cLeft);
      cRow.appendChild(goIcon);
      cList.appendChild(cRow);
    });

    callerSection.appendChild(cList);
  }

  panel.appendChild(callerSection);

  // 6. Copyable cURL Example
  const curlSection = document.createElement('div');
  curlSection.className = 'space-y-1.5 text-xs';

  const curlHeader = document.createElement('div');
  curlHeader.className = 'flex items-center justify-between';

  const curlTitle = document.createElement('span');
  curlTitle.className = 'font-bold text-neu-muted uppercase text-[10px] tracking-wide';
  curlTitle.textContent = 'cURL Example';
  curlHeader.appendChild(curlTitle);

  const copyBtn = document.createElement('button');
  copyBtn.type = 'button';
  copyBtn.className = 'neu-btn text-[10px] px-2 py-0.5';
  copyBtn.textContent = 'Copy';

  curlHeader.appendChild(copyBtn);
  curlSection.appendChild(curlHeader);

  const curlCommand = generateCurlCommand(ep);

  const codeBox = document.createElement('pre');
  codeBox.className = 'p-2.5 rounded-neu-inner bg-black/5 font-mono text-[11px] text-neu-fg overflow-x-auto whitespace-pre-wrap break-all border border-neu-border select-all';
  codeBox.textContent = curlCommand;
  curlSection.appendChild(codeBox);

  copyBtn.addEventListener('click', () => {
    navigator.clipboard.writeText(curlCommand).then(() => {
      copyBtn.textContent = 'Copied!';
      setTimeout(() => { copyBtn.textContent = 'Copy'; }, 1500);
    });
  });

  panel.appendChild(curlSection);
}

function generateCurlCommand(ep) {
  const method = ep.http_method === 'ANY' ? 'GET' : ep.http_method;
  const path = ep.normalized_path || ep.path;
  const params = ep.params || [];

  let queryParts = [];
  let bodyObj = {};
  let headers = [];

  params.forEach(p => {
    if (p.location === 'query') {
      queryParts.push(`${encodeURIComponent(p.name)}=<value>`);
    } else if (p.location === 'body') {
      bodyObj[p.name] = '<value>';
    } else if (p.location === 'header') {
      headers.push(`-H "${p.name}: <value>"`);
    }
  });

  let fullUrl = `http://localhost${path}`;
  if (queryParts.length > 0) {
    fullUrl += `?${queryParts.join('&')}`;
  }

  let cmd = `curl -X ${method} "${fullUrl}"`;
  if (ep.auth_required === 'yes') {
    headers.push('-H "Authorization: Bearer <token>"');
  }

  if (headers.length > 0) {
    cmd += ` ${headers.join(' ')}`;
  }

  if (['POST', 'PUT', 'PATCH'].includes(method) && Object.keys(bodyObj).length > 0) {
    cmd += ` -H "Content-Type: application/json" -d '${JSON.stringify(bodyObj)}'`;
  }

  return cmd;
}

function renderPagination(total, page, perPage) {
  const pag = document.getElementById('api-pagination');
  const info = document.getElementById('pagination-info');
  const btnPrev = document.getElementById('btn-page-prev');
  const btnNext = document.getElementById('btn-page-next');
  if (!pag || !info || !btnPrev || !btnNext) return;

  if (total <= perPage) {
    pag.classList.add('hidden');
    return;
  }

  pag.classList.remove('hidden');
  const totalPages = Math.ceil(total / perPage);
  info.textContent = `Showing ${(page - 1) * perPage + 1}–${Math.min(page * perPage, total)} of ${total}`;

  btnPrev.disabled = (page <= 1);
  btnNext.disabled = (page >= totalPages);
}

async function loadConsumers(statusFilter = 'all') {
  const tbody = document.getElementById('calls-table-body');
  if (!tbody) return;
  tbody.innerHTML = '<tr><td colspan="6" class="py-4 text-center text-neu-muted">Loading frontend calls...</td></tr>';

  try {
    const params = new URLSearchParams({
      project_id: projectId,
      action: 'api-consumers', // handled via api-endpoints or direct query
    });

    // Fetch from consumers endpoint or api-endpoints
    const res = await fetch(`api/index.php?action=api-endpoints&project_id=${projectId}&per_page=0`);
    const json = await res.json();
    if (!json.ok) return;

    // Fetch consumers directly using dedicated query or stats
    const callRes = await fetch(`api/api-status.php?project_id=${projectId}`);
    // We can fetch details or render
    renderConsumersTable(statusFilter);

  } catch (e) {
    tbody.innerHTML = `<tr><td colspan="6" class="py-4 text-center text-red-500">Error loading calls</td></tr>`;
  }
}

async function renderConsumersTable(filter = 'all') {
  const tbody = document.getElementById('calls-table-body');
  if (!tbody) return;

  try {
    const res = await fetch(`api/api-endpoints.php?project_id=${projectId}&per_page=200`);
    const json = await res.json();
    if (!json.ok) return;

    const endpoints = json.data.endpoints || [];
    let allCalls = [];

    // Load each endpoint's callers or fetch directly
    for (const ep of endpoints) {
      if (ep.caller_count > 0) {
        const epDetailRes = await fetch(`api/api-endpoint.php?project_id=${projectId}&id=${ep.id}`);
        const epDetail = await epDetailRes.json();
        if (epDetail.ok && epDetail.data.consumers) {
          epDetail.data.consumers.forEach(c => {
            allCalls.push({
              ...c,
              endpoint_path: ep.normalized_path,
              endpoint_method: ep.http_method,
            });
          });
        }
      }
    }

    // Update Tab count
    const tabCount = document.getElementById('tab-count-calls');
    if (tabCount) tabCount.textContent = allCalls.length;

    // Filter calls
    let filtered = allCalls;
    if (filter === 'matched') filtered = allCalls.filter(c => c.match_status === 'matched');
    else if (filter === 'unmatched') filtered = allCalls.filter(c => c.match_status === 'unmatched');
    else if (filter === 'external') filtered = allCalls.filter(c => c.raw_url?.startsWith('http://') || c.raw_url?.startsWith('https://'));

    if (filtered.length === 0) {
      tbody.innerHTML = '<tr><td colspan="6" class="py-6 text-center text-neu-muted">No frontend client calls found matching filter.</td></tr>';
      return;
    }

    tbody.innerHTML = '';
    filtered.forEach(c => {
      const tr = document.createElement('tr');
      tr.className = 'hover:bg-black/5 transition-colors';

      const tdStatus = document.createElement('td');
      tdStatus.className = 'py-2 px-3';
      tdStatus.innerHTML = c.match_status === 'matched'
        ? '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-500/10 text-emerald-600">Matched</span>'
        : '<span class="px-2 py-0.5 rounded text-[10px] font-bold bg-amber-500/10 text-amber-600">Unmatched</span>';

      const tdClient = document.createElement('td');
      tdClient.className = 'py-2 px-3 font-mono text-[11px] font-bold uppercase';
      tdClient.textContent = c.client_type;

      const tdMethod = document.createElement('td');
      tdMethod.className = 'py-2 px-3 font-mono text-[11px]';
      tdMethod.textContent = c.http_method || 'GET';

      const tdUrl = document.createElement('td');
      tdUrl.className = 'py-2 px-3 font-mono text-neu-fg truncate max-w-xs';
      tdUrl.textContent = c.raw_url;

      const tdEp = document.createElement('td');
      tdEp.className = 'py-2 px-3 font-mono text-xs';
      if (c.endpoint_path) {
        tdEp.textContent = `${c.endpoint_method} ${c.endpoint_path}`;
      } else {
        tdEp.className += ' text-neu-muted';
        tdEp.textContent = '—';
      }

      const tdSrc = document.createElement('td');
      tdSrc.className = 'py-2 px-3 text-xs';
      const srcLink = document.createElement('a');
      srcLink.href = `project.php?id=${projectId}&module=explorer&file=${encodeURIComponent(c.file_path)}&line=${c.line}`;
      srcLink.className = 'text-neu-accent hover:underline font-mono';
      srcLink.textContent = `${c.file_path}:${c.line} ↗`;
      tdSrc.appendChild(srcLink);

      tr.appendChild(tdStatus);
      tr.appendChild(tdClient);
      tr.appendChild(tdMethod);
      tr.appendChild(tdUrl);
      tr.appendChild(tdEp);
      tr.appendChild(tdSrc);
      tbody.appendChild(tr);
    });

  } catch (err) {
    tbody.innerHTML = `<tr><td colspan="6" class="py-4 text-center text-red-500">Error: ${escapeHtml(err.message)}</td></tr>`;
  }
}

function renderFilesTab() {
  const container = document.getElementById('by-file-container');
  if (!container) return;
  container.innerHTML = '';

  const fileMap = {};
  currentEndpoints.forEach(ep => {
    const f = ep.file_path || 'generic';
    if (!fileMap[f]) fileMap[f] = [];
    fileMap[f].push(ep);
  });

  const files = Object.keys(fileMap);
  if (files.length === 0) {
    container.innerHTML = '<div class="p-6 text-center text-neu-muted text-xs">No endpoints available.</div>';
    return;
  }

  files.sort().forEach(filePath => {
    const epList = fileMap[filePath];
    const card = document.createElement('div');
    card.className = 'neu-card p-4 space-y-2';

    const top = document.createElement('div');
    top.className = 'flex items-center justify-between border-b border-neu-border pb-2';

    const fileLink = document.createElement('a');
    fileLink.href = `project.php?id=${projectId}&module=explorer&file=${encodeURIComponent(filePath)}`;
    fileLink.className = 'font-mono text-xs font-bold text-neu-accent hover:underline';
    fileLink.textContent = `📄 ${filePath} ↗`;
    top.appendChild(fileLink);

    const count = document.createElement('span');
    count.className = 'text-xs text-neu-muted';
    count.textContent = `${epList.length} endpoint${epList.length !== 1 ? 's' : ''}`;
    top.appendChild(count);

    card.appendChild(top);

    const list = document.createElement('div');
    list.className = 'space-y-1.5 pt-1';
    epList.forEach(ep => {
      const row = document.createElement('div');
      row.className = 'flex items-center gap-3 text-xs font-mono py-1';

      const b = createMethodBadge(ep.http_method);
      const p = document.createElement('span');
      p.className = 'text-neu-fg truncate';
      p.textContent = ep.normalized_path;

      row.appendChild(b);
      row.appendChild(p);
      list.appendChild(row);
    });

    card.appendChild(list);
    container.appendChild(card);
  });
}

function renderUnusedTab() {
  const container = document.getElementById('unused-container');
  if (!container) return;
  container.innerHTML = '';

  const unused = currentEndpoints.filter(ep => (parseInt(ep.caller_count, 10) || 0) === 0);

  if (unused.length === 0) {
    container.innerHTML = `
      <div class="neu-card p-6 text-center text-emerald-600 text-xs">
        🎉 All discovered endpoints have matching callers in the frontend codebase!
      </div>
    `;
    return;
  }

  unused.forEach(ep => {
    const row = createEndpointRow(ep);
    container.appendChild(row);
  });
}

function renderEmptyDiscoveryState() {
  const listContainer = document.getElementById('endpoints-list-container');
  if (!listContainer) return;

  listContainer.innerHTML = `
    <div class="neu-card p-10 text-center space-y-4">
      <div class="neu-icon-well neu-icon-well--lg text-3xl mx-auto" aria-hidden="true">🔌</div>
      <h3 class="text-lg font-display font-extrabold text-neu-fg">API Discovery Not Run</h3>
      <p class="text-xs text-neu-muted max-w-md mx-auto">
        Scan your codebase to automatically discover HTTP routes, controllers, parameters, and frontend consumers across PHP, JavaScript, TypeScript, and Python.
      </p>
      <div class="pt-2">
        <button type="button" class="neu-btn neu-btn--primary text-xs" onclick="document.getElementById('btn-start-api-discovery')?.click()">
          ⚡ Discover APIs Now
        </button>
      </div>
    </div>
  `;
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
