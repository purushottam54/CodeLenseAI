<<<<<<< HEAD
# CodeLens AI — Codebase Understanding Platform

> **AI-Powered Codebase Understanding Platform**  
> Pure Soft UI (Neumorphism) App Shell, Design System, and Empty Module Templates.

---

## 🛠️ Technology Stack
- **Web Server:** XAMPP (Apache + PHP 8.0+ + MySQL / MariaDB)
- **Frontend:** HTML5, Tailwind CSS via CDN, Vanilla JavaScript (ES modules, zero build step)
- **Design System:** Neumorphism (Soft UI) tokens, custom extruded & inset shadows, cool grey `#E0E5EC` palette
- **CDNs (Loaded dynamically per module):** Chart.js, Cytoscape.js, Mermaid.js, Highlight.js
- **Database:** MySQL 8 with PDO singleton (utf8mb4, strict exceptions)
- **Analysis Engine:** Python 3 (`engine/` CLI stub for AST parsing, radon, tree-sitter, networkx)
- **AI Integration:** Google Gemini API (`gemini-2.0-flash` stub in `config/secrets.php`)

---

## 🚀 XAMPP Setup Instructions

### 1. Place Project in XAMPP `htdocs`
The project is located in:
```
d:/xampp/htdocs/Codelense/
```
Or your XAMPP installation directory under `htdocs/codelens-ai/`.

### 2. Configure Virtual Host or Base URL
In `config/app.php`, adjust `BASE_URL` if needed:
```php
define('BASE_URL', '/Codelense');
```
*(If you run directly via virtual host `http://localhost`, set `BASE_URL` to `'/'` or `''`)*.

### 3. Start Apache & MySQL in XAMPP
Open **XAMPP Control Panel** and click **Start** next to:
- **Apache**
- **MySQL**

### 4. Import Database Schema & Migrations
You can import the database using either the MySQL CLI or phpMyAdmin:

#### Option A: MySQL Command Line
Run these commands from your terminal:
```bash
# Import base schema
d:\xampp\mysql\bin\mysql.exe -u root < d:\xampp\htdocs\Codelense\database\schema.sql

# Run Module 1 Migration (adds file_count, storage_path, extensions, is_binary)
d:\xampp\mysql\bin\mysql.exe -u root < d:\xampp\htdocs\Codelense\database\migrations\001_module1.sql

# Run Module 2 Migration (adds category to project_files, language_count to projects, project_languages, project_frameworks)
d:\xampp\mysql\bin\mysql.exe -u root < d:\xampp\htdocs\Codelense\database\migrations\002_module2.sql

# Run Module 3 Migration (adds parse_status to projects & project_files, code_symbols, code_imports, code_calls)
d:\xampp\mysql\bin\mysql.exe -u root < d:\xampp\htdocs\Codelense\database\migrations\003_module3.sql

# Run Module 4 Migration (adds graph_status to projects, dependency_edges, symbol_edges, graph_metrics, graph_cycles)
d:\xampp\mysql\bin\mysql.exe -u root < d:\xampp\htdocs\Codelense\database\migrations\004_module4.sql
```

#### Option B: phpMyAdmin
1. Open your browser and navigate to: `http://localhost/phpmyadmin/`
2. Click **Import** in the top navigation bar.
3. Import `database/schema.sql` (or migrations `001_module1.sql`, `002_module2.sql`, `003_module3.sql`, `004_module4.sql` in order).
4. Click **Go**. All tables (`projects`, `project_files`, `project_languages`, `project_frameworks`, `code_symbols`, `code_imports`, `code_calls`, `dependency_edges`, `symbol_edges`, `graph_metrics`, `graph_cycles`, `analysis_jobs`, `settings`) are created with `utf8mb4` encoding and cascade foreign keys.

### 5. Python 3 Analysis Engine & Tree-sitter AST Grammars (Module 3)
The analysis engine executes Python scripts from PHP via the reusable `EngineRunner` service and parses Python, JavaScript, TypeScript, and PHP code into ASTs using tree-sitter.
1. **Install Python 3.10+:** Ensure Python 3.10 or newer is installed. On Windows, make sure **"Add Python to PATH"** is ticked during installation. Verify in terminal:
   ```cmd
   python --version
   ```
2. **Install Engine Dependencies & Grammars:**
   ```cmd
   pip install -r engine/requirements.txt
   ```
   Or install tree-sitter grammars directly:
   ```cmd
   pip install tree-sitter tree-sitter-python tree-sitter-javascript tree-sitter-typescript tree-sitter-php networkx radon
   ```
3. **Configure Python Binary Path (`PYTHON_BIN`):**
   In `config/app.php`, set `PYTHON_BIN`. Defaults to automatic detection (`python` or Windows `py` or full path like `C:\Python311\python.exe` or `d:\xampp\htdocs\Codelense\.venv\Scripts\python.exe`).
4. **Apache & XAMPP Service Permissions:**
   - Ensure `shell_exec` and `proc_open` are **not** listed in `disable_functions` in `xampp/php/php.ini`.
   - Ensure Apache's service user has permission to execute Python. If `proc_open` fails or cannot find Python, run XAMPP Control Panel as administrator or specify the absolute path to `python.exe` in `config/app.php`.
5. **Verify Engine & Grammar Health:**
   Navigate to:
   ```
   http://localhost/Codelense/api/engine-health.php
   ```
   This endpoint confirms Python version, checks `tree-sitter`, `networkx`, and `radon`, and validates that all 4 language grammars (`python`, `javascript`, `typescript`, `php`) are installed and functional.

### 6. Recommended XAMPP `php.ini` Settings
For smooth archive uploads up to 100 MB and long-running static analysis, update your `xampp/php/php.ini`:
```ini
upload_max_filesize = 100M
post_max_size = 105M
max_execution_time = 300
memory_limit = 512M
extension=zip
```
> **Note on Windows Zip Support:** Ensure `extension=zip` is enabled (uncommented) in `php.ini`.

### 6. Git for Windows Requirement
Module 1 cloning requires Git on your system PATH:
```cmd
git --version
```
If Git is not installed or not in PATH, download [Git for Windows](https://git-scm.com/download/win) and ensure the "Git from command line and 3rd-party software" option is checked during installation.

### 7. Configure Secrets (Gemini API & Custom DB Credentials)
Copy the example secrets file:
```bash
cp config/secrets.example.php config/secrets.php
```
Open `config/secrets.php` and fill in your Gemini API key:
```php
<?php
define('GEMINI_API_KEY', 'your-gemini-api-key-here');
```
*Note: `secrets.php` is strictly gitignored.*

### 8. Path Normalization Note
On Windows platforms, all storage files use `DIRECTORY_SEPARATOR`-safe operations and are automatically normalized to forward slashes (`/`) when saved to MySQL `project_files.path` and `projects.storage_path`.

### 6. Verify Installation
Open your browser and navigate to:
- **Landing Page:** `http://localhost/Codelense/`
- **Dashboard:** `http://localhost/Codelense/dashboard.php`
- **Project Shell:** `http://localhost/Codelense/project.php?id=1`
- **Design System Showcase:** `http://localhost/Codelense/design-system.php`
- **Settings:** `http://localhost/Codelense/settings.php`
- **API Health Check:** `http://localhost/Codelense/api/?action=health` (add `&db=1` to test MySQL)

---

## 📁 Project Architecture & File Structure

```
Codelense/
├── index.php                  (landing page with hero and feature grid)
├── dashboard.php              (overview, KPI stat tiles, recent projects empty-state)
├── projects.php               (project list table, new project modal shell)
├── project.php                (project workspace shell with 15 horizontal module tabs, ?id=)
├── settings.php               (Gemini API key, Python engine, and preference toggles)
├── design-system.php          (visual verification showcase of all components in all states)
├── pages/modules/             (15 module placeholders, loaded dynamically by project.php)
│   ├── overview.php           (project overview and health summary)
│   ├── upload.php             (ZIP archive and Git repository ingestion dropzone)
│   ├── explorer.php           (AST code explorer + Highlight.js)
│   ├── architecture.php       (architecture layers + Mermaid.js)
│   ├── dependency-graph.php   (interactive module network + Cytoscape.js)
│   ├── uml.php                (class and sequence diagrams + Mermaid.js)
│   ├── api-discovery.php      (endpoint catalog and HTTP routes)
│   ├── database.php           (database schema & ERD + Mermaid.js)
│   ├── ask-ai.php             (conversational Gemini codebase assistant)
│   ├── tech-debt.php          (code smells and debt hours calculation)
│   ├── performance.php        (Big-O complexity & bottlenecks + Chart.js)
│   ├── security.php           (OWASP Top 10 vulnerabilities & secret detection)
│   ├── quality-score.php      (multi-metric code quality index + Chart.js)
│   ├── refactoring.php        (targeted AI refactoring recommendations)
│   └── timeline.php           (Git commit velocity and churn timeline)
├── api/
│   ├── index.php              (micro router, JSON responses only)
│   └── health.php             (returns {status: "ok", php: "..."})
├── config/
│   ├── app.php                (APP_NAME, BASE_URL, directory constants, env flags)
│   ├── database.php           (PDO connection singleton, utf8mb4, exceptions enabled)
│   └── secrets.example.php    (GEMINI_API_KEY placeholder; real secrets.php is gitignored)
├── includes/
│   ├── bootstrap.php          (session start, error handler, auto-includes)
│   ├── functions.php          (e(), url(), asset(), json_response(), csrf_token(), flash(), component())
│   ├── layout/
│   │   ├── head.php           (Google fonts, Tailwind CDN token config, CSS links, meta tags)
│   │   ├── header.php         (sticky top header, global search bar, settings icon)
│   │   ├── sidebar.php        (responsive collapsible navigation sidebar)
│   │   ├── footer.php         (layout closer, copyright, toast container)
│   │   └── scripts.php        (loads core app.js and api.js)
│   └── components/            (reusable PHP partials with parameter arrays)
│       ├── button.php         (primary, secondary, icon, disabled states)
│       ├── card.php           (neumorphic extruded surface card)
│       ├── icon-well.php      (deep inset circle/box for icons)
│       ├── input.php          (inset form input with label and focus ring)
│       ├── textarea.php       (multiline inset input)
│       ├── select.php         (custom dropdown select with chevron)
│       ├── file-dropzone.php  (drag-and-drop file upload UI shell)
│       ├── tabs.php           (horizontal tab bar)
│       ├── badge.php          (status pill in default, accent, success, warning, danger)
│       ├── stat-tile.php      (metric KPI card with icon)
│       ├── progress-bar.php   (inset track with gradient bar)
│       ├── toggle.php         (neumorphic switch with smooth knob translation)
│       ├── modal.php          (accessible backdrop modal)
│       ├── toast.php          (floating toast alert)
│       ├── empty-state.php    (placeholder state with icon, title, description, and action)
│       ├── loader.php         (shimmer skeleton loader in line, circle, and card styles)
│       ├── table.php          (data table with hover states and empty row handler)
│       ├── code-block.php     (Highlight.js compatible pre/code block)
│       └── page-header.php    (breadcrumb, page title h1, and action button slots)
├── assets/
│   ├── css/
│   │   ├── neumorphism.css    (CSS custom properties, shadow utilities, animations)
│   │   └── app.css            (layout grid, responsive sidebar, mobile breakpoints)
│   ├── js/
│   │   ├── app.js             (mobile sidebar toggle, modals, toasts, tabs init)
│   │   ├── api.js             (fetch wrapper with automatic CSRF header injection)
│   │   └── modules/           (15 module JS stubs exporting init())
│   └── img/                   (static asset folder)
├── engine/
│   ├── main.py                (CLI entry: reads --job <job.json>, prints JSON)
│   ├── requirements.txt       (tree-sitter, networkx, radon)
│   └── modules/               (15 analysis engine python stubs)
├── storage/                   (.htaccess blocks direct HTTP access; uploads/, projects/, cache/, logs/)
├── database/
│   └── schema.sql             (MySQL schema with InnoDB, utf8mb4, foreign keys ON DELETE CASCADE)
├── composer.json
├── .gitignore
├── .htaccess                  (security headers, blocks direct access to config/ includes/ engine/)
└── README.md
```

---

## 🎨 Neumorphic Design System Philosophy

The design system implements a soft, tactile, monochromatic cool grey palette (`#E0E5EC`) where all UI elements appear molded from the same continuous material.

- **Light Direction:** Top-left illumination (`-x -y` white highlight, `+x +y` dark shadow).
- **Edges:** Shadows define contours — no solid, harsh borders are used.
- **Extruded (Raised):** Cards, primary/secondary buttons at rest, and stat tiles.
- **Inset (Pressed/Well):** Form inputs, icon wells, progress bar tracks, and active tabs.
- **Micro-Animations:** 300ms transitions for smooth tactile interaction and hover elevation.
- **Accessibility:** Touch targets exceed 44px, semantic HTML elements, visible focus rings, and `prefers-reduced-motion` compliance.

---

## 🔌 Module 5: API Discovery & Explorer

Module 5 automatically detects all HTTP REST API endpoints and frontend consumer callers across PHP, JavaScript/TypeScript, and Python frameworks.

### Key Capabilities
- **PHP File-based & Frameworks:** Plain PHP file endpoints (`api/`, `ajax/`, `controllers/` or returning JSON / superglobals with guard detection), Laravel (`routes/web.php`, `routes/api.php`, `Route::...`, `apiResource` CRUD expansion, FormRequests), Slim (`$app->get/post/map/group`).
- **JavaScript & TypeScript:** Express/Fastify (`app/router.get/post`, `app.use('/prefix', router)` mounting resolution, req parameter and destructuring extraction), NestJS (`@Controller`, `@Get`, `@Post`, `@Body`, `@Param`, `@Query`, `@UseGuards`).
- **Python:** Flask (`@app.route`, `@bp.route`, Blueprint `url_prefix`), FastAPI (`APIRouter`, Pydantic models, `Depends(auth)`), Django (`urls.py`, `path()`, `<int:pk>`, CBVs, DRF ViewSets).
- **Frontend Consumer Detection:** Identifies calls using `fetch()`, `axios`, `XMLHttpRequest`, and jQuery `$.ajax`/`$.get`/`$.post` in `.js`, `.ts`, `.tsx`, `.vue`, `.html`, and `.php` `<script>` blocks.
- **Segment-by-Segment URL Matcher:** Normalizes parameters (`:id`, `<int:id>` -> `{param}`), strips query strings and origins, resolves relative PHP file paths, and links consumers to endpoints.
- **API Explorer UI:** Interactive Neumorphic explorer with Chart.js method doughnut chart, live filtering, grouping (by resource or file), detail inspector, copyable client-side cURL commands, and uncalled endpoints view.
- **OpenAPI 3.0, CSV & Markdown Exports:** Valid OpenAPI 3.0.3 specification JSON generation, downloadable CSV sheets, and formatted Markdown tables.

### Testing Module 5
```bash
php tests/test_module5.php
```

---

## 🧪 Testing the PHP Skeleton
To verify all pages for PHP syntax errors, run:
```bash
php -l index.php
php -l dashboard.php
php -l projects.php
php -l project.php
php -l settings.php
php -l design-system.php
```
All endpoints and pages are self-contained and ready for modular implementation.
=======
# CodeLenseAI
>>>>>>> 2be4b861fcfe77eb623ca7dcb3165c5a2cf4fb75
