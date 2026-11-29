-- 029_message_queue_idempotency_key.sql
-- F-WA-13: API idempotency — a retried POST /api/send.php must not enqueue a duplicate.
ALTER TABLE `message_queue` ADD COLUMN `idempotency_key` varchar(80) DEFAULT NULL;
ALTER TABLE `message_queue` ADD UNIQUE KEY `uq_message_queue_idempotency` (`user_id`, `idempotency_key`);
