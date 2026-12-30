/*
 * Add a city to offers.
 *
 * Rollback preserves values in trash_city; reapplying restores the column.
 *
 * @author Andrej Kabachnik
 */
-- UP

SET @shopper_city_sql = (
    SELECT CASE
        WHEN EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'offer' AND COLUMN_NAME = 'city'
        ) THEN 'SELECT 1'
        WHEN EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'offer' AND COLUMN_NAME = 'trash_city'
        ) THEN 'ALTER TABLE `offer` CHANGE COLUMN `trash_city` `city`
            varchar(100) DEFAULT NULL AFTER `seller_address`'
        ELSE 'ALTER TABLE `offer` ADD COLUMN `city`
            varchar(100) DEFAULT NULL AFTER `seller_address`'
    END
);
PREPARE shopper_city_stmt FROM @shopper_city_sql;
EXECUTE shopper_city_stmt;
DEALLOCATE PREPARE shopper_city_stmt;

-- DOWN

SET @shopper_city_sql = (
    SELECT IF(EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'offer' AND COLUMN_NAME = 'city'
    ), 'ALTER TABLE `offer` CHANGE COLUMN `city` `trash_city`
        varchar(100) DEFAULT NULL
        COMMENT ''Originally city; preserved when reverting offer city migration''',
        'SELECT 1')
);
PREPARE shopper_city_stmt FROM @shopper_city_sql;
EXECUTE shopper_city_stmt;
DEALLOCATE PREPARE shopper_city_stmt;
