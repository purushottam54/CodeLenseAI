/**
 * CodeLens AI — Module 4: Dependency Graph Frontend Logic
 *
 * Handles Cytoscape.js network visualization, layout rendering, interactive filters,
 * background job polling, node inspection, and analytics side tabs.
 */

let cy = null;
let currentProjectId = null;
let currentView = 'file';
let currentFilters = {
    view: 'file',
    language: null,
    folder: null,
    include_external: true,
    min_weight: 1,
    cycles_only: false,
    hubs_only: false,
    max_nodes: 300,
    search: '',
};
let pollTimer = null;
let fullGraphElements = null;
let isFocusMode = false;
let forceFilesView = false;
let loaderTimeout = null;

function loadValidatedPrefs() {
    const validViews = ['file', 'folder', 'class'];
    try {
        const raw = localStorage.getItem('codelense_graph_prefs');
        if (!raw) return;
        const p = JSON.parse(raw);
        if (validViews.includes(p.view)) {
            currentView = p.view;
            currentFilters.view = p.view;
        }
        if (typeof p.include_external === 'boolean') currentFilters.include_external = p.include_external;
        if (typeof p.cycles_only === 'boolean') currentFilters.cycles_only = p.cycles_only;
        if (typeof p.hubs_only === 'boolean') currentFilters.hubs_only = p.hubs_only;
        const mw = parseInt(p.min_weight, 10);
        if (!Number.isNaN(mw) && mw >= 1 && mw <= 10) currentFilters.min_weight = mw;
    } catch {}
}

export function init() {
    const root = document.getElementById('graph-module-root');
    if (!root) return;

    currentProjectId = parseInt(root.dataset.projectId, 10);
    const initialStatus = root.dataset.graphStatus;

    loadValidatedPrefs();
    setActiveViewButton(currentView);
    setupEventListeners();
    setupAnalyticsTabs();

    if (initialStatus === 'running') {
        startPolling();
    } else if (initialStatus === 'done') {
        loadGraphData();
        loadAnalyticsData();
    } else {
        showEmptyCanvas('Graph Not Built Yet', 'Click "Build Graph" above to resolve imports and relationships for this codebase.');
    }
}

function setupEventListeners() {
    // 1. Build / Rebuild Graph Button
    const btnBuild = document.getElementById('btn-build-graph');
    if (btnBuild) {
        btnBuild.addEventListener('click', () => {
            triggerGraphBuild();
        });
    }

    const btnRebuildOutdated = document.getElementById('btn-rebuild-outdated');
    if (btnRebuildOutdated) {
        btnRebuildOutdated.addEventListener('click', () => {
            triggerGraphBuild();
        });
    }

    document.getElementById('btn-retry-build')?.addEventListener('click', () => triggerGraphBuild());
    document.getElementById('btn-retry-graph')?.addEventListener('click', () => loadGraphData());
    document.getElementById('btn-show-files')?.addEventListener('click', () => {
        forceFilesView = true;
        setActiveViewButton('file');
        currentView = 'file';
        currentFilters.view = 'file';
        loadGraphData();
    });

    // 2. View Switcher (Files | Folders | Classes)
    document.querySelectorAll('.view-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            if (btn.dataset.view === 'file') forceFilesView = true;
            setActiveViewButton(btn.dataset.view);
            currentView = btn.dataset.view;
            currentFilters.view = currentView;
            loadGraphData();
        });
    });

    // 3. Layout Selector
    const layoutSelect = document.getElementById('layout-select');
    if (layoutSelect) {
        layoutSelect.addEventListener('change', () => {
            runLayout(layoutSelect.value);
        });
    }

    // 4. Zoom and Fit Controls
    document.getElementById('btn-zoom-in')?.addEventListener('click', () => {
        if (cy) cy.zoom({ level: cy.zoom() * 1.25, renderedPosition: { x: cy.width() / 2, y: cy.height() / 2 } });
    });
    document.getElementById('btn-zoom-out')?.addEventListener('click', () => {
        if (cy) cy.zoom({ level: cy.zoom() * 0.8, renderedPosition: { x: cy.width() / 2, y: cy.height() / 2 } });
    });
    document.getElementById('btn-fit')?.addEventListener('click', () => {
        if (cy) cy.fit(30);
    });

    // 5. Reset Focus Button
    document.getElementById('btn-reset-focus')?.addEventListener('click', () => {
        exitFocusMode();
    });
    document.getElementById('btn-exit-focus')?.addEventListener('click', () => {
        exitFocusMode();
    });

    // 6. Export PNG
    document.getElementById('btn-export-png')?.addEventListener('click', () => {
        exportGraphPng();
    });

    // 7. Filter Toggles
    const toggleExt = document.getElementById('toggle-external');
    if (toggleExt) {
        toggleExt.addEventListener('change', () => {
            currentFilters.include_external = toggleExt.checked;
            loadGraphData();
        });
    }

    const toggleCycles = document.getElementById('toggle-cycles');
    if (toggleCycles) {
        toggleCycles.addEventListener('change', () => {
            currentFilters.cycles_only = toggleCycles.checked;
            loadGraphData();
        });
    }

    const toggleHubs = document.getElementById('toggle-hubs');
    if (toggleHubs) {
        toggleHubs.addEventListener('change', () => {
            currentFilters.hubs_only = toggleHubs.checked;
            loadGraphData();
        });
    }

    // 8. Min Weight Slider
    const weightSlider = document.getElementById('min-weight-slider');
    const weightVal = document.getElementById('min-weight-val');
    if (weightSlider) {
        weightSlider.addEventListener('input', () => {
            if (weightVal) weightVal.textContent = weightSlider.value;
        });
        weightSlider.addEventListener('change', () => {
            currentFilters.min_weight = parseInt(weightSlider.value, 10);
            loadGraphData();
        });
    }

    // 9. Search Input
    const searchInput = document.getElementById('graph-search-input');
    const clearSearch = document.getElementById('btn-clear-search');
    if (searchInput) {
        let debounceTimer = null;
        searchInput.addEventListener('input', () => {
            clearTimeout(debounceTimer);
            if (clearSearch) {
                clearSearch.classList.toggle('hidden', !searchInput.value.trim());
            }
            debounceTimer = setTimeout(() => {
                highlightSearchMatch(searchInput.value.trim());
            }, 300);
        });

        clearSearch?.addEventListener('click', () => {
            searchInput.value = '';
            clearSearch.classList.add('hidden');
            clearHighlights();
        });
    }
}

async function triggerGraphBuild() {
    document.getElementById('graph-error-card')?.classList.add('hidden');
    const btn = document.getElementById('btn-build-graph');
    if (btn) {
        btn.disabled = true;
        btn.querySelector('.btn-spinner')?.classList.remove('hidden');
        btn.querySelector('.btn-icon')?.classList.add('hidden');
    }

    try {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
        const res = await fetch(`api/graph-start.php`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-Token': csrfToken,
            },
            body: `project_id=${encodeURIComponent(currentProjectId)}&csrf_token=${encodeURIComponent(csrfToken)}`
        });

        const data = await res.json();
        if (!data.ok) {
            showBuildError(data.error || 'Failed to start dependency graph generation.');
            if (btn) {
                btn.disabled = false;
                btn.querySelector('.btn-spinner')?.classList.add('hidden');
                btn.querySelector('.btn-icon')?.classList.remove('hidden');
            }
            return;
        }

        // Show progress bar and start polling
        const progContainer = document.getElementById('graph-progress-container');
        if (progContainer) progContainer.classList.remove('hidden');
        document.getElementById('graph-outdated-banner')?.classList.add('hidden');
        updateGraphStatusBadge('running');

        startPolling();

    } catch (err) {
        console.error('Trigger build error:', err);
        showBuildError('Network error starting graph build.');
        if (btn) {
            btn.disabled = false;
            btn.querySelector('.btn-spinner')?.classList.add('hidden');
            btn.querySelector('.btn-icon')?.classList.remove('hidden');
        }
    }
}

function setActiveViewButton(view) {
    document.querySelectorAll('.view-btn').forEach(b => {
        const isAct = b.dataset.view === view;
        b.classList.toggle('active', isAct);
        b.classList.toggle('bg-neu-accent', isAct);
        b.classList.toggle('text-white', isAct);
        b.classList.toggle('text-neu-muted', !isAct);
    });
}

function showBuildError(msg) {
    const card = document.getElementById('graph-error-card');
    const el = document.getElementById('graph-error-msg');
    if (el) el.textContent = msg;
    if (card) card.classList.remove('hidden');
    window.CodeLens?.showToast(msg, 'error');
}

function updateGraphStatusBadge(status) {
    const wrap = document.getElementById('graph-status-badge');
    if (!wrap) return;
    const badge = wrap.querySelector('.neu-badge') || wrap;
    badge.textContent = status.charAt(0).toUpperCase() + status.slice(1);
    if (badge.classList.contains('neu-badge')) {
        badge.className = 'neu-badge ' + (status === 'done' ? 'neu-badge--success' : (status === 'running' ? 'neu-badge--warning' : (status === 'failed' ? 'neu-badge--danger' : 'neu-badge--default')));
    }
}

function startPolling() {
    if (pollTimer) clearInterval(pollTimer);

    const progBar = document.getElementById('graph-progress-bar');
    const progPct = document.getElementById('graph-progress-percent');
    const progStage = document.getElementById('graph-progress-stage');

    pollTimer = setInterval(async () => {
        try {
            const res = await fetch(`api/graph-status.php?project_id=${currentProjectId}`);
            const json = await res.json();
            if (!json.ok) return;

            const st = json.data;
            const percent = st.percent || 0;
            const stage = st.stage || 'Processing...';

            if (progBar) {
                progBar.style.width = `${percent}%`;
                progBar.setAttribute('aria-valuenow', percent);
            }
            if (progPct) progPct.textContent = `${percent}%`;
            if (progStage) progStage.textContent = stage;

            if (st.graph_status === 'done') {
                clearInterval(pollTimer);
                pollTimer = null;

                const progContainer = document.getElementById('graph-progress-container');
                if (progContainer) progContainer.classList.add('hidden');

                const btn = document.getElementById('btn-build-graph');
                if (btn) {
                    btn.disabled = false;
                    btn.querySelector('.btn-spinner')?.classList.add('hidden');
                    btn.querySelector('.btn-icon')?.classList.remove('hidden');
                    const btnText = btn.querySelector('.btn-text');
                    if (btnText) btnText.textContent = 'Rebuild Graph';
                }

                // Update stat badges
                document.getElementById('stat-edges').textContent = Number(st.edge_count || 0).toLocaleString();
                document.getElementById('stat-cycles').textContent = Number(st.cycle_count || 0).toLocaleString();
                document.getElementById('stat-unresolved').textContent = Number(st.unresolved_import_count || 0).toLocaleString();
                document.getElementById('tab-count-cycles').textContent = Number(st.cycle_count || 0).toLocaleString();
                document.getElementById('tab-count-unresolved').textContent = Number(st.unresolved_import_count || 0).toLocaleString();

                updateGraphStatusBadge('done');
                loadGraphData();
                loadAnalyticsData();
                window.CodeLens?.showToast('Dependency graph built!', 'success');

            } else if (st.graph_status === 'failed') {
                clearInterval(pollTimer);
                pollTimer = null;
                document.getElementById('graph-progress-container')?.classList.add('hidden');
                updateGraphStatusBadge('failed');
                showBuildError('Dependency graph build failed: ' + (st.stage || 'Unknown error'));
                const btn = document.getElementById('btn-build-graph');
                if (btn) {
                    btn.disabled = false;
                    btn.querySelector('.btn-spinner')?.classList.add('hidden');
                    btn.querySelector('.btn-icon')?.classList.remove('hidden');
                }
            }

        } catch (err) {
            console.error('Polling error:', err);
        }
    }, 1500);
}

async function loadGraphData() {
    showLoader(true);
    hideEmptyCanvas();

    const params = new URLSearchParams({
        project_id: currentProjectId,
        view: currentFilters.view,
        include_external: currentFilters.include_external ? '1' : '0',
        min_weight: currentFilters.min_weight,
        cycles_only: currentFilters.cycles_only ? '1' : '0',
        hubs_only: currentFilters.hubs_only ? '1' : '0',
        max_nodes: currentFilters.max_nodes,
    });

    try {
        const res = await fetch(`api/graph-data.php?${params.toString()}`);
        const json = await res.json();

        if (!json.ok) {
            showLoader(false);
            showEmptyCanvas('Error Loading Graph', json.error || 'Failed to fetch graph data.', true);
            return;
        }

        const data = json.data;
        const nodes = data.nodes || [];
        const edges = data.edges || [];

        // If file graph has >120 nodes, default to Folders view unless user clicked Show files
        if (currentFilters.view === 'file' && !forceFilesView && (nodes.length > 120 || (data.total_nodes || 0) > 120)) {
            currentView = 'folder';
            currentFilters.view = 'folder';
            setActiveViewButton('folder');
            await loadGraphData();
            const truncBanner = document.getElementById('truncation-notice');
            const truncMsg = document.getElementById('truncation-msg');
            const showFilesBtn = document.getElementById('btn-show-files');
            if (truncBanner && truncMsg) {
                truncBanner.classList.remove('hidden');
                truncMsg.textContent = `Large codebase (${data.total_nodes || nodes.length} files) — defaulted to Folders view for readability.`;
                showFilesBtn?.classList.remove('hidden');
            }
            return;
        }

        // Update stat tiles
        const statNodes = document.getElementById('stat-nodes');
        if (statNodes) statNodes.textContent = nodes.length.toLocaleString();

        const extCount = nodes.filter(n => n.data.type === 'external').length;
        const statExt = document.getElementById('stat-external');
        if (statExt) statExt.textContent = extCount.toLocaleString();

        // Truncation banner
        const truncBanner = document.getElementById('truncation-notice');
        const truncMsg = document.getElementById('truncation-msg');
        const showFilesBtn = document.getElementById('btn-show-files');
        if (truncBanner && truncMsg) {
            showFilesBtn?.classList.add('hidden');
            if (data.truncated) {
                truncBanner.classList.remove('hidden');
                truncMsg.textContent = `Showing top ${nodes.length} of ${data.total_nodes} nodes by PageRank. Use filters to narrow down.`;
            } else {
                truncBanner.classList.add('hidden');
            }
        }

        // Show zero-edges notice if nodes exist without any edges
        const noEdgesNotice = document.getElementById('no-edges-notice');
        if (noEdgesNotice) {
            noEdgesNotice.classList.toggle('hidden', !(nodes.length > 0 && edges.length === 0));
        }

        if (nodes.length === 0) {
            showLoader(false);
            showEmptyCanvas('No Graph Elements Found', 'No dependencies match the current filter criteria.');
            return;
        }

        renderCytoscape(nodes, edges);

    } catch (err) {
        console.error('Load graph data error:', err);
        showLoader(false);
        showEmptyCanvas('Network Error', 'Could not communicate with graph data API.', true);
    }
}

function renderCytoscape(nodes, edges, retryCount = 0) {
    if (typeof cytoscape === 'undefined') {
        showLoader(false);
        showEmptyCanvas('Cytoscape Not Loaded', 'Please verify your internet connection to load Cytoscape.js CDN.');
        return;
    }

    const container = document.getElementById('cy-container');
    if (!container) {
        showLoader(false);
        return;
    }

    if ((container.clientWidth === 0 || container.clientHeight === 0) && retryCount < 20) {
        requestAnimationFrame(() => renderCytoscape(nodes, edges, retryCount + 1));
        return;
    }

    fullGraphElements = { nodes, edges };
    isFocusMode = false;

    if (cy) {
        cy.destroy();
        cy = null;
    }

    const selectedLayout = document.getElementById('layout-select')?.value || 'cose';
    const initialLayout = (edges.length === 0 || nodes.length < 4)
        ? { name: 'grid', padding: 40, avoidOverlap: true, animate: false }
        : getLayoutConfig(selectedLayout);

    try {
        cy = cytoscape({
            container: container,
            elements: {
                nodes: nodes,
                edges: edges,
            },
            minZoom: 0.15,
            maxZoom: 2.5,
            style: [
                // Core Node Styling
                {
                    selector: 'node',
                    style: {
                        'label': 'data(label)',
                        'text-valign': 'bottom',
                        'text-halign': 'center',
                        'text-margin-y': 6,
                        'font-size': '11px',
                        'min-zoomed-font-size': 8,
                        'font-family': 'Plus Jakarta Sans, sans-serif',
                        'color': '#3D4852',
                        'text-wrap': 'ellipsis',
                        'text-max-width': '120px',
                        'width': 'mapData(pagerank, 0, 0.15, 28, 56)',
                        'height': 'mapData(pagerank, 0, 0.15, 28, 56)',
                        'opacity': 1,
                        'background-color': '#6B7280',
                        'border-width': 2,
                        'border-color': 'rgba(255,255,255,0.85)',
                        'transition-property': 'background-color, border-color, border-width, opacity, width, height',
                        'transition-duration': '0.2s',
                    }
                },
                // Language-specific Node Colors (full opacity)
                { selector: 'node[language = "Python"]', style: { 'background-color': '#6C63FF' } },
                { selector: 'node[language = "JavaScript"]', style: { 'background-color': '#ED8936' } },
                { selector: 'node[language = "TypeScript"]', style: { 'background-color': '#8B84FF' } },
                { selector: 'node[language = "PHP"]', style: { 'background-color': '#38B2AC' } },
                { selector: 'node[language = "HTML"]', style: { 'background-color': '#E53E3E' } },
                { selector: 'node[language = "CSS"]', style: { 'background-color': '#3182CE' } },
            // External Library Nodes
            {
                selector: 'node[type = "external"]',
                style: {
                    'shape': 'diamond',
                    'background-color': '#718096',
                    'border-color': '#CBD5E0',
                    'font-style': 'italic',
                }
            },
            // Folder Nodes
            {
                selector: 'node[type = "folder"]',
                style: {
                    'shape': 'round-rectangle',
                    'background-color': '#4A5568',
                    'border-radius': '6px',
                }
            },
            // Class Nodes
            {
                selector: 'node[type = "symbol"]',
                style: {
                    'shape': 'hexagon',
                }
            },
            // Hub Nodes (Accented Border)
            {
                selector: 'node[is_hub = 1]',
                style: {
                    'border-width': 3.5,
                    'border-color': '#6C63FF',
                }
            },
            // Cycle Nodes (Red Border & Outline)
            {
                selector: 'node[in_cycle = 1]',
                style: {
                    'border-width': 3.5,
                    'border-color': '#E53E3E',
                }
            },
            // Core Edge Styling
            {
                selector: 'edge',
                style: {
                    'curve-style': 'bezier',
                    'target-arrow-shape': 'triangle',
                    'target-arrow-color': '#A0AEC0',
                    'line-color': '#CBD5E0',
                    'width': 'mapData(weight, 1, 10, 1.5, 6)',
                    'arrow-scale': 0.8,
                    'opacity': 0.75,
                    'transition-property': 'line-color, target-arrow-color, width, opacity',
                    'transition-duration': '0.2s',
                }
            },
            // Cycle Edges
            {
                selector: 'edge[in_cycle = 1]',
                style: {
                    'line-color': '#E53E3E',
                    'target-arrow-color': '#E53E3E',
                    'line-style': 'dashed',
                    'width': 2.5,
                }
            },
            // Highlighted State
            {
                selector: '.highlighted',
                style: {
                    'opacity': 1.0,
                    'border-color': '#6C63FF',
                    'border-width': 3.5,
                    'z-index': 999,
                }
            },
            {
                selector: 'edge.highlighted',
                style: {
                    'line-color': '#6C63FF',
                    'target-arrow-color': '#6C63FF',
                    'opacity': 1.0,
                    'z-index': 998,
                }
            },
            // Dimmed State
            {
                selector: '.dimmed',
                style: {
                    'opacity': 0.12,
                }
            },
            // Zoomed-out label hiding (keep hubs and highlighted nodes visible)
            {
                selector: 'node.zoom-hide-label',
                style: {
                    'label': '',
                }
            }
        ],
        layout: initialLayout,
        wheelSensitivity: 0.25,
    });

    setupCytoscapeInteractions();
    } catch (err) {
        console.error('Cytoscape render error:', err);
        showLoader(false);
        showEmptyCanvas('Render Error', 'Could not render dependency graph layout.', true);
    }
}

function getLayoutConfig(name) {
    if (name === 'concentric') {
        return {
            name: 'concentric',
            concentric: function(node) {
                return (node.data('pagerank') || 0) * 1000 + (node.data('fan_in') || 0);
            },
            levelWidth: function() { return 1.5; },
            animate: false,
            padding: 30,
        };
    } else if (name === 'breadthfirst') {
        return {
            name: 'breadthfirst',
            directed: true,
            padding: 30,
            spacingFactor: 1.2,
            animate: false,
        };
    } else if (name === 'circle') {
        return {
            name: 'circle',
            padding: 30,
            animate: false,
        };
    }

    // Default: fast COSE layout
    return {
        name: 'cose',
        animate: false,
        numIter: 1000,
        nodeRepulsion: 4500,
        idealEdgeLength: 60,
        edgeElasticity: 0.45,
        nestingFactor: 0.1,
        gravity: 0.25,
        padding: 30,
    };
}

function runLayout(name) {
    if (!cy) return;
    showLoader(true);
    setTimeout(() => {
        try {
            const layout = cy.layout(getLayoutConfig(name));
            layout.one('layoutstop', () => {
                try {
                    cy.resize();
                    cy.fit(undefined, 40);
                    if (cy.zoom() > 1.5) {
                        cy.zoom(1.5);
                        cy.center();
                    }
                } finally {
                    showLoader(false);
                }
            });
            layout.run();
        } catch (err) {
            console.error('Layout error:', err);
            showLoader(false);
        }
    }, 50);
}

function setupCytoscapeInteractions() {
    cy.one('layoutstop', () => {
        try {
            cy.resize();
            cy.fit(undefined, 40);
            if (cy.zoom() > 1.5) {
                cy.zoom(1.5);
                cy.center();
            }
        } finally {
            showLoader(false);
        }
    });

    // 1. Click Node -> Highlight neighbours and inspect
    cy.on('tap', 'node', function(evt) {
        const node = evt.target;
        highlightNodeAndNeighbours(node);
        inspectNode(node);
    });

    // 2. Click Background -> Clear highlight and inspector selection
    cy.on('tap', function(evt) {
        if (evt.target === cy && !isFocusMode) {
            clearHighlights();
            clearInspector();
        }
    });

    // 3. Double Click Node -> Enter Focus Mode (subgraph of node + direct neighbours)
    let lastTapTime = 0;
    cy.on('tap', 'node', function(evt) {
        const now = Date.now();
        if (now - lastTapTime < 300) {
            enterFocusMode(evt.target);
        }
        lastTapTime = now;
    });

    // 4. Hover Tooltip
    cy.on('mouseover', 'node', function(evt) {
        evt.target.css('cursor', 'pointer');
    });

    // 5. Zoom-out label decluttering
    const updateZoomLabels = () => {
        if (!cy) return;
        const zoomedOut = cy.zoom() < 0.75;
        cy.nodes().forEach(n => {
            const keep = !zoomedOut || n.data('is_hub') === 1 || n.hasClass('highlighted');
            n.toggleClass('zoom-hide-label', !keep);
        });
    };
    cy.on('zoom', updateZoomLabels);
    cy.one('layoutstop', updateZoomLabels);
}

function highlightNodeAndNeighbours(node) {
    if (!cy) return;

    cy.elements().removeClass('highlighted dimmed');

    const neighborhood = node.neighborhood().add(node);
    cy.elements().difference(neighborhood).addClass('dimmed');
    neighborhood.addClass('highlighted');

    document.getElementById('btn-reset-focus')?.classList.remove('hidden');
}

function clearHighlights() {
    if (!cy) return;
    cy.elements().removeClass('highlighted dimmed');
    document.getElementById('btn-reset-focus')?.classList.add('hidden');
}

function enterFocusMode(node) {
    if (!cy) return;

    isFocusMode = true;
    const focusBanner = document.getElementById('focus-banner');
    const focusNodeName = document.getElementById('focus-node-name');
    if (focusBanner && focusNodeName) {
        focusBanner.classList.remove('hidden');
        focusNodeName.textContent = node.data('label');
    }

    const neighborhood = node.neighborhood().add(node);
    cy.elements().difference(neighborhood).remove();
    cy.fit(neighborhood, 40);
}

function exitFocusMode() {
    if (!fullGraphElements) return;

    isFocusMode = false;
    document.getElementById('focus-banner')?.classList.add('hidden');
    document.getElementById('btn-reset-focus')?.classList.add('hidden');

    renderCytoscape(fullGraphElements.nodes, fullGraphElements.edges);
}

async function inspectNode(node) {
    const ndata = node.data();
    const inspectorEmpty = document.getElementById('inspector-empty');
    const inspectorContent = document.getElementById('inspector-content');

    if (inspectorEmpty) inspectorEmpty.classList.add('hidden');
    if (inspectorContent) inspectorContent.classList.remove('hidden');

    const inspName = document.getElementById('insp-name');
    const inspPath = document.getElementById('insp-path');
    if (inspName) inspName.textContent = ndata.label;
    if (inspPath) inspPath.textContent = ndata.path || ndata.label;

    // Badges / Flags
    const flagsContainer = document.getElementById('insp-flags');
    if (flagsContainer) {
        flagsContainer.innerHTML = '';
        if (ndata.language) {
            const span = document.createElement('span');
            span.className = 'px-2 py-0.5 rounded text-[11px] font-semibold bg-black/5 text-neu-fg';
            span.textContent = ndata.language;
            flagsContainer.appendChild(span);
        }
        if (ndata.is_hub) {
            const span = document.createElement('span');
            span.className = 'px-2 py-0.5 rounded text-[11px] font-semibold bg-neu-accent/20 text-neu-accent';
            span.textContent = 'Hub';
            flagsContainer.appendChild(span);
        }
        if (ndata.in_cycle) {
            const span = document.createElement('span');
            span.className = 'px-2 py-0.5 rounded text-[11px] font-semibold bg-red-100 text-neu-danger';
            span.textContent = 'In Cycle';
            flagsContainer.appendChild(span);
        }
        if (ndata.is_orphan) {
            const span = document.createElement('span');
            span.className = 'px-2 py-0.5 rounded text-[11px] font-semibold bg-gray-200 text-gray-700';
            span.textContent = 'Orphan';
            flagsContainer.appendChild(span);
        }
    }

    // Network Metrics
    const fi = Number(ndata.fan_in || 0);
    const fo = Number(ndata.fan_out || 0);
    const inst = ndata.instability !== undefined ? Number(ndata.instability) : (fi + fo > 0 ? fo / (fi + fo) : 0);
    document.getElementById('insp-pagerank').textContent = (ndata.pagerank || 0).toFixed(4);
    document.getElementById('insp-depth').textContent = ndata.depth !== undefined ? ndata.depth : '-';
    document.getElementById('insp-fanin').textContent = fi;
    document.getElementById('insp-fanout').textContent = fo;
    const instEl = document.getElementById('insp-instability');
    if (instEl) instEl.textContent = inst.toFixed(2);

    // Fetch Full Details from API
    try {
        const res = await fetch(`api/graph-node.php?project_id=${currentProjectId}&node_type=${encodeURIComponent(ndata.type)}&node_ref=${encodeURIComponent(ndata.id.split(':')[1] || ndata.id)}`);
        const json = await res.json();
        if (json.ok && json.data) {
            renderNodeDetailsData(json.data);
        }
    } catch (err) {
        console.error('Fetch node details error:', err);
    }
}

function renderNodeDetailsData(data) {
    // 1. Outgoing list
    const outList = document.getElementById('insp-outgoing-list');
    const outCount = document.getElementById('insp-outgoing-count');
    if (outList && outCount) {
        outList.innerHTML = '';
        const items = data.outgoing || [];
        outCount.textContent = items.length;

        if (items.length === 0) {
            outList.innerHTML = '<li class="text-neu-muted italic py-1">None</li>';
        } else {
            items.forEach(item => {
                const li = document.createElement('li');
                li.className = 'flex items-center justify-between p-1.5 rounded hover:bg-black/5 cursor-pointer text-xs transition-colors';
                li.innerHTML = `<span class="truncate font-medium text-neu-fg" title="${escapeHtml(item.path)}">${escapeHtml(item.label)}</span>
                                <span class="text-[10px] font-mono text-neu-muted">w:${item.weight}</span>`;
                li.addEventListener('click', () => {
                    const targetNode = cy?.$(`#${item.id}`);
                    if (targetNode && targetNode.length) {
                        highlightNodeAndNeighbours(targetNode);
                        inspectNode(targetNode);
                    }
                });
                outList.appendChild(li);
            });
        }
    }

    // 2. Incoming list
    const inList = document.getElementById('insp-incoming-list');
    const inCount = document.getElementById('insp-incoming-count');
    if (inList && inCount) {
        inList.innerHTML = '';
        const items = data.incoming || [];
        inCount.textContent = items.length;

        if (items.length === 0) {
            inList.innerHTML = '<li class="text-neu-muted italic py-1">None</li>';
        } else {
            items.forEach(item => {
                const li = document.createElement('li');
                li.className = 'flex items-center justify-between p-1.5 rounded hover:bg-black/5 cursor-pointer text-xs transition-colors';
                li.innerHTML = `<span class="truncate font-medium text-neu-fg" title="${escapeHtml(item.path)}">${escapeHtml(item.label)}</span>
                                <span class="text-[10px] font-mono text-neu-muted">w:${item.weight}</span>`;
                li.addEventListener('click', () => {
                    const targetNode = cy?.$(`#${item.id}`);
                    if (targetNode && targetNode.length) {
                        highlightNodeAndNeighbours(targetNode);
                        inspectNode(targetNode);
                    }
                });
                inList.appendChild(li);
            });
        }
    }

    // 3. Defined Symbols (for file nodes)
    const symSection = document.getElementById('insp-symbols-section');
    const symList = document.getElementById('insp-symbols-list');
    const symCount = document.getElementById('insp-symbols-count');
    if (symSection && symList && symCount) {
        if (data.node_type === 'file' && data.symbols && data.symbols.length > 0) {
            symSection.classList.remove('hidden');
            symList.innerHTML = '';
            symCount.textContent = data.symbols.length;

            data.symbols.forEach(s => {
                const li = document.createElement('li');
                li.className = 'flex items-center justify-between py-1 px-1.5 text-[11px] border-b border-black/5 last:border-0';
                li.innerHTML = `<span class="font-medium text-neu-fg truncate"><span class="text-[10px] font-mono text-neu-accent uppercase mr-1">${escapeHtml(s.kind)}</span> ${escapeHtml(s.name)}</span>
                                <span class="text-[10px] font-mono text-neu-muted">L${s.start_line}</span>`;
                symList.appendChild(li);
            });
        } else {
            symSection.classList.add('hidden');
        }
    }

    // 4. Open in Explorer Link
    const openExplorer = document.getElementById('insp-open-explorer');
    if (openExplorer) {
        if (data.node_type === 'file' && data.file) {
            openExplorer.classList.remove('hidden');
            openExplorer.href = `project.php?id=${currentProjectId}&module=explorer&file=${data.file.id}`;
        } else {
            openExplorer.classList.add('hidden');
        }
    }
}

function clearInspector() {
    document.getElementById('inspector-empty')?.classList.remove('hidden');
    document.getElementById('inspector-content')?.classList.add('hidden');
}

function highlightSearchMatch(query) {
    if (!cy) return;
    if (!query) {
        clearHighlights();
        return;
    }

    const q = query.toLowerCase();
    const matched = cy.nodes().filter(n => {
        const label = (n.data('label') || '').toLowerCase();
        const path = (n.data('path') || '').toLowerCase();
        return label.includes(q) || path.includes(q);
    });

    if (matched.length > 0) {
        cy.elements().removeClass('highlighted dimmed');
        cy.elements().difference(matched).addClass('dimmed');
        matched.addClass('highlighted');

        cy.animate({
            center: { eles: matched.first() },
            zoom: 1.2,
            duration: 300,
        });
    }
}

function setupAnalyticsTabs() {
    document.querySelectorAll('.analytics-tab-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.analytics-tab-btn').forEach(b => {
                b.classList.remove('active', 'bg-neu-accent', 'text-white');
                b.classList.add('text-neu-muted');
            });
            btn.classList.add('active', 'bg-neu-accent', 'text-white');
            btn.classList.remove('text-neu-muted');

            const tabName = btn.dataset.tab;
            document.querySelectorAll('.analytics-tab-panel').forEach(p => p.classList.add('hidden'));
            document.getElementById(`tab-content-${tabName}`)?.classList.remove('hidden');
        });
    });
}

async function loadAnalyticsData() {
    try {
        const res = await fetch(`api/graph-cycles.php?project_id=${currentProjectId}`);
        const json = await res.json();
        if (!res.ok || !json.ok) {
            throw new Error(json.error || `HTTP ${res.status}`);
        }

        const data = json.data;
        renderCyclesList(data.cycles || []);
        renderHubsTable(data.hubs || []);
        renderUnresolvedTable(data.unresolved?.items || []);
        renderExternalTable(data.libraries || []);

    } catch (err) {
        console.error('Load analytics data error:', err);
        renderAnalyticsError(err.message || 'Failed to load analytics.');
    }
}

function renderAnalyticsError(msg) {
    const errHtml = `<div class="flex items-center justify-between gap-2 text-xs text-neu-danger py-3"><span>⚠️ ${escapeHtml(msg)}</span><button type="button" class="neu-btn neu-btn--secondary py-1 px-2.5 text-xs btn-retry-analytics">Retry</button></div>`;
    const cycles = document.getElementById('cycles-list');
    if (cycles) cycles.innerHTML = errHtml;
    [['hubs-table-body', 7], ['unresolved-table-body', 4], ['external-table-body', 2]].forEach(([id, cols]) => {
        const tb = document.getElementById(id);
        if (tb) tb.innerHTML = `<tr><td colspan="${cols}" class="py-3 px-3">${errHtml}</td></tr>`;
    });
    document.querySelectorAll('.btn-retry-analytics').forEach(b => b.addEventListener('click', loadAnalyticsData));
}

function renderCyclesList(cycles) {
    const container = document.getElementById('cycles-list');
    if (!container) return;
    container.innerHTML = '';

    if (cycles.length === 0) {
        container.innerHTML = '<p class="text-xs text-neu-success font-medium py-2">✓ No circular dependencies detected in this codebase.</p>';
        return;
    }

    cycles.forEach((c, idx) => {
        const severityClass = c.severity === 'high' ? 'bg-red-100 text-neu-danger' : (c.severity === 'medium' ? 'bg-amber-100 text-neu-warning' : 'bg-blue-100 text-neu-accent');
        const card = document.createElement('div');
        card.className = 'neu-card p-3 space-y-2 border-l-4 ' + (c.severity === 'high' ? 'border-neu-danger' : (c.severity === 'medium' ? 'border-neu-warning' : 'border-neu-accent'));

        const header = document.createElement('div');
        header.className = 'flex items-center justify-between text-xs flex-wrap gap-2';
        header.innerHTML = `
            <div class="flex items-center gap-2">
                <span class="font-bold text-neu-fg">Cycle #${idx + 1} (${c.size} elements)</span>
                <span class="px-2 py-0.5 rounded text-[10px] uppercase font-bold ${severityClass}">${c.severity}</span>
            </div>
            <button class="neu-btn neu-btn--secondary py-0.5 px-2 text-[11px] font-semibold btn-highlight-cycle">Highlight in Graph</button>
        `;

        const nodesFlow = document.createElement('div');
        nodesFlow.className = 'flex items-center gap-1.5 flex-wrap text-xs font-mono text-neu-fg pt-1';

        const nodes = c.nodes || [];
        nodes.forEach((n, nIdx) => {
            const span = document.createElement('span');
            span.className = 'bg-black/5 px-2 py-0.5 rounded truncate max-w-xs';
            span.textContent = n.label || n.path;
            span.title = n.path || n.label;
            nodesFlow.appendChild(span);

            if (nIdx < nodes.length - 1) {
                const arrow = document.createElement('span');
                arrow.className = 'text-neu-muted';
                arrow.textContent = '➔';
                nodesFlow.appendChild(arrow);
            }
        });

        // Loop back arrow
        if (nodes.length > 1) {
            const loopArrow = document.createElement('span');
            loopArrow.className = 'text-neu-danger font-bold';
            loopArrow.textContent = '➔ (loops back)';
            nodesFlow.appendChild(loopArrow);
        }

        header.querySelector('.btn-highlight-cycle')?.addEventListener('click', () => {
            highlightCycleOnGraph(nodes);
        });

        card.appendChild(header);
        card.appendChild(nodesFlow);
        container.appendChild(card);
    });
}

function highlightCycleOnGraph(cycleNodes) {
    if (!cy) return;

    cy.elements().removeClass('highlighted dimmed');
    const ids = cycleNodes.map(n => n.id || `f:${n.node_ref}`);
    const matched = cy.nodes().filter(n => ids.includes(n.id()));

    if (matched.length > 0) {
        const cycleEles = matched.connectedEdges().filter(e => {
            return matched.contains(e.source()) && matched.contains(e.target());
        }).add(matched);

        cy.elements().difference(cycleEles).addClass('dimmed');
        cycleEles.addClass('highlighted');
        cy.fit(cycleEles, 40);

        // Scroll up to canvas smoothly
        document.getElementById('canvas-card')?.scrollIntoView({ behavior: 'smooth' });
    }
}

function renderHubsTable(hubs) {
    const tbody = document.getElementById('hubs-table-body');
    if (!tbody) return;
    tbody.innerHTML = '';

    if (hubs.length === 0) {
        tbody.innerHTML = '<tr><td colspan="7" class="py-4 text-center text-neu-muted italic">No hub files identified.</td></tr>';
        return;
    }

    hubs.forEach((h, idx) => {
        const tr = document.createElement('tr');
        tr.className = 'hover:bg-black/5 transition-colors';
        tr.innerHTML = `
            <td class="py-2.5 px-3 font-bold text-neu-fg">#${idx + 1}</td>
            <td class="py-2.5 px-3 truncate max-w-xs font-medium text-neu-fg" title="${escapeHtml(h.path)}">${escapeHtml(h.path)}</td>
            <td class="py-2.5 px-3"><span class="px-2 py-0.5 rounded text-[10px] font-semibold bg-black/5">${escapeHtml(h.language || 'Other')}</span></td>
            <td class="py-2.5 px-3 font-bold text-neu-accent">${Number(h.pagerank || 0).toFixed(4)}</td>
            <td class="py-2.5 px-3 text-neu-fg">${h.fan_in}</td>
            <td class="py-2.5 px-3 text-neu-fg">${h.fan_out}</td>
            <td class="py-2.5 px-3">
                <button class="neu-btn neu-btn--secondary py-0.5 px-2 text-[11px] btn-focus-hub" data-node-id="f:${h.node_ref}">Focus</button>
            </td>
        `;

        tr.querySelector('.btn-focus-hub')?.addEventListener('click', () => {
            const node = cy?.$(`#f:${h.node_ref}`);
            if (node && node.length) {
                highlightNodeAndNeighbours(node);
                inspectNode(node);
                document.getElementById('canvas-card')?.scrollIntoView({ behavior: 'smooth' });
            }
        });

        tbody.appendChild(tr);
    });
}

function renderUnresolvedTable(items) {
    const tbody = document.getElementById('unresolved-table-body');
    if (!tbody) return;
    tbody.innerHTML = '';

    if (items.length === 0) {
        tbody.innerHTML = '<tr><td colspan="4" class="py-4 text-center text-neu-success italic">✓ All imports were successfully resolved.</td></tr>';
        return;
    }

    items.forEach(item => {
        const tr = document.createElement('tr');
        tr.className = 'hover:bg-black/5 transition-colors';
        tr.innerHTML = `
            <td class="py-2.5 px-3 font-medium text-neu-fg truncate max-w-xs" title="${escapeHtml(item.file_path)}">${escapeHtml(item.file_path)}</td>
            <td class="py-2.5 px-3"><span class="px-2 py-0.5 rounded text-[10px] font-semibold bg-black/5">${escapeHtml(item.language || '')}</span></td>
            <td class="py-2.5 px-3 font-mono text-neu-danger truncate max-w-sm" title="${escapeHtml(item.raw_module_path)}">${escapeHtml(item.raw_module_path)}</td>
            <td class="py-2.5 px-3 font-mono text-neu-muted uppercase text-[10px]">${escapeHtml(item.edge_type)}</td>
        `;
        tbody.appendChild(tr);
    });
}

function renderExternalTable(libs) {
    const tbody = document.getElementById('external-table-body');
    if (!tbody) return;
    tbody.innerHTML = '';

    if (libs.length === 0) {
        tbody.innerHTML = '<tr><td colspan="2" class="py-4 text-center text-neu-muted italic">No external libraries identified.</td></tr>';
        return;
    }

    libs.forEach(lib => {
        const tr = document.createElement('tr');
        tr.className = 'hover:bg-black/5 transition-colors';
        tr.innerHTML = `
            <td class="py-2.5 px-3 font-medium text-neu-fg font-mono">${escapeHtml(lib.name)}</td>
            <td class="py-2.5 px-3 text-neu-muted">${lib.file_count} files</td>
        `;
        tbody.appendChild(tr);
    });
}

function exportGraphPng() {
    if (!cy) return;
    const png64 = cy.png({
        bg: '#E0E5EC',
        full: true,
        scale: 2,
    });
    const a = document.createElement('a');
    a.href = png64;
    a.download = `codelens-dependency-graph-project-${currentProjectId}.png`;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
}

function showLoader(visible) {
    const loader = document.getElementById('cy-loader');
    if (loader) loader.classList.toggle('hidden', !visible);
    if (loaderTimeout) {
        clearTimeout(loaderTimeout);
        loaderTimeout = null;
    }
    if (visible) {
        loaderTimeout = setTimeout(() => {
            if (loader) loader.classList.add('hidden');
            loaderTimeout = null;
        }, 8000);
    }
}

function showEmptyCanvas(title, desc, showRetry = false) {
    const empty = document.getElementById('cy-empty');
    if (empty) {
        empty.classList.remove('hidden');
        const t = document.getElementById('cy-empty-title');
        const d = document.getElementById('cy-empty-desc');
        const r = document.getElementById('btn-retry-graph');
        if (t) t.textContent = title;
        if (d) d.textContent = desc;
        if (r) r.classList.toggle('hidden', !showRetry);
    }
}

function hideEmptyCanvas() {
    document.getElementById('cy-empty')?.classList.add('hidden');
}

function escapeHtml(str) {
    if (!str) return '';
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}
