/*
 * Short name for project requirements
 *
 * Used as abbreviation of the custom attributes generated from requirements
 * - e.g. for narrow table column headers: `PS` instead of `Leistung (PS)`.
 *
 * @author Andrej Kabachnik
 */
-- UP

ALTER TABLE `project_requirement`
    ADD COLUMN `name_short` varchar(20) DEFAULT NULL AFTER `name`;

-- DOWN

ALTER TABLE `project_requirement`
    DROP COLUMN `name_short`;
