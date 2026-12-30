/*
 * Distinguish product model revisions independently of technical variants.
 *
 * Existing models keep an unknown revision. Rollback preserves revisions.
 *
 * @author Andrej Kabachnik
 */
-- UP

SET @shopper_revision_sql = (
    SELECT CASE
        WHEN EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'product_model'
                AND COLUMN_NAME = 'model_revision'
        ) THEN 'SELECT 1'
        WHEN EXISTS (
            SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'product_model'
                AND COLUMN_NAME = 'trash_model_revision'
        ) THEN 'ALTER TABLE `product_model` CHANGE COLUMN
            `trash_model_revision` `model_revision` varchar(100) DEFAULT NULL'
        ELSE 'ALTER TABLE `product_model`
            ADD COLUMN `model_revision` varchar(100) DEFAULT NULL'
    END
);
PREPARE shopper_revision_stmt FROM @shopper_revision_sql;
EXECUTE shopper_revision_stmt;
DEALLOCATE PREPARE shopper_revision_stmt;

-- DOWN

SET @shopper_revision_sql = (
    SELECT IF(EXISTS (
        SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'product_model'
            AND COLUMN_NAME = 'model_revision'
    ), 'ALTER TABLE `product_model` CHANGE COLUMN `model_revision`
        `trash_model_revision` varchar(100) DEFAULT NULL
        COMMENT ''Model revision preserved on rollback''',
        'SELECT 1')
);
PREPARE shopper_revision_stmt FROM @shopper_revision_sql;
EXECUTE shopper_revision_stmt;
DEALLOCATE PREPARE shopper_revision_stmt;
