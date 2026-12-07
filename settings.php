<?php
/**
 * Settings Page
 * Configuration for Gemini API key, Python analysis engine, and user preferences.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pageTitle = 'Settings & Configuration';
?>
<?php include INCLUDES_PATH . '/layout/head.php'; ?>

<div class="app-layout">
  <?php include INCLUDES_PATH . '/layout/sidebar.php'; ?>

  <div class="app-main">
    <?php include INCLUDES_PATH . '/layout/header.php'; ?>

    <main class="app-content" id="main-content">
      <?php component('page-header', [
        'title' => 'Settings',
        'breadcrumbs' => [
          ['label' => 'Home', 'url' => url('/')],
          ['label' => 'Settings'],
        ],
      ]); ?>

      <div class="max-w-4xl space-y-8">
        <!-- AI Provider Settings -->
        <div class="neu-card">
          <div class="flex items-center gap-3 mb-6">
            <?php component('icon-well', ['icon' => '🤖', 'size' => 'md']); ?>
            <div>
              <h2 class="text-xl font-display font-bold text-neu-fg">Gemini AI Configuration</h2>
              <p class="text-sm text-neu-muted">Manage your Google Gemini API credentials and model preferences.</p>
            </div>
          </div>

          <form onsubmit="event.preventDefault(); window.CodeLens?.showToast('Settings saved successfully (Placeholder)', 'success');" class="space-y-5">
            <?= csrf_field() ?>

            <div>
              <?php component('input', [
                'name'        => 'gemini_api_key',
                'label'       => 'Gemini API Key',
                'type'        => 'password',
                'placeholder' => 'AIzaSy...',
                'value'       => (defined('GEMINI_API_KEY') && GEMINI_API_KEY !== '') ? '••••••••••••••••••••' : '',
              ]); ?>
              <p class="text-xs text-neu-muted mt-2">
                Stored in <code class="px-1.5 py-0.5 rounded bg-black/5 font-mono text-[11px]">config/secrets.php</code> (never tracked by git).
              </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <?php component('select', [
                  'name'     => 'gemini_model',
                  'label'    => 'Default AI Model',
                  'options'  => [
                    'gemini-2.0-flash' => 'Gemini 2.0 Flash (Recommended - Fastest)',
                    'gemini-1.5-pro'   => 'Gemini 1.5 Pro (Deep reasoning)',
                    'gemini-1.5-flash' => 'Gemini 1.5 Flash (Lightweight)',
                  ],
                  'selected' => 'gemini-2.0-flash',
                ]); ?>
              </div>
              <div>
                <?php component('input', [
                  'name'        => 'gemini_endpoint',
                  'label'       => 'Custom Endpoint / Proxy (Optional)',
                  'placeholder' => 'https://generativelanguage.googleapis.com',
                  'value'       => 'https://generativelanguage.googleapis.com/v1beta',
                ]); ?>
              </div>
            </div>

            <div class="pt-2 flex items-center gap-3">
              <?php component('button', [
                'label'   => 'Save API Settings',
                'type'    => 'submit',
                'variant' => 'primary',
              ]); ?>
              <?php component('button', [
                'label'   => 'Test Connection',
                'type'    => 'button',
                'variant' => 'secondary',
                'attrs'   => ['onclick' => "window.CodeLens?.showToast('Testing Gemini API handshake... (Stub)', 'info');"],
              ]); ?>
            </div>
          </form>
        </div>

        <!-- Engine Settings -->
        <div class="neu-card">
          <div class="flex items-center gap-3 mb-6">
            <?php component('icon-well', ['icon' => '⚙️', 'size' => 'md']); ?>
            <div>
              <h2 class="text-xl font-display font-bold text-neu-fg">Python Analysis Engine</h2>
              <p class="text-sm text-neu-muted">Execution binary and CLI bridge paths for static analysis.</p>
            </div>
          </div>

          <div class="space-y-4">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <?php component('input', [
                  'name'        => 'python_bin',
                  'label'       => 'Python Binary Path',
                  'placeholder' => 'python or C:\\Python311\\python.exe',
                  'value'       => PYTHON_BIN,
                ]); ?>
              </div>
              <div>
                <?php component('input', [
                  'name'        => 'job_timeout',
                  'label'       => 'Analysis Timeout (seconds)',
                  'placeholder' => '300',
                  'value'       => '300',
                ]); ?>
              </div>
            </div>

            <div>
              <label class="block font-display text-sm font-semibold mb-2 text-neu-fg">Engine Status</label>
              <div class="flex items-center gap-3">
                <?php component('badge', ['label' => 'Engine Stub Ready', 'variant' => 'accent']); ?>
                <span class="text-xs text-neu-muted font-mono"><?= e(ENGINE_ENTRY) ?></span>
              </div>
            </div>
          </div>
        </div>

        <!-- Preferences & Diagnostics -->
        <div class="neu-card">
          <div class="flex items-center gap-3 mb-6">
            <?php component('icon-well', ['icon' => '🎛️', 'size' => 'md']); ?>
            <div>
              <h2 class="text-xl font-display font-bold text-neu-fg">System Preferences</h2>
              <p class="text-sm text-neu-muted">Interface behavior and background task notifications.</p>
            </div>
          </div>

          <div class="space-y-4">
            <div class="flex items-center justify-between py-2 border-b border-black/5">
              <div>
                <span class="font-display font-semibold text-sm text-neu-fg block">Automatic Static Analysis</span>
                <span class="text-xs text-neu-muted">Trigger AST extraction immediately upon upload.</span>
              </div>
              <?php component('toggle', ['name' => 'auto_analyze', 'checked' => true, 'label' => 'Auto Analyze']); ?>
            </div>

            <div class="flex items-center justify-between py-2 border-b border-black/5">
              <div>
                <span class="font-display font-semibold text-sm text-neu-fg block">Debug Logging</span>
                <span class="text-xs text-neu-muted">Log analysis stdout/stderr into storage/logs/.</span>
              </div>
              <?php component('toggle', ['name' => 'debug_log', 'checked' => APP_DEBUG, 'label' => 'Debug Logging']); ?>
            </div>

            <div class="flex items-center justify-between py-2">
              <div>
                <span class="font-display font-semibold text-sm text-neu-fg block">Smooth UI Transitions</span>
                <span class="text-xs text-neu-muted">Enable neumorphic micro-animations and elevations.</span>
              </div>
              <?php component('toggle', ['name' => 'ui_motion', 'checked' => true, 'label' => 'UI Motion']); ?>
            </div>
          </div>
        </div>
      </div>

<?php include INCLUDES_PATH . '/layout/footer.php'; ?>
<?php include INCLUDES_PATH . '/layout/scripts.php'; ?>
