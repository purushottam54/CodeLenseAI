/**
 * CodeLens AI — Module 3: Code Explorer Controller
 *
 * - Virtualized file tree (works before & after parsing)
 * - Resizable 3-pane desktop workbench, tablet drawer, mobile sticky bar
 * - Highlight.js source viewer with line selection, tabs, wrap, font size
 * - Background AST parsing with 1.5s polling, stats, and insights strip
 * - Symbol browser (file & project-wide), references, Ctrl+P & Ctrl+Shift+O
 * - Strict textContent usage for all project-derived strings (zero innerHTML)
 */

const ROW_HEIGHT = 30;
const BUFFER_ROWS = 12;
const MAX_TABS = 8;
const MAX_VIEWER_BYTES = 1024 * 1024;
const DEFAULT_WIDTHS = { tree: 280, symbols: 320 };

const EXT_TO_HLJS = {
  php: 'php', phtml: 'php',
  js: 'javascript', mjs: 'javascript', cjs: 'javascript', jsx: 'javascript',
  ts: 'typescript', tsx: 'typescript',
  py: 'python', pyw: 'python',
  json: 'json',
  css: 'css', scss: 'scss', less: 'less',
  html: 'xml', htm: 'xml', xml: 'xml', svg: 'xml', vue: 'xml',
  sql: 'sql',
  sh: 'bash', bash: 'bash', zsh: 'bash',
  md: 'markdown', markdown: 'markdown',
  yml: 'yaml', yaml: 'yaml',
  java: 'java', go: 'go', rs: 'rust', rb: 'ruby',
  c: 'c', h: 'c', cpp: 'cpp', hpp: 'cpp', cs: 'csharp',
};

const KIND_META = {
  class:           { label: 'Classes',    icon: '🔷', badge: 'neu-badge--accent' },
  interface:       { label: 'Interfaces', icon: '🔶', badge: 'neu-badge--warning' },
  trait:           { label: 'Traits',     icon: '🔸', badge: 'neu-badge--default' },
  enum:            { label: 'Enums',      icon: '🔢', badge: 'neu-badge--default' },
  function:        { label: 'Functions',  icon: 'ƒ',  badge: 'neu-badge--success' },
  method:          { label: 'Methods',    icon: '⚙️', badge: 'neu-badge--default' },
  constructor:     { label: 'Constructors', icon: '🔨', badge: 'neu-badge--default' },
  property:        { label: 'Properties', icon: '📌', badge: 'neu-badge--default' },
  constant:        { label: 'Constants',  icon: '🔒', badge: 'neu-badge--default' },
  variable_export: { label: 'Exports',    icon: '📤', badge: 'neu-badge--default' },
};

export function init() {
  const root = document.getElementById('explorer-module-root');
  if (!root) return;

  const projectId = parseInt(root.dataset.projectId || '0', 10);
  if (!projectId) return;

  // ── DOM References ──────────────────────────────────────────
  const liveRegion = document.getElementById('explorer-live-region');
  const workbench = document.getElementById('explorer-workbench');
  const paneTree = document.getElementById('pane-tree');
  const paneSymbols = document.getElementById('pane-symbols');
  const paneCode = document.getElementById('pane-code');
  const resizerTree = document.getElementById('resizer-tree');
  const resizerSymbols = document.getElementById('resizer-symbols');

  // Parse controls & stats
  const btnStartParse = document.getElementById('btn-start-parse');
  const parseBtnSpinner = document.getElementById('parse-btn-spinner');
  const parseBtnIcon = document.getElementById('parse-btn-icon');
  const parseBtnLabel = document.getElementById('parse-btn-label');
  const statusBadge = document.getElementById('explorer-status-badge');
  const progressContainer = document.getElementById('parse-progress-container');
  const progressBar = document.getElementById('parse-progress-bar');
  const progressPercent = document.getElementById('parse-progress-percent');
  const progressFile = document.getElementById('parse-progress-file');
  const parseErrorCard = document.getElementById('parse-error-card');
  const parseErrorCardMsg = document.getElementById('parse-error-card-msg');
  const btnRetryParse = document.getElementById('btn-retry-parse');
  const statsGrid = document.getElementById('explorer-stats-grid');

  // Tree controls
  const treeContainer = document.getElementById('file-tree-container');
  const treeSpacer = document.getElementById('file-tree-spacer');
  const treeLoadingSkeleton = document.getElementById('tree-loading-skeleton');
  const treeErrorState = document.getElementById('tree-error-state');
  const treeErrorMsg = document.getElementById('tree-error-msg');
  const treeEmptyState = document.getElementById('tree-empty-state');
  const btnRetryTree = document.getElementById('btn-retry-tree');
  const btnEmptyClearFilters = document.getElementById('btn-empty-clear-filters');
  const treeFilesCount = document.getElementById('tree-files-count');
  const treeSearchInput = document.getElementById('tree-search-input');
  const btnClearTreeSearch = document.getElementById('btn-clear-tree-search');
  const treeFilterStatus = document.getElementById('tree-filter-status');
  const treeFilterCategory = document.getElementById('tree-filter-category');
  const treeFilterErrors = document.getElementById('tree-filter-errors');
  const btnClearTreeFilters = document.getElementById('btn-clear-tree-filters');
  const treeLangChips = document.getElementById('tree-lang-chips');
  const btnExpandAll = document.getElementById('btn-expand-all');
  const btnCollapseAll = document.getElementById('btn-collapse-all');

  // Symbols controls
  const symbolListContainer = document.getElementById('symbol-list-container');
  const symbolsLoadingSkeleton = document.getElementById('symbols-loading-skeleton');
  const symbolsErrorState = document.getElementById('symbols-error-state');
  const symbolsErrorMsg = document.getElementById('symbols-error-msg');
  const btnRetrySymbols = document.getElementById('btn-retry-symbols');
  const symbolSearchInput = document.getElementById('symbol-search-input');
  const symbolsTargetFile = document.getElementById('symbols-target-file');
  const symbolsCountBadge = document.getElementById('symbols-count-badge');
  const btnScopeFile = document.getElementById('btn-scope-file');
  const btnScopeProject = document.getElementById('btn-scope-project');
  const kindFilterButtons = document.querySelectorAll('.symbol-kind-filter');
  const symbolsPagination = document.getElementById('symbols-pagination');
  const btnSymPrev = document.getElementById('btn-sym-prev');
  const btnSymNext = document.getElementById('btn-sym-next');
  const symPageInfo = document.getElementById('sym-page-info');
  const symbolReferencesBox = document.getElementById('symbol-references-box');
  const refBoxTitle = document.getElementById('ref-box-title');
  const refBoxContent = document.getElementById('ref-box-content');
  const btnCloseRefs = document.getElementById('btn-close-refs');
  const btnToggleSymbolsDrawer = document.getElementById('btn-toggle-symbols-drawer');
  const btnCloseSymbolsDrawer = document.getElementById('btn-close-symbols-drawer');

  // Viewer controls
  const openFileTabsEl = document.getElementById('open-file-tabs');
  const viewerBreadcrumbs = document.getElementById('viewer-breadcrumbs');
  const viewerLangBadge = document.getElementById('viewer-lang-badge');
  const viewerStatusPill = document.getElementById('viewer-status-pill');
  const viewerFileMeta = document.getElementById('viewer-file-meta');
  const btnCopyPath = document.getElementById('btn-copy-path');
  const btnCopyCode = document.getElementById('btn-copy-code');
  const btnToggleWrap = document.getElementById('btn-toggle-wrap');
  const btnFontDec = document.getElementById('btn-font-dec');
  const btnFontInc = document.getElementById('btn-font-inc');
  const viewerErrorAlert = document.getElementById('viewer-error-alert');
  const viewerErrorText = document.getElementById('viewer-error-text');
  const viewerParsedExtras = document.getElementById('viewer-parsed-extras');
  const viewerOutlineStrip = document.getElementById('viewer-outline-strip');
  const viewerImportsAccordion = document.getElementById('viewer-imports-accordion');
  const viewerImportsCount = document.getElementById('viewer-imports-count');
  const viewerImportsList = document.getElementById('viewer-imports-list');
  const viewerLoadingSkeleton = document.getElementById('viewer-loading-skeleton');
  const viewerEmpty = document.getElementById('code-viewer-empty');
  const viewerMessageState = document.getElementById('viewer-message-state');
  const viewerMessageIcon = document.getElementById('viewer-message-icon');
  const viewerMessageTitle = document.getElementById('viewer-message-title');
  const viewerMessageDesc = document.getElementById('viewer-message-desc');
  const btnRetryViewer = document.getElementById('btn-retry-viewer');
  const codeViewerWrapper = document.getElementById('code-viewer-wrapper');
  const codeViewerGrid = document.getElementById('code-viewer-grid');
  const codeLineNumbers = document.getElementById('code-line-numbers');
  const codeContent = document.getElementById('code-content');

  // Palette modal
  const paletteBackdrop = document.getElementById('explorer-palette-backdrop');
  const paletteTitle = document.getElementById('palette-title');
  const paletteInput = document.getElementById('palette-input');
  const paletteResults = document.getElementById('palette-results');
  const btnClosePalette = document.getElementById('btn-close-palette');
  const btnQuickOpenFiles = document.getElementById('btn-quick-open-files');
  const btnQuickOpenSymbols = document.getElementById('btn-quick-open-symbols');

  // ── State ───────────────────────────────────────────────────
  let rawTreeData = [];
  let allFilesList = [];
  let fileById = new Map();
  let expandedPaths = new Set();
  let visibleNodes = [];
  let focusedIndex = -1;

  let treeFilters = {
    search: '',
    status: '',
    category: '',
    language: '',
    errorsOnly: false,
  };

  let activeFileId = null;
  let activeFileContent = '';
  let activeFilePath = '';
  let currentFileSymbols = [];
  let highlightRange = { start: null, end: null };
  let lastClickedLine = null;

  let openTabs = []; // [{ id, name, path }]
  let symbolScope = 'file'; // 'file' | 'project'
  let activeKindFilter = '';
  let symbolSearchQuery = '';
  let symbolPage = 1;
  let symbolTotalPages = 1;
  let pollInterval = null;

  let fontSize = loadNumber('codelense_explorer_font', 12, 10, 18);
  let isWrapped = localStorage.getItem('codelense_explorer_wrap') === '1';

  // ── Utilities ───────────────────────────────────────────────
  function announce(msg) {
    if (liveRegion) liveRegion.textContent = msg;
  }

  function toast(msg, type = 'info') {
    const safeType = type === 'danger' ? 'error' : type;
    if (window.CodeLens?.showToast) {
      window.CodeLens.showToast(escapeTextForToast(msg), safeType);
    }
  }

  function escapeTextForToast(str) {
    return String(str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

  function getCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
  }

  function loadNumber(key, fallback, min, max) {
    const v = parseInt(localStorage.getItem(key) || '', 10);
    if (Number.isNaN(v)) return fallback;
    return Math.max(min, Math.min(max, v));
  }

  function formatBytes(bytes) {
    if (!bytes || bytes <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB'];
    const i = Math.min(units.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)));
    return (bytes / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 1) + ' ' + units[i];
  }

  function langShortCode(lang) {
    if (!lang || lang === 'Unknown') return 'TXT';
    const map = {
      JavaScript: 'JS', TypeScript: 'TS', Python: 'PY', PHP: 'PHP',
      HTML: 'HTML', CSS: 'CSS', JSON: 'JSON', Markdown: 'MD',
      SQL: 'SQL', YAML: 'YML', Shell: 'SH', Java: 'JAVA', Go: 'GO', Rust: 'RS',
    };
    return map[lang] || lang.slice(0, 4).toUpperCase();
  }

  function resolveHljsLang(file) {
    if (!file) return 'plaintext';
    const ext = (file.name || '').split('.').pop()?.toLowerCase() || '';
    if (EXT_TO_HLJS[ext]) return EXT_TO_HLJS[ext];
    const langLower = (file.language || '').toLowerCase();
    if (EXT_TO_HLJS[langLower]) return EXT_TO_HLJS[langLower];
    if (window.hljs && langLower && window.hljs.getLanguage(langLower)) return langLower;
    return 'plaintext';
  }

  function createEl(tag, className, text) {
    const el = document.createElement(tag);
    if (className) el.className = className;
    if (text !== undefined && text !== null) el.textContent = String(text);
    return el;
  }

  function appendHighlightedText(parent, text, query) {
    const str = String(text || '');
    if (!query) {
      parent.textContent = str;
      return;
    }
    const lower = str.toLowerCase();
    const q = query.toLowerCase();
    let idx = 0;
    let pos = lower.indexOf(q, idx);
    if (pos === -1) {
      parent.textContent = str;
      return;
    }
    while (pos !== -1) {
      if (pos > idx) {
        parent.appendChild(document.createTextNode(str.slice(idx, pos)));
      }
      const mark = createEl('span', 'explorer-match', str.slice(pos, pos + q.length));
      parent.appendChild(mark);
      idx = pos + q.length;
      pos = lower.indexOf(q, idx);
    }
    if (idx < str.length) {
      parent.appendChild(document.createTextNode(str.slice(idx)));
    }
  }

  // ── Pane Resizing & Persistence (>= 1280px) ─────────────────
  function applySavedWidths() {
    if (!workbench) return;
    let saved = DEFAULT_WIDTHS;
    try {
      const raw = localStorage.getItem('codelense_explorer_widths');
      if (raw) {
        const parsed = JSON.parse(raw);
        if (parsed.tree >= 180 && parsed.symbols >= 200) saved = parsed;
      }
    } catch {}
    workbench.style.setProperty('--tree-width', `${saved.tree}px`);
    workbench.style.setProperty('--symbols-width', `${saved.symbols}px`);
  }

  function saveWidths(treeW, symbolsW) {
    try {
      localStorage.setItem('codelense_explorer_widths', JSON.stringify({
        tree: Math.round(treeW),
        symbols: Math.round(symbolsW),
      }));
    } catch {}
  }

  function setupResizer(resizerEl, targetProp, getMinMax) {
    if (!resizerEl || !workbench) return;
    let startX = 0;
    let startW = 0;

    resizerEl.addEventListener('pointerdown', (e) => {
      if (window.innerWidth < 1024) return;
      e.preventDefault();
      resizerEl.setPointerCapture(e.pointerId);
      resizerEl.classList.add('is-dragging');
      startX = e.clientX;
      const paneEl = targetProp === '--tree-width' ? paneTree : paneSymbols;
      startW = paneEl.getBoundingClientRect().width;

      const onMove = (ev) => {
        const { min, max } = getMinMax();
        const next = Math.max(min, Math.min(max, startW + (ev.clientX - startX)));
        workbench.style.setProperty(targetProp, `${next}px`);
      };

      const onUp = () => {
        resizerEl.classList.remove('is-dragging');
        resizerEl.removeEventListener('pointermove', onMove);
        resizerEl.removeEventListener('pointerup', onUp);
        resizerEl.removeEventListener('pointercancel', onUp);
        saveWidths(paneTree.getBoundingClientRect().width, paneSymbols.getBoundingClientRect().width);
      };

      resizerEl.addEventListener('pointermove', onMove);
      resizerEl.addEventListener('pointerup', onUp);
      resizerEl.addEventListener('pointercancel', onUp);
    });

    resizerEl.addEventListener('dblclick', () => {
      workbench.style.setProperty(targetProp, `${targetProp === '--tree-width' ? DEFAULT_WIDTHS.tree : DEFAULT_WIDTHS.symbols}px`);
      saveWidths(paneTree.getBoundingClientRect().width, paneSymbols.getBoundingClientRect().width);
    });
  }

  applySavedWidths();
  setupResizer(resizerTree, '--tree-width', () => ({ min: 190, max: Math.max(260, workbench.clientWidth * 0.4) }));
  setupResizer(resizerSymbols, '--symbols-width', () => ({ min: 220, max: Math.max(300, workbench.clientWidth * 0.45) }));

  // ── Responsive Tablet Drawer & Mobile Tabs ──────────────────
  btnToggleSymbolsDrawer?.addEventListener('click', () => {
    const isOpen = paneSymbols.classList.toggle('is-drawer-open');
    btnToggleSymbolsDrawer.setAttribute('aria-expanded', String(isOpen));
  });
  btnCloseSymbolsDrawer?.addEventListener('click', () => {
    paneSymbols.classList.remove('is-drawer-open');
    btnToggleSymbolsDrawer?.setAttribute('aria-expanded', 'false');
  });

  const mobileTabs = document.querySelectorAll('.mobile-pane-tab');
  function switchMobilePane(target) {
    mobileTabs.forEach(t => {
      const active = t.dataset.pane === target;
      t.classList.toggle('neu-tab--active', active);
      t.classList.toggle('active', active);
      t.setAttribute('aria-selected', String(active));
    });
    [paneTree, paneSymbols, paneCode].forEach(p => {
      if (!p) return;
      p.classList.toggle('is-mobile-hidden', p.id !== `pane-${target}`);
    });
  }
  mobileTabs.forEach(tab => {
    tab.addEventListener('click', () => switchMobilePane(tab.dataset.pane));
  });

  // ── Open File Tabs (max 8, persist in localStorage) ─────────
  function loadSavedTabs() {
    try {
      const raw = localStorage.getItem(`codelense_explorer_tabs_${projectId}`);
      if (!raw) return null;
      const parsed = JSON.parse(raw);
      if (Array.isArray(parsed.tabs)) {
        openTabs = parsed.tabs.slice(0, MAX_TABS);
        return parsed.activeId || null;
      }
    } catch {}
    return null;
  }

  function saveTabs() {
    try {
      localStorage.setItem(`codelense_explorer_tabs_${projectId}`, JSON.stringify({
        tabs: openTabs.slice(0, MAX_TABS),
        activeId: activeFileId,
      }));
    } catch {}
  }

  function addOrActivateTab(file) {
    if (!file || !file.id) return;
    const existing = openTabs.find(t => t.id === file.id);
    if (!existing) {
      if (openTabs.length >= MAX_TABS) openTabs.shift();
      openTabs.push({ id: file.id, name: file.name, path: file.path });
    }
    saveTabs();
    renderTabs();
  }

  function closeTab(fileId) {
    const idx = openTabs.findIndex(t => t.id === fileId);
    if (idx === -1) return;
    openTabs.splice(idx, 1);
    if (activeFileId === fileId) {
      const next = openTabs[idx] || openTabs[idx - 1] || null;
      if (next) {
        openFile(next.id);
      } else {
        activeFileId = null;
        activeFileContent = '';
        activeFilePath = '';
        showViewerEmpty();
      }
    }
    saveTabs();
    renderTabs();
  }

  function renderTabs() {
    if (!openFileTabsEl) return;
    openFileTabsEl.textContent = '';
    if (openTabs.length === 0) {
      openFileTabsEl.classList.add('hidden');
      return;
    }
    openFileTabsEl.classList.remove('hidden');

    openTabs.forEach(tab => {
      const btn = createEl('button', `explorer-file-tab ${tab.id === activeFileId ? 'is-active' : ''}`);
      btn.type = 'button';
      btn.title = tab.path;
      btn.setAttribute('role', 'tab');
      btn.setAttribute('aria-selected', String(tab.id === activeFileId));

      const label = createEl('span', 'truncate', tab.name);
      const closeBtn = createEl('span', 'text-[10px] opacity-60 hover:opacity-100 px-0.5', '×');
      closeBtn.setAttribute('aria-label', `Close ${tab.name}`);
      closeBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        closeTab(tab.id);
      });

      btn.appendChild(label);
      btn.appendChild(closeBtn);

      btn.addEventListener('click', () => {
        if (tab.id !== activeFileId) openFile(tab.id);
      });
      btn.addEventListener('auxclick', (e) => {
        if (e.button === 1) {
          e.preventDefault();
          closeTab(tab.id);
        }
      });

      openFileTabsEl.appendChild(btn);
    });
  }

  // ── Tree Data & Virtualization ──────────────────────────────
  function indexTree(nodes, depth = 0, parentPath = '') {
    let filesCount = 0;
    let symCount = 0;

    nodes.forEach(node => {
      node._depth = depth;
      node._parentPath = parentPath;
      if (node.type === 'directory') {
        const sub = indexTree(node.children || [], depth + 1, node.path);
        node._fileCount = sub.filesCount;
        node._symbolCount = sub.symCount;
        filesCount += sub.filesCount;
        symCount += sub.symCount;
      } else {
        filesCount += 1;
        symCount += (node.symbol_count || 0);
        allFilesList.push(node);
        fileById.set(node.id, node);
      }
    });

    return { filesCount, symCount };
  }

  function hasActiveFilters() {
    return Boolean(
      treeFilters.search ||
      treeFilters.status ||
      treeFilters.category ||
      treeFilters.language ||
      treeFilters.errorsOnly
    );
  }

  function fileMatchesFilters(file) {
    if (treeFilters.search) {
      const q = treeFilters.search.toLowerCase();
      if (!file.name.toLowerCase().includes(q) && !file.path.toLowerCase().includes(q)) {
        return false;
      }
    }
    if (treeFilters.status && file.parse_status !== treeFilters.status) return false;
    if (treeFilters.category && file.category !== treeFilters.category) return false;
    if (treeFilters.language && file.language !== treeFilters.language) return false;
    if (treeFilters.errorsOnly && file.parse_status !== 'failed' && !file.parse_error) return false;
    return true;
  }

  function buildVisibleNodes() {
    const filtering = hasActiveFilters();
    const out = [];

    function walk(nodes) {
      let anyMatchedInBranch = false;
      for (const node of nodes) {
        if (node.type === 'directory') {
          const childOut = [];
          const prevOutLen = out.length;
          const childMatched = walkInto(node.children || [], childOut);
          if (!filtering || childMatched) {
            out.push(node);
            if (filtering || expandedPaths.has(node.path)) {
              for (const c of childOut) out.push(c);
            }
            anyMatchedInBranch = true;
          }
          void prevOutLen;
        } else {
          if (!filtering || fileMatchesFilters(node)) {
            out.push(node);
            anyMatchedInBranch = true;
          }
        }
      }
      return anyMatchedInBranch;
    }

    function walkInto(nodes, targetArr) {
      let any = false;
      for (const node of nodes) {
        if (node.type === 'directory') {
          const subArr = [];
          const subMatched = walkInto(node.children || [], subArr);
          if (!filtering || subMatched) {
            targetArr.push(node);
            if (filtering || expandedPaths.has(node.path)) {
              for (const c of subArr) targetArr.push(c);
            }
            any = true;
          }
        } else if (!filtering || fileMatchesFilters(node)) {
          targetArr.push(node);
          any = true;
        }
      }
      return any;
    }

    walk(rawTreeData);
    visibleNodes = out;
  }

  function renderVirtualTree() {
    if (!treeContainer || !treeSpacer) return;
    buildVisibleNodes();

    const filtering = hasActiveFilters();
    btnClearTreeFilters?.classList.toggle('hidden', !filtering);
    btnClearTreeSearch?.classList.toggle('hidden', !treeFilters.search);

    if (visibleNodes.length === 0) {
      treeContainer.classList.add('hidden');
      treeEmptyState?.classList.remove('hidden');
      return;
    }

    treeEmptyState?.classList.add('hidden');
    treeContainer.classList.remove('hidden');

    const totalH = visibleNodes.length * ROW_HEIGHT;
    treeSpacer.style.height = `${totalH}px`;

    const scrollTop = treeContainer.scrollTop;
    const viewH = treeContainer.clientHeight || 400;
    const startIdx = Math.max(0, Math.floor(scrollTop / ROW_HEIGHT) - BUFFER_ROWS);
    const endIdx = Math.min(visibleNodes.length - 1, Math.ceil((scrollTop + viewH) / ROW_HEIGHT) + BUFFER_ROWS);

    treeSpacer.textContent = '';
    const frag = document.createDocumentFragment();

    for (let i = startIdx; i <= endIdx; i++) {
      const node = visibleNodes[i];
      const row = createEl('div', 'explorer-tree-row');
      row.style.top = `${i * ROW_HEIGHT}px`;
      row.style.paddingLeft = `${8 + node._depth * 14}px`;
      row.setAttribute('role', 'treeitem');
      row.setAttribute('aria-level', String(node._depth + 1));
      row.dataset.index = String(i);

      if (node.type === 'directory') {
        const isExp = filtering || expandedPaths.has(node.path);
        row.setAttribute('aria-expanded', String(isExp));
        row.setAttribute('aria-selected', 'false');

        const caret = createEl('span', 'text-[10px] text-neu-muted w-3 text-center flex-shrink-0', isExp ? '▼' : '▶');
        const icon = createEl('span', 'flex-shrink-0', isExp ? '📂' : '📁');
        const nameSpan = createEl('span', 'truncate flex-1 min-w-0 font-semibold');
        appendHighlightedText(nameSpan, node.name, treeFilters.search);

        const countText = node._symbolCount > 0
          ? `${node._fileCount}f · ${node._symbolCount}s`
          : `${node._fileCount}f`;
        const meta = createEl('span', 'text-[10px] text-neu-muted flex-shrink-0', countText);

        row.appendChild(caret);
        row.appendChild(icon);
        row.appendChild(nameSpan);
        row.appendChild(meta);

        row.addEventListener('click', () => {
          focusedIndex = i;
          if (expandedPaths.has(node.path)) expandedPaths.delete(node.path);
          else expandedPaths.add(node.path);
          renderVirtualTree();
        });
      } else {
        const isSel = node.id === activeFileId;
        row.classList.toggle('is-selected', isSel);
        row.setAttribute('aria-selected', String(isSel));
        if (i === focusedIndex) row.classList.add('is-focused');

        const status = node.parse_status || 'pending';
        const dot = createEl('span', `explorer-status-dot explorer-status-dot--${status}`);
        dot.title = `Status: ${status}${node.parse_error ? ' — ' + node.parse_error : ''}`;

        const nameSpan = createEl('span', 'truncate flex-1 min-w-0');
        appendHighlightedText(nameSpan, node.name, treeFilters.search);

        const langBadge = createEl('span', 'text-[9px] px-1 py-0.5 rounded bg-black/5 text-neu-muted flex-shrink-0', langShortCode(node.language));
        const sizeSpan = createEl('span', 'text-[10px] text-neu-muted flex-shrink-0 hidden sm:inline', formatBytes(node.size_bytes));

        row.appendChild(dot);
        row.appendChild(nameSpan);
        if (node.symbol_count > 0) {
          row.appendChild(createEl('span', 'text-[10px] font-bold text-neu-accent flex-shrink-0', node.symbol_count));
        }
        row.appendChild(langBadge);
        row.appendChild(sizeSpan);

        row.addEventListener('click', () => {
          focusedIndex = i;
          openFile(node.id);
          if (window.innerWidth < 768) switchMobilePane('code');
        });
      }

      frag.appendChild(row);
    }

    treeSpacer.appendChild(frag);
  }

  treeContainer?.addEventListener('scroll', () => {
    window.requestAnimationFrame(renderVirtualTree);
  }, { passive: true });

  // Keyboard navigation for tree
  treeContainer?.addEventListener('keydown', (e) => {
    if (visibleNodes.length === 0) return;
    if (focusedIndex < 0 || focusedIndex >= visibleNodes.length) focusedIndex = 0;
    const curr = visibleNodes[focusedIndex];

    if (e.key === 'ArrowDown') {
      e.preventDefault();
      focusedIndex = Math.min(visibleNodes.length - 1, focusedIndex + 1);
      ensureTreeRowVisible(focusedIndex);
      renderVirtualTree();
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      focusedIndex = Math.max(0, focusedIndex - 1);
      ensureTreeRowVisible(focusedIndex);
      renderVirtualTree();
    } else if (e.key === 'Home') {
      e.preventDefault();
      focusedIndex = 0;
      ensureTreeRowVisible(0);
      renderVirtualTree();
    } else if (e.key === 'End') {
      e.preventDefault();
      focusedIndex = visibleNodes.length - 1;
      ensureTreeRowVisible(focusedIndex);
      renderVirtualTree();
    } else if (e.key === 'ArrowRight') {
      e.preventDefault();
      if (curr.type === 'directory') {
        if (!expandedPaths.has(curr.path)) {
          expandedPaths.add(curr.path);
          renderVirtualTree();
        } else if (focusedIndex + 1 < visibleNodes.length) {
          focusedIndex++;
          ensureTreeRowVisible(focusedIndex);
          renderVirtualTree();
        }
      }
    } else if (e.key === 'ArrowLeft') {
      e.preventDefault();
      if (curr.type === 'directory' && expandedPaths.has(curr.path)) {
        expandedPaths.delete(curr.path);
        renderVirtualTree();
      } else if (curr._parentPath) {
        const pIdx = visibleNodes.findIndex(n => n.type === 'directory' && n.path === curr._parentPath);
        if (pIdx !== -1) {
          focusedIndex = pIdx;
          ensureTreeRowVisible(pIdx);
          renderVirtualTree();
        }
      }
    } else if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      if (curr.type === 'directory') {
        if (expandedPaths.has(curr.path)) expandedPaths.delete(curr.path);
        else expandedPaths.add(curr.path);
        renderVirtualTree();
      } else {
        openFile(curr.id);
      }
    } else if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
      const ch = e.key.toLowerCase();
      for (let offset = 1; offset <= visibleNodes.length; offset++) {
        const idx = (focusedIndex + offset) % visibleNodes.length;
        if (visibleNodes[idx].name.toLowerCase().startsWith(ch)) {
          focusedIndex = idx;
          ensureTreeRowVisible(idx);
          renderVirtualTree();
          break;
        }
      }
    }
  });

  function ensureTreeRowVisible(idx) {
    if (!treeContainer) return;
    const top = idx * ROW_HEIGHT;
    const bottom = top + ROW_HEIGHT;
    if (top < treeContainer.scrollTop) treeContainer.scrollTop = top;
    else if (bottom > treeContainer.scrollTop + treeContainer.clientHeight) {
      treeContainer.scrollTop = bottom - treeContainer.clientHeight;
    }
  }

  function renderLanguageChips() {
    if (!treeLangChips) return;
    const counts = new Map();
    allFilesList.forEach(f => {
      const l = f.language || 'Unknown';
      counts.set(l, (counts.get(l) || 0) + 1);
    });
    const sorted = Array.from(counts.entries()).sort((a, b) => b[1] - a[1]);

    treeLangChips.textContent = '';
    const allChip = createEl('button', `neu-badge cursor-pointer flex-shrink-0 ${treeFilters.language === '' ? 'neu-badge--accent' : 'neu-badge--default'}`, `All (${allFilesList.length})`);
    allChip.type = 'button';
    allChip.addEventListener('click', () => {
      treeFilters.language = '';
      renderLanguageChips();
      renderVirtualTree();
    });
    treeLangChips.appendChild(allChip);

    sorted.forEach(([lang, cnt]) => {
      const chip = createEl('button', `neu-badge cursor-pointer flex-shrink-0 ${treeFilters.language === lang ? 'neu-badge--accent' : 'neu-badge--default'}`, `${lang} (${cnt})`);
      chip.type = 'button';
      chip.addEventListener('click', () => {
        treeFilters.language = treeFilters.language === lang ? '' : lang;
        renderLanguageChips();
        renderVirtualTree();
      });
      treeLangChips.appendChild(chip);
    });
  }

  function clearAllTreeFilters() {
    treeFilters = { search: '', status: '', category: '', language: '', errorsOnly: false };
    if (treeSearchInput) treeSearchInput.value = '';
    if (treeFilterStatus) treeFilterStatus.value = '';
    if (treeFilterCategory) treeFilterCategory.value = '';
    if (treeFilterErrors) treeFilterErrors.checked = false;
    renderLanguageChips();
    renderVirtualTree();
  }

  btnExpandAll?.addEventListener('click', () => {
    function addAllDirs(nodes) {
      nodes.forEach(n => {
        if (n.type === 'directory') {
          expandedPaths.add(n.path);
          addAllDirs(n.children || []);
        }
      });
    }
    addAllDirs(rawTreeData);
    renderVirtualTree();
  });

  btnCollapseAll?.addEventListener('click', () => {
    expandedPaths.clear();
    renderVirtualTree();
  });

  treeSearchInput?.addEventListener('input', (e) => {
    treeFilters.search = e.target.value.trim();
    renderVirtualTree();
  });
  btnClearTreeSearch?.addEventListener('click', () => {
    treeFilters.search = '';
    if (treeSearchInput) treeSearchInput.value = '';
    renderVirtualTree();
  });
  treeFilterStatus?.addEventListener('change', (e) => {
    treeFilters.status = e.target.value;
    renderVirtualTree();
  });
  treeFilterCategory?.addEventListener('change', (e) => {
    treeFilters.category = e.target.value;
    renderVirtualTree();
  });
  treeFilterErrors?.addEventListener('change', (e) => {
    treeFilters.errorsOnly = e.target.checked;
    renderVirtualTree();
  });
  btnClearTreeFilters?.addEventListener('click', clearAllTreeFilters);
  btnEmptyClearFilters?.addEventListener('click', clearAllTreeFilters);
  btnRetryTree?.addEventListener('click', loadFileTree);

  async function loadFileTree() {
    treeLoadingSkeleton?.classList.remove('hidden');
    treeErrorState?.classList.add('hidden');
    treeEmptyState?.classList.add('hidden');
    treeContainer?.classList.add('hidden');

    try {
      const res = await fetch(`api/file-tree.php?project_id=${projectId}`, {
        headers: { 'Accept': 'application/json' },
      });
      const json = await res.json();
      if (!res.ok || !json.ok) {
        throw new Error(json.error || `HTTP ${res.status}`);
      }

      rawTreeData = json.data || [];
      allFilesList = [];
      fileById.clear();
      indexTree(rawTreeData);

      // Expand top-level directories on first load
      if (expandedPaths.size === 0) {
        rawTreeData.forEach(n => {
          if (n.type === 'directory') expandedPaths.add(n.path);
        });
      }

      if (treeFilesCount) treeFilesCount.textContent = `${allFilesList.length.toLocaleString()} files`;
      treeLoadingSkeleton?.classList.add('hidden');
      renderLanguageChips();
      renderVirtualTree();
      renderInsights();
      updateStatTotalsFromTree();
    } catch (err) {
      treeLoadingSkeleton?.classList.add('hidden');
      treeErrorState?.classList.remove('hidden');
      if (treeErrorMsg) treeErrorMsg.textContent = err.message || 'Failed to load file tree.';
    }
  }

  function updateStatTotalsFromTree() {
    let parsed = 0, failed = 0, skipped = 0, lines = 0;
    allFilesList.forEach(f => {
      if (f.parse_status === 'parsed') parsed++;
      else if (f.parse_status === 'failed') failed++;
      else if (f.parse_status === 'skipped') skipped++;
      lines += (f.lines || 0);
    });
    const elParsed = document.getElementById('stat-parsed-files');
    const elFailed = document.getElementById('stat-failed-files');
    const elSkipped = document.getElementById('stat-skipped-files');
    const elLines = document.getElementById('stat-total-lines');
    if (elParsed) elParsed.textContent = parsed.toLocaleString();
    if (elFailed) {
      elFailed.textContent = failed.toLocaleString();
      elFailed.className = `text-base font-display font-extrabold ${failed > 0 ? 'text-neu-danger' : 'text-neu-fg'}`;
    }
    if (elSkipped) elSkipped.textContent = skipped.toLocaleString();
    if (elLines) elLines.textContent = lines.toLocaleString();
  }

  // ── Insights Strip ──────────────────────────────────────────
  function renderInsights() {
    const badge = document.getElementById('insights-summary-badge');
    const largest = [...allFilesList].sort((a, b) => (b.size_bytes || 0) - (a.size_bytes || 0)).slice(0, 5);
    const mostSym = [...allFilesList].filter(f => (f.symbol_count || 0) > 0).sort((a, b) => b.symbol_count - a.symbol_count).slice(0, 5);
    const errors = allFilesList.filter(f => f.parse_status === 'failed' || f.parse_error).slice(0, 5);
    const noSym = allFilesList.filter(f => f.parse_status === 'parsed' && (f.symbol_count || 0) === 0).slice(0, 5);

    if (badge) {
      badge.textContent = errors.length > 0 ? `${errors.length} syntax errors` : `${allFilesList.length} files analyzed`;
      badge.className = `neu-badge text-[10px] ${errors.length > 0 ? 'neu-badge--danger' : 'neu-badge--default'}`;
    }

    renderInsightList('insight-largest-files', largest, f => formatBytes(f.size_bytes), 'No files');
    renderInsightList('insight-most-symbols', mostSym, f => `${f.symbol_count} sym`, 'Parse codebase to populate');
    renderInsightList('insight-syntax-errors', errors, f => 'Failed', 'No syntax errors');
    renderInsightList('insight-no-symbols', noSym, f => `${f.lines || 0}L`, 'None');
  }

  function renderInsightList(containerId, items, rightFormatter, emptyMsg) {
    const el = document.getElementById(containerId);
    if (!el) return;
    el.textContent = '';
    if (!items.length) {
      el.appendChild(createEl('div', 'text-neu-muted italic', emptyMsg));
      return;
    }
    items.forEach(f => {
      const btn = createEl('button', 'w-full flex items-center justify-between gap-2 text-left hover:text-neu-accent py-0.5 rounded px-1 hover:bg-black/5');
      btn.type = 'button';
      btn.title = f.path;
      btn.appendChild(createEl('span', 'truncate font-mono', f.name));
      btn.appendChild(createEl('span', 'text-neu-muted flex-shrink-0 font-mono', rightFormatter(f)));
      btn.addEventListener('click', () => {
        openFile(f.id);
        if (window.innerWidth < 768) switchMobilePane('code');
      });
      el.appendChild(btn);
    });
  }

  // ── Source Viewer ───────────────────────────────────────────
  function showViewerEmpty() {
    viewerLoadingSkeleton?.classList.add('hidden');
    viewerMessageState?.classList.add('hidden');
    codeViewerWrapper?.classList.add('hidden');
    viewerEmpty?.classList.remove('hidden');
    viewerErrorAlert?.classList.add('hidden');
    viewerParsedExtras?.classList.add('hidden');
    if (btnCopyPath) btnCopyPath.disabled = true;
    if (btnCopyCode) btnCopyCode.disabled = true;
    if (viewerBreadcrumbs) {
      viewerBreadcrumbs.textContent = '';
      viewerBreadcrumbs.appendChild(createEl('span', 'text-neu-muted', 'No file selected'));
    }
    if (viewerFileMeta) viewerFileMeta.textContent = 'Select a file from the tree';
  }

  function showViewerMessage(icon, title, desc, showRetry = false) {
    viewerLoadingSkeleton?.classList.add('hidden');
    viewerEmpty?.classList.add('hidden');
    codeViewerWrapper?.classList.add('hidden');
    viewerMessageState?.classList.remove('hidden');
    if (viewerMessageIcon) viewerMessageIcon.textContent = icon;
    if (viewerMessageTitle) viewerMessageTitle.textContent = title;
    if (viewerMessageDesc) viewerMessageDesc.textContent = desc;
    btnRetryViewer?.classList.toggle('hidden', !showRetry);
  }

  btnRetryViewer?.addEventListener('click', () => {
    if (activeFileId) openFile(activeFileId, highlightRange.start, highlightRange.end);
  });

  function renderBreadcrumbs(pathStr) {
    if (!viewerBreadcrumbs) return;
    viewerBreadcrumbs.textContent = '';
    const parts = String(pathStr || '').split('/').filter(Boolean);
    parts.forEach((seg, idx) => {
      if (idx > 0) viewerBreadcrumbs.appendChild(createEl('span', 'text-neu-muted', '/'));
      const isLast = idx === parts.length - 1;
      viewerBreadcrumbs.appendChild(createEl('span', isLast ? 'font-bold text-neu-fg' : 'text-neu-muted', seg));
    });
  }

  function splitHighlightedNodesIntoLines(sourceRoot) {
    const lines = [[]];

    function walk(node, activeClasses) {
      if (node.nodeType === Node.TEXT_NODE) {
        const parts = node.nodeValue.split('\n');
        parts.forEach((part, idx) => {
          if (idx > 0) lines.push([]);
          if (part.length > 0) {
            if (activeClasses.length > 0) {
              const span = document.createElement('span');
              span.className = activeClasses.join(' ');
              span.textContent = part;
              lines[lines.length - 1].push(span);
            } else {
              lines[lines.length - 1].push(document.createTextNode(part));
            }
          }
        });
      } else if (node.nodeType === Node.ELEMENT_NODE) {
        const nextClasses = node.className ? [...activeClasses, node.className] : activeClasses;
        node.childNodes.forEach(child => walk(child, nextClasses));
      }
    }

    sourceRoot.childNodes.forEach(child => walk(child, []));
    return lines;
  }

  function applyLineHighlights() {
    if (!codeLineNumbers || !codeContent) return;
    const s = highlightRange.start;
    const e = highlightRange.end ?? s;
    const min = s && e ? Math.min(s, e) : null;
    const max = s && e ? Math.max(s, e) : null;

    codeLineNumbers.querySelectorAll('.explorer-line-num').forEach(el => {
      const ln = parseInt(el.dataset.line || '0', 10);
      el.classList.toggle('is-highlighted', min !== null && ln >= min && ln <= max);
    });
    codeContent.querySelectorAll('.explorer-code-line').forEach(el => {
      const ln = parseInt(el.dataset.line || '0', 10);
      el.classList.toggle('is-highlighted', min !== null && ln >= min && ln <= max);
    });
  }

  function scrollToLine(lineNum) {
    if (!codeViewerWrapper || !lineNum) return;
    const lineEl = codeLineNumbers?.querySelector(`[data-line="${lineNum}"]`);
    if (lineEl) {
      lineEl.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }
  }

  function renderCode(content, file) {
    if (!codeContent || !codeLineNumbers || !codeViewerWrapper) return;
    activeFileContent = content;

    const hljsLang = resolveHljsLang(file);
    const tmp = document.createElement('code');
    tmp.className = `language-${hljsLang}`;
    tmp.textContent = content;

    if (window.hljs && hljsLang !== 'plaintext') {
      try {
        window.hljs.highlightElement(tmp);
      } catch {}
    }

    const lineNodes = splitHighlightedNodesIntoLines(tmp);
    codeLineNumbers.textContent = '';
    codeContent.textContent = '';

    const gutterFrag = document.createDocumentFragment();
    const codeFrag = document.createDocumentFragment();

    lineNodes.forEach((nodes, idx) => {
      const ln = idx + 1;
      const numEl = createEl('span', 'explorer-line-num', String(ln));
      numEl.dataset.line = String(ln);
      numEl.addEventListener('click', (ev) => {
        if (ev.shiftKey && lastClickedLine !== null) {
          highlightRange = { start: Math.min(lastClickedLine, ln), end: Math.max(lastClickedLine, ln) };
        } else {
          lastClickedLine = ln;
          highlightRange = { start: ln, end: ln };
        }
        applyLineHighlights();
      });
      gutterFrag.appendChild(numEl);

      const lineEl = createEl('span', 'explorer-code-line');
      lineEl.dataset.line = String(ln);
      if (nodes.length === 0) {
        lineEl.textContent = ' ';
      } else {
        nodes.forEach(n => lineEl.appendChild(n));
      }
      codeFrag.appendChild(lineEl);
    });

    codeLineNumbers.appendChild(gutterFrag);
    codeContent.appendChild(codeFrag);

    viewerLoadingSkeleton?.classList.add('hidden');
    viewerEmpty?.classList.add('hidden');
    viewerMessageState?.classList.add('hidden');
    codeViewerWrapper.classList.remove('hidden');

    if (btnCopyPath) btnCopyPath.disabled = false;
    if (btnCopyCode) btnCopyCode.disabled = false;

    applyLineHighlights();
    if (highlightRange.start) {
      setTimeout(() => scrollToLine(highlightRange.start), 50);
    } else {
      codeViewerWrapper.scrollTop = 0;
    }
  }

  async function openFile(fileId, startLine = null, endLine = null) {
    activeFileId = fileId;
    highlightRange = { start: startLine, end: endLine ?? startLine };
    lastClickedLine = startLine;

    const treeMeta = fileById.get(fileId);
    if (treeMeta) {
      addOrActivateTab(treeMeta);
      expandAncestors(treeMeta.path);
    }
    renderVirtualTree();

    // Update header immediately from tree metadata if available
    if (treeMeta) {
      activeFilePath = treeMeta.path;
      renderBreadcrumbs(treeMeta.path);
      if (viewerLangBadge) viewerLangBadge.textContent = treeMeta.language || 'Plain';
      if (viewerStatusPill) {
        const st = treeMeta.parse_status || 'pending';
        viewerStatusPill.textContent = st;
        viewerStatusPill.className = `neu-badge text-[10px] ${st === 'parsed' ? 'neu-badge--success' : (st === 'failed' ? 'neu-badge--danger' : (st === 'skipped' ? 'neu-badge--warning' : 'neu-badge--default'))}`;
      }
      if (viewerFileMeta) viewerFileMeta.textContent = `${treeMeta.lines || 0} lines · ${formatBytes(treeMeta.size_bytes)}`;
      if (btnCopyPath) btnCopyPath.disabled = false;
    }

    // Check binary / oversized upfront
    if (treeMeta?.is_binary) {
      viewerErrorAlert?.classList.add('hidden');
      viewerParsedExtras?.classList.add('hidden');
      showViewerMessage('📦', 'Binary File', `${treeMeta.name} (${formatBytes(treeMeta.size_bytes)}) is a binary file. Raw bytes are not displayed in the source viewer.`);
      if (symbolScope === 'file') {
        currentFileSymbols = [];
        renderFileSymbols();
      }
      return;
    }
    if (treeMeta && treeMeta.size_bytes > MAX_VIEWER_BYTES) {
      viewerErrorAlert?.classList.add('hidden');
      viewerParsedExtras?.classList.add('hidden');
      showViewerMessage('📏', 'File Too Large', `${treeMeta.name} is ${formatBytes(treeMeta.size_bytes)}, which exceeds the 1 MB source viewer limit.`);
      if (symbolScope === 'file') {
        currentFileSymbols = [];
        renderFileSymbols();
      }
      return;
    }

    viewerEmpty?.classList.add('hidden');
    viewerMessageState?.classList.add('hidden');
    codeViewerWrapper?.classList.add('hidden');
    viewerLoadingSkeleton?.classList.remove('hidden');

    try {
      const res = await fetch(`api/parse-file.php?project_id=${projectId}&file_id=${fileId}`, {
        headers: { 'Accept': 'application/json' },
      });
      const json = await res.json();
      if (!res.ok || !json.ok || !json.data) {
        throw new Error(json.error || `HTTP ${res.status}`);
      }

      const { file, content, symbols, imports } = json.data;
      activeFilePath = file.path;
      addOrActivateTab({ id: Number(file.id), name: file.path.split('/').pop(), path: file.path });

      renderBreadcrumbs(file.path);
      if (viewerLangBadge) viewerLangBadge.textContent = file.language || 'Plain';
      if (viewerStatusPill) {
        const st = file.parse_status || 'pending';
        viewerStatusPill.textContent = st;
        viewerStatusPill.className = `neu-badge text-[10px] ${st === 'parsed' ? 'neu-badge--success' : (st === 'failed' ? 'neu-badge--danger' : (st === 'skipped' ? 'neu-badge--warning' : 'neu-badge--default'))}`;
      }
      if (viewerFileMeta) viewerFileMeta.textContent = `${file.lines || 0} lines · ${formatBytes(file.size_bytes)}`;

      // Status banners (syntax error vs unsupported language)
      if (file.parse_status === 'failed' || file.parse_error) {
        viewerErrorAlert?.classList.remove('hidden');
        viewerErrorAlert.className = 'neu-card-sm p-2.5 border-l-4 border-neu-danger bg-red-500/10 text-xs text-neu-fg flex-shrink-0';
        if (viewerErrorText) viewerErrorText.textContent = `Syntax / Parse Error: ${file.parse_error || 'Failed to parse AST.'}`;
      } else if (file.parse_status === 'skipped' || file.language === 'Unknown') {
        viewerErrorAlert?.classList.remove('hidden');
        viewerErrorAlert.className = 'neu-card-sm p-2.5 border-l-4 border-neu-warning bg-amber-500/10 text-xs text-neu-fg flex-shrink-0';
        if (viewerErrorText) viewerErrorText.textContent = 'Unsupported language for AST symbol extraction — showing syntax-highlighted source only.';
      } else {
        viewerErrorAlert?.classList.add('hidden');
      }

      renderCode(content || '', file);
      renderParsedExtras(symbols || [], imports || []);

      currentFileSymbols = symbols || [];
      if (symbolScope === 'file') {
        if (symbolsTargetFile) symbolsTargetFile.textContent = file.path;
        renderFileSymbols();
      }

      announce(`Opened ${file.path}`);
    } catch (err) {
      const msg = err.message || 'Failed to load file.';
      if (msg.toLowerCase().includes('binary')) {
        showViewerMessage('📦', 'Binary File', msg);
      } else if (msg.toLowerCase().includes('1 mb')) {
        showViewerMessage('📏', 'File Too Large', msg);
      } else {
        showViewerMessage('⚠️', 'Failed to Load File', msg, true);
      }
    }
  }

  function expandAncestors(pathStr) {
    const parts = String(pathStr || '').split('/');
    parts.pop();
    let acc = '';
    for (const seg of parts) {
      acc += (acc ? '/' : '') + seg;
      expandedPaths.add(acc);
    }
  }

  function renderParsedExtras(symbols, imports) {
    const hasSym = symbols.length > 0;
    const hasImp = imports.length > 0;
    viewerParsedExtras?.classList.toggle('hidden', !hasSym && !hasImp);

    if (viewerOutlineStrip) {
      viewerOutlineStrip.textContent = '';
      if (hasSym) {
        viewerOutlineStrip.classList.remove('hidden');
        symbols.slice(0, 20).forEach(s => {
          const meta = KIND_META[s.kind] || { icon: '•' };
          const pill = createEl('button', 'neu-badge neu-badge--default cursor-pointer flex-shrink-0 hover:text-neu-accent', `${meta.icon} ${s.name} :${s.start_line}`);
          pill.type = 'button';
          pill.addEventListener('click', () => {
            highlightRange = { start: Number(s.start_line), end: Number(s.end_line || s.start_line) };
            applyLineHighlights();
            scrollToLine(Number(s.start_line));
          });
          viewerOutlineStrip.appendChild(pill);
        });
      } else {
        viewerOutlineStrip.classList.add('hidden');
      }
    }

    if (viewerImportsAccordion && viewerImportsList) {
      viewerImportsList.textContent = '';
      if (hasImp) {
        viewerImportsAccordion.classList.remove('hidden');
        if (viewerImportsCount) viewerImportsCount.textContent = String(imports.length);
        imports.forEach(imp => {
          const row = createEl('div', 'flex items-center justify-between gap-2 py-0.5');
          const namesStr = Array.isArray(imp.names) && imp.names.length ? ` (${imp.names.join(', ')})` : '';
          row.appendChild(createEl('span', 'truncate text-neu-fg', `${imp.import_type}: ${imp.module_path}${namesStr}`));
          const lnBtn = createEl('button', 'text-neu-accent hover:underline flex-shrink-0', `L${imp.line}`);
          lnBtn.type = 'button';
          lnBtn.addEventListener('click', () => {
            highlightRange = { start: Number(imp.line), end: Number(imp.line) };
            applyLineHighlights();
            scrollToLine(Number(imp.line));
          });
          row.appendChild(lnBtn);
          viewerImportsList.appendChild(row);
        });
      } else {
        viewerImportsAccordion.classList.add('hidden');
      }
    }
  }

  // Viewer toolbar actions
  btnCopyPath?.addEventListener('click', async () => {
    if (!activeFilePath) return;
    try {
      await navigator.clipboard.writeText(activeFilePath);
      toast('Copied file path', 'success');
    } catch {
      toast('Clipboard unavailable', 'warning');
    }
  });

  btnCopyCode?.addEventListener('click', async () => {
    if (!activeFileContent) return;
    try {
      await navigator.clipboard.writeText(activeFileContent);
      toast('Copied source code', 'success');
    } catch {
      toast('Clipboard unavailable', 'warning');
    }
  });

  function applyWrapAndFont() {
    if (codeViewerGrid) {
      codeViewerGrid.classList.toggle('is-wrapped', isWrapped);
      codeViewerGrid.style.fontSize = `${fontSize}px`;
    }
    btnToggleWrap?.setAttribute('aria-pressed', String(isWrapped));
    btnToggleWrap?.classList.toggle('neu-btn--primary', isWrapped);
  }
  applyWrapAndFont();

  btnToggleWrap?.addEventListener('click', () => {
    isWrapped = !isWrapped;
    localStorage.setItem('codelense_explorer_wrap', isWrapped ? '1' : '0');
    applyWrapAndFont();
  });
  btnFontDec?.addEventListener('click', () => {
    fontSize = Math.max(10, fontSize - 1);
    localStorage.setItem('codelense_explorer_font', String(fontSize));
    applyWrapAndFont();
  });
  btnFontInc?.addEventListener('click', () => {
    fontSize = Math.min(18, fontSize + 1);
    localStorage.setItem('codelense_explorer_font', String(fontSize));
    applyWrapAndFont();
  });

  // ── Symbols Pane (File & Project-wide) & References ─────────
  function setScope(scope) {
    symbolScope = scope;
    btnScopeFile?.classList.toggle('neu-tab--active', scope === 'file');
    btnScopeFile?.classList.toggle('active', scope === 'file');
    btnScopeProject?.classList.toggle('neu-tab--active', scope === 'project');
    btnScopeProject?.classList.toggle('active', scope === 'project');

    if (scope === 'file') {
      symbolsPagination?.classList.add('hidden');
      symbolsPagination?.classList.remove('flex');
      if (symbolsTargetFile) symbolsTargetFile.textContent = activeFilePath || 'Select a file';
      renderFileSymbols();
    } else {
      symbolPage = 1;
      if (symbolsTargetFile) symbolsTargetFile.textContent = 'Whole project';
      loadProjectSymbols();
    }
  }

  btnScopeFile?.addEventListener('click', () => setScope('file'));
  btnScopeProject?.addEventListener('click', () => setScope('project'));

  kindFilterButtons.forEach(btn => {
    btn.addEventListener('click', () => {
      activeKindFilter = btn.dataset.kind || '';
      kindFilterButtons.forEach(b => {
        const isAct = (b.dataset.kind || '') === activeKindFilter;
        b.classList.toggle('neu-badge--accent', isAct);
        b.classList.toggle('neu-badge--default', !isAct);
      });
      if (symbolScope === 'file') renderFileSymbols();
      else {
        symbolPage = 1;
        loadProjectSymbols();
      }
    });
  });

  let symSearchTimer = null;
  symbolSearchInput?.addEventListener('input', (e) => {
    symbolSearchQuery = e.target.value.trim();
    if (symbolScope === 'file') {
      renderFileSymbols();
    } else {
      clearTimeout(symSearchTimer);
      symSearchTimer = setTimeout(() => {
        symbolPage = 1;
        loadProjectSymbols();
      }, 220);
    }
  });

  btnSymPrev?.addEventListener('click', () => {
    if (symbolPage > 1) {
      symbolPage--;
      loadProjectSymbols();
    }
  });
  btnSymNext?.addEventListener('click', () => {
    if (symbolPage < symbolTotalPages) {
      symbolPage++;
      loadProjectSymbols();
    }
  });
  btnRetrySymbols?.addEventListener('click', loadProjectSymbols);

  function clearSymbolFilters() {
    activeKindFilter = '';
    symbolSearchQuery = '';
    if (symbolSearchInput) symbolSearchInput.value = '';
    kindFilterButtons.forEach(b => {
      const isAct = (b.dataset.kind || '') === '';
      b.classList.toggle('neu-badge--accent', isAct);
      b.classList.toggle('neu-badge--default', !isAct);
    });
    if (symbolScope === 'file') renderFileSymbols();
    else {
      symbolPage = 1;
      loadProjectSymbols();
    }
  }

  function filterSymbolsList(list) {
    return list.filter(s => {
      if (activeKindFilter && s.kind !== activeKindFilter) return false;
      if (symbolSearchQuery) {
        const q = symbolSearchQuery.toLowerCase();
        if (!s.name.toLowerCase().includes(q) && !(s.qualified_name || '').toLowerCase().includes(q)) {
          return false;
        }
      }
      return true;
    });
  }

  function renderFileSymbols() {
    if (!symbolListContainer) return;
    symbolsErrorState?.classList.add('hidden');
    symbolsLoadingSkeleton?.classList.add('hidden');
    symbolListContainer.classList.remove('hidden');
    symbolListContainer.textContent = '';

    if (!activeFileId) {
      if (symbolsCountBadge) symbolsCountBadge.textContent = '0';
      symbolListContainer.appendChild(createEl('div', 'text-center py-8 text-neu-muted text-xs', 'Select a file to inspect its symbols or switch to Whole project.'));
      return;
    }

    const filtered = filterSymbolsList(currentFileSymbols);
    if (symbolsCountBadge) symbolsCountBadge.textContent = String(filtered.length);

    if (filtered.length === 0) {
      if (currentFileSymbols.length > 0) {
        const wrap = createEl('div', 'text-center py-8 space-y-2 px-3');
        wrap.appendChild(createEl('div', 'text-neu-muted text-xs', `${currentFileSymbols.length} symbol(s) hidden by this filter.`));
        const clr = createEl('button', 'neu-btn neu-btn--secondary text-xs py-1 px-3 min-h-[28px]', 'Clear filter');
        clr.type = 'button';
        clr.addEventListener('click', clearSymbolFilters);
        wrap.appendChild(clr);
        symbolListContainer.appendChild(wrap);
      } else {
        const meta = fileById.get(activeFileId);
        const st = meta?.parse_status || 'pending';
        let emptyText = 'No AST symbols found in this file.';
        if (st === 'pending') emptyText = 'File not parsed yet. Click "Parse Codebase" to extract AST symbols.';
        else if (st === 'skipped') emptyText = 'Language not supported for AST parsing.';
        else if (st === 'failed') emptyText = 'Parsing failed for this file due to syntax errors.';
        symbolListContainer.appendChild(createEl('div', 'text-center py-8 text-neu-muted text-xs px-3', emptyText));
      }
      return;
    }

    // Group by kind or show nested under parent
    const parentIds = new Set(filtered.map(s => Number(s.id)));
    const childrenByParent = new Map();
    const roots = [];

    filtered.forEach(s => {
      const pid = s.parent_id ? Number(s.parent_id) : null;
      if (pid && parentIds.has(pid)) {
        if (!childrenByParent.has(pid)) childrenByParent.set(pid, []);
        childrenByParent.get(pid).push(s);
      } else {
        roots.push(s);
      }
    });

    const groups = new Map();
    roots.forEach(s => {
      if (!groups.has(s.kind)) groups.set(s.kind, []);
      groups.get(s.kind).push(s);
    });

    const frag = document.createDocumentFragment();
    groups.forEach((items, kind) => {
      const meta = KIND_META[kind] || { label: kind, icon: '•' };
      const hdr = createEl('div', 'text-[10px] font-display font-bold uppercase tracking-wider text-neu-muted pt-1.5 pb-0.5 px-1', `${meta.icon} ${meta.label} (${items.length})`);
      frag.appendChild(hdr);
      items.forEach(sym => {
        frag.appendChild(buildSymbolRow(sym, 0));
        const kids = childrenByParent.get(Number(sym.id)) || [];
        kids.forEach(kid => frag.appendChild(buildSymbolRow(kid, 1)));
      });
    });

    symbolListContainer.appendChild(frag);
  }

  function buildSymbolRow(sym, indentLevel) {
    const meta = KIND_META[sym.kind] || { icon: '•', badge: 'neu-badge--default' };
    const btn = createEl('button', 'w-full text-left p-2 rounded-lg hover:bg-black/5 focus:outline-none focus:ring-2 focus:ring-neu-accent transition-colors flex flex-col gap-0.5');
    btn.type = 'button';
    btn.setAttribute('role', 'listitem');
    if (indentLevel > 0) btn.style.paddingLeft = `${8 + indentLevel * 14}px`;

    const paramsStr = Array.isArray(sym.params) && sym.params.length ? `(${sym.params.join(', ')})` : '()';
    const retStr = sym.return_type ? ` -> ${sym.return_type}` : '';
    btn.title = `${sym.qualified_name || sym.name}${sym.kind === 'function' || sym.kind === 'method' ? paramsStr : ''}${retStr}`;

    const top = createEl('div', 'flex items-center justify-between gap-2 w-full');
    const left = createEl('div', 'flex items-center gap-1.5 min-w-0');
    left.appendChild(createEl('span', 'flex-shrink-0', meta.icon));
    left.appendChild(createEl('span', 'font-mono font-semibold text-neu-fg truncate', sym.name));
    if (sym.visibility && sym.visibility !== 'none') {
      left.appendChild(createEl('span', 'text-[9px] px-1 rounded bg-black/5 text-neu-muted flex-shrink-0', sym.visibility));
    }

    const lineTag = createEl('span', 'text-[10px] font-mono text-neu-accent flex-shrink-0', `L${sym.start_line}-${sym.end_line}`);
    top.appendChild(left);
    top.appendChild(lineTag);
    btn.appendChild(top);

    if (sym.file_path && symbolScope === 'project') {
      btn.appendChild(createEl('div', 'text-[10px] font-mono text-neu-muted truncate w-full', sym.file_path));
    }

    let highlightFlashTimer = null;
    btn.addEventListener('click', async () => {
      const fId = Number(sym.file_id);
      const sLine = Number(sym.start_line);
      const eLine = Number(sym.end_line || sym.start_line);
      if (fId && fId !== activeFileId) {
        await openFile(fId, sLine, eLine);
      } else {
        highlightRange = { start: sLine, end: eLine };
        applyLineHighlights();
        scrollToLine(sLine);
      }
      if (highlightFlashTimer) clearTimeout(highlightFlashTimer);
      highlightFlashTimer = setTimeout(() => {
        highlightRange = { start: null, end: null };
        applyLineHighlights();
      }, 2000);
      loadSymbolReferences(sym);
      if (window.innerWidth < 768) switchMobilePane('code');
      paneSymbols.classList.remove('is-drawer-open');
    });

    return btn;
  }

  async function loadProjectSymbols() {
    if (!symbolListContainer) return;
    symbolsErrorState?.classList.add('hidden');
    symbolListContainer.classList.add('hidden');
    symbolsLoadingSkeleton?.classList.remove('hidden');

    const params = new URLSearchParams({
      project_id: String(projectId),
      page: String(symbolPage),
      per_page: '50',
    });
    if (activeKindFilter) params.set('kind', activeKindFilter);
    if (symbolSearchQuery) params.set('search', symbolSearchQuery);

    try {
      const res = await fetch(`api/parse-symbols.php?${params.toString()}`, {
        headers: { 'Accept': 'application/json' },
      });
      const json = await res.json();
      if (!res.ok || !json.ok || !json.data) {
        throw new Error(json.error || `HTTP ${res.status}`);
      }

      const { symbols, total, total_pages } = json.data;
      symbolTotalPages = Math.max(1, total_pages || 1);
      if (symbolsCountBadge) symbolsCountBadge.textContent = String(total || 0);

      symbolsLoadingSkeleton?.classList.add('hidden');
      symbolListContainer.classList.remove('hidden');
      symbolListContainer.textContent = '';

      if (!symbols || symbols.length === 0) {
        if (activeKindFilter || symbolSearchQuery) {
          const wrap = createEl('div', 'text-center py-8 space-y-2 px-3');
          wrap.appendChild(createEl('div', 'text-neu-muted text-xs', 'Symbols hidden by this filter.'));
          const clr = createEl('button', 'neu-btn neu-btn--secondary text-xs py-1 px-3 min-h-[28px]', 'Clear filter');
          clr.type = 'button';
          clr.addEventListener('click', clearSymbolFilters);
          wrap.appendChild(clr);
          symbolListContainer.appendChild(wrap);
        } else {
          symbolListContainer.appendChild(createEl('div', 'text-center py-8 text-neu-muted text-xs', 'No symbols found. Parse the codebase or adjust filters.'));
        }
      } else {
        const frag = document.createDocumentFragment();
        symbols.forEach(s => frag.appendChild(buildSymbolRow(s, 0)));
        symbolListContainer.appendChild(frag);
      }

      if (symbolTotalPages > 1) {
        symbolsPagination?.classList.remove('hidden');
        symbolsPagination?.classList.add('flex');
        if (symPageInfo) symPageInfo.textContent = `Page ${symbolPage} / ${symbolTotalPages}`;
        if (btnSymPrev) btnSymPrev.disabled = symbolPage <= 1;
        if (btnSymNext) btnSymNext.disabled = symbolPage >= symbolTotalPages;
      } else {
        symbolsPagination?.classList.add('hidden');
        symbolsPagination?.classList.remove('flex');
      }
    } catch (err) {
      symbolsLoadingSkeleton?.classList.add('hidden');
      symbolsErrorState?.classList.remove('hidden');
      if (symbolsErrorMsg) symbolsErrorMsg.textContent = err.message || 'Failed to load symbols.';
    }
  }

  btnCloseRefs?.addEventListener('click', () => {
    symbolReferencesBox?.classList.add('hidden');
  });

  async function loadSymbolReferences(sym) {
    if (!symbolReferencesBox || !refBoxContent || !sym?.id) return;
    symbolReferencesBox.classList.remove('hidden');
    if (refBoxTitle) refBoxTitle.textContent = `References: ${sym.name}`;
    refBoxContent.textContent = '';
    refBoxContent.appendChild(createEl('div', 'text-neu-muted', 'Loading references...'));

    try {
      const res = await fetch(`api/explorer-references.php?project_id=${projectId}&symbol_id=${sym.id}`, {
        headers: { 'Accept': 'application/json' },
      });
      const json = await res.json();
      if (!res.ok || !json.ok || !json.data) throw new Error(json.error || 'Failed');

      const { outgoing, out_edges, incoming, in_edges } = json.data;
      refBoxContent.textContent = '';

      const outAll = [
        ...(outgoing || []).map(c => ({ label: c.callee_object ? `${c.callee_object}.${c.callee_name}` : c.callee_name, file_id: c.file_id, file_path: c.file_path, line: c.line })),
        ...(out_edges || []).map(e => ({ label: `${e.edge_type}: ${e.callee_name}`, file_id: e.file_id, file_path: e.file_path, line: e.line })),
      ];
      const inAll = [
        ...(incoming || []).map(c => ({ label: c.caller_name || '(module)', file_id: c.file_id, file_path: c.file_path, line: c.line })),
        ...(in_edges || []).map(e => ({ label: `${e.edge_type} from ${e.caller_name}`, file_id: e.file_id, file_path: e.file_path, line: e.line })),
      ];

      if (outAll.length === 0 && inAll.length === 0) {
        refBoxContent.appendChild(createEl('div', 'text-neu-muted italic', 'No recorded calls or edges for this symbol.'));
        return;
      }

      if (outAll.length > 0) {
        refBoxContent.appendChild(createEl('div', 'font-bold text-neu-fg', `Calls made (${outAll.length}):`));
        outAll.slice(0, 12).forEach(item => {
          refBoxContent.appendChild(buildRefItem(item));
        });
      }
      if (inAll.length > 0) {
        refBoxContent.appendChild(createEl('div', 'font-bold text-neu-fg pt-1', `Called by (${inAll.length}):`));
        inAll.slice(0, 12).forEach(item => {
          refBoxContent.appendChild(buildRefItem(item));
        });
      }
    } catch {
      refBoxContent.textContent = '';
      refBoxContent.appendChild(createEl('div', 'text-neu-muted', 'Could not load references.'));
    }
  }

  function buildRefItem(item) {
    const btn = createEl('button', 'w-full flex items-center justify-between gap-2 text-left font-mono hover:text-neu-accent py-0.5');
    btn.type = 'button';
    btn.appendChild(createEl('span', 'truncate', item.label));
    btn.appendChild(createEl('span', 'text-neu-muted flex-shrink-0', `${(item.file_path || '').split('/').pop()}:${item.line}`));
    btn.addEventListener('click', () => openFile(Number(item.file_id), Number(item.line), Number(item.line)));
    return btn;
  }

  // ── Quick-Open Palette (Ctrl+P & Ctrl+Shift+O) ──────────────
  let paletteMode = 'files'; // 'files' | 'symbols'
  let paletteItems = [];
  let paletteSelected = 0;

  function openPalette(mode) {
    paletteMode = mode;
    if (paletteTitle) paletteTitle.textContent = mode === 'files' ? 'Quick Open File (Ctrl+P)' : 'Go to Symbol (Ctrl+Shift+O)';
    if (paletteInput) {
      paletteInput.value = '';
      paletteInput.placeholder = mode === 'files' ? 'Type file name or path...' : 'Type symbol name...';
    }
    paletteBackdrop?.classList.remove('hidden');
    paletteSelected = 0;
    updatePaletteResults('');
    setTimeout(() => paletteInput?.focus(), 20);
  }

  function closePalette() {
    paletteBackdrop?.classList.add('hidden');
  }

  async function updatePaletteResults(query) {
    if (!paletteResults) return;
    const q = query.trim().toLowerCase();

    if (paletteMode === 'files') {
      paletteItems = allFilesList
        .filter(f => !q || f.name.toLowerCase().includes(q) || f.path.toLowerCase().includes(q))
        .slice(0, 40)
        .map(f => ({ type: 'file', id: f.id, title: f.name, sub: f.path, badge: langShortCode(f.language) }));
    } else {
      let syms = currentFileSymbols;
      if (symbolScope === 'project' || syms.length === 0) {
        try {
          const p = new URLSearchParams({ project_id: String(projectId), per_page: '30' });
          if (q) p.set('search', q);
          const res = await fetch(`api/parse-symbols.php?${p.toString()}`);
          const json = await res.json();
          if (json.ok && json.data?.symbols) syms = json.data.symbols;
        } catch {}
      }
      paletteItems = syms
        .filter(s => !q || s.name.toLowerCase().includes(q) || (s.qualified_name || '').toLowerCase().includes(q))
        .slice(0, 40)
        .map(s => ({
          type: 'symbol',
          fileId: Number(s.file_id),
          line: Number(s.start_line),
          endLine: Number(s.end_line || s.start_line),
          title: s.name,
          sub: `${s.file_path || activeFilePath}:${s.start_line}`,
          badge: s.kind,
        }));
    }

    paletteSelected = Math.min(paletteSelected, Math.max(0, paletteItems.length - 1));
    renderPaletteItems();
  }

  function renderPaletteItems() {
    if (!paletteResults) return;
    paletteResults.textContent = '';
    if (paletteItems.length === 0) {
      paletteResults.appendChild(createEl('div', 'text-center py-6 text-neu-muted', 'No matches found.'));
      return;
    }
    paletteItems.forEach((item, idx) => {
      const btn = createEl('button', `w-full flex items-center justify-between gap-2 text-left p-2 rounded-lg font-mono ${idx === paletteSelected ? 'bg-neu-accent/15 text-neu-accent' : 'hover:bg-black/5'}`);
      btn.type = 'button';
      btn.setAttribute('role', 'option');
      btn.setAttribute('aria-selected', String(idx === paletteSelected));

      const left = createEl('div', 'min-w-0');
      left.appendChild(createEl('div', 'font-bold truncate', item.title));
      left.appendChild(createEl('div', 'text-[10px] text-neu-muted truncate', item.sub));
      btn.appendChild(left);
      btn.appendChild(createEl('span', 'neu-badge neu-badge--default text-[10px] flex-shrink-0', item.badge));

      btn.addEventListener('click', () => selectPaletteItem(item));
      paletteResults.appendChild(btn);
    });
  }

  function selectPaletteItem(item) {
    closePalette();
    if (item.type === 'file') {
      openFile(item.id);
    } else {
      openFile(item.fileId, item.line, item.endLine);
    }
  }

  paletteInput?.addEventListener('input', (e) => updatePaletteResults(e.target.value));
  paletteInput?.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      paletteSelected = Math.min(paletteItems.length - 1, paletteSelected + 1);
      renderPaletteItems();
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      paletteSelected = Math.max(0, paletteSelected - 1);
      renderPaletteItems();
    } else if (e.key === 'Enter' && paletteItems[paletteSelected]) {
      e.preventDefault();
      selectPaletteItem(paletteItems[paletteSelected]);
    } else if (e.key === 'Escape') {
      closePalette();
    }
  });

  btnClosePalette?.addEventListener('click', closePalette);
  paletteBackdrop?.addEventListener('click', (e) => {
    if (e.target === paletteBackdrop) closePalette();
  });
  btnQuickOpenFiles?.addEventListener('click', () => openPalette('files'));
  btnQuickOpenSymbols?.addEventListener('click', () => openPalette('symbols'));

  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'p') {
      e.preventDefault();
      openPalette('files');
    } else if ((e.ctrlKey || e.metaKey) && e.shiftKey && e.key.toLowerCase() === 'o') {
      e.preventDefault();
      openPalette('symbols');
    } else if (e.key === 'Escape' && !paletteBackdrop?.classList.contains('hidden')) {
      closePalette();
    }
  });

  // ── Background Parse Job & Polling ──────────────────────────
  function setParsingState(isParsing, label = 'Parsing...') {
    if (btnStartParse) btnStartParse.disabled = isParsing;
    parseBtnSpinner?.classList.toggle('hidden', !isParsing);
    parseBtnIcon?.classList.toggle('hidden', isParsing);
    if (parseBtnLabel) parseBtnLabel.textContent = isParsing ? label : 'Re-run Parsing';
    progressContainer?.classList.toggle('hidden', !isParsing);
  }

  function updateStatusBadge(status) {
    if (!statusBadge) return;
    if (status === 'done') {
      statusBadge.textContent = 'Parsed';
      statusBadge.className = 'neu-badge neu-badge--success text-[11px]';
    } else if (status === 'running') {
      statusBadge.textContent = 'Parsing...';
      statusBadge.className = 'neu-badge neu-badge--warning text-[11px]';
    } else if (status === 'failed') {
      statusBadge.textContent = 'Failed';
      statusBadge.className = 'neu-badge neu-badge--danger text-[11px]';
    } else {
      statusBadge.textContent = 'Not Parsed';
      statusBadge.className = 'neu-badge neu-badge--default text-[11px]';
    }
  }

  async function triggerParseStart() {
    if (btnStartParse?.disabled) return;
    parseErrorCard?.classList.add('hidden');
    setParsingState(true, 'Starting...');
    updateStatusBadge('running');
    announce('Starting background AST parsing.');

    try {
      const res = await fetch('api/parse-start.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-CSRF-TOKEN': getCsrfToken(),
        },
        body: JSON.stringify({ project_id: projectId, _csrf_token: getCsrfToken() }),
      });
      const json = await res.json();
      if (!res.ok || !json.ok) throw new Error(json.error || 'Failed to start parsing.');
      toast('AST parsing started in background', 'info');
      startPolling();
    } catch (err) {
      setParsingState(false);
      updateStatusBadge('failed');
      if (parseErrorCardMsg) parseErrorCardMsg.textContent = err.message || 'Failed to start parsing.';
      parseErrorCard?.classList.remove('hidden');
      toast(err.message, 'error');
    }
  }

  btnStartParse?.addEventListener('click', triggerParseStart);
  btnRetryParse?.addEventListener('click', triggerParseStart);

  function startPolling() {
    if (pollInterval) clearInterval(pollInterval);
    pollInterval = setInterval(checkParseStatus, 1500);
    checkParseStatus();
  }

  async function checkParseStatus() {
    try {
      const res = await fetch(`api/parse-status.php?project_id=${projectId}`, {
        headers: { 'Accept': 'application/json' },
      });
      const json = await res.json();
      if (!res.ok || !json.ok || !json.data) return;

      const d = json.data;
      const pct = d.percent || 0;
      if (progressBar) progressBar.style.width = `${pct}%`;
      if (progressPercent) progressPercent.textContent = `${pct}%`;
      if (progressFile) progressFile.textContent = d.current_file || 'Processing files...';

      if (d.status === 'done') {
        clearInterval(pollInterval);
        pollInterval = null;
        setParsingState(false);
        updateStatusBadge('done');
        statsGrid?.classList.remove('hidden');

        const elCls = document.getElementById('stat-classes');
        const elFn = document.getElementById('stat-functions');
        const elImp = document.getElementById('stat-imports');
        if (elCls && d.classes_count !== undefined) elCls.textContent = Number(d.classes_count).toLocaleString();
        if (elFn && d.functions_count !== undefined) elFn.textContent = Number(d.functions_count).toLocaleString();
        if (elImp && d.imports_count !== undefined) elImp.textContent = Number(d.imports_count).toLocaleString();

        await loadFileTree();
        if (activeFileId) await openFile(activeFileId, highlightRange.start, highlightRange.end);
        if (symbolScope === 'project') await loadProjectSymbols();

        const failedCount = allFilesList.filter(f => f.parse_status === 'failed').length;
        if (failedCount > 0) {
          toast(`Parsing finished with ${failedCount} file(s) having syntax errors.`, 'warning');
        } else {
          toast('AST code parsing completed!', 'success');
        }
        announce('Parsing completed.');
      } else if (d.status === 'failed') {
        clearInterval(pollInterval);
        pollInterval = null;
        setParsingState(false);
        updateStatusBadge('failed');
        const errMsg = d.error || 'Parsing failed.';
        if (parseErrorCardMsg) parseErrorCardMsg.textContent = errMsg;
        parseErrorCard?.classList.remove('hidden');
        toast(errMsg, 'error');
      }
    } catch (e) {
      console.warn('Parse poll error:', e);
    }
  }

  // ── Init & Deep Link ────────────────────────────────────────
  async function boot() {
    const savedActiveTab = loadSavedTabs();
    renderTabs();

    await loadFileTree();

    const params = new URLSearchParams(window.location.search);
    const deepFileId = parseInt(params.get('file') || '0', 10);
    const deepLine = parseInt(params.get('line') || '0', 10) || null;
    const deepEndLine = parseInt(params.get('end_line') || '0', 10) || deepLine;

    if (deepFileId > 0) {
      await openFile(deepFileId, deepLine, deepEndLine);
    } else if (savedActiveTab && fileById.has(savedActiveTab)) {
      await openFile(savedActiveTab);
    } else if (root.dataset.parseStatus === 'done') {
      setScope('project');
    }

    if (root.dataset.parseStatus === 'running') {
      setParsingState(true, 'Parsing...');
      startPolling();
    }
  }

  boot();
}
