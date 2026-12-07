-- ============================================================
-- CodeLens AI — Migration 004: Module 4 Dependency Graph
-- ============================================================

-- 1. Extend projects table with graph state metrics
ALTER TABLE `projects`
  ADD COLUMN `graph_status` ENUM('not_started','running','done','failed') NOT NULL DEFAULT 'not_started' AFTER `symbol_count`,
  ADD COLUMN `edge_count` INT NOT NULL DEFAULT 0 AFTER `graph_status`,
  ADD COLUMN `cycle_count` INT NOT NULL DEFAULT 0 AFTER `edge_count`,
  ADD COLUMN `unresolved_import_count` INT NOT NULL DEFAULT 0 AFTER `cycle_count`;

-- 2. Dependency Edges (File-to-file and file-to-external library dependencies)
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

-- 3. Symbol Edges (Calls, Extends, Implements, Uses Trait, Instantiates)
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

-- 4. Graph Metrics (Calculated via NetworkX per file, folder, symbol, and external lib)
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

-- 5. Graph Cycles (Detected Circular Dependencies)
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
