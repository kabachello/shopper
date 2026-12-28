/*
 * Initial tables for projects: project, requirements, criteria, offer sources
 *
 * A project describes what to buy. Requirements become custom attributes of
 * offers (and optionally product models), criteria are used to score offers
 * and offer sources are saved searches, that are monitored automatically.
 *
 * @author Andrej Kabachnik
 */
-- UP

-- Projects: what the user wants to buy
CREATE TABLE IF NOT EXISTS `project` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  -- Owner of the project - for future multi-user support
  `user_oid` binary(16) DEFAULT NULL,
  `name` varchar(200) NOT NULL,
  -- Main part of the agent instructions: what exactly the user wants
  `description` text,
  -- Language for AI answers and generated texts (e.g. `de`)
  `language` varchar(10) DEFAULT NULL,
  -- Default category for product models created by agents
  `product_category_id` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `FK_project_product_category` FOREIGN KEY (`product_category_id`)
    REFERENCES `product_category` (`id`)
);

-- Requirements: custom attributes of offers to be filled by AI
CREATE TABLE IF NOT EXISTS `project_requirement` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `project_id` int NOT NULL,
  `name` varchar(100) NOT NULL,
  `description` text,
  -- Key of the JSON property in `requirements_json` of offers and models
  `alias` varchar(50) NOT NULL,
  -- Type model of the custom attribute: Text, Number, Integer, Boolean, etc.
  `data_type` varchar(20) NOT NULL DEFAULT 'Text',
  -- Condition to be met, e.g. `== 1` or `> 120`. Empty = not ranked.
  `condition_expr` varchar(200) DEFAULT NULL,
  `weight` tinyint NOT NULL DEFAULT 2,
  `sorter` int DEFAULT NULL,
  -- Comma separated list of attribute group aliases
  `attribute_groups` varchar(400) DEFAULT NULL,
  -- 1 = this requirement is a property of the product model too
  `model_property_flag` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  CONSTRAINT `UQ_project_requirement_alias` UNIQUE (`project_id`, `alias`),
  CONSTRAINT `FK_project_requirement_project` FOREIGN KEY (`project_id`)
    REFERENCES `project` (`id`)
);

-- Criteria: weighted rating criteria to score offers
CREATE TABLE IF NOT EXISTS `project_criteria` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `project_id` int NOT NULL,
  `name` varchar(100) NOT NULL,
  `description` text,
  `weight` tinyint NOT NULL DEFAULT 2,
  `sorter` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `FK_project_criteria_project` FOREIGN KEY (`project_id`)
    REFERENCES `project` (`id`)
);

-- Offer sources: saved searches, that are monitored by prototypes
CREATE TABLE IF NOT EXISTS `offer_source` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `project_id` int NOT NULL,
  `shop_id` int NOT NULL,
  `name` varchar(200) NOT NULL,
  `description` text,
  -- Path to the PHP prototype class (e.g. `kabachello/shopper/...php`)
  `prototype_path` varchar(400) NOT NULL,
  -- Configuration of the prototype: search URL, limits, etc.
  `uxon_config` longtext,
  `disabled_flag` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  CONSTRAINT `FK_offer_source_project` FOREIGN KEY (`project_id`)
    REFERENCES `project` (`id`),
  CONSTRAINT `FK_offer_source_shop` FOREIGN KEY (`shop_id`)
    REFERENCES `shop` (`id`)
);

-- DOWN

DROP TABLE IF EXISTS `offer_source`;
DROP TABLE IF EXISTS `project_criteria`;
DROP TABLE IF EXISTS `project_requirement`;
DROP TABLE IF EXISTS `project`;
