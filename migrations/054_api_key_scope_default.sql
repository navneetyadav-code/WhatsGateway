-- 054_api_key_scope_default.sql
-- Least-privilege default for new API keys: 'send,read' instead of '*'.
-- Existing keys keep their stored scopes; only the column default changes,
-- so rows inserted without an explicit scopes value no longer get full access.
ALTER TABLE `api_keys`
  MODIFY COLUMN `scopes` varchar(255) NOT NULL DEFAULT 'send,read';
