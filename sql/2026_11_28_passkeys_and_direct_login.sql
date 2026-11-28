ALTER TABLE auth_email_login_codes
  MODIFY client_id BIGINT UNSIGNED NULL;

CREATE TABLE auth_passkeys (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  credential_hash BINARY(32) NOT NULL UNIQUE,
  credential_id VARBINARY(1023) NOT NULL,
  public_key TEXT NOT NULL,
  signature_count INT UNSIGNED NULL,
  backup_eligible TINYINT(1) NOT NULL,
  label VARCHAR(80) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL,
  KEY idx_passkey_user (user_id),
  CONSTRAINT fk_passkey_user
    FOREIGN KEY (user_id) REFERENCES auth_users(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
