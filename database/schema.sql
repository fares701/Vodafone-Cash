CREATE DATABASE IF NOT EXISTS vodafone_system
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE vodafone_system;

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(60) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('user','admin') NOT NULL DEFAULT 'user',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS receipts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  image_path VARCHAR(255) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  reference_code VARCHAR(100) NOT NULL,
  status ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending',
  matched_transaction_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_at TIMESTAMP NULL,
  reviewed_by BIGINT UNSIGNED NULL,
  INDEX idx_receipts_status (status),
  CONSTRAINT fk_receipts_user FOREIGN KEY (user_id) REFERENCES users(id),
  CONSTRAINT fk_receipts_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS transactions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  external_id VARCHAR(150) NOT NULL UNIQUE,
  reference_code VARCHAR(100) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  received_at DATETIME NOT NULL,
  source ENUM('admin_test_entry','provider_webhook','trusted_bridge') NOT NULL DEFAULT 'admin_test_entry',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_transaction_reference (reference_code),
  INDEX idx_transaction_amount (amount)
) ENGINE=InnoDB;

ALTER TABLE receipts
  ADD CONSTRAINT fk_receipts_transaction
  FOREIGN KEY (matched_transaction_id) REFERENCES transactions(id);

CREATE TABLE IF NOT EXISTS verification_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receipt_id BIGINT UNSIGNED NOT NULL,
  admin_id BIGINT UNSIGNED NOT NULL,
  decision ENUM('verified','rejected') NOT NULL,
  reason VARCHAR(500) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_log_receipt FOREIGN KEY (receipt_id) REFERENCES receipts(id),
  CONSTRAINT fk_log_admin FOREIGN KEY (admin_id) REFERENCES users(id)
) ENGINE=InnoDB;
