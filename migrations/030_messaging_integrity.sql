-- Migration 030: Messaging integrity — API idempotency key and inbound chat replay deduplication
-- Additive and backward-compatible: existing rows remain NULL and unaffected.

ALTER TABLE `message_queue`
    ADD COLUMN `idempotency_key` varchar(128) DEFAULT NULL AFTER `api_key_id`,
    ADD UNIQUE KEY `uq_message_queue_idempotency` (`user_id`, `idempotency_key`);

ALTER TABLE `chat_messages`
    ADD UNIQUE KEY `uq_chat_messages_user_wa_id` (`user_id`, `wa_message_id`);
