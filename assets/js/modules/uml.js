/**
 * CodeLens AI — Module: UML Diagrams
 * Mermaid securityLevel: 'strict', pan/zoom/fit/reset, SVG/PNG/MMD export, textContent-only DOM.
 */

let projectId = 0;
let activeType = 'class';
let currentMermaid = '';
let optionsData = { classes: [], folders: [], entry_functions: [], graph_status: 'not_started' };

let panX = 0;
let panY = 0;
let scale = 1;
let isDragging = false;
let dragStartX = 0;
let dragStartY = 0;
let renderCount = 0;

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined && text !== null) node.textContent = String(text);
  return node;
}

export function init() {
  const root = document.getElementById('uml-module-root');
  if (!root) return;
  projectId = parseInt(root.dataset.projectId || '0', 10);
  if (!projectId) return;

  if (window.mermaid) {
    window.mermaid.initialize({
      startOnLoad: false,
      securityLevel: 'strict',
      theme: 'neutral',
    });
  }

  bindControls();
  loadOptions().then(() => {
    if ((optionsData.classes || []).length === 0) {
      switchDiagramType('package', false);
    }
    loadDiagram();
  });
}

function switchDiagramType(type, reload = true) {
  activeType = type || 'class';
  document.querySelectorAll('.uml-type-btn').forEach(b => {
    const act = b.dataset.type === activeType;
    b.classList.toggle('neu-tab--active', act);
    b.classList.toggle('active', act);
  });
  document.getElementById('uml-filters-class')?.classList.toggle('hidden', activeType !== 'class');
  document.getElementById('uml-filters-sequence')?.classList.toggle('hidden', activeType !== 'sequence');
  document.getElementById('uml-filters-package')?.classList.toggle('hidden', activeType !== 'package');
  if (reload) loadDiagram();
}

function bindControls() {
  document.querySelectorAll('.uml-type-btn').forEach(btn => {
    btn.addEventListener('click', () => switchDiagramType(btn.dataset.type || 'class', true));
  });

  document.getElementById('uml-empty-pkg-btn')?.addEventListener('click', () => {
    document.querySelector('.uml-type-btn[data-type="package"]')?.click();
  });
  document.getElementById('uml-empty-retry')?.addEventListener('click', loadDiagram);

  ['uml-filter-folder', 'uml-filter-class', 'uml-class-depth', 'uml-show-members', 'uml-seq-entry', 'uml-seq-depth'].forEach(id => {
    document.getElementById(id)?.addEventListener('change', loadDiagram);
  });

  document.getElementById('uml-side-search')?.addEventListener('input', renderSideClassList);

  // Pan & Zoom
  const vp = document.getElementById('uml-viewport');
  vp?.addEventListener('wheel', e => {
    e.preventDefault();
    const factor = e.deltaY < 0 ? 1.12 : 0.89;
    scale = Math.max(0.2, Math.min(4, scale * factor));
    applyTransform();
  }, { passive: false });

  vp?.addEventListener('pointerdown', e => {
    isDragging = true;
    dragStartX = e.clientX - panX;
    dragStartY = e.clientY - panY;
  });
  window.addEventListener('pointermove', e => {
    if (!isDragging) return;
    panX = e.clientX - dragStartX;
    panY = e.clientY - dragStartY;
    applyTransform();
  });
  window.addEventListener('pointerup', () => { isDragging = false; });

  document.getElementById('uml-zoom-in')?.addEventListener('click', () => { scale = Math.min(4, scale * 1.25); applyTransform(); });
  document.getElementById('uml-zoom-out')?.addEventListener('click', () => { scale = Math.max(0.2, scale * 0.8); applyTransform(); });
  document.getElementById('uml-reset')?.addEventListener('click', () => { scale = 1; panX = 0; panY = 0; applyTransform(); });
  document.getElementById('uml-fit')?.addEventListener('click', fitDiagram);

  // Exports
  document.getElementById('uml-copy-mmd')?.addEventListener('click', async () => {
    if (!currentMermaid) return;
    try {
      await navigator.clipboard.writeText(currentMermaid);
      window.CodeLens?.showToast('Mermaid code copied', 'success');
    } catch {
      window.CodeLens?.showToast('Clipboard unavailable', 'warning');
    }
  });
  document.getElementById('uml-export-mmd')?.addEventListener('click', () => {
    if (!currentMermaid) return;
    downloadBlob(new Blob([currentMermaid], { type: 'text/plain;charset=utf-8' }), `uml-${activeType}-project-${projectId}.mmd`);
  });
  document.getElementById('uml-export-svg')?.addEventListener('click', () => {
    const svg = document.querySelector('#uml-canvas-inner svg');
    if (!svg) return;
    const xml = new XMLSerializer().serializeToString(svg);
    downloadBlob(new Blob([xml], { type: 'image/svg+xml;charset=utf-8' }), `uml-${activeType}-project-${projectId}.svg`);
  });
  document.getElementById('uml-export-png')?.addEventListener('click', exportPng);
}

function applyTransform() {
  const inner = document.getElementById('uml-canvas-inner');
  if (inner) inner.style.transform = `translate(${panX}px, ${panY}px) scale(${scale})`;
}

function fitDiagram() {
  const vp = document.getElementById('uml-viewport');
  const inner = document.getElementById('uml-canvas-inner');
  const svg = inner?.querySelector('svg');
  if (!vp || !svg) return;
  svg.style.maxWidth = 'none';
  const vb = svg.viewBox?.baseVal;
  const r = svg.getBoundingClientRect();
  const baseW = (vb && vb.width > 0) ? vb.width : (r.width / scale || 1);
  const baseH = (vb && vb.height > 0) ? vb.height : (r.height / scale || 1);
  scale = Math.max(0.2, Math.min(1.8, Math.min((vp.clientWidth - 36) / baseW, (vp.clientHeight - 36) / baseH)));
  panX = 0;
  panY = 0;
  applyTransform();
}

async function loadOptions() {
  try {
    const res = await fetch(`api/uml-options.php?project_id=${projectId}`);
    const json = await res.json();
    if (!res.ok || !json.ok) throw new Error(json.error || `HTTP ${res.status}`);
    optionsData = json.data;

    const folderSel = document.getElementById('uml-filter-folder');
    if (folderSel) {
      folderSel.textContent = '';
      folderSel.appendChild(el('option', '', 'All folders')).value = '';
      (optionsData.folders || []).forEach(f => {
        const opt = el('option', '', `${f.path} (${f.file_count})`);
        opt.value = f.path;
        folderSel.appendChild(opt);
      });
    }

    const classSel = document.getElementById('uml-filter-class');
    if (classSel) {
      classSel.textContent = '';
      classSel.appendChild(el('option', '', 'All classes (top 30)')).value = '';
      (optionsData.classes || []).forEach(c => {
        const opt = el('option', '', `${c.name} (${c.kind})`);
        opt.value = String(c.id);
        classSel.appendChild(opt);
      });
    }

    const seqSel = document.getElementById('uml-seq-entry');
    if (seqSel) {
      seqSel.textContent = '';
      seqSel.appendChild(el('option', '', 'Select entry function or method...')).value = '';
      (optionsData.entry_functions || []).forEach(fn => {
        const opt = el('option', '', `${fn.name} — ${fn.file_path}:${fn.start_line}`);
        opt.value = String(fn.id);
        seqSel.appendChild(opt);
      });
      if ((optionsData.entry_functions || []).length > 0) {
        seqSel.value = String(optionsData.entry_functions[0].id);
      }
    }

    renderSideClassList();
  } catch (err) {
    showEmpty('Failed to Load Options', err.message, true);
  }
}

function renderSideClassList() {
  const list = document.getElementById('uml-class-list');
  const searchEl = document.getElementById('uml-side-search');
  if (!list) return;
  const q = (searchEl?.value || '').trim().toLowerCase();
  const hasClasses = (optionsData.classes || []).length > 0;
  const sideTitle = list.closest('aside')?.querySelector('h3');

  if (!hasClasses) {
    if (sideTitle) sideTitle.textContent = 'Files & Details';
    if (searchEl) searchEl.placeholder = 'Filter files...';
    const files = (optionsData.files || []).filter(f => !q || f.name.toLowerCase().includes(q) || f.path.toLowerCase().includes(q));
    list.textContent = '';
    if (!files.length) {
      list.appendChild(el('div', 'text-neu-muted italic py-4 text-center', 'No files found.'));
      return;
    }
    files.forEach(f => {
      const btn = el('button', 'w-full text-left p-2 rounded-lg hover:bg-black/5 flex items-center justify-between gap-2');
      btn.type = 'button';
      btn.appendChild(el('span', 'font-mono font-semibold text-neu-fg truncate', f.path));
      btn.appendChild(el('span', 'text-[10px] text-neu-muted flex-shrink-0', `${f.language} · ${f.lines}L`));
      btn.addEventListener('click', () => {
        const box = document.getElementById('uml-class-detail');
        if (!box) return;
        box.classList.remove('hidden');
        document.getElementById('uml-detail-name').textContent = `${f.name} (${f.language})`;
        document.getElementById('uml-detail-meta').textContent = `${f.path} · ${f.lines} lines`;
        const link = document.getElementById('uml-detail-explorer');
        if (link) link.href = `project.php?id=${projectId}&module=explorer&file=${f.id}&line=1`;
      });
      list.appendChild(btn);
    });
    return;
  }

  if (sideTitle) sideTitle.textContent = 'Classes & Details';
  if (searchEl) searchEl.placeholder = 'Filter classes...';
  const items = (optionsData.classes || []).filter(c => !q || c.name.toLowerCase().includes(q) || c.file_path.toLowerCase().includes(q));
  list.textContent = '';
  items.forEach(c => {
    const btn = el('button', 'w-full text-left p-2 rounded-lg hover:bg-black/5 flex items-center justify-between gap-2');
    btn.type = 'button';
    btn.appendChild(el('span', 'font-mono font-semibold text-neu-fg truncate', c.name));
    btn.appendChild(el('span', 'text-[10px] text-neu-muted flex-shrink-0', c.kind));
    btn.addEventListener('click', () => showClassDetail(c));
    list.appendChild(btn);
  });
}

function showClassDetail(c) {
  const box = document.getElementById('uml-class-detail');
  if (!box) return;
  box.classList.remove('hidden');
  document.getElementById('uml-detail-name').textContent = `${c.name} (${c.kind})`;
  document.getElementById('uml-detail-meta').textContent = `${c.file_path}:${c.start_line}-${c.end_line}`;
  const link = document.getElementById('uml-detail-explorer');
  if (link) link.href = `project.php?id=${projectId}&module=explorer&file=${c.file_id}&line=${c.start_line}`;
}

async function loadDiagram() {
  showLoader(true);
  hideEmpty();
  const params = new URLSearchParams({ project_id: String(projectId), type: activeType });
  if (activeType === 'class') {
    params.set('folder', document.getElementById('uml-filter-folder')?.value || '');
    params.set('focus_class_id', document.getElementById('uml-filter-class')?.value || '0');
    params.set('depth', document.getElementById('uml-class-depth')?.value || '1');
    params.set('show_members', document.getElementById('uml-show-members')?.checked ? '1' : '0');
  } else if (activeType === 'sequence') {
    params.set('entry_symbol_id', document.getElementById('uml-seq-entry')?.value || '0');
    params.set('depth', document.getElementById('uml-seq-depth')?.value || '3');
  } else if (activeType === 'package') {
    params.set('show_files_folder', document.getElementById('uml-pkg-show-folder')?.value || '');
  }

  try {
    const res = await fetch(`api/uml-diagram.php?${params.toString()}`);
    const json = await res.json();
    if (!res.ok || !json.ok) throw new Error(json.error || `HTTP ${res.status}`);
    const d = json.data;
    currentMermaid = d.mermaid || '';

    const badge = document.getElementById('uml-counts-badge');
    if (badge && d.counts) {
      badge.textContent = Object.entries(d.counts).map(([k, v]) => `${v} ${k}`).join(' · ');
    }

    const notice = document.getElementById('uml-notice-banner');
    if (notice) {
      if (d.type === 'package' && d.no_links_reason) {
        notice.classList.remove('hidden');
        notice.textContent = d.no_links_reason === 'graph_not_built'
          ? 'Showing files without arrows because the Dependency Graph has not been built yet.'
          : 'Showing files without arrows because no file dependencies or API links were detected.';
      } else if (d.truncated) {
        notice.classList.remove('hidden');
        notice.textContent = 'Diagram truncated to keep rendering readable.';
      } else {
        notice.classList.add('hidden');
      }
    }

    if (activeType === 'package') {
      document.getElementById('uml-pkg-graph-warning')?.classList.toggle('hidden', Boolean(d.graph_built));
      ensurePackageFolderPicker(d);
    }

    if (!currentMermaid) {
      showLoader(false);
      if (d.empty_reason === 'no_classes') {
        showEmpty('No Classes Found', 'This codebase has no classes/interfaces. Try Package view to see folder dependencies.', false, true);
      } else if (d.empty_reason === 'no_calls' || d.empty_reason === 'no_entry') {
        showEmpty('No Resolved Call Sequence', 'Select an entry function with resolved calls in the codebase.', false, false);
      } else {
        showEmpty('Empty Diagram', 'No elements matched the current filters.');
      }
      return;
    }

    if (!window.mermaid) throw new Error('Mermaid.js failed to load.');
    const inner = document.getElementById('uml-canvas-inner');
    const id = `uml_svg_${++renderCount}`;
    const { svg } = await window.mermaid.render(id, currentMermaid);
    if (inner) inner.innerHTML = svg;
    scale = 1; panX = 0; panY = 0;
    requestAnimationFrame(() => fitDiagram());
    showLoader(false);
  } catch (err) {
    showLoader(false);
    showEmpty('Diagram Render Error', err.message || 'Could not render UML diagram.', true, false);
  }
}

function ensurePackageFolderPicker(d) {
  const pkgBar = document.getElementById('uml-filters-package');
  if (!pkgBar) return;
  let sel = document.getElementById('uml-pkg-show-folder');
  if (!d.over_40_files) {
    sel?.remove();
    return;
  }
  if (!sel) {
    sel = el('select', 'neu-input py-1 px-2 text-xs');
    sel.id = 'uml-pkg-show-folder';
    sel.setAttribute('aria-label', 'Show files in folder');
    sel.addEventListener('change', loadDiagram);
    pkgBar.appendChild(sel);
  }
  const prev = sel.value;
  sel.textContent = '';
  const def = el('option', '', 'Folders only (>40 files) — Show files for...');
  def.value = '';
  sel.appendChild(def);
  (d.folders || []).forEach(f => {
    const opt = el('option', '', `Show files: ${f}`);
    opt.value = f;
    sel.appendChild(opt);
  });
  sel.value = prev;
}

function exportPng() {
  const svg = document.querySelector('#uml-canvas-inner svg');
  if (!svg) return;
  const xml = new XMLSerializer().serializeToString(svg);
  const img = new Image();
  const blob = new Blob([xml], { type: 'image/svg+xml;charset=utf-8' });
  const url = URL.createObjectURL(blob);
  img.onload = () => {
    const canvas = document.createElement('canvas');
    canvas.width = (img.width || 800) * 2;
    canvas.height = (img.height || 600) * 2;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#E0E5EC';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
    URL.revokeObjectURL(url);
    canvas.toBlob(pngBlob => pngBlob && downloadBlob(pngBlob, `uml-${activeType}-project-${projectId}.png`), 'image/png');
  };
  img.src = url;
}

function downloadBlob(blob, filename) {
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
}

function showLoader(v) {
  document.getElementById('uml-loader')?.classList.toggle('hidden', !v);
}

function showEmpty(title, desc, retry = false, suggestPkg = false) {
  const box = document.getElementById('uml-empty');
  if (!box) return;
  box.classList.remove('hidden');
  document.getElementById('uml-empty-title').textContent = title;
  document.getElementById('uml-empty-desc').textContent = desc;
  document.getElementById('uml-empty-retry')?.classList.toggle('hidden', !retry);
  document.getElementById('uml-empty-pkg-btn')?.classList.toggle('hidden', !suggestPkg);
}

function hideEmpty() {
  document.getElementById('uml-empty')?.classList.add('hidden');
}
