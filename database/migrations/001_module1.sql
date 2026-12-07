-- ============================================================
-- Migration 001_module1.sql
-- Module 1: Project Upload, Storage, and File Inventory
-- ============================================================

USE `codelens_ai`;

-- 1. Extend projects table
ALTER TABLE `projects`
  ADD COLUMN `file_count`       INT NOT NULL DEFAULT 0 AFTER `primary_language`,
  ADD COLUMN `total_lines`      INT NOT NULL DEFAULT 0 AFTER `file_count`,
  ADD COLUMN `total_size_bytes` BIGINT NOT NULL DEFAULT 0 AFTER `total_lines`,
  ADD COLUMN `storage_path`     VARCHAR(255) NULL AFTER `total_size_bytes`,
  ADD COLUMN `error_message`    TEXT NULL AFTER `storage_path`,
  ADD COLUMN `commit_hash`      VARCHAR(64) NULL AFTER `error_message`;

-- 2. Extend project_files table
ALTER TABLE `project_files`
  ADD COLUMN `extension` VARCHAR(20) NULL AFTER `lines`,
  ADD COLUMN `is_binary` TINYINT(1) NOT NULL DEFAULT 0 AFTER `extension`,
  ADD INDEX `idx_files_project_ext` (`project_id`, `extension`);
