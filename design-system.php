<?php
/**
 * Design System Showcase
 * Visual verification page demonstrating every Neumorphic component in all states:
 * default, hover, active, focus, disabled.
 */
require_once __DIR__ . '/includes/bootstrap.php';

$pageTitle = 'Design System & Component Showcase';
?>
<?php include INCLUDES_PATH . '/layout/head.php'; ?>

<div class="app-layout">
  <?php include INCLUDES_PATH . '/layout/sidebar.php'; ?>

  <div class="app-main">
    <?php include INCLUDES_PATH . '/layout/header.php'; ?>

    <main class="app-content" id="main-content">
      <?php component('page-header', [
        'title' => 'Design System Showcase',
        'breadcrumbs' => [
          ['label' => 'Home', 'url' => url('/')],
          ['label' => 'System'],
          ['label' => 'Design System'],
        ],
        'actions' => '<button class="neu-btn neu-btn--primary" onclick="window.CodeLens?.showToast(\'Interactive Toast Triggered!\', \'success\')">Test Toast</button>',
      ]); ?>

      <p class="text-neu-muted max-w-3xl mb-8 -mt-4 text-sm leading-relaxed">
        Soft UI / Neumorphism tokens, extruded (raised) and inset (pressed) elevations, 44px+ touch targets,
        pure CSS variable design system without harsh solid borders. All states visually verified below.
      </p>

      <div class="space-y-12">
        <!-- 1. Color Tokens & Elevation Shadows -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">1. Surface Elevations & Shadows</h2>
          <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-6">
            <div class="neu-card neu-extruded text-center p-4">
              <span class="text-xs font-semibold block text-neu-fg">Extruded</span>
              <span class="text-[10px] text-neu-muted">Standard Raised</span>
            </div>
            <div class="neu-card neu-extruded-hover text-center p-4">
              <span class="text-xs font-semibold block text-neu-fg">Extruded Hover</span>
              <span class="text-[10px] text-neu-muted">Elevated Lift</span>
            </div>
            <div class="neu-card neu-extruded-sm text-center p-4">
              <span class="text-xs font-semibold block text-neu-fg">Extruded SM</span>
              <span class="text-[10px] text-neu-muted">Small Lift</span>
            </div>
            <div class="neu-card neu-inset text-center p-4">
              <span class="text-xs font-semibold block text-neu-fg">Inset</span>
              <span class="text-[10px] text-neu-muted">Standard Inset</span>
            </div>
            <div class="neu-card neu-inset-deep text-center p-4">
              <span class="text-xs font-semibold block text-neu-fg">Inset Deep</span>
              <span class="text-[10px] text-neu-muted">Deep Well</span>
            </div>
            <div class="neu-card neu-inset-sm text-center p-4">
              <span class="text-xs font-semibold block text-neu-fg">Inset SM</span>
              <span class="text-[10px] text-neu-muted">Subtle Pressed</span>
            </div>
          </div>
        </section>

        <!-- 2. Buttons -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">2. Buttons (Primary, Secondary, Icon, Disabled)</h2>
          <div class="neu-card space-y-6">
            <div>
              <h3 class="text-xs font-bold uppercase tracking-wider text-neu-muted mb-3">Primary Buttons</h3>
              <div class="flex flex-wrap items-center gap-4">
                <?php component('button', ['label' => 'Primary Default', 'variant' => 'primary']); ?>
                <?php component('button', ['label' => 'Primary with Icon', 'variant' => 'primary', 'icon' => '⚡']); ?>
                <?php component('button', ['label' => 'Primary Disabled', 'variant' => 'primary', 'disabled' => true]); ?>
              </div>
            </div>

            <div>
              <h3 class="text-xs font-bold uppercase tracking-wider text-neu-muted mb-3">Secondary Buttons</h3>
              <div class="flex flex-wrap items-center gap-4">
                <?php component('button', ['label' => 'Secondary Default', 'variant' => 'secondary']); ?>
                <?php component('button', ['label' => 'Secondary with Icon', 'variant' => 'secondary', 'icon' => '🔍']); ?>
                <?php component('button', ['label' => 'Secondary Disabled', 'variant' => 'secondary', 'disabled' => true]); ?>
              </div>
            </div>

            <div>
              <h3 class="text-xs font-bold uppercase tracking-wider text-neu-muted mb-3">Icon Buttons</h3>
              <div class="flex flex-wrap items-center gap-4">
                <?php component('button', ['variant' => 'icon', 'icon' => '⚙️', 'ariaLabel' => 'Settings']); ?>
                <?php component('button', ['variant' => 'icon', 'icon' => '🔔', 'ariaLabel' => 'Notifications']); ?>
                <?php component('button', ['variant' => 'icon', 'icon' => '🗑️', 'ariaLabel' => 'Delete', 'disabled' => true]); ?>
              </div>
            </div>
          </div>
        </section>

        <!-- 3. Icon Wells & Cards -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">3. Icon Wells (Inset Molded)</h2>
          <div class="neu-card flex flex-wrap items-center gap-8">
            <div class="text-center">
              <?php component('icon-well', ['icon' => '⚡', 'size' => 'sm']); ?>
              <span class="block text-xs text-neu-muted mt-2">Small (44px)</span>
            </div>
            <div class="text-center">
              <?php component('icon-well', ['icon' => '🧠', 'size' => 'md']); ?>
              <span class="block text-xs text-neu-muted mt-2">Medium (64px)</span>
            </div>
            <div class="text-center">
              <?php component('icon-well', ['icon' => '🚀', 'size' => 'lg']); ?>
              <span class="block text-xs text-neu-muted mt-2">Large (80px)</span>
            </div>
          </div>
        </section>

        <!-- 4. Form Controls (Input, Textarea, Select, Toggle) -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">4. Form Controls (Inputs, Select, Textarea, Toggle)</h2>
          <div class="neu-card space-y-6">
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
              <div>
                <?php component('input', [
                  'name'        => 'demo_input_default',
                  'label'       => 'Default Input',
                  'placeholder' => 'Enter text here...',
                ]); ?>
              </div>
              <div>
                <?php component('input', [
                  'name'        => 'demo_input_filled',
                  'label'       => 'Filled Input',
                  'value'       => 'Pre-filled value',
                ]); ?>
              </div>
              <div>
                <?php component('input', [
                  'name'        => 'demo_input_disabled',
                  'label'       => 'Disabled Input',
                  'value'       => 'Read-only / disabled',
                  'disabled'    => true,
                ]); ?>
              </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
              <div>
                <?php component('select', [
                  'name'    => 'demo_select',
                  'label'   => 'Dropdown Select',
                  'options' => ['opt1' => 'Option Alpha', 'opt2' => 'Option Beta', 'opt3' => 'Option Gamma'],
                  'selected'=> 'opt1',
                ]); ?>
              </div>
              <div>
                <?php component('select', [
                  'name'     => 'demo_select_disabled',
                  'label'    => 'Disabled Select',
                  'options'  => ['opt1' => 'Locked Value'],
                  'disabled' => true,
                ]); ?>
              </div>
            </div>

            <div>
              <?php component('textarea', [
                'name'        => 'demo_textarea',
                'label'       => 'Textarea Component',
                'placeholder' => 'Write multiline notes, prompts, or configuration...',
                'rows'        => 3,
              ]); ?>
            </div>

            <div>
              <h3 class="text-xs font-bold uppercase tracking-wider text-neu-muted mb-3">Toggles / Switches</h3>
              <div class="flex flex-wrap items-center gap-6">
                <div class="flex items-center gap-3">
                  <?php component('toggle', ['name' => 't1', 'checked' => true, 'label' => 'Active Toggle']); ?>
                  <span class="text-sm font-semibold text-neu-fg">Enabled</span>
                </div>
                <div class="flex items-center gap-3">
                  <?php component('toggle', ['name' => 't2', 'checked' => false, 'label' => 'Inactive Toggle']); ?>
                  <span class="text-sm font-semibold text-neu-fg">Disabled</span>
                </div>
                <div class="flex items-center gap-3">
                  <?php component('toggle', ['name' => 't3', 'checked' => true, 'disabled' => true, 'label' => 'Locked Toggle']); ?>
                  <span class="text-sm text-neu-muted">Locked/Disabled</span>
                </div>
              </div>
            </div>
          </div>
        </section>

        <!-- 5. Badges & Status Pills -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">5. Badges & Status Pills</h2>
          <div class="neu-card flex flex-wrap items-center gap-3">
            <?php component('badge', ['label' => 'Default Badge', 'variant' => 'default']); ?>
            <?php component('badge', ['label' => 'Accent Pill', 'variant' => 'accent']); ?>
            <?php component('badge', ['label' => 'Success / Ready', 'variant' => 'success']); ?>
            <?php component('badge', ['label' => 'Warning State', 'variant' => 'warning']); ?>
            <?php component('badge', ['label' => 'Danger / Failed', 'variant' => 'danger']); ?>
          </div>
        </section>

        <!-- 6. Stat Tiles & Progress Bars -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">6. Stat Tiles & Progress Bars</h2>
          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 mb-6">
            <?php component('stat-tile', ['value' => '1,420', 'label' => 'Lines of Code', 'icon' => '📜']); ?>
            <?php component('stat-tile', ['value' => '94%',   'label' => 'Test Coverage', 'icon' => '🧪']); ?>
            <?php component('stat-tile', ['value' => '12ms',  'label' => 'P99 Latency',   'icon' => '⚡']); ?>
            <?php component('stat-tile', ['value' => '0',     'label' => 'Critical Bugs', 'icon' => '🛡️']); ?>
          </div>

          <div class="neu-card space-y-4">
            <div class="flex justify-between text-xs font-semibold text-neu-fg">
              <span>Codebase Parsing Progress</span>
              <span>75%</span>
            </div>
            <?php component('progress-bar', ['value' => 75, 'label' => 'Parsing progress']); ?>
          </div>
        </section>

        <!-- 7. File Dropzone -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">7. File Dropzone (UI Shell)</h2>
          <div class="neu-card">
            <?php component('file-dropzone', [
              'id'    => 'demo-dropzone',
              'label' => 'Drag and drop repository archive (.zip, .tar.gz)',
              'hint'  => 'Supports archives up to 100MB (UI Shell representation)',
            ]); ?>
          </div>
        </section>

        <!-- 8. Tabs -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">8. Tabs Navigation</h2>
          <div class="neu-card">
            <?php component('tabs', [
              'id'      => 'demo-tabs',
              'baseUrl' => url('design-system.php'),
              'active'  => 'tab-one',
              'tabs'    => [
                ['slug' => 'tab-one',   'label' => 'Overview Tab', 'icon' => '📌'],
                ['slug' => 'tab-two',   'label' => 'Details Tab',  'icon' => '📄'],
                ['slug' => 'tab-three', 'label' => 'Metrics Tab',  'icon' => '📊'],
              ],
            ]); ?>
          </div>
        </section>

        <!-- 9. Skeletons / Loaders -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">9. Loaders & Shimmer Skeletons</h2>
          <div class="neu-card space-y-4">
            <div class="flex items-center gap-4">
              <?php component('loader', ['variant' => 'circle', 'width' => '54px', 'height' => '54px']); ?>
              <div class="space-y-2 flex-1">
                <?php component('loader', ['width' => '40%', 'height' => '18px']); ?>
                <?php component('loader', ['width' => '70%', 'height' => '14px']); ?>
              </div>
            </div>
            <?php component('loader', ['width' => '100%', 'height' => '60px']); ?>
          </div>
        </section>

        <!-- 10. Table Component -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">10. Data Table</h2>
          <?php component('table', [
            'columns' => ['Module', 'Status', 'Language', 'Health Score'],
            'rows'    => [
              ['Architecture', '<span class="neu-badge neu-badge--success">Ready</span>', 'PHP / JS', '98 / 100'],
              ['Dependency Graph', '<span class="neu-badge neu-badge--accent">Analyzing</span>', 'TypeScript', '85 / 100'],
              ['Security Scanner', '<span class="neu-badge neu-badge--warning">Pending</span>', 'Python', '72 / 100'],
            ],
          ]); ?>
        </section>

        <!-- 11. Code Block Component -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">11. Highlighted Code Block</h2>
          <?php component('code-block', [
            'language' => 'json',
            'code'     => json_encode([
              'service' => 'CodeLens AI',
              'engine'  => 'Python 3 AST Parser',
              'status'  => 'ready',
              'modules' => 15,
            ], JSON_PRETTY_PRINT),
          ]); ?>
        </section>

        <!-- 12. Modals & Interactive Triggers -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">12. Modal Dialog</h2>
          <div class="neu-card flex items-center gap-4">
            <?php component('button', [
              'label'   => 'Open Verification Modal',
              'variant' => 'primary',
              'attrs'   => ['data-modal-open' => 'demo-verification-modal'],
            ]); ?>
          </div>

          <?php
          component('modal', [
            'id'      => 'demo-verification-modal',
            'title'   => 'Neumorphic Modal Dialog',
            'content' => '<p class="text-sm text-neu-muted leading-relaxed">This modal uses backdrop blur and an elevated neumorphic container. Press Escape or click Close to dismiss.</p>',
            'footer'  => '<button class="neu-btn neu-btn--secondary" data-modal-close>Dismiss</button><button class="neu-btn neu-btn--primary" data-modal-close>Confirm Action</button>',
          ]);
          ?>
        </section>

        <!-- 13. Toast Notification Triggers -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">13. Toast Notifications</h2>
          <div class="neu-card flex flex-wrap gap-4">
            <button class="neu-btn neu-btn--secondary" onclick="window.CodeLens?.showToast('Information notice: system healthy', 'info')">Info Toast</button>
            <button class="neu-btn neu-btn--primary" onclick="window.CodeLens?.showToast('Success: Project indexed successfully!', 'success')">Success Toast</button>
            <button class="neu-btn neu-btn--secondary" onclick="window.CodeLens?.showToast('Warning: High circular coupling found', 'warning')">Warning Toast</button>
            <button class="neu-btn neu-btn--secondary" onclick="window.CodeLens?.showToast('Error: Failed to parse AST tokens', 'error')">Error Toast</button>
          </div>
        </section>

        <!-- 14. Empty State -->
        <section>
          <h2 class="text-xl font-display font-bold mb-4 text-neu-fg">14. Empty State Component</h2>
          <div class="neu-card">
            <?php component('empty-state', [
              'icon'        => '📦',
              'title'       => 'Empty State Demonstration',
              'description' => 'Used across module stubs and project screens when analysis or content has not yet been populated.',
              'action'      => '<button class="neu-btn neu-btn--primary">Action Trigger</button>',
            ]); ?>
          </div>
        </section>
      </div>

<?php include INCLUDES_PATH . '/layout/footer.php'; ?>
<?php include INCLUDES_PATH . '/layout/scripts.php'; ?>
