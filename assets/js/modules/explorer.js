/**
 * CodeLens AI — Module 3: Code Explorer Controller
 *
 * ES Module handling:
 * - Three-pane explorer (file tree, symbol catalog, source reader)
 * - Background AST parsing jobs with live 1.5s polling
 * - Highlight.js syntax coloring with line-range jump & highlight
 * - Real-time file filtering, symbol kind filters, and mobile pane toggling
 */

let pollInterval = null;
let activeFileId = null;
let currentFileSymbols = [];
let activeKindFilter = '';

export function init() {
  const root = document.getElementById('explorer-module-root');
  if (!root) return;

  const projectId = parseInt(root.dataset.projectId || '0', 10);
  if (!projectId) return;

  // Elements
  const btnStartParse = document.getElementById('btn-start-parse');
  const parseBtnSpinner = document.getElementById('parse-btn-spinner');
  const parseBtnIcon = document.getElementById('parse-btn-icon');
  const parseBtnLabel = document.getElementById('parse-btn-label');
  const statusBadge = document.getElementById('explorer-status-badge');
  const progressContainer = document.getElementById('parse-progress-container');
  const progressBar = document.getElementById('parse-progress-bar');
  const progressPercent = document.getElementById('parse-progress-percent');
  const progressFile = document.getElementById('parse-progress-file');
  const liveRegion = document.getElementById('explorer-live-region');

  // Stats Elements
  const statsGrid = document.getElementById('explorer-stats-grid');
  const statParsedFiles = document.getElementById('stat-parsed-files');
  const statTotalSymbols = document.getElementById('stat-total-symbols');
  const statClasses = document.getElementById('stat-classes');
  const statFunctions = document.getElementById('stat-functions');
  const statImports = document.getElementById('stat-imports');
  const statFailedSkipped = document.getElementById('stat-failed-skipped');

  // Pane Elements
  const treeContainer = document.getElementById('file-tree-container');
  const treeSearchInput = document.getElementById('tree-search-input');
  const treeFilesCount = document.getElementById('tree-files-count');

  const symbolContainer = document.getElementById('symbol-list-container');
  const symbolSearchInput = document.getElementById('symbol-search-input');
  const symbolsTargetFile = document.getElementById('symbols-target-file');
  const symbolsCountBadge = document.getElementById('symbols-count-badge');
  const kindFilterButtons = document.querySelectorAll('.symbol-kind-filter');

  const viewerWrapper = document.getElementById('code-viewer-wrapper');
  const viewerEmpty = document.getElementById('code-viewer-empty');
  const viewerFilePath = document.getElementById('viewer-file-path');
  const viewerFileMeta = document.getElementById('viewer-file-meta');
  const viewerLangBadge = document.getElementById('viewer-lang-badge');
  const viewerErrorAlert = document.getElementById('viewer-error-alert');
  const viewerErrorText = document.getElementById('viewer-error-text');
  const viewerImportsAccordion = document.getElementById('viewer-imports-accordion');
  const viewerImportsCount = document.getElementById('viewer-imports-count');
  const viewerImportsList = document.getElementById('viewer-imports-list');
  const codeContent = document.getElementById('code-content');
  const codeLineNumbers = document.getElementById('code-line-numbers');

  function announce(msg) {
    if (liveRegion) liveRegion.textContent = msg;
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

  function escapeHtml(str) {
    if (!str) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  // ── Mobile Pane Switcher ──────────────────────────────────────
  const mobileTabs = document.querySelectorAll('.mobile-pane-tab');
  mobileTabs.forEach(tab => {
    tab.addEventListener('click', () => {
      mobileTabs.forEach(t => t.classList.remove('neu-tab--active', 'active'));
      tab.classList.add('neu-tab--active', 'active');
      const targetPane = tab.dataset.pane;

      document.querySelectorAll('.mobile-pane').forEach(p => {
        p.classList.add('hidden');
        p.classList.remove('lg:block');
      });

      const activePane = document.getElementById(`pane-${targetPane}`);
      if (activePane) {
        activePane.classList.remove('hidden');
      }
    });
  });

  // ── Background Parse Job Handler ──────────────────────────────
  btnStartParse?.addEventListener('click', async () => {
    if (btnStartParse.disabled) return;
    setParsingState(true, 'Starting parser engine...');
    announce('Initiating background AST parser...');

    try {
      const res = await fetch('api/parse-start.php', {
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
        throw new Error(json.error || 'Failed to start parsing job.');
      }

      window.CodeLens?.showToast('AST parsing started in background', 'info');
      startPolling();

    } catch (err) {
      setParsingState(false);
      announce(`Parsing start error: ${err.message}`);
      window.CodeLens?.showToast(err.message, 'danger');
    }
  });

  function startPolling() {
    if (pollInterval) clearInterval(pollInterval);
    pollInterval = setInterval(checkParseStatus, 1500);
    checkParseStatus();
  }

  async function checkParseStatus() {
    try {
      const res = await fetch(`api/parse-status.php?project_id=${projectId}`, {
        headers: { 'Accept': 'application/json' }
      });
      const json = await res.json();
      if (!res.ok || !json.ok || !json.data) return;

      const d = json.data;
      const status = d.status;
      const percent = d.percent || 0;
      const currFile = d.current_file || 'Processing files...';

      if (progressBar) progressBar.style.width = `${percent}%`;
      if (progressPercent) progressPercent.textContent = `${percent}%`;
      if (progressFile) progressFile.textContent = currFile;

      if (status === 'done') {
        clearInterval(pollInterval);
        pollInterval = null;
        setParsingState(false);
        updateStatusBadge('done');

        // Update stats
        if (statParsedFiles) statParsedFiles.textContent = (d.parsed_files || 0).toLocaleString();
        if (statTotalSymbols) statTotalSymbols.textContent = (d.symbol_count || 0).toLocaleString();
        if (statsGrid) statsGrid.classList.remove('hidden');

        announce('Parsing completed successfully.');
        window.CodeLens?.showToast('AST code parsing completed!', 'success');

        loadFileTree();
        if (activeFileId) loadFileDetails(activeFileId);

      } else if (status === 'failed') {
        clearInterval(pollInterval);
        pollInterval = null;
        setParsingState(false);
        updateStatusBadge('failed');
        const err = d.error || 'Parsing failed';
        announce(`Parsing failed: ${err}`);
        window.CodeLens?.showToast(err, 'danger');
      }

    } catch (e) {
      console.warn('Status poll error:', e);
    }
  }

  function setParsingState(isParsing, label = 'Parsing...') {
    if (btnStartParse) btnStartParse.disabled = isParsing;
    if (parseBtnSpinner) parseBtnSpinner.classList.toggle('hidden', !isParsing);
    if (parseBtnIcon) parseBtnIcon.classList.toggle('hidden', isParsing);
    if (parseBtnLabel) parseBtnLabel.textContent = isParsing ? label : 'Re-run Parsing';
    if (progressContainer) progressContainer.classList.toggle('hidden', !isParsing);
  }

  function updateStatusBadge(status) {
    if (!statusBadge) return;
    if (status === 'done') {
      statusBadge.textContent = 'Parsed';
      statusBadge.className = 'neu-badge neu-badge--success text-xs';
    } else if (status === 'running') {
      statusBadge.textContent = 'Parsing...';
      statusBadge.className = 'neu-badge neu-badge--warning text-xs';
    } else if (status === 'failed') {
      statusBadge.textContent = 'Failed';
      statusBadge.className = 'neu-badge neu-badge--danger text-xs';
    } else {
      statusBadge.textContent = 'Not Parsed';
      statusBadge.className = 'neu-badge neu-badge--default text-xs';
    }
  }

  // ── File Tree Navigation ──────────────────────────────────────
  let rawTreeData = [];

  async function loadFileTree() {
    try {
      const res = await fetch(`api/file-tree.php?project_id=${projectId}`, {
        headers: { 'Accept': 'application/json' }
      });
      const json = await res.json();
      if (!res.ok || !json.ok) throw new Error(json.error || 'Failed to load tree');

      rawTreeData = json.data || [];
      renderTree(rawTreeData);

      let totalCount = 0;
      function countFiles(nodes) {
        nodes.forEach(n => {
          if (n.type === 'file') totalCount++;
          else if (n.children) countFiles(n.children);
        });
      }
      countFiles(rawTreeData);
      if (treeFilesCount) treeFilesCount.textContent = `${totalCount} files`;

    } catch (err) {
      if (treeContainer) {
        treeContainer.innerHTML = `<div class="text-center py-6 text-neu-danger text-xs">${escapeHtml(err.message)}</div>`;
      }
    }
  }

  function renderTree(nodes, filterQuery = '') {
    if (!treeContainer) return;
    if (!nodes || nodes.length === 0) {
      treeContainer.innerHTML = '<div class="text-center py-6 text-neu-muted text-xs">No files match your query.</div>';
      return;
    }

    treeContainer.innerHTML = generateTreeHtml(nodes, filterQuery);
    bindTreeEvents();
  }

  function generateTreeHtml(nodes, filterQuery) {
    let html = '<ul class="space-y-0.5 list-none m-0 p-0">';
    const q = filterQuery.toLowerCase();

    nodes.forEach(node => {
      if (node.type === 'directory') {
        const hasChildren = node.children && node.children.length > 0;
        const dirHtml = hasChildren ? generateTreeHtml(node.children, filterQuery) : '';

        // If filtering, only render directories that contain matching children
        if (filterQuery && !dirHtml.includes('<li data-file-id=')) {
          return;
        }

        html += `
          <li class="tree-dir-item select-none" role="treeitem" aria-expanded="true">
            <div class="tree-dir-header flex items-center gap-1.5 py-1 px-1.5 rounded cursor-pointer hover:bg-black/5 transition-colors">
              <span class="tree-dir-toggle text-[10px] text-neu-muted transition-transform select-none">▼</span>
              <span class="text-sm">📁</span>
              <span class="font-semibold text-neu-fg truncate">${escapeHtml(node.name)}</span>
            </div>
            <div class="tree-dir-children pl-4 border-l border-black/5 ml-2 mt-0.5 space-y-0.5">
              ${dirHtml}
            </div>
          </li>
        `;
      } else {
        // File node
        if (filterQuery && !node.path.toLowerCase().includes(q)) {
          return;
        }

        const isParsed = node.parse_status === 'parsed';
        const isFailed = node.parse_status === 'failed';
        const isSkipped = node.parse_status === 'skipped';

        let dotColor = 'bg-neu-placeholder';
        if (isParsed) dotColor = 'bg-neu-success';
        else if (isFailed) dotColor = 'bg-neu-danger';
        else if (isSkipped) dotColor = 'bg-neu-muted';

        const isSelected = (activeFileId === node.id);

        html += `
          <li data-file-id="${node.id}"
              data-file-path="${escapeHtml(node.path)}"
              class="tree-file-item flex items-center justify-between gap-1 py-1 px-2 rounded cursor-pointer transition-colors ${isSelected ? 'bg-neu-accent/15 text-neu-accent font-bold shadow-neu-inset-sm' : 'hover:bg-black/5 text-neu-fg'}"
              role="treeitem"
              tabindex="0">
            <div class="flex items-center gap-1.5 min-w-0">
              <span class="w-1.5 h-1.5 rounded-full ${dotColor} flex-shrink-0" title="Status: ${node.parse_status}"></span>
              <span class="truncate">${escapeHtml(node.name)}</span>
            </div>
            <div class="flex items-center gap-1 flex-shrink-0">
              ${node.symbol_count > 0 ? `<span class="text-[9px] px-1 py-0.2 rounded bg-black/5 font-mono text-neu-muted">${node.symbol_count}</span>` : ''}
              <span class="text-[9px] uppercase px-1 rounded bg-black/5 font-mono opacity-60">${escapeHtml(node.language.substring(0, 3))}</span>
            </div>
          </li>
        `;
      }
    });

    html += '</ul>';
    return html;
  }

  function bindTreeEvents() {
    // Directory expand / collapse
    document.querySelectorAll('.tree-dir-header').forEach(header => {
      header.addEventListener('click', (e) => {
        e.stopPropagation();
        const item = header.closest('.tree-dir-item');
        const children = item?.querySelector('.tree-dir-children');
        const toggle = header.querySelector('.tree-dir-toggle');
        if (!children) return;

        const isCollapsed = children.classList.contains('hidden');
        children.classList.toggle('hidden', !isCollapsed);
        if (toggle) toggle.textContent = isCollapsed ? '▼' : '▶';
        item.setAttribute('aria-expanded', isCollapsed ? 'true' : 'false');
      });
    });

    // File selection
    document.querySelectorAll('.tree-file-item').forEach(fileEl => {
      fileEl.addEventListener('click', () => {
        const fileId = parseInt(fileEl.dataset.fileId, 10);
        if (fileId) {
          selectFile(fileId);
        }
      });
      fileEl.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          const fileId = parseInt(fileEl.dataset.fileId, 10);
          if (fileId) selectFile(fileId);
        }
      });
    });
  }

  treeSearchInput?.addEventListener('input', () => {
    const q = treeSearchInput.value.trim();
    renderTree(rawTreeData, q);
  });

  // ── File Selection & Source Viewer ────────────────────────────
  async function selectFile(fileId) {
    activeFileId = fileId;

    // Update active highlight in tree
    document.querySelectorAll('.tree-file-item').forEach(el => {
      const match = parseInt(el.dataset.fileId, 10) === fileId;
      el.classList.toggle('bg-neu-accent/15', match);
      el.classList.toggle('text-neu-accent', match);
      el.classList.toggle('font-bold', match);
      el.classList.toggle('shadow-neu-inset-sm', match);
    });

    await loadFileDetails(fileId);
  }

  async function loadFileDetails(fileId) {
    if (viewerEmpty) viewerEmpty.classList.add('hidden');
    if (viewerWrapper) viewerWrapper.classList.remove('hidden');

    try {
      const res = await fetch(`api/parse-file.php?project_id=${projectId}&file_id=${fileId}`, {
        headers: { 'Accept': 'application/json' }
      });
      const json = await res.json();
      if (!res.ok || !json.ok) {
        throw new Error(json.error || 'Failed to load file content.');
      }

      const data = json.data;
      const file = data.file;
      const content = data.content || '';
      currentFileSymbols = data.symbols || [];
      const imports = data.imports || [];

      // File header metadata
      if (viewerFilePath) viewerFilePath.textContent = file.path;
      if (viewerFileMeta) viewerFileMeta.textContent = `${formatBytes(file.size_bytes)} • ${(file.lines || 0).toLocaleString()} lines`;
      if (viewerLangBadge) viewerLangBadge.textContent = file.language || 'Plain';

      // Error alert
      if (viewerErrorAlert && viewerErrorText) {
        if (file.parse_error) {
          viewerErrorText.textContent = `Warning: ${file.parse_error}`;
          viewerErrorAlert.classList.remove('hidden');
        } else {
          viewerErrorAlert.classList.add('hidden');
        }
      }

      // Imports
      if (viewerImportsAccordion && viewerImportsList && viewerImportsCount) {
        if (imports.length > 0) {
          viewerImportsCount.textContent = String(imports.length);
          viewerImportsList.innerHTML = imports.map(imp => `
            <div class="flex items-center justify-between py-1 px-1.5 rounded bg-black/5 hover:bg-black/10">
              <span class="text-neu-fg truncate max-w-[280px]">
                <strong class="text-neu-accent font-semibold">${escapeHtml(imp.import_type)}:</strong> ${escapeHtml(imp.module_path)}
                ${imp.alias ? `<span class="text-neu-muted"> as ${escapeHtml(imp.alias)}</span>` : ''}
              </span>
              <span class="text-[10px] text-neu-muted font-mono">L${imp.line}</span>
            </div>
          `).join('');
          viewerImportsAccordion.classList.remove('hidden');
        } else {
          viewerImportsAccordion.classList.add('hidden');
        }
      }

      // Render line numbers and code safely
      renderCodeWithLines(content, file.language);

      // Render symbols for this file in Middle Pane
      if (symbolsTargetFile) symbolsTargetFile.textContent = file.path;
      renderSymbols(currentFileSymbols);

    } catch (err) {
      if (codeContent) codeContent.textContent = `Error loading file: ${err.message}`;
      if (viewerErrorAlert && viewerErrorText) {
        viewerErrorText.textContent = err.message;
        viewerErrorAlert.classList.remove('hidden');
      }
    }
  }

  function renderCodeWithLines(sourceText, language = '') {
    if (!codeContent || !codeLineNumbers) return;

    // Set code text safely via textContent (NO innerHTML injection)
    codeContent.textContent = sourceText;

    // Apply Highlight.js if available
    if (typeof window.hljs !== 'undefined') {
      try {
        window.hljs.highlightElement(codeContent);
      } catch (e) {
        // Fallback plain
      }
    }

    // Line Numbers
    const lines = sourceText.split('\n');
    const lineCount = lines.length;
    let numbersHtml = '';
    for (let i = 1; i <= lineCount; i++) {
      numbersHtml += `<div id="gutter-line-${i}" class="leading-relaxed hover:text-neu-accent cursor-pointer" data-line="${i}">${i}</div>`;
    }
    codeLineNumbers.innerHTML = numbersHtml;
  }

  // ── Symbols List Rendering & Navigation ───────────────────────
  function renderSymbols(symbols) {
    if (!symbolContainer) return;

    let filtered = symbols;
    if (activeKindFilter) {
      filtered = filtered.filter(s => s.kind.toLowerCase() === activeKindFilter.toLowerCase());
    }

    const q = symbolSearchInput ? symbolSearchInput.value.trim().toLowerCase() : '';
    if (q) {
      filtered = filtered.filter(s =>
        s.name.toLowerCase().includes(q) || (s.qualified_name && s.qualified_name.toLowerCase().includes(q))
      );
    }

    if (symbolsCountBadge) symbolsCountBadge.textContent = String(filtered.length);

    if (filtered.length === 0) {
      symbolContainer.innerHTML = '<div class="text-center py-6 text-neu-muted text-xs">No symbols match current filter.</div>';
      return;
    }

    const kindIcons = {
      class: '🏛️',
      interface: '📜',
      trait: '🧬',
      enum: '🔢',
      function: '🔧',
      method: '⚡',
      constructor: '🏗️',
      property: '📦',
      constant: '💎',
      variable_export: '📤',
    };

    symbolContainer.innerHTML = filtered.map(sym => {
      const icon = kindIcons[sym.kind] || '🔹';
      const isNested = Boolean(sym.parent_id || sym.parent_local_id);
      const vis = sym.visibility !== 'none' ? sym.visibility : '';

      return `
        <div class="symbol-card neu-card-sm p-2 rounded-neu-inner cursor-pointer hover:bg-black/5 transition-all ${isNested ? 'ml-3 border-l-2 border-neu-accent/30' : ''}"
             data-start-line="${sym.start_line}"
             data-end-line="${sym.end_line}"
             tabindex="0"
             role="listitem">
          <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-1.5 min-w-0">
              <span class="text-sm select-none">${icon}</span>
              <span class="font-display font-bold text-neu-fg text-xs truncate" title="${escapeHtml(sym.qualified_name || sym.name)}">
                ${escapeHtml(sym.name)}
              </span>
              ${vis ? `<span class="text-[9px] uppercase px-1 rounded bg-black/5 text-neu-muted font-mono">${escapeHtml(vis)}</span>` : ''}
            </div>
            <span class="text-[10px] font-mono font-semibold text-neu-accent flex-shrink-0">
              L${sym.start_line}-${sym.end_line}
            </span>
          </div>
          ${sym.docstring ? `<p class="text-[10px] text-neu-muted truncate mt-0.5">${escapeHtml(sym.docstring)}</p>` : ''}
        </div>
      `;
    }).join('');

    // Attach click events to jump to line
    symbolContainer.querySelectorAll('.symbol-card').forEach(card => {
      card.addEventListener('click', () => {
        const start = parseInt(card.dataset.startLine, 10);
        const end = parseInt(card.dataset.endLine, 10);
        highlightCodeRange(start, end);
      });
      card.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          const start = parseInt(card.dataset.startLine, 10);
          const end = parseInt(card.dataset.endLine, 10);
          highlightCodeRange(start, end);
        }
      });
    });
  }

  function highlightCodeRange(startLine, endLine) {
    if (!startLine || !codeLineNumbers) return;

    // Remove previous highlights
    document.querySelectorAll('.code-line-highlight').forEach(el => el.classList.remove('code-line-highlight', 'bg-neu-accent/20', 'text-neu-accent', 'font-bold'));

    const targetGutter = document.getElementById(`gutter-line-${startLine}`);
    if (targetGutter) {
      targetGutter.scrollIntoView({ behavior: 'smooth', block: 'center' });
      targetGutter.classList.add('code-line-highlight', 'bg-neu-accent/20', 'text-neu-accent', 'font-bold');
    }

    announce(`Jumped to line ${startLine}`);
  }

  // Kind filter clicks
  kindFilterButtons.forEach(btn => {
    btn.addEventListener('click', () => {
      kindFilterButtons.forEach(b => {
        b.classList.remove('neu-badge--accent');
        b.classList.add('neu-badge--default');
      });
      btn.classList.remove('neu-badge--default');
      btn.classList.add('neu-badge--accent');

      activeKindFilter = btn.dataset.kind || '';
      renderSymbols(currentFileSymbols);
    });
  });

  symbolSearchInput?.addEventListener('input', () => {
    renderSymbols(currentFileSymbols);
  });

  // Initial load
  loadFileTree();

  // If already running, start polling immediately
  if (root.dataset.parseStatus === 'running') {
    startPolling();
  }
}
