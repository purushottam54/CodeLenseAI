-- ============================================================
-- CodeLens AI — Database Schema
-- Run:  mysql -u root < database/schema.sql
-- ============================================================

CREATE DATABASE IF NOT EXISTS `codelens_ai`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `codelens_ai`;

-- ── Projects ────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `projects` (
  `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `name`             VARCHAR(255)    NOT NULL,
  `source_type`      ENUM('zip','github') NOT NULL DEFAULT 'zip',
  `source_url`       VARCHAR(2048)   NULL,
  `branch`           VARCHAR(255)    NULL DEFAULT 'main',
  `status`           ENUM('created','uploaded','analyzing','ready','failed')
                                     NOT NULL DEFAULT 'created',
  `primary_language` VARCHAR(64)    NULL,
  `file_count`       INT             NOT NULL DEFAULT 0,
  `language_count`   INT             NOT NULL DEFAULT 0,
  `parse_status`     ENUM('not_started','running','done','failed') NOT NULL DEFAULT 'not_started',
  `parsed_files`     INT             NOT NULL DEFAULT 0,
  `symbol_count`     INT             NOT NULL DEFAULT 0,
  `graph_status`     ENUM('not_started','running','done','failed') NOT NULL DEFAULT 'not_started',
  `edge_count`       INT             NOT NULL DEFAULT 0,
  `cycle_count`      INT             NOT NULL DEFAULT 0,
  `unresolved_import_count` INT        NOT NULL DEFAULT 0,
  `api_status`       ENUM('not_started','running','done','failed') NOT NULL DEFAULT 'not_started',
  `endpoint_count`   INT             NOT NULL DEFAULT 0,
  `unmatched_call_count` INT         NOT NULL DEFAULT 0,
  `total_lines`      INT             NOT NULL DEFAULT 0,
  `total_size_bytes` BIGINT          NOT NULL DEFAULT 0,
  `storage_path`     VARCHAR(255)    NULL,
  `error_message`    TEXT            NULL,
  `commit_hash`      VARCHAR(64)     NULL,
  `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP
                                     ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_projects_status` (`status`),
  INDEX `idx_projects_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Project Files ───────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `project_files` (
  `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `project_id`       INT UNSIGNED    NOT NULL,
  `path`             VARCHAR(1024)   NOT NULL,
  `language`         VARCHAR(64)     NULL,
  `category`         ENUM('source','config','markup','style','data','docs','build','test','other')
                                     NOT NULL DEFAULT 'other',
  `parse_status`     ENUM('pending','parsed','skipped','failed') NOT NULL DEFAULT 'pending',
  `parse_error`      VARCHAR(255)    NULL,
  `size_bytes`       INT UNSIGNED    NOT NULL DEFAULT 0,
  `lines`            INT UNSIGNED    NOT NULL DEFAULT 0,
  `extension`        VARCHAR(20)     NULL,
  `is_binary`        TINYINT(1)      NOT NULL DEFAULT 0,
  `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_files_project` (`project_id`),
  INDEX `idx_files_language` (`language`),
  INDEX `idx_files_project_ext` (`project_id`, `extension`),
  INDEX `idx_files_parse_status` (`project_id`, `parse_status`),
  CONSTRAINT `fk_files_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Project Languages ───────────────────────────────────────
CREATE TABLE IF NOT EXISTS `project_languages` (
  `id`           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `project_id`   INT UNSIGNED    NOT NULL,
  `language`     VARCHAR(40)     NOT NULL,
  `file_count`   INT             NOT NULL DEFAULT 0,
  `total_lines`  INT             NOT NULL DEFAULT 0,
  `total_bytes`  BIGINT          NOT NULL DEFAULT 0,
  `percentage`   DECIMAL(5,2)    NOT NULL DEFAULT 0.00,
  `is_primary`   TINYINT(1)      NOT NULL DEFAULT 0,
  `is_supported` TINYINT(1)      NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_project_language` (`project_id`, `language`),
  INDEX `idx_languages_project` (`project_id`),
  CONSTRAINT `fk_languages_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Project Frameworks ──────────────────────────────────────
CREATE TABLE IF NOT EXISTS `project_frameworks` (
  `id`           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `project_id`   INT UNSIGNED    NOT NULL,
  `name`         VARCHAR(60)     NOT NULL,
  `type`         ENUM('framework','library','build_tool','package_manager','database','testing') NOT NULL,
  `language`     VARCHAR(40)     NOT NULL,
  `evidence`     VARCHAR(255)    NOT NULL,
  `version`      VARCHAR(40)     NULL,
  PRIMARY KEY (`id`),
  INDEX `idx_frameworks_project` (`project_id`),
  CONSTRAINT `fk_frameworks_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Code Symbols ────────────────────────────────────────────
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

-- ── Code Imports ────────────────────────────────────────────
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

-- ── Code Calls ──────────────────────────────────────────────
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

-- ── Dependency Edges (Module 4) ─────────────────────────────
CREATE TABLE IF NOT EXISTS `dependency_edges` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`       INT UNSIGNED    NOT NULL,
  `source_file_id`   INT UNSIGNED    NOT NULL,
  `target_file_id`   INT UNSIGNED    NULL,
  `target_external`  VARCHAR(255)    NULL,
  `edge_type`        ENUM('import','include','require','use') NOT NULL DEFAULT 'import',
  `weight`           INT             NOT NULL DEFAULT 1,
  `is_resolved`      TINYINT(1)      NOT NULL DEFAULT 1,
  `raw_module_path`  VARCHAR(500)    NULL,
  `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_dep_proj_source` (`project_id`, `source_file_id`),
  INDEX `idx_dep_proj_target` (`project_id`, `target_file_id`),
  INDEX `idx_dep_proj_ext`    (`project_id`, `target_external`),
  UNIQUE KEY `uq_dep_edge` (`source_file_id`, `target_file_id`, `target_external`, `edge_type`),
  CONSTRAINT `fk_dep_edges_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_dep_edges_source_file`
    FOREIGN KEY (`source_file_id`) REFERENCES `project_files` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_dep_edges_target_file`
    FOREIGN KEY (`target_file_id`) REFERENCES `project_files` (`id`)
    ON DELETE SET NULL
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Symbol Edges (Module 4) ─────────────────────────────────
CREATE TABLE IF NOT EXISTS `symbol_edges` (
  `id`               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`       INT UNSIGNED    NOT NULL,
  `source_symbol_id` BIGINT UNSIGNED NOT NULL,
  `target_symbol_id` BIGINT UNSIGNED NOT NULL,
  `edge_type`        ENUM('calls','extends','implements','uses_trait','instantiates') NOT NULL,
  `weight`           INT             NOT NULL DEFAULT 1,
  `confidence`       ENUM('high','medium','low') NOT NULL DEFAULT 'high',
  `created_at`       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_sym_proj_type` (`project_id`, `edge_type`),
  INDEX `idx_sym_source`    (`source_symbol_id`),
  INDEX `idx_sym_target`    (`target_symbol_id`),
  UNIQUE KEY `uq_sym_edge` (`source_symbol_id`, `target_symbol_id`, `edge_type`),
  CONSTRAINT `fk_sym_edges_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_sym_edges_source`
    FOREIGN KEY (`source_symbol_id`) REFERENCES `code_symbols` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_sym_edges_target`
    FOREIGN KEY (`target_symbol_id`) REFERENCES `code_symbols` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Graph Metrics (Module 4) ────────────────────────────────
CREATE TABLE IF NOT EXISTS `graph_metrics` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`  INT UNSIGNED    NOT NULL,
  `node_type`   ENUM('file','folder','symbol','external') NOT NULL,
  `node_ref`    VARCHAR(500)    NOT NULL,
  `fan_in`      INT             NOT NULL DEFAULT 0,
  `fan_out`     INT             NOT NULL DEFAULT 0,
  `pagerank`    DECIMAL(10,8)   NOT NULL DEFAULT 0.00000000,
  `instability` DECIMAL(5,4)    NULL,
  `depth`       INT             NULL,
  `in_cycle`    TINYINT(1)      NOT NULL DEFAULT 0,
  `is_hub`      TINYINT(1)      NOT NULL DEFAULT 0,
  `is_orphan`   TINYINT(1)      NOT NULL DEFAULT 0,
  `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_metrics_proj_type`     (`project_id`, `node_type`),
  INDEX `idx_metrics_proj_pagerank` (`project_id`, `pagerank`),
  INDEX `idx_metrics_proj_ref`      (`project_id`, `node_ref`(255)),
  CONSTRAINT `fk_metrics_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Graph Cycles (Module 4) ─────────────────────────────────
CREATE TABLE IF NOT EXISTS `graph_cycles` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`  INT UNSIGNED    NOT NULL,
  `cycle_type`  ENUM('file','folder','class') NOT NULL,
  `size`        INT             NOT NULL,
  `nodes_json`  TEXT            NOT NULL,
  `severity`    ENUM('low','medium','high') NOT NULL DEFAULT 'low',
  `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_cycles_proj_type` (`project_id`, `cycle_type`),
  CONSTRAINT `fk_cycles_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── API Endpoints (Module 5) ────────────────────────────────
CREATE TABLE IF NOT EXISTS `api_endpoints` (
  `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`         INT UNSIGNED    NOT NULL,
  `file_id`            INT UNSIGNED    NOT NULL,
  `handler_symbol_id`  BIGINT UNSIGNED NULL,
  `http_method`        ENUM('GET','POST','PUT','PATCH','DELETE','OPTIONS','HEAD','ANY') NOT NULL,
  `path`               VARCHAR(500)    NOT NULL,
  `normalized_path`    VARCHAR(500)    NOT NULL,
  `framework`          VARCHAR(40)     NOT NULL,
  `handler_name`       VARCHAR(255)    NULL,
  `start_line`         INT             NOT NULL,
  `end_line`           INT             NULL,
  `auth_required`      ENUM('yes','no','unknown') NOT NULL DEFAULT 'unknown',
  `auth_evidence`      VARCHAR(255)    NULL,
  `middleware_json`    TEXT            NULL,
  `response_type`      ENUM('json','html','redirect','file','unknown') NOT NULL DEFAULT 'unknown',
  `summary`            VARCHAR(255)    NULL,
  `detection`          ENUM('route_definition','file_based','decorator','convention') NOT NULL,
  `confidence`         ENUM('high','medium','low') NOT NULL DEFAULT 'medium',
  `created_at`         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_endpoints_proj_method` (`project_id`, `http_method`),
  INDEX `idx_endpoints_proj_norm_path` (`project_id`, `normalized_path`),
  INDEX `idx_endpoints_file` (`file_id`),
  INDEX `idx_endpoints_handler_sym` (`handler_symbol_id`),
  CONSTRAINT `fk_endpoints_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_endpoints_file`
    FOREIGN KEY (`file_id`) REFERENCES `project_files` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_endpoints_handler_symbol`
    FOREIGN KEY (`handler_symbol_id`) REFERENCES `code_symbols` (`id`)
    ON DELETE SET NULL
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── API Parameters (Module 5) ───────────────────────────────
CREATE TABLE IF NOT EXISTS `api_params` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `endpoint_id`  BIGINT UNSIGNED NOT NULL,
  `location`     ENUM('path','query','body','header','cookie','file') NOT NULL,
  `name`         VARCHAR(120)    NOT NULL,
  `data_type`    VARCHAR(40)     NULL,
  `required`     TINYINT(1)      NOT NULL DEFAULT 0,
  `evidence`     VARCHAR(120)    NULL,
  PRIMARY KEY (`id`),
  INDEX `idx_params_endpoint` (`endpoint_id`),
  CONSTRAINT `fk_params_endpoint`
    FOREIGN KEY (`endpoint_id`) REFERENCES `api_endpoints` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── API Consumers (Module 5) ────────────────────────────────
CREATE TABLE IF NOT EXISTS `api_consumers` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`   INT UNSIGNED    NOT NULL,
  `endpoint_id`  BIGINT UNSIGNED NULL,
  `file_id`      INT UNSIGNED    NOT NULL,
  `line`         INT             NOT NULL,
  `client_type`  ENUM('fetch','axios','xhr','jquery','other') NOT NULL,
  `http_method`  VARCHAR(10)     NULL,
  `raw_url`      VARCHAR(500)    NOT NULL,
  `match_status` ENUM('matched','unmatched') NOT NULL DEFAULT 'unmatched',
  `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_consumers_proj_endpoint` (`project_id`, `endpoint_id`),
  INDEX `idx_consumers_file` (`file_id`),
  CONSTRAINT `fk_consumers_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_consumers_endpoint`
    FOREIGN KEY (`endpoint_id`) REFERENCES `api_endpoints` (`id`)
    ON DELETE SET NULL
    ON UPDATE CASCADE,
  CONSTRAINT `fk_consumers_file`
    FOREIGN KEY (`file_id`) REFERENCES `project_files` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Analysis Jobs ───────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `analysis_jobs` (
  `id`               INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `project_id`       INT UNSIGNED    NOT NULL,
  `module`           VARCHAR(64)     NOT NULL,
  `status`           ENUM('queued','running','done','failed')
                                     NOT NULL DEFAULT 'queued',
  `result_json`      LONGTEXT        NULL,
  `error`            TEXT            NULL,
  `started_at`       TIMESTAMP       NULL,
  `finished_at`      TIMESTAMP       NULL,
  PRIMARY KEY (`id`),
  INDEX `idx_jobs_project` (`project_id`),
  INDEX `idx_jobs_module` (`module`),
  INDEX `idx_jobs_status` (`status`),
  CONSTRAINT `fk_jobs_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Settings (key-value store) ──────────────────────────────
CREATE TABLE IF NOT EXISTS `settings` (
  `key`              VARCHAR(128)    NOT NULL,
  `value`            TEXT            NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ============================================================
-- Module 6: Architecture Recovery (Migration 006)
-- ============================================================
SET @db := DATABASE();

SET @sql := IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'projects' AND COLUMN_NAME = 'arch_status') = 0,
  'ALTER TABLE `projects`
     ADD COLUMN `arch_status` ENUM(''not_started'',''running'',''done'',''failed'') NOT NULL DEFAULT ''not_started'' AFTER `api_status`,
     ADD COLUMN `arch_style` VARCHAR(128) NULL AFTER `arch_status`,
     ADD COLUMN `arch_style_confidence` ENUM(''high'',''medium'',''low'') NULL AFTER `arch_style`,
     ADD COLUMN `arch_candidates_json` TEXT NULL AFTER `arch_style_confidence`,
     ADD COLUMN `arch_modularity` TINYINT UNSIGNED NULL AFTER `arch_candidates_json`,
     ADD COLUMN `arch_approximate` TINYINT(1) NOT NULL DEFAULT 0 AFTER `arch_modularity`,
     ADD COLUMN `arch_component_count` INT NOT NULL DEFAULT 0 AFTER `arch_approximate`,
     ADD COLUMN `arch_violation_count` INT NOT NULL DEFAULT 0 AFTER `arch_component_count`',
  'SELECT 1'
);
PREPARE stmt_arch_proj FROM @sql;
EXECUTE stmt_arch_proj;
DEALLOCATE PREPARE stmt_arch_proj;

CREATE TABLE IF NOT EXISTS `arch_components` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`     INT UNSIGNED NOT NULL,
  `name`           VARCHAR(255) NOT NULL,
  `path_prefix`    VARCHAR(512) NOT NULL,
  `layer`          ENUM('presentation','api','business','data','infrastructure','tests','unclassified') NOT NULL DEFAULT 'unclassified',
  `component_type` VARCHAR(64)  NOT NULL DEFAULT 'module',
  `file_count`     INT          NOT NULL DEFAULT 0,
  `symbol_count`   INT          NOT NULL DEFAULT 0,
  `loc`            INT          NOT NULL DEFAULT 0,
  `fan_in`         INT          NOT NULL DEFAULT 0,
  `fan_out`        INT          NOT NULL DEFAULT 0,
  `instability`    DECIMAL(5,4) NULL,
  `cohesion`       DECIMAL(5,4) NULL,
  `confidence`     ENUM('high','medium','low') NOT NULL DEFAULT 'low',
  `evidence`       TEXT         NULL,
  `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_arch_comp_project` (`project_id`),
  INDEX `idx_arch_comp_layer`   (`project_id`, `layer`),
  CONSTRAINT `fk_arch_comp_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `arch_edges` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`        INT UNSIGNED NOT NULL,
  `from_component_id` INT UNSIGNED NOT NULL,
  `to_component_id`   INT UNSIGNED NOT NULL,
  `weight`            INT          NOT NULL DEFAULT 1,
  `is_violation`      TINYINT(1)   NOT NULL DEFAULT 0,
  `violation_reason`  VARCHAR(500) NULL,
  `created_at`        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_arch_edges_project` (`project_id`),
  INDEX `idx_arch_edges_from`    (`from_component_id`),
  INDEX `idx_arch_edges_to`      (`to_component_id`),
  CONSTRAINT `fk_arch_edges_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_arch_edges_from`
    FOREIGN KEY (`from_component_id`) REFERENCES `arch_components` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_arch_edges_to`
    FOREIGN KEY (`to_component_id`) REFERENCES `arch_components` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `arch_findings` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`   INT UNSIGNED NOT NULL,
  `finding_type` VARCHAR(64)  NOT NULL,
  `severity`     ENUM('info','low','medium','high') NOT NULL DEFAULT 'info',
  `component_id` INT UNSIGNED NULL,
  `message`      TEXT         NOT NULL,
  `details_json` LONGTEXT     NULL,
  `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  INDEX `idx_arch_findings_project` (`project_id`, `severity`),
  INDEX `idx_arch_findings_comp`    (`component_id`),
  CONSTRAINT `fk_arch_findings_project`
    FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_arch_findings_comp`
    FOREIGN KEY (`component_id`) REFERENCES `arch_components` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `arch_files` (
  `component_id` INT UNSIGNED NOT NULL,
  `file_id`      INT UNSIGNED NOT NULL,
  PRIMARY KEY (`component_id`, `file_id`),
  INDEX `idx_arch_files_file` (`file_id`),
  CONSTRAINT `fk_arch_files_comp`
    FOREIGN KEY (`component_id`) REFERENCES `arch_components` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE,
  CONSTRAINT `fk_arch_files_file`
    FOREIGN KEY (`file_id`) REFERENCES `project_files` (`id`)
    ON DELETE CASCADE
    ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
