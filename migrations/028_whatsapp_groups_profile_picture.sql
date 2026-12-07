-- 028_whatsapp_groups_profile_picture.sql
-- Store official WhatsApp group profile picture URLs in whatsapp_groups

ALTER TABLE `whatsapp_groups`
  ADD COLUMN `profile_picture` TEXT DEFAULT NULL AFTER `description`;
