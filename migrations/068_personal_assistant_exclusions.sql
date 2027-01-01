-- Owner-managed exclusions for personal-assistant auto-replies only.
-- Do not modify contacts.opt_in or recipient_suppressions.
CREATE TABLE IF NOT EXISTS `personal_assistant_exclusions` (
  `user_id` bigint(20) unsigned NOT NULL,
  `phone` varchar(15) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`, `phone`),
  CONSTRAINT `fk_personal_exclusions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
