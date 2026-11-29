-- 028_message_logs_provider_message_id.sql
-- F-WA-04: let delivery/read receipts attribute message_logs rows to the exact
-- message instead of the newest log row for the recipient.
ALTER TABLE `message_logs` ADD COLUMN `provider_message_id` varchar(120) DEFAULT NULL;
ALTER TABLE `message_logs` ADD KEY `idx_message_logs_provider_msg` (`user_id`, `provider_message_id`);
