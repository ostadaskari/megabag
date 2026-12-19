-- MegaBag store-order coordinator additions.
-- Manual deployment only. Review the live schema, existing indexes, and engines
-- before applying. This file is intentionally not executed by the application.
ALTER TABLE `store_orders`
    ADD COLUMN `payment_decision_version` INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN `payment_decision_state` VARCHAR(32) NOT NULL DEFAULT 'undecided',
    ADD COLUMN `payment_attempt_id` BIGINT UNSIGNED NULL,
    ADD COLUMN `payment_attempt_state` VARCHAR(32) NULL,
    ADD COLUMN `last_payment_check_at` DATETIME NULL,
    ADD COLUMN `last_payment_error` VARCHAR(1000) NULL;

-- A released generation remains in history. A later authorized retry can create
-- a new reservation generation for the same external order.
ALTER TABLE `store_reservations`
    DROP INDEX `uq_store_reservations_external_order`,
    ADD COLUMN `generation` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `external_order_id`,
    ADD UNIQUE KEY `uq_store_reservation_order_generation` (`external_order_id`, `generation`),
    ADD KEY `idx_store_reservation_order_state_generation` (`store_order_id`, `state`, `generation`);

CREATE TABLE `store_order_command_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_key` VARCHAR(191) NOT NULL,
    `store_order_id` BIGINT UNSIGNED NOT NULL,
    `payment_attempt_id` BIGINT UNSIGNED NOT NULL,
    `decision_version` INT UNSIGNED NOT NULL,
    `decision` VARCHAR(32) NOT NULL,
    `result` VARCHAR(48) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_store_order_command_event_key` (`event_key`),
    UNIQUE KEY `uq_store_order_command_version` (`store_order_id`, `decision_version`),
    KEY `idx_store_order_command_history` (`store_order_id`, `created_at`),
    CONSTRAINT `fk_store_order_command_event_order` FOREIGN KEY (`store_order_id`) REFERENCES `store_orders` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
