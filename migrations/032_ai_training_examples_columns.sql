-- Migration 032: ai_training_examples columns used by public/api/memory.php and
-- the memory/chatbot dashboards (user_query, ideal_response, negative_constraint).
-- Migration 017 created the table with user_prompt/assistant_response instead, so
-- the PHP training-example API selected non-existent columns and failed.
-- Backfill copies existing rows so worker-side examples keep working.

ALTER TABLE `ai_training_examples`
  ADD COLUMN `user_query` TEXT NULL DEFAULT NULL,
  ADD COLUMN `ideal_response` TEXT NULL DEFAULT NULL,
  ADD COLUMN `negative_constraint` TEXT NULL DEFAULT NULL;

UPDATE `ai_training_examples`
  SET user_query = user_prompt, ideal_response = assistant_response
  WHERE (user_query IS NULL OR user_query = '') AND user_prompt IS NOT NULL;
