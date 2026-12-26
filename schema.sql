-- Sri Mandoth Jewellers — Hostinger MySQL Schema
-- Import this file into your Hostinger MySQL database via phpMyAdmin.

CREATE TABLE IF NOT EXISTS users (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(64) NOT NULL UNIQUE,
    display_name VARCHAR(120) NOT NULL DEFAULT '',
    role VARCHAR(16) NOT NULL DEFAULT 'EMPLOYEE',
    password_hash VARCHAR(128) NOT NULL,
    password_version INT NOT NULL DEFAULT 1,
    can_customer_order TINYINT(1) NOT NULL DEFAULT 1,
    can_manufacturer_order TINYINT(1) NOT NULL DEFAULT 0,
    can_order_logs TINYINT(1) NOT NULL DEFAULT 0,
    can_customer_estimate TINYINT(1) NOT NULL DEFAULT 0,
    can_edit_catalog TINYINT(1) NOT NULL DEFAULT 0,
    device_code VARCHAR(16) NOT NULL DEFAULT '',
    updated_at BIGINT NOT NULL DEFAULT 0,
    deleted_at BIGINT NULL DEFAULT NULL,
    INDEX idx_users_updated (updated_at),
    INDEX idx_users_deleted (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
    code VARCHAR(64) PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    factory VARCHAR(120) NOT NULL DEFAULT 'Unassigned',
    weights_json TEXT NOT NULL,
    image_file VARCHAR(120) NOT NULL DEFAULT '',
    updated_at BIGINT NOT NULL DEFAULT 0,
    INDEX idx_products_factory (factory),
    INDEX idx_products_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_orders (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    order_uuid VARCHAR(64) NOT NULL UNIQUE,
    order_no VARCHAR(64) NOT NULL,
    customer_name VARCHAR(255) NOT NULL,
    customer_phone VARCHAR(64) NOT NULL DEFAULT '',
    notes TEXT NOT NULL,
    order_date CHAR(10) NOT NULL,
    order_time CHAR(5) NOT NULL DEFAULT '00:00',
    total_weight DOUBLE NOT NULL DEFAULT 0,
    created_by VARCHAR(120) NOT NULL DEFAULT '',
    updated_by VARCHAR(120) NOT NULL DEFAULT '',
    device_code VARCHAR(32) NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    deleted_at BIGINT NULL DEFAULT NULL,
    INDEX idx_co_date_time (order_date, order_time),
    INDEX idx_co_order_no (order_no),
    INDEX idx_co_customer (customer_name),
    INDEX idx_co_updated (updated_at),
    INDEX idx_co_deleted (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_order_items (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT NOT NULL,
    sl_no INT NOT NULL,
    product_code VARCHAR(64) NOT NULL,
    product_name VARCHAR(255) NOT NULL,
    factory VARCHAR(120) NOT NULL DEFAULT 'Unassigned',
    weight DOUBLE NOT NULL DEFAULT 0,
    quantity INT NOT NULL DEFAULT 1,
    purity VARCHAR(16) NOT NULL DEFAULT '92.5%',
    total_weight DOUBLE NOT NULL DEFAULT 0,
    image_file VARCHAR(120) NOT NULL DEFAULT '',
    compiled_mo_no VARCHAR(64) NOT NULL DEFAULT '',
    remarks TEXT NOT NULL,
    INDEX idx_coi_order (order_id),
    INDEX idx_coi_factory (factory),
    CONSTRAINT fk_coi_order FOREIGN KEY (order_id) REFERENCES customer_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS manufacturer_orders (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    order_uuid VARCHAR(64) NOT NULL UNIQUE,
    order_no VARCHAR(64) NOT NULL,
    factory_name VARCHAR(120) NOT NULL,
    order_date CHAR(10) NOT NULL,
    source_dates TEXT NOT NULL,
    notes TEXT NOT NULL,
    total_weight DOUBLE NOT NULL DEFAULT 0,
    created_by VARCHAR(120) NOT NULL DEFAULT '',
    updated_by VARCHAR(120) NOT NULL DEFAULT '',
    device_code VARCHAR(32) NOT NULL DEFAULT '',
    created_at BIGINT NOT NULL DEFAULT 0,
    updated_at BIGINT NOT NULL DEFAULT 0,
    deleted_at BIGINT NULL DEFAULT NULL,
    INDEX idx_mo_date (order_date),
    INDEX idx_mo_factory (factory_name),
    INDEX idx_mo_updated (updated_at),
    INDEX idx_mo_deleted (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS manufacturer_order_items (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT NOT NULL,
    sl_no INT NOT NULL,
    product_code VARCHAR(64) NOT NULL,
    product_name VARCHAR(255) NOT NULL,
    weight DOUBLE NOT NULL DEFAULT 0,
    quantity INT NOT NULL DEFAULT 1,
    purity VARCHAR(16) NOT NULL DEFAULT '92.5%',
    total_weight DOUBLE NOT NULL DEFAULT 0,
    image_file VARCHAR(120) NOT NULL DEFAULT '',
    source_order_nos TEXT NOT NULL,
    remarks TEXT NOT NULL,
    INDEX idx_moi_order (order_id),
    CONSTRAINT fk_moi_order FOREIGN KEY (order_id) REFERENCES manufacturer_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sync_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(64) NOT NULL DEFAULT '',
    employee_name VARCHAR(120) NOT NULL DEFAULT '',
    device_code VARCHAR(32) NOT NULL DEFAULT '',
    sync_type VARCHAR(32) NOT NULL DEFAULT 'auto',
    pushed_count INT NOT NULL DEFAULT 0,
    pulled_count INT NOT NULL DEFAULT 0,
    synced_at BIGINT NOT NULL DEFAULT 0,
    INDEX idx_sync_logs_time (synced_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exception_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    entity_type VARCHAR(32) NOT NULL,
    entity_ref VARCHAR(64) NOT NULL,
    entity_uuid VARCHAR(64) NOT NULL DEFAULT '',
    action VARCHAR(48) NOT NULL,
    changes_json MEDIUMTEXT NOT NULL,
    reason_note TEXT NOT NULL,
    admin_user VARCHAR(120) NOT NULL DEFAULT 'Admin',
    created_at BIGINT NOT NULL DEFAULT 0,
    INDEX idx_exc_created (created_at),
    INDEX idx_exc_ref (entity_ref),
    INDEX idx_exc_type (entity_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
