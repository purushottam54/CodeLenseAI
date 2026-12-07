-- ============================================================
-- CodeLens AI — Migration 006: Module 6 Architecture Recovery
-- Additive, idempotent, safe to run twice in MySQL 8 / MariaDB 10.4 / phpMyAdmin.
-- ============================================================

USE `codelens_ai`;

-- 1. Extend projects table with architecture summary columns (if missing)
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

-- 2. Architecture Components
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

-- 3. Architecture Component Edges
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

-- 4. Architecture Findings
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

-- 5. Architecture Component <-> File Mapping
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
