-- ============================================================
-- Migration 002_module2.sql
-- Module 2: Language Detection, Statistics & Framework Detection
-- ============================================================

USE `codelens_ai`;

-- 1. Extend project_files with file category
ALTER TABLE `project_files`
  ADD COLUMN `category` ENUM('source','config','markup','style','data','docs','build','test','other')
  NOT NULL DEFAULT 'other' AFTER `language`;

-- 2. Extend projects with language_count
ALTER TABLE `projects`
  ADD COLUMN `language_count` INT NOT NULL DEFAULT 0 AFTER `file_count`;

-- 3. Create project_languages table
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

-- 4. Create project_frameworks table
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
