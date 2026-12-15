CREATE DATABASE IF NOT EXISTS bill_digitisation
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE bill_digitisation;

CREATE TABLE IF NOT EXISTS bills (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  merchant_name VARCHAR(255) NULL,
  bill_date DATE NULL,
  subtotal DECIMAL(12,2) NULL,
  tax DECIMAL(12,2) NULL,
  total DECIMAL(12,2) NULL,
  computed_total DECIMAL(12,2) NULL,
  totals_status ENUM('match','tolerance','mismatch','unknown') NOT NULL DEFAULT 'unknown',
  currency VARCHAR(8) NOT NULL DEFAULT 'INR',
  detected_language VARCHAR(16) NULL,
  needs_review TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('draft','saved') NOT NULL DEFAULT 'saved',
  raw_ai_json JSON NULL,
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_bills_date_total (bill_date, total),
  INDEX idx_bills_merchant (merchant_name),
  INDEX idx_bills_needs_review (needs_review)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bill_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bill_id INT UNSIGNED NOT NULL,
  item_name VARCHAR(255) NOT NULL,
  quantity DECIMAL(10,2) NOT NULL DEFAULT 1,
  unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
  line_total DECIMAL(12,2) NOT NULL DEFAULT 0,
  confidence VARCHAR(16) NULL,
  needs_review TINYINT(1) NOT NULL DEFAULT 0,
  sort_order INT NOT NULL DEFAULT 0,
  CONSTRAINT fk_bill_items_bill
    FOREIGN KEY (bill_id) REFERENCES bills(id) ON DELETE CASCADE,
  INDEX idx_bill_items_bill (bill_id),
  INDEX idx_bill_items_name (item_name)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS bill_images (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bill_id INT UNSIGNED NOT NULL,
  image_path VARCHAR(512) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_bill_images_bill
    FOREIGN KEY (bill_id) REFERENCES bills(id) ON DELETE CASCADE,
  INDEX idx_bill_images_bill (bill_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS corrections (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  scope ENUM('item_name','merchant') NOT NULL,
  raw_value VARCHAR(255) NOT NULL,
  corrected_value VARCHAR(255) NOT NULL,
  merchant_hint VARCHAR(255) NULL,
  hit_count INT UNSIGNED NOT NULL DEFAULT 1,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_correction (scope, raw_value, merchant_hint),
  INDEX idx_corrections_hits (hit_count)
) ENGINE=InnoDB;
