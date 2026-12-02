-- ---------------------------------------------------------------------------
-- Commodity cycles priced up front by the Store Officer + store inventory
-- Same as migration 2026_12_02_000001_a_add_commodity_inventory
--
-- HOW TO RUN: phpMyAdmin -> select the site's database -> SQL tab ->
-- paste everything below -> Go.  Run it ONCE only.
-- ---------------------------------------------------------------------------

-- 1. Cycles on the new flow. Cycles still open, or closed but not yet priced,
--    move to it; cycles already past pricing finish the old way.
ALTER TABLE `commodity_cycles`
    ADD COLUMN `uses_inventory` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`;

UPDATE `commodity_cycles` SET `uses_inventory` = 1 WHERE `status` IN ('open', 'requests_closed');

-- 2. A price is for one unit of an item (e.g. Full bag / Half bag).
ALTER TABLE `commodity_cycle_prices`
    ADD COLUMN `unit` VARCHAR(255) NULL DEFAULT NULL AFTER `commodity_item_id`;

-- 3. The store inventory ledger.
CREATE TABLE `commodity_stock_movements` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `commodity_cycle_id` BIGINT UNSIGNED NOT NULL,
    `commodity_item_id` BIGINT UNSIGNED NOT NULL,
    `unit` VARCHAR(255) NOT NULL,
    `type` VARCHAR(255) NOT NULL,
    `quantity` DECIMAL(10,2) NOT NULL,
    `unit_cost` DECIMAL(14,2) NULL DEFAULT NULL,
    `reference` VARCHAR(255) NULL DEFAULT NULL,
    `note` TEXT NULL DEFAULT NULL,
    `commodity_request_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `related_cycle_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `occurred_on` DATE NOT NULL,
    `recorded_by` BIGINT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP NULL DEFAULT NULL,
    `updated_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `csm_cycle_item_unit_idx` (`commodity_cycle_id`, `commodity_item_id`, `unit`),
    KEY `commodity_stock_movements_commodity_item_id_foreign` (`commodity_item_id`),
    KEY `commodity_stock_movements_commodity_request_id_foreign` (`commodity_request_id`),
    KEY `commodity_stock_movements_related_cycle_id_foreign` (`related_cycle_id`),
    KEY `commodity_stock_movements_recorded_by_foreign` (`recorded_by`),
    CONSTRAINT `commodity_stock_movements_commodity_cycle_id_foreign`
        FOREIGN KEY (`commodity_cycle_id`) REFERENCES `commodity_cycles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `commodity_stock_movements_commodity_item_id_foreign`
        FOREIGN KEY (`commodity_item_id`) REFERENCES `commodity_items` (`id`),
    CONSTRAINT `commodity_stock_movements_commodity_request_id_foreign`
        FOREIGN KEY (`commodity_request_id`) REFERENCES `commodity_requests` (`id`) ON DELETE SET NULL,
    CONSTRAINT `commodity_stock_movements_related_cycle_id_foreign`
        FOREIGN KEY (`related_cycle_id`) REFERENCES `commodity_cycles` (`id`) ON DELETE SET NULL,
    CONSTRAINT `commodity_stock_movements_recorded_by_foreign`
        FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Permissions.
INSERT IGNORE INTO `permissions` (`name`, `guard_name`, `created_at`, `updated_at`) VALUES
    ('manage_commodity_inventory', 'web', NOW(), NOW()),
    ('view_commodity_inventory', 'web', NOW(), NOW()),
    ('price_commodity_cycle', 'web', NOW(), NOW()),
    ('manage_commodity_catalogue', 'web', NOW(), NOW());

-- Store Officer: prices, catalogue units, and runs the inventory.
-- Chairman and Secretary: can view the inventory. Super Admin: everything.
INSERT IGNORE INTO `role_has_permissions` (`permission_id`, `role_id`)
SELECT p.`id`, r.`id`
FROM `permissions` p
JOIN `roles` r ON r.`guard_name` = 'web'
WHERE p.`guard_name` = 'web' AND (
       (r.`name` = 'store_officer' AND p.`name` IN ('manage_commodity_inventory', 'view_commodity_inventory', 'price_commodity_cycle', 'manage_commodity_catalogue'))
    OR (r.`name` IN ('chairman', 'secretary') AND p.`name` = 'view_commodity_inventory')
    OR (r.`name` = 'super_admin' AND p.`name` IN ('manage_commodity_inventory', 'view_commodity_inventory'))
);

-- Pricing moves from the Secretary to the Store Officer.
DELETE rp FROM `role_has_permissions` rp
JOIN `roles` r ON r.`id` = rp.`role_id`
JOIN `permissions` p ON p.`id` = rp.`permission_id`
WHERE r.`name` = 'secretary' AND p.`name` = 'price_commodity_cycle';

-- 5. Record the migration as done, so a later `php artisan migrate` skips it.
INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_02_000001_a_add_commodity_inventory', COALESCE(MAX(`batch`), 0) + 1
FROM `migrations`
WHERE NOT EXISTS (
    SELECT 1 FROM `migrations` WHERE `migration` = '2026_12_02_000001_a_add_commodity_inventory'
);

-- 6. Clear the cached permissions so the new menus show immediately.
DELETE FROM `cache` WHERE `key` LIKE '%spatie.permission.cache%';

-- Check: who can do what with commodities now.
SELECT r.`name` AS `role`, p.`name` AS `permission`
FROM `role_has_permissions` rp
JOIN `roles` r ON r.`id` = rp.`role_id`
JOIN `permissions` p ON p.`id` = rp.`permission_id`
WHERE p.`name` IN ('manage_commodity_inventory', 'view_commodity_inventory', 'price_commodity_cycle', 'manage_commodity_catalogue')
ORDER BY p.`name`, r.`name`;
