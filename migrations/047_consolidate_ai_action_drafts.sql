-- 047_consolidate_ai_action_drafts.sql
-- Consolidate legacy ai_action_drafts rows into the single canonical ai_pending_actions store.

INSERT IGNORE INTO `ai_pending_actions`
  (`user_id`, `conversation_id`, `action_code`, `tool_slug`, `tool_arguments`, `preview_summary`, `status`, `expires_at`, `created_at`, `updated_at`)
SELECT
  `user_id`,
  `conversation_id`,
  `draft_code`,
  CASE WHEN `action_type` = 'send_email' THEN 'send_mail' ELSE `action_type` END,
  JSON_OBJECT('to', `recipient`, 'subject', `subject`, 'body', `body_content`, 'metadata', `metadata`),
  COALESCE(`subject`, LEFT(`body_content`, 160)),
  CASE WHEN `status` IN ('approved', 'sent') THEN 'confirmed' ELSE `status` END,
  `expires_at`,
  `created_at`,
  `updated_at`
FROM `ai_action_drafts`;
