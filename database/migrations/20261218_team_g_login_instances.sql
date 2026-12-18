-- Team G login instance storage
-- Apply only to an existing database; this migration does not drop or recreate existing objects.

CREATE TABLE IF NOT EXISTS login_instances (
  login_instance_id CHAR(64) NOT NULL PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  role VARCHAR(30) NOT NULL,
  session_id_hash CHAR(64) NOT NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_activity_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  revoked_at DATETIME NULL,
  INDEX idx_login_instances_user_revoked (user_id, revoked_at),
  INDEX idx_login_instances_role_revoked (role, revoked_at),
  INDEX idx_login_instances_activity (last_activity_at),
  CONSTRAINT fk_login_instances_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
