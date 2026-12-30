/*
 * Add category-specific instructions for offer enrichment.
 *
 * Rollback preserves instructions; reapplying restores them.
 *
 * @author Andrej Kabachnik
 */
-- UP

SET @shopper_category_sql = (
    SELECT CASE
        WHEN EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'product_category'
                AND COLUMN_NAME = 'offer_enrichment_instructions'
        ) THEN 'SELECT 1'
        WHEN EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'product_category'
                AND COLUMN_NAME = 'trash_offer_enrichment_instructions'
        ) THEN 'ALTER TABLE `product_category` CHANGE COLUMN
            `trash_offer_enrichment_instructions`
            `offer_enrichment_instructions` longtext DEFAULT NULL'
        ELSE 'ALTER TABLE `product_category`
            ADD COLUMN `offer_enrichment_instructions` longtext DEFAULT NULL'
    END
);
PREPARE shopper_category_stmt FROM @shopper_category_sql;
EXECUTE shopper_category_stmt;
DEALLOCATE PREPARE shopper_category_stmt;

-- DOWN

SET @shopper_category_sql = (
    SELECT IF(EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'product_category'
            AND COLUMN_NAME = 'offer_enrichment_instructions'
    ), 'ALTER TABLE `product_category` CHANGE COLUMN
        `offer_enrichment_instructions`
        `trash_offer_enrichment_instructions` longtext DEFAULT NULL
        COMMENT ''Category enrichment instructions preserved on rollback''',
        'SELECT 1')
);
PREPARE shopper_category_stmt FROM @shopper_category_sql;
EXECUTE shopper_category_stmt;
DEALLOCATE PREPARE shopper_category_stmt;
