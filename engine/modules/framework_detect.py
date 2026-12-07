"""
CodeLens AI — Module 2: Framework, Library & Build Tool Detection
"""
import os
import json
import re
from typing import List, Dict, Any

try:
    from engine.common.fs import walk_source_files, read_head_text
except ModuleNotFoundError:
    from common.fs import walk_source_files, read_head_text

# Framework and Library Signatures for package.json
NPM_PACKAGES = {
    "react": {"name": "React", "type": "framework", "lang": "JavaScript"},
    "react-dom": {"name": "React DOM", "type": "library", "lang": "JavaScript"},
    "vue": {"name": "Vue.js", "type": "framework", "lang": "JavaScript"},
    "@angular/core": {"name": "Angular", "type": "framework", "lang": "TypeScript"},
    "next": {"name": "Next.js", "type": "framework", "lang": "JavaScript"},
    "nuxt": {"name": "Nuxt.js", "type": "framework", "lang": "JavaScript"},
    "svelte": {"name": "Svelte", "type": "framework", "lang": "JavaScript"},
    "express": {"name": "Express", "type": "framework", "lang": "JavaScript"},
    "@nestjs/core": {"name": "NestJS", "type": "framework", "lang": "TypeScript"},
    "koa": {"name": "Koa", "type": "framework", "lang": "JavaScript"},
    "fastify": {"name": "Fastify", "type": "framework", "lang": "JavaScript"},
    "tailwindcss": {"name": "Tailwind CSS", "type": "library", "lang": "CSS"},
    "bootstrap": {"name": "Bootstrap", "type": "library", "lang": "CSS"},
    "jquery": {"name": "jQuery", "type": "library", "lang": "JavaScript"},
    "jest": {"name": "Jest", "type": "testing", "lang": "JavaScript"},
    "mocha": {"name": "Mocha", "type": "testing", "lang": "JavaScript"},
    "vitest": {"name": "Vitest", "type": "testing", "lang": "JavaScript"},
    "cypress": {"name": "Cypress", "type": "testing", "lang": "JavaScript"},
    "vite": {"name": "Vite", "type": "build_tool", "lang": "JavaScript"},
    "webpack": {"name": "Webpack", "type": "build_tool", "lang": "JavaScript"},
    "esbuild": {"name": "esbuild", "type": "build_tool", "lang": "JavaScript"},
    "rollup": {"name": "Rollup", "type": "build_tool", "lang": "JavaScript"},
    "gulp": {"name": "Gulp", "type": "build_tool", "lang": "JavaScript"},
    "prisma": {"name": "Prisma", "type": "database", "lang": "TypeScript"},
    "@prisma/client": {"name": "Prisma Client", "type": "database", "lang": "TypeScript"},
    "mongoose": {"name": "MongoDB (Mongoose)", "type": "database", "lang": "JavaScript"},
    "pg": {"name": "PostgreSQL (pg)", "type": "database", "lang": "JavaScript"},
    "mysql2": {"name": "MySQL (mysql2)", "type": "database", "lang": "JavaScript"},
    "mysql": {"name": "MySQL", "type": "database", "lang": "JavaScript"},
    "redis": {"name": "Redis", "type": "database", "lang": "JavaScript"},
    "ioredis": {"name": "Redis (ioredis)", "type": "database", "lang": "JavaScript"},
    "sqlite3": {"name": "SQLite (sqlite3)", "type": "database", "lang": "JavaScript"},
}

# Composer Signatures for composer.json
COMPOSER_PACKAGES = {
    "laravel/framework": {"name": "Laravel", "type": "framework", "lang": "PHP"},
    "symfony/framework-bundle": {"name": "Symfony", "type": "framework", "lang": "PHP"},
    "symfony/symfony": {"name": "Symfony", "type": "framework", "lang": "PHP"},
    "codeigniter4/framework": {"name": "CodeIgniter", "type": "framework", "lang": "PHP"},
    "slim/slim": {"name": "Slim", "type": "framework", "lang": "PHP"},
    "yiisoft/yii2": {"name": "Yii2", "type": "framework", "lang": "PHP"},
    "phpunit/phpunit": {"name": "PHPUnit", "type": "testing", "lang": "PHP"},
    "pestphp/pest": {"name": "Pest", "type": "testing", "lang": "PHP"},
    "guzzlehttp/guzzle": {"name": "Guzzle", "type": "library", "lang": "PHP"},
    "doctrine/orm": {"name": "Doctrine ORM", "type": "database", "lang": "PHP"},
}

# Python Signatures for requirements.txt / pyproject.toml
PYTHON_PACKAGES = {
    "django": {"name": "Django", "type": "framework", "lang": "Python"},
    "flask": {"name": "Flask", "type": "framework", "lang": "Python"},
    "fastapi": {"name": "FastAPI", "type": "framework", "lang": "Python"},
    "tornado": {"name": "Tornado", "type": "framework", "lang": "Python"},
    "pyramid": {"name": "Pyramid", "type": "framework", "lang": "Python"},
    "pytest": {"name": "pytest", "type": "testing", "lang": "Python"},
    "unittest": {"name": "unittest", "type": "testing", "lang": "Python"},
    "numpy": {"name": "NumPy", "type": "library", "lang": "Python"},
    "pandas": {"name": "Pandas", "type": "library", "lang": "Python"},
    "scipy": {"name": "SciPy", "type": "library", "lang": "Python"},
    "sqlalchemy": {"name": "SQLAlchemy", "type": "database", "lang": "Python"},
    "psycopg2": {"name": "PostgreSQL (psycopg2)", "type": "database", "lang": "Python"},
    "asyncpg": {"name": "PostgreSQL (asyncpg)", "type": "database", "lang": "Python"},
    "pymysql": {"name": "MySQL (pymysql)", "type": "database", "lang": "Python"},
    "redis": {"name": "Redis", "type": "database", "lang": "Python"},
    "pymongo": {"name": "MongoDB (pymongo)", "type": "database", "lang": "Python"},
}


def clean_version(raw_val: Any) -> str:
    """Normalize version string."""
    if not raw_val or not isinstance(raw_val, str):
        return None
    val = raw_val.strip().lstrip("^~>=< ")
    return val[:40] if val else None


def detect_frameworks(job_data: dict) -> dict:
    """
    Scan manifest files and project structure to detect frameworks, libraries and tools.
    """
    source_root = job_data["source_path"]
    ignore_dirs = job_data.get("ignore_dirs", [])

    results: List[dict] = []
    seen_keys = set()

    def add_item(name: str, item_type: str, language: str, evidence: str, version: str = None):
        key = (name.lower(), item_type, evidence)
        if key not in seen_keys:
            seen_keys.add(key)
            results.append({
                "name": name,
                "type": item_type,
                "language": language,
                "evidence": evidence,
                "version": version
            })

    # Walk directory to find manifests and special indicator files
    for full_path, rel_path, _, is_bin in walk_source_files(source_root, ignore_dirs):
        if is_bin:
            continue

        filename = os.path.basename(full_path)
        fn_lower = filename.lower()
        rel_lower = rel_path.lower()

        # 1. Environment Config Presence (FLAG ONLY, NEVER READ CONTENT)
        if fn_lower in (".env", ".env.local", ".env.production", ".env.staging"):
            add_item(".env File", "library", "Config", rel_path, None)
            continue

        # 2. Docker & Containerization
        if fn_lower == "dockerfile":
            add_item("Docker", "build_tool", "DevOps", rel_path, None)
        elif fn_lower in ("docker-compose.yml", "docker-compose.yaml", "compose.yaml", "compose.yml"):
            add_item("Docker Compose", "build_tool", "DevOps", rel_path, None)
            # Scan docker-compose text for database services
            text = read_head_text(full_path, 8192).lower()
            if "postgres" in text:
                add_item("PostgreSQL", "database", "DevOps", rel_path, None)
            if "mysql" in text or "mariadb" in text:
                add_item("MySQL / MariaDB", "database", "DevOps", rel_path, None)
            if "mongo" in text:
                add_item("MongoDB", "database", "DevOps", rel_path, None)
            if "redis" in text:
                add_item("Redis", "database", "DevOps", rel_path, None)

        # 3. CI/CD Workflows
        if ".github/workflows" in rel_lower and fn_lower.endswith((".yml", ".yaml")):
            add_item("GitHub Actions", "build_tool", "DevOps", rel_path, None)

        # 4. Special root indicators
        if fn_lower == "artisan":
            add_item("Laravel Artisan", "build_tool", "PHP", rel_path, None)
        elif fn_lower == "manage.py":
            add_item("Django Manage", "build_tool", "Python", rel_path, None)
        elif fn_lower == "wp-config.php" or "wp-content" in rel_lower:
            add_item("WordPress", "framework", "PHP", rel_path, None)

        # 5. Node.js package.json
        if fn_lower == "package.json":
            add_item("npm", "package_manager", "JavaScript", rel_path, None)
            try:
                with open(full_path, "r", encoding="utf-8", errors="ignore") as f:
                    pkg_data = json.load(f)
                if isinstance(pkg_data, dict):
                    deps = {**pkg_data.get("dependencies", {}), **pkg_data.get("devDependencies", {})}
                    for dep_name, dep_ver in deps.items():
                        lookup = NPM_PACKAGES.get(dep_name.lower())
                        if lookup:
                            add_item(
                                lookup["name"],
                                lookup["type"],
                                lookup["lang"],
                                rel_path,
                                clean_version(dep_ver)
                            )
            except Exception:
                pass

        # 6. PHP composer.json
        if fn_lower == "composer.json":
            add_item("Composer", "package_manager", "PHP", rel_path, None)
            try:
                with open(full_path, "r", encoding="utf-8", errors="ignore") as f:
                    comp_data = json.load(f)
                if isinstance(comp_data, dict):
                    deps = {**comp_data.get("require", {}), **comp_data.get("require-dev", {})}
                    for dep_name, dep_ver in deps.items():
                        lookup = COMPOSER_PACKAGES.get(dep_name.lower())
                        if lookup:
                            add_item(
                                lookup["name"],
                                lookup["type"],
                                lookup["lang"],
                                rel_path,
                                clean_version(dep_ver)
                            )
            except Exception:
                pass

        # 7. Python requirements.txt
        if fn_lower == "requirements.txt":
            add_item("pip", "package_manager", "Python", rel_path, None)
            try:
                with open(full_path, "r", encoding="utf-8", errors="ignore") as f:
                    for line in f:
                        line = line.strip()
                        if not line or line.startswith("#"):
                            continue
                        parts = re.split(r"[><=~]", line, maxsplit=1)
                        pkg = parts[0].strip().lower()
                        ver = parts[1].strip() if len(parts) > 1 else None
                        lookup = PYTHON_PACKAGES.get(pkg)
                        if lookup:
                            add_item(
                                lookup["name"],
                                lookup["type"],
                                lookup["lang"],
                                rel_path,
                                clean_version(ver)
                            )
            except Exception:
                pass

        # 8. Python pyproject.toml
        if fn_lower == "pyproject.toml":
            text = read_head_text(full_path, 8192).lower()
            if "poetry" in text:
                add_item("Poetry", "package_manager", "Python", rel_path, None)
            for pkg, lookup in PYTHON_PACKAGES.items():
                if f'"{pkg}"' in text or f"'{pkg}'" in text or f"{pkg} =" in text:
                    add_item(lookup["name"], lookup["type"], lookup["lang"], rel_path, None)

        # 9. Java pom.xml / build.gradle
        if fn_lower == "pom.xml":
            add_item("Maven", "build_tool", "Java", rel_path, None)
            text = read_head_text(full_path, 8192).lower()
            if "spring-boot" in text:
                add_item("Spring Boot", "framework", "Java", rel_path, None)
            if "hibernate" in text:
                add_item("Hibernate", "database", "Java", rel_path, None)
            if "junit" in text:
                add_item("JUnit", "testing", "Java", rel_path, None)

        if fn_lower in ("build.gradle", "build.gradle.kts"):
            add_item("Gradle", "build_tool", "Java", rel_path, None)
            text = read_head_text(full_path, 8192).lower()
            if "spring" in text:
                add_item("Spring Boot", "framework", "Java", rel_path, None)
            if "junit" in text:
                add_item("JUnit", "testing", "Java", rel_path, None)

        # 10. .NET *.csproj
        if fn_lower.endswith(".csproj"):
            add_item(".NET SDK", "build_tool", "C#", rel_path, None)
            text = read_head_text(full_path, 8192).lower()
            if "microsoft.aspnetcore" in text:
                add_item("ASP.NET Core", "framework", "C#", rel_path, None)
            if "entityframeworkcore" in text:
                add_item("Entity Framework Core", "database", "C#", rel_path, None)

        # 11. Go go.mod
        if fn_lower == "go.mod":
            add_item("Go Modules", "package_manager", "Go", rel_path, None)
            text = read_head_text(full_path, 8192).lower()
            if "github.com/gin-gonic/gin" in text:
                add_item("Gin", "framework", "Go", rel_path, None)
            if "github.com/labstack/echo" in text:
                add_item("Echo", "framework", "Go", rel_path, None)
            if "gorm.io/gorm" in text:
                add_item("GORM", "database", "Go", rel_path, None)

    return {
        "ok": True,
        "frameworks_count": len(results),
        "frameworks": results
    }
