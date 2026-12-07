-- ============================================================
-- CodeLens AI — Migration 005: Module 5 API Discovery
-- ============================================================

-- 1. Extend projects table with API state metrics
ALTER TABLE `projects`
  ADD COLUMN `api_status` ENUM('not_started','running','done','failed') NOT NULL DEFAULT 'not_started' AFTER `unresolved_import_count`,
  ADD COLUMN `endpoint_count` INT NOT NULL DEFAULT 0 AFTER `api_status`,
  ADD COLUMN `unmatched_call_count` INT NOT NULL DEFAULT 0 AFTER `endpoint_count`;

-- 2. API Endpoints Table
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

-- 3. API Parameters Table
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

-- 4. API Consumers Table (Frontend calls)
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
