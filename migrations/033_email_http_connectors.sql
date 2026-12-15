-- Support both SMTP and HTTP Email API connectors in user_smtp_credentials
ALTER TABLE user_smtp_credentials ADD COLUMN transport VARCHAR(20) NOT NULL DEFAULT 'smtp' AFTER label;
ALTER TABLE user_smtp_credentials ADD COLUMN http_config LONGTEXT NULL AFTER password;
