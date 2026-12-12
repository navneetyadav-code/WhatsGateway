-- Migration 033: ai_tool_invocations.status must accept the statuses the worker
-- actually logs ('denied', 'staged', 'error'). Migration 009 only allowed
-- success/failed/blocked, so denial/staging/error audit rows failed to insert
-- (or stored as '' in non-strict mode) and the security-relevant trail was lost.

ALTER TABLE `ai_tool_invocations`
  MODIFY COLUMN `status` ENUM('success', 'failed', 'blocked', 'denied', 'staged', 'error') NOT NULL DEFAULT 'success';
