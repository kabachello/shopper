/*
 * Store requirement values, fulfilment and user overrides per offer.
 *
 * Legacy JSON is retained for recovery; existing values are copied without
 * inventing fulfilment scores. NULL scores mean unknown (ranked as 25%).
 *
 * @author Andrej Kabachnik
 */
-- UP

-- Group requirements independently of custom-attribute display groups.
ALTER TABLE `project_requirement`
  ADD COLUMN `group` varchar(100) DEFAULT NULL;

-- One assessment per offer and project requirement, including unknowns.
CREATE TABLE `offer_requirement_score` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `offer_id` int NOT NULL,
  `project_requirement_id` int NOT NULL,
  `value` text,
  `score` decimal(5,2) DEFAULT NULL,
  `comment` text,
  `feedback` text,
  PRIMARY KEY (`id`),
  CONSTRAINT `UQ_offer_requirement_score`
    UNIQUE (`offer_id`, `project_requirement_id`),
  CONSTRAINT `CHK_offer_requirement_score`
    CHECK (`score` IS NULL OR (`score` >= 0 AND `score` <= 100)),
  CONSTRAINT `FK_offer_requirement_score_offer` FOREIGN KEY (`offer_id`)
    REFERENCES `offer` (`id`),
  CONSTRAINT `FK_offer_requirement_score_requirement`
    FOREIGN KEY (`project_requirement_id`)
    REFERENCES `project_requirement` (`id`)
);

-- Include every requirement, preserving false, zero and unknown distinctly.
INSERT INTO `offer_requirement_score`
  (`offer_id`, `project_requirement_id`, `value`)
SELECT o.id, r.id,
  CASE JSON_TYPE(JSON_EXTRACT(
    NULLIF(o.requirements_json, ''), CONCAT('$.', JSON_QUOTE(r.alias))))
    WHEN 'NULL' THEN NULL
    WHEN 'BOOLEAN' THEN CASE JSON_UNQUOTE(JSON_EXTRACT(
      NULLIF(o.requirements_json, ''), CONCAT('$.', JSON_QUOTE(r.alias))))
      WHEN 'true' THEN '1'
      ELSE '0'
    END
    ELSE JSON_UNQUOTE(JSON_EXTRACT(
      NULLIF(o.requirements_json, ''), CONCAT('$.', JSON_QUOTE(r.alias))))
  END
FROM `offer` o
INNER JOIN `project_requirement` r ON r.project_id = o.project_id;

-- DOWN

-- Preserve assessments and grouping when reverting the schema.
-- MyISAM installations ignore foreign keys; only drop those actually created.
SET @shopper_drop_fk = IF(
  EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'offer_requirement_score'
      AND CONSTRAINT_NAME = 'FK_offer_requirement_score_offer'),
  'ALTER TABLE `offer_requirement_score` DROP FOREIGN KEY `FK_offer_requirement_score_offer`',
  'DO 0');
PREPARE shopper_drop_fk FROM @shopper_drop_fk;
EXECUTE shopper_drop_fk;
DEALLOCATE PREPARE shopper_drop_fk;
SET @shopper_drop_fk = IF(
  EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'offer_requirement_score'
      AND CONSTRAINT_NAME = 'FK_offer_requirement_score_requirement'),
  'ALTER TABLE `offer_requirement_score` DROP FOREIGN KEY `FK_offer_requirement_score_requirement`',
  'DO 0');
PREPARE shopper_drop_fk FROM @shopper_drop_fk;
EXECUTE shopper_drop_fk;
DEALLOCATE PREPARE shopper_drop_fk;
-- Release the schema-wide check name before keeping the table as trash.
SET @shopper_drop_check = IF(
  EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'offer_requirement_score'
      AND CONSTRAINT_NAME = 'CHK_offer_requirement_score'
      AND CONSTRAINT_TYPE = 'CHECK'),
  IF(LOCATE('MariaDB', VERSION()) > 0,
    'ALTER TABLE `offer_requirement_score` DROP CONSTRAINT `CHK_offer_requirement_score`',
    'ALTER TABLE `offer_requirement_score` DROP CHECK `CHK_offer_requirement_score`'),
  'DO 0');
PREPARE shopper_drop_check FROM @shopper_drop_check;
EXECUTE shopper_drop_check;
DEALLOCATE PREPARE shopper_drop_check;
RENAME TABLE `offer_requirement_score` TO `trash_offer_requirement_score`;
ALTER TABLE `project_requirement`
  CHANGE COLUMN `group` `trash_group` varchar(100) DEFAULT NULL
  COMMENT 'Former requirement group, retained on migration rollback';
