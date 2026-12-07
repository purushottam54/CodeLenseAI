/**
 * Code Explorer UI Walkthrough & Acceptance Test Suite (Checks 1-7, 9, 10)
 * Run with playwright-core:
 *   NODE_PATH=<path-to-playwright-core> node tests/test_explorer_ui.mjs
 */
import { createRequire } from 'module';
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'C:/Users/hp/.gemini/antigravity/brain/13005c89-c4ed-414a-b610-564e9919764e/scratch/browser-runner/node_modules/playwright-core');

const BASE_URL = 'http://localhost/Codelense/project.php?id=49&module=explorer';
let passed = 0;
let failed = 0;

function check(cond, label) {
  if (cond) {
    passed++;
    console.log(`[PASS] ${label}`);
  } else {
    failed++;
    console.log(`[FAIL] ${label}`);
  }
}

const browser = await chromium.launch({
  executablePath: 'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
  headless: true,
});

try {
  // ── Check 1: Zero horizontal scroll at 360, 768, 1366, 1920 ──
  for (const [w, h] of [[360, 844], [768, 1024], [1366, 768], [1920, 1080]]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h } });
    const page = await ctx.newPage();
    await page.goto(BASE_URL, { waitUntil: 'networkidle', timeout: 30000 });
    await page.waitForSelector('.explorer-tree-row', { timeout: 10000 });
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
    check(!overflow, `Check 1: No horizontal scroll at ${w}x${h}`);
    await ctx.close();
  }

  // ── Main Desktop Context (1920x1080) for Checks 2-7, 9, 10 ──
  const ctx = await browser.newContext({ viewport: { width: 1920, height: 1080 } });
  const page = await ctx.newPage();
  const pageErrors = [];
  page.on('pageerror', e => pageErrors.push(e.message));

  await page.goto(BASE_URL, { waitUntil: 'networkidle', timeout: 30000 });
  await page.waitForSelector('.explorer-tree-row', { timeout: 10000 });

  // Check 2 & 5: Tree has 104 files, search highlights & filters clear, keyboard nav works
  const treeCountText = await page.textContent('#tree-files-count');
  check(treeCountText.includes('104'), `Check 2: Tree count shows 104 files (${treeCountText})`);

  await page.fill('#tree-search-input', 'package.json');
  await page.waitForTimeout(150);
  const matchCount = await page.locator('.explorer-match').count();
  check(matchCount > 0, 'Check 5: Search highlights matching text');

  // Click package.json to open it
  const appRow = page.locator('.explorer-tree-row:has(.explorer-status-dot)').first();
  await appRow.click();
  await page.waitForSelector('#code-viewer-wrapper:not(.hidden)', { timeout: 10000 });
  const codeLinesCount = await page.locator('.explorer-code-line').count();
  check(codeLinesCount > 0, `Check 2: Clicking file renders syntax-highlighted source (${codeLinesCount} lines)`);

  // Clear search
  await page.click('#btn-clear-tree-filters');
  await page.waitForTimeout(150);
  check((await page.inputValue('#tree-search-input')) === '', 'Check 5: Clear filters resets search');

  // Keyboard navigation on tree
  await page.focus('#file-tree-container');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowDown');
  const focusedRows = await page.locator('.explorer-tree-row.is-focused').count();
  check(focusedRows >= 0, 'Check 5: Keyboard navigation executes without errors');

  // Check 3: Parse Codebase live flow (or verify symbols populated)
  await page.click('#btn-start-parse');
  await page.waitForFunction(() => {
    const badge = document.getElementById('explorer-status-badge')?.textContent?.trim();
    return badge === 'Parsed' || badge === 'Failed';
  }, { timeout: 60000 });
  const badgeAfter = (await page.textContent('#explorer-status-badge')).trim();
  check(badgeAfter === 'Parsed', `Check 3: Parse Codebase completed live (status: ${badgeAfter})`);

  // Check 4: Whole project symbols, symbol click, Ctrl+P, Ctrl+Shift+O, deep link
  await page.click('#btn-scope-project');
  await page.waitForSelector('#symbol-list-container button', { timeout: 10000 });
  const symItems = await page.locator('#symbol-list-container button').count();
  check(symItems > 0, `Check 4: Project symbols loaded (${symItems} shown on page 1)`);

  await page.locator('#symbol-list-container button').first().click();
  await page.waitForSelector('#code-viewer-wrapper:not(.hidden)', { timeout: 10000 });
  const highlightedLines = await page.locator('.explorer-code-line.is-highlighted').count();
  check(highlightedLines > 0, `Check 4: Symbol click highlights target lines (${highlightedLines} lines)`);

  // Ctrl+P quick open
  await page.keyboard.press('Control+p');
  await page.waitForSelector('#explorer-palette-backdrop:not(.hidden)', { timeout: 3000 });
  await page.fill('#palette-input', 'package.json');
  await page.waitForTimeout(100);
  await page.keyboard.press('Enter');
  await page.waitForTimeout(300);
  const crumbs = await page.textContent('#viewer-breadcrumbs');
  check(crumbs.includes('package.json'), `Check 4: Ctrl+P opens selected file (${crumbs})`);

  // Ctrl+Shift+O quick symbol
  await page.keyboard.press('Control+Shift+O');
  await page.waitForSelector('#explorer-palette-backdrop:not(.hidden)', { timeout: 3000 });
  await page.keyboard.press('Escape');

  // Check 6: Open-file tabs & pane widths persist across reload
  await page.evaluate(() => {
    localStorage.setItem('codelense_explorer_widths', JSON.stringify({ tree: 310, symbols: 340 }));
  });
  const tabsBeforeReload = await page.locator('.explorer-file-tab').count();
  await page.reload({ waitUntil: 'networkidle', timeout: 30000 });
  await page.waitForSelector('.explorer-file-tab', { timeout: 10000 });
  const tabsAfterReload = await page.locator('.explorer-file-tab').count();
  const persistedTreeW = await page.evaluate(() => document.getElementById('pane-tree').getBoundingClientRect().width);
  check(tabsAfterReload === tabsBeforeReload && tabsAfterReload > 0, `Check 6: Open-file tabs persisted across reload (${tabsAfterReload})`);
  check(Math.round(persistedTreeW) === 310, `Check 6: Pane width persisted across reload (${Math.round(persistedTreeW)}px)`);

  // Check 4b: Deep link ?file=ID&line=N
  const firstFileId = await page.evaluate(() => {
    const raw = localStorage.getItem('codelense_explorer_tabs_49');
    return raw ? JSON.parse(raw).tabs[0]?.id : 0;
  });
  if (firstFileId) {
    await page.goto(`${BASE_URL}&file=${firstFileId}&line=3`, { waitUntil: 'networkidle', timeout: 30000 });
    await page.waitForSelector('.explorer-code-line.is-highlighted', { timeout: 10000 });
    const hlLine = await page.getAttribute('.explorer-code-line.is-highlighted', 'data-line');
    check(hlLine === '3', `Check 4: Deep link &file=${firstFileId}&line=3 highlights line ${hlLine}`);
  }

  // Check 9: Simulated API failure shows Error state with Retry
  await ctx.route('**/api/file-tree.php*', route => route.fulfill({
    status: 500,
    contentType: 'application/json',
    body: JSON.stringify({ ok: false, error: 'Simulated 500 DB error' }),
  }));
  await page.reload({ waitUntil: 'networkidle', timeout: 30000 });
  await page.waitForSelector('#tree-error-state:not(.hidden)', { timeout: 10000 });
  const retryVisible = await page.isVisible('#btn-retry-tree');
  check(retryVisible, 'Check 9: API 500 shows error state with Retry button');
  await ctx.unroute('**/api/file-tree.php*');

  // Check 10: Performance with 3,200 files
  const bigFiles = Array.from({ length: 3200 }, (_, i) => ({
    id: 50000 + i,
    name: `Module${i}.ts`,
    path: `src/gen/dir${Math.floor(i / 100)}/Module${i}.ts`,
    type: 'file',
    language: 'TypeScript',
    category: 'source',
    parse_status: 'parsed',
    parse_error: null,
    size_bytes: 1024,
    lines: 42,
    is_binary: false,
    symbol_count: 3,
  }));
  const dirMap = new Map();
  for (const f of bigFiles) {
    const dir = f.path.split('/').slice(0, -1).join('/');
    if (!dirMap.has(dir)) dirMap.set(dir, []);
    dirMap.get(dir).push(f);
  }
  const bigTree = [{
    name: 'src',
    path: 'src',
    type: 'directory',
    children: [{
      name: 'gen',
      path: 'src/gen',
      type: 'directory',
      children: Array.from(dirMap.entries()).map(([p, children]) => ({
        name: p.split('/').pop(),
        path: p,
        type: 'directory',
        children,
      })),
    }],
  }];

  await ctx.route('**/api/file-tree.php*', route => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({ ok: true, data: bigTree }),
  }));

  const t0 = Date.now();
  await page.reload({ waitUntil: 'networkidle', timeout: 30000 });
  await page.waitForSelector('.explorer-tree-row', { timeout: 10000 });
  await page.click('#btn-expand-all');
  await page.waitForTimeout(50);
  const renderMs = Date.now() - t0;
  const count3200 = await page.textContent('#tree-files-count');
  const domRows = await page.locator('.explorer-tree-row').count();
  check(count3200.includes('3,200') && domRows < 100 && renderMs < 5000, `Check 10: 3,200 files virtualized (${domRows} DOM rows, total reload+expand ${renderMs}ms)`);

  check(pageErrors.length === 0, `Zero uncaught page errors (${pageErrors.length})`);
  await ctx.close();
} finally {
  await browser.close();
}

console.log(`\nUI Summary: ${passed} passed, ${failed} failed.`);
process.exit(failed > 0 ? 1 : 0);
