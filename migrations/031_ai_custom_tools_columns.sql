-- Migration 031: Add columns referenced by worker/tools-engine.mjs loadUserTools()
-- (requires_confirmation, confirmation_prompt, semantic_keywords, timeout_ms,
-- max_retries). Migration 010 never created them, so on a database built from
-- migrations the tool SELECT fails with 'Unknown column' and loadUserTools()
-- silently returns no tools at all.

ALTER TABLE `ai_custom_tools`
  ADD COLUMN `requires_confirmation` TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN `confirmation_prompt` TEXT NULL DEFAULT NULL,
  ADD COLUMN `semantic_keywords` TEXT NULL DEFAULT NULL,
  ADD COLUMN `timeout_ms` INT NOT NULL DEFAULT 5000,
  ADD COLUMN `max_retries` INT NOT NULL DEFAULT 1;
