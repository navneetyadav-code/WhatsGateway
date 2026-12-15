CREATE TABLE IF NOT EXISTS bot_activity_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NULL,
  conversation_id BIGINT UNSIGNED NULL,
  event_type VARCHAR(64) NOT NULL,
  actor VARCHAR(32) NOT NULL DEFAULT 'bot',
  summary VARCHAR(500) NULL,
  detail TEXT NULL,
  duration_ms INT NULL,
  status VARCHAR(32) NOT NULL DEFAULT 'ok',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_bot_activity_user_time (user_id, created_at),
  INDEX idx_bot_activity_type_time (event_type, created_at),
  INDEX idx_bot_activity_conv (conversation_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
