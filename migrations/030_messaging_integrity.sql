-- Migration 030: Messaging integrity — API idempotency key and inbound chat replay deduplication
-- Split into separate statements for TiDB compatibility and dedupe existing chat_messages before adding UNIQUE KEY.

ALTER TABLE `message_queue` ADD COLUMN `idempotency_key` varchar(128) DEFAULT NULL AFTER `api_key_id`;
ALTER TABLE `message_queue` ADD UNIQUE KEY `uq_message_queue_idempotency` (`user_id`, `idempotency_key`);

UPDATE `chat_messages` SET `wa_message_id` = NULL WHERE `wa_message_id` = '';

DELETE c1 FROM `chat_messages` c1
JOIN `chat_messages` c2
  ON c1.`user_id` = c2.`user_id`
 AND c1.`wa_message_id` = c2.`wa_message_id`
 AND c1.`id` > c2.`id`
WHERE c1.`wa_message_id` IS NOT NULL;

ALTER TABLE `chat_messages` ADD UNIQUE KEY `uq_chat_messages_user_wa_id` (`user_id`, `wa_message_id`);
