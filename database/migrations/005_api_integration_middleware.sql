-- Apply once to an existing BHIMS database. API credentials are stored as hashes only.
CREATE TABLE IF NOT EXISTS api_clients (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_name VARCHAR(120) NOT NULL,
  key_id VARCHAR(32) NOT NULL UNIQUE,
  secret_hash VARCHAR(255) NOT NULL,
  scopes JSON NOT NULL,
  status ENUM('active','revoked') NOT NULL DEFAULT 'active',
  expires_at DATETIME NULL,
  last_used_at DATETIME NULL,
  created_by INT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_api_clients_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS api_rate_limits (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id BIGINT UNSIGNED NOT NULL,
  window_start DATETIME NOT NULL,
  request_count INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY uq_api_rate_window (client_id, window_start),
  CONSTRAINT fk_api_rate_client FOREIGN KEY (client_id) REFERENCES api_clients(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS api_request_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  request_id CHAR(36) NOT NULL,
  client_id BIGINT UNSIGNED NULL,
  method VARCHAR(10) NOT NULL,
  route VARCHAR(190) NOT NULL,
  http_status SMALLINT UNSIGNED NOT NULL,
  duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_api_logs_created (created_at),
  KEY idx_api_logs_client (client_id, created_at),
  CONSTRAINT fk_api_logs_client FOREIGN KEY (client_id) REFERENCES api_clients(id) ON DELETE SET NULL
) ENGINE=InnoDB;
