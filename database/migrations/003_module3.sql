-- ============================================================
-- CodeLens AI — Migration 003: Module 3 Code Parser (AST Extraction)
-- ============================================================

-- 1. Extend projects table with parsing state metrics
ALTER TABLE `projects`
  ADD COLUMN `parse_status` ENUM('not_started','running','done','failed') NOT NULL DEFAULT 'not_started' AFTER `language_count`,
  ADD COLUMN `parsed_files` INT NOT NULL DEFAULT 0 AFTER `parse_status`,
  ADD COLUMN `symbol_count` INT NOT NULL DEFAULT 0 AFTER `parsed_files`;

-- 2. Extend project_files with file-level parse tracking
ALTER TABLE `project_files`
  ADD COLUMN `parse_status` ENUM('pending','parsed','skipped','failed') NOT NULL DEFAULT 'pending' AFTER `category`,
  ADD COLUMN `parse_error` VARCHAR(255) NULL AFTER `parse_status`,
  ADD INDEX `idx_files_parse_status` (`project_id`, `parse_status`);

-- 3. Code Symbols (Classes, Interfaces, Functions, Methods, Properties, etc.)
CREATE TABLE IF NOT EXISTS `code_symbols` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`       INT UNSIGNED    NOT NULL,
  `file_id`          INT UNSIGNED    NOT NULL,
  `parent_id`        BIGINT UNSIGNED NULL,
  `kind`             ENUM('class','interface','trait','enum','function','method','constructor','property','constant','variable_export') NOT NULL,
  `name`             VARCHAR(255)    NOT NULL,
  `qualified_name`   VARCHAR(500)    NULL,
  `visibility`       ENUM('public','protected','private','none') NOT NULL DEFAULT 'none',
  `is_static`        TINYINT(1)      NOT NULL DEFAULT 0,
  `is_abstract`      TINYINT(1)      NOT NULL DEFAULT 0,
  `is_async`         TINYINT(1)      NOT NULL DEFAULT 0,
  `return_type`      VARCHAR(255)    NULL,
  `params_json`      TEXT            NULL,
  `decorators_json`  TEXT            NULL,
  `docstring`        TEXT            NULL,
  `extends_name`     VARCHAR(255)    NULL,
  `implements_json`  TEXT            NULL,
  `start_line`       INT             NOT NULL,
  `end_line`         INT             NOT NULL,
  `loc`              INT             NOT NULL,
  `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_symbols_proj_kind` (`project_id`, `kind`),
  INDEX `idx_symbols_file` (`file_id`),
  INDEX `idx_symbols_proj_name` (`project_id`, `name`),
  INDEX `idx_symbols_parent` (`parent_id`),
  CONSTRAINT `fk_symbols_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_symbols_file`
    FOREIGN KEY (`file_id`) REFERENCES `project_files` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Code Imports (Imports, Requires, Uses)
CREATE TABLE IF NOT EXISTS `code_imports` (
  `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`          INT UNSIGNED    NOT NULL,
  `file_id`             INT UNSIGNED    NOT NULL,
  `module_path`         VARCHAR(500)    NOT NULL,
  `imported_names_json` TEXT            NULL,
  `alias`               VARCHAR(255)    NULL,
  `import_type`         ENUM('import','from_import','require','include','use','dynamic') NOT NULL,
  `is_relative`         TINYINT(1)      NOT NULL DEFAULT 0,
  `line`                INT             NOT NULL,
  `created_at`          TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_imports_project` (`project_id`),
  INDEX `idx_imports_file` (`file_id`),
  CONSTRAINT `fk_imports_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_imports_file`
    FOREIGN KEY (`file_id`) REFERENCES `project_files` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Code Calls (Call sites: function calls, method calls, instantiations)
CREATE TABLE IF NOT EXISTS `code_calls` (
  `id`                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`        INT UNSIGNED    NOT NULL,
  `file_id`           INT UNSIGNED    NOT NULL,
  `caller_symbol_id`  BIGINT UNSIGNED NULL,
  `callee_name`       VARCHAR(255)    NOT NULL,
  `callee_object`     VARCHAR(255)    NULL,
  `line`              INT             NOT NULL,
  `created_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_calls_proj_callee` (`project_id`, `callee_name`),
  INDEX `idx_calls_caller` (`caller_symbol_id`),
  INDEX `idx_calls_file` (`file_id`),
  CONSTRAINT `fk_calls_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_calls_file`
    FOREIGN KEY (`file_id`) REFERENCES `project_files` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
