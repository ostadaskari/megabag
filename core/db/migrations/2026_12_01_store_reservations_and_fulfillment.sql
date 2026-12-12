-- MegaBag Store Orders / product-level reservations.
-- Manual deployment only. Do not execute from the application.
-- Precondition: run against the intended MegaBag schema and inspect existing
-- tables/engines first. This script checks display_lock before adding it.

SET @schema_name = DATABASE();
-- SET @has_display_lock = (
--     SELECT COUNT(*)
--     FROM information_schema.COLUMNS
--     WHERE TABLE_SCHEMA = @schema_name
--       AND TABLE_NAME = 'product_lots'
--       AND COLUMN_NAME = 'display_lock'
-- );
-- SET @display_lock_ddl = IF(
--     @has_display_lock = 0,
--     'ALTER TABLE `product_lots` ADD COLUMN `display_lock` TINYINT(1) NOT NULL DEFAULT 0 AFTER `lock`',
--     'SELECT 1'
-- );
-- PREPARE display_lock_stmt FROM @display_lock_ddl;
-- EXECUTE display_lock_stmt;
-- DEALLOCATE PREPARE display_lock_stmt;

-- -- Preserve the existing lock semantics and initialize locked lots as hidden.
-- UPDATE `product_lots`
-- SET `display_lock` = 1
-- WHERE `lock` = 1 AND `display_lock` <> 1;

CREATE TABLE IF NOT EXISTS `store_orders` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `external_order_id` BIGINT UNSIGNED NOT NULL,
    `order_number` VARCHAR(80) NULL,
    `customer_name` VARCHAR(255) NULL,
    `customer_reference` VARCHAR(255) NULL,
    `payment_method` VARCHAR(32) NOT NULL,
    `payment_state` VARCHAR(32) NOT NULL DEFAULT 'pending',
    `order_state` VARCHAR(32) NOT NULL DEFAULT 'pending',
    `currency` VARCHAR(12) NULL,
    `original_total` DECIMAL(20,2) NULL,
    `refund_status_snapshot` VARCHAR(32) NULL,
    `refund_amount_snapshot` DECIMAL(20,2) NULL,
    `refund_reference_snapshot` VARCHAR(255) NULL,
    `last_synced_at` DATETIME NULL,
    `fulfilled_at` DATETIME NULL,
    `laravel_sync_state` VARCHAR(32) NOT NULL DEFAULT 'pending',
    `last_sync_error` VARCHAR(1000) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_store_orders_external_order` (`external_order_id`),
    KEY `idx_store_orders_state_payment` (`order_state`, `payment_state`),
    KEY `idx_store_orders_number` (`order_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_order_items` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `store_order_id` BIGINT UNSIGNED NOT NULL,
    `external_order_item_id` BIGINT UNSIGNED NOT NULL,
    `product_id` INT NOT NULL,
    `part_number_snapshot` VARCHAR(120) NULL,
    `original_requested_qty` INT UNSIGNED NOT NULL,
    `proposed_qty` INT UNSIGNED NULL,
    `agreed_qty` INT UNSIGNED NOT NULL,
    `fulfilled_qty` INT UNSIGNED NOT NULL DEFAULT 0,
    `unfulfilled_qty` INT UNSIGNED NOT NULL DEFAULT 0,
    `unit_price_snapshot` DECIMAL(20,2) NULL,
    `discount_percent_snapshot` DECIMAL(7,3) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_store_order_items_external_item` (`external_order_item_id`),
    KEY `idx_store_order_items_order_product` (`store_order_id`, `product_id`),
    CONSTRAINT `fk_store_order_items_order` FOREIGN KEY (`store_order_id`) REFERENCES `store_orders` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_reservations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `store_order_id` BIGINT UNSIGNED NOT NULL,
    `external_order_id` BIGINT UNSIGNED NOT NULL,
    `idempotency_key` VARCHAR(191) NOT NULL,
    `state` VARCHAR(32) NOT NULL DEFAULT 'held',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `payment_deadline_at` DATETIME NULL,
    `paid_at` DATETIME NULL,
    `last_reconciled_at` DATETIME NULL,
    `released_at` DATETIME NULL,
    `fulfilled_at` DATETIME NULL,
    `release_reason` VARCHAR(120) NULL,
    `created_by_system` VARCHAR(80) NOT NULL DEFAULT 'shirazchip',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_store_reservations_idempotency` (`idempotency_key`),
    UNIQUE KEY `uq_store_reservations_external_order` (`external_order_id`),
    KEY `idx_store_reservations_expiry` (`state`, `payment_deadline_at`),
    CONSTRAINT `fk_store_reservations_order` FOREIGN KEY (`store_order_id`) REFERENCES `store_orders` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_reservation_items` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `reservation_id` BIGINT UNSIGNED NOT NULL,
    `store_order_item_id` BIGINT UNSIGNED NOT NULL,
    `external_order_item_id` BIGINT UNSIGNED NOT NULL,
    `product_id` INT NOT NULL,
    `qty_reserved` INT UNSIGNED NOT NULL,
    `qty_remaining` INT UNSIGNED NOT NULL,
    `qty_fulfilled` INT UNSIGNED NOT NULL DEFAULT 0,
    `qty_released` INT UNSIGNED NOT NULL DEFAULT 0,
    `qty_canceled` INT UNSIGNED NOT NULL DEFAULT 0,
    `state` VARCHAR(32) NOT NULL DEFAULT 'active',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reservation_item_external_item` (`reservation_id`, `external_order_item_id`),
    KEY `idx_reservation_items_product_state` (`product_id`, `state`, `reservation_id`),
    CONSTRAINT `fk_reservation_items_reservation` FOREIGN KEY (`reservation_id`) REFERENCES `store_reservations` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_reservation_items_order_item` FOREIGN KEY (`store_order_item_id`) REFERENCES `store_order_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_reservation_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `reservation_id` BIGINT UNSIGNED NOT NULL,
    `reservation_item_id` BIGINT UNSIGNED NULL,
    `event_key` VARCHAR(191) NOT NULL,
    `event_type` VARCHAR(48) NOT NULL,
    `qty_delta` INT NOT NULL DEFAULT 0,
    `from_state` VARCHAR(32) NULL,
    `to_state` VARCHAR(32) NULL,
    `reason` VARCHAR(255) NULL,
    `actor_type` VARCHAR(32) NOT NULL,
    `actor_id` BIGINT UNSIGNED NULL,
    `external_reference` VARCHAR(191) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reservation_event_key` (`event_key`),
    KEY `idx_reservation_events_history` (`reservation_id`, `created_at`),
    CONSTRAINT `fk_reservation_events_reservation` FOREIGN KEY (`reservation_id`) REFERENCES `store_reservations` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_reservation_events_item` FOREIGN KEY (`reservation_item_id`) REFERENCES `store_reservation_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_order_agreements` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `store_order_item_id` BIGINT UNSIGNED NOT NULL,
    `proposed_qty` INT UNSIGNED NOT NULL,
    `agreed_qty` INT UNSIGNED NOT NULL,
    `unfulfilled_qty` INT UNSIGNED NOT NULL,
    `operator_id` INT NULL,
    `notes` TEXT NULL,
    `evidence_reference` VARCHAR(255) NULL,
    `idempotency_key` VARCHAR(191) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_store_order_agreement_key` (`idempotency_key`),
    KEY `idx_store_order_agreement_item` (`store_order_item_id`, `created_at`),
    CONSTRAINT `fk_store_order_agreements_item` FOREIGN KEY (`store_order_item_id`) REFERENCES `store_order_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_fulfillments` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `store_order_id` BIGINT UNSIGNED NOT NULL,
    `reservation_id` BIGINT UNSIGNED NOT NULL,
    `idempotency_key` VARCHAR(191) NOT NULL,
    `state` VARCHAR(32) NOT NULL DEFAULT 'committed',
    `operator_id` INT NOT NULL,
    `notes` TEXT NULL,
    `committed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_store_fulfillments_idempotency` (`idempotency_key`),
    KEY `idx_store_fulfillments_order` (`store_order_id`, `committed_at`),
    CONSTRAINT `fk_store_fulfillments_order` FOREIGN KEY (`store_order_id`) REFERENCES `store_orders` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_store_fulfillments_reservation` FOREIGN KEY (`reservation_id`) REFERENCES `store_reservations` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_fulfillment_items` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `fulfillment_id` BIGINT UNSIGNED NOT NULL,
    `store_order_item_id` BIGINT UNSIGNED NOT NULL,
    `reservation_item_id` BIGINT UNSIGNED NOT NULL,
    `product_id` INT NOT NULL,
    `qty_fulfilled` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_fulfillment_item_source` (`fulfillment_id`, `store_order_item_id`),
    KEY `idx_fulfillment_items_reservation_item` (`reservation_item_id`),
    CONSTRAINT `fk_fulfillment_items_fulfillment` FOREIGN KEY (`fulfillment_id`) REFERENCES `store_fulfillments` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_fulfillment_items_order_item` FOREIGN KEY (`store_order_item_id`) REFERENCES `store_order_items` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_fulfillment_items_reservation_item` FOREIGN KEY (`reservation_item_id`) REFERENCES `store_reservation_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_fulfillment_lot_allocations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `fulfillment_item_id` BIGINT UNSIGNED NOT NULL,
    `product_lot_id` INT NOT NULL,
    `qty_issued` INT UNSIGNED NOT NULL,
    `stock_issue_id` INT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_fulfillment_lot_allocation` (`fulfillment_item_id`, `product_lot_id`),
    KEY `idx_fulfillment_allocations_lot` (`product_lot_id`),
    UNIQUE KEY `uq_fulfillment_allocations_stock_issue` (`stock_issue_id`),
    CONSTRAINT `fk_fulfillment_allocations_item` FOREIGN KEY (`fulfillment_item_id`) REFERENCES `store_fulfillment_items` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_inventory_conflicts` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `store_order_id` BIGINT UNSIGNED NULL,
    `reservation_id` BIGINT UNSIGNED NULL,
    `product_id` INT NOT NULL,
    `reserved_qty` INT UNSIGNED NOT NULL,
    `eligible_qty_before` INT UNSIGNED NOT NULL,
    `eligible_qty_after` INT UNSIGNED NOT NULL,
    `cause_type` VARCHAR(48) NOT NULL,
    `cause_id` BIGINT UNSIGNED NULL,
    `state` VARCHAR(32) NOT NULL DEFAULT 'open',
    `resolution_reason` TEXT NULL,
    `resolved_by` INT NULL,
    `resolved_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_inventory_conflicts_open` (`state`, `product_id`, `created_at`),
    CONSTRAINT `fk_inventory_conflicts_order` FOREIGN KEY (`store_order_id`) REFERENCES `store_orders` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_inventory_conflicts_reservation` FOREIGN KEY (`reservation_id`) REFERENCES `store_reservations` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `store_operational_audits` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_key` VARCHAR(191) NOT NULL,
    `actor_id` INT NULL,
    `event_type` VARCHAR(64) NOT NULL,
    `entity_type` VARCHAR(64) NOT NULL,
    `entity_id` BIGINT UNSIGNED NOT NULL,
    `reason` TEXT NULL,
    `details` JSON NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_store_operational_audit_event_key` (`event_key`),
    KEY `idx_store_operational_audits_entity` (`entity_type`, `entity_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One stock issue can represent one physical lot allocation. This supports
-- multiple lot allocations for one product in a single fulfillment.
SET @has_issue_link = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @schema_name AND TABLE_NAME = 'stock_issues'
      AND COLUMN_NAME = 'store_fulfillment_allocation_id'
);
SET @issue_link_ddl = IF(
    @has_issue_link = 0,
    'ALTER TABLE `stock_issues` ADD COLUMN `store_fulfillment_allocation_id` BIGINT UNSIGNED NULL',
    'SELECT 1'
);
PREPARE issue_link_stmt FROM @issue_link_ddl;
EXECUTE issue_link_stmt;
DEALLOCATE PREPARE issue_link_stmt;

SET @has_issue_link_index = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @schema_name AND TABLE_NAME = 'stock_issues'
      AND INDEX_NAME = 'uq_stock_issues_store_fulfillment_allocation'
);
SET @issue_link_index_ddl = IF(
    @has_issue_link_index = 0,
    'ALTER TABLE `stock_issues` ADD UNIQUE KEY `uq_stock_issues_store_fulfillment_allocation` (`store_fulfillment_allocation_id`)',
    'SELECT 1'
);
PREPARE issue_link_index_stmt FROM @issue_link_index_ddl;
EXECUTE issue_link_index_stmt;
DEALLOCATE PREPARE issue_link_index_stmt;
