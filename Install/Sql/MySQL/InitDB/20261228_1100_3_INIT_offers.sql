/*
 * Initial tables for offers and their analysis
 *
 * Shop offers are local snapshots of ads in shops - either imported by offer
 * sources or created manually. They are combined into offers, which are then
 * analysed and scored by AI agents.
 *
 * Images belong to shop offers (`shop_offer_id`) and are linked to the
 * combined offer via `offer_id` once the offer is constructed.
 *
 * @author Andrej Kabachnik
 */
-- UP

-- Product models: knowledge base of concrete models per project
CREATE TABLE IF NOT EXISTS `product_model` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `project_id` int NOT NULL,
  -- Unique identifier within the category - e.g. `<hsn>/<tsn>` for cars
  `model_number` varchar(50) DEFAULT NULL,
  `model_name` varchar(100) NOT NULL,
  `model_suffix` varchar(200) DEFAULT NULL,
  `product_category_id` int DEFAULT NULL,
  `manufacturer_id` int DEFAULT NULL,
  `manufactured_from_year` smallint DEFAULT NULL,
  `manufactured_to_year` smallint DEFAULT NULL,
  -- Values of requirements marked as model properties
  `properties_json` longtext,
  -- AI analysis
  `summary` text,
  `verdict` text,
  `relevance` tinyint DEFAULT NULL,
  `risks` text,
  `notes` longtext,
  PRIMARY KEY (`id`),
  CONSTRAINT `FK_product_model_project` FOREIGN KEY (`project_id`)
    REFERENCES `project` (`id`),
  CONSTRAINT `FK_product_model_category` FOREIGN KEY (`product_category_id`)
    REFERENCES `product_category` (`id`),
  CONSTRAINT `FK_product_model_manufacturer` FOREIGN KEY (`manufacturer_id`)
    REFERENCES `manufacturer` (`id`)
);

-- Offers: unified buying opportunities combined from shop offers
CREATE TABLE IF NOT EXISTS `offer` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `project_id` int NOT NULL,
  `name` varchar(400) NOT NULL,
  `description` longtext,
  `product_model_id` int DEFAULT NULL,
  `seller_name` varchar(200) DEFAULT NULL,
  `seller_address` varchar(400) DEFAULT NULL,
  `price` decimal(12,2) DEFAULT NULL,
  -- 10 active, 20 irrelevant, 50 analysed, 80 rejected, 100 obsolete
  `status` smallint NOT NULL DEFAULT 10,
  -- Values of project requirements (custom attributes)
  `requirements_json` longtext,
  -- AI analysis
  `summary` text,
  `risks` text,
  -- User feedback for the agents
  `feedback` text,
  PRIMARY KEY (`id`),
  KEY `IDX_offer_project_status` (`project_id`, `status`),
  CONSTRAINT `FK_offer_project` FOREIGN KEY (`project_id`)
    REFERENCES `project` (`id`),
  CONSTRAINT `FK_offer_product_model` FOREIGN KEY (`product_model_id`)
    REFERENCES `product_model` (`id`)
);

-- Shop offers: local snapshots of ads in shops
CREATE TABLE IF NOT EXISTS `shop_offer` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `project_id` int NOT NULL,
  -- Empty for manually created shop offers
  `offer_source_id` int DEFAULT NULL,
  `shop_id` int NOT NULL,
  `created_by_flow_run_oid` binary(16) DEFAULT NULL,
  `modified_by_flow_run_oid` binary(16) DEFAULT NULL,
  -- Identifier of the ad in the shop - not unique: ads may change
  `ad_no` varchar(100) DEFAULT NULL,
  `url` varchar(1000) DEFAULT NULL,
  `price` decimal(12,2) DEFAULT NULL,
  `seller_name` varchar(200) DEFAULT NULL,
  `seller_address` varchar(400) DEFAULT NULL,
  `title` varchar(400) DEFAULT NULL,
  -- Original text of the ad as-is (or pasted manually)
  `description` longtext,
  -- Structured properties from the shop as-is
  `metadata_json` longtext,
  -- 10 imported, 20 offer update failed, 30 offer updated,
  -- 60 requirements analysed, 70 analysis failed, 100 processed
  `status` smallint NOT NULL DEFAULT 10,
  -- Last time the ad was found in its offer source
  `last_seen_on` datetime DEFAULT NULL,
  `offer_id` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_shop_offer_ad_no` (`project_id`, `shop_id`, `ad_no`),
  KEY `IDX_shop_offer_status` (`status`),
  CONSTRAINT `FK_shop_offer_project` FOREIGN KEY (`project_id`)
    REFERENCES `project` (`id`),
  CONSTRAINT `FK_shop_offer_offer_source` FOREIGN KEY (`offer_source_id`)
    REFERENCES `offer_source` (`id`),
  CONSTRAINT `FK_shop_offer_shop` FOREIGN KEY (`shop_id`)
    REFERENCES `shop` (`id`),
  CONSTRAINT `FK_shop_offer_offer` FOREIGN KEY (`offer_id`)
    REFERENCES `offer` (`id`)
);

-- Images of shop offers, linked to the combined offer
CREATE TABLE IF NOT EXISTS `offer_image` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `shop_offer_id` int NOT NULL,
  `offer_id` int DEFAULT NULL,
  `image_url` varchar(1000) NOT NULL,
  `sorter` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `FK_offer_image_shop_offer` FOREIGN KEY (`shop_offer_id`)
    REFERENCES `shop_offer` (`id`),
  CONSTRAINT `FK_offer_image_offer` FOREIGN KEY (`offer_id`)
    REFERENCES `offer` (`id`)
);

-- Scores of offers per project criteria
CREATE TABLE IF NOT EXISTS `offer_score` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `offer_id` int NOT NULL,
  `criteria_id` int NOT NULL,
  -- Percentage from 0 to 100
  `score` decimal(5,2) DEFAULT NULL,
  -- Explanation of the score by the AI
  `reasoning` text,
  -- User feedback to this particular score
  `feedback` text,
  PRIMARY KEY (`id`),
  CONSTRAINT `UQ_offer_score_criteria` UNIQUE (`offer_id`, `criteria_id`),
  CONSTRAINT `FK_offer_score_offer` FOREIGN KEY (`offer_id`)
    REFERENCES `offer` (`id`),
  CONSTRAINT `FK_offer_score_criteria` FOREIGN KEY (`criteria_id`)
    REFERENCES `project_criteria` (`id`)
);

-- AI conversations about offers (conversations live in the model DB)
CREATE TABLE IF NOT EXISTS `offer_conversation` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `offer_id` int NOT NULL,
  `ai_conversation_oid` binary(16) NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `UQ_offer_conversation` UNIQUE (`offer_id`, `ai_conversation_oid`),
  CONSTRAINT `FK_offer_conversation_offer` FOREIGN KEY (`offer_id`)
    REFERENCES `offer` (`id`)
);

-- Communication with sellers
CREATE TABLE IF NOT EXISTS `offer_message` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `offer_id` int NOT NULL,
  -- Empty = draft
  `sent_on` datetime DEFAULT NULL,
  -- `in` or `out`
  `direction` varchar(3) NOT NULL DEFAULT 'out',
  -- `email`, `in-app`, etc.
  `channel` varchar(20) DEFAULT NULL,
  `subject` varchar(400) DEFAULT NULL,
  `body` longtext,
  PRIMARY KEY (`id`),
  CONSTRAINT `FK_offer_message_offer` FOREIGN KEY (`offer_id`)
    REFERENCES `offer` (`id`)
);

-- DOWN

DROP TABLE IF EXISTS `offer_message`;
DROP TABLE IF EXISTS `offer_conversation`;
DROP TABLE IF EXISTS `offer_score`;
DROP TABLE IF EXISTS `offer_image`;
DROP TABLE IF EXISTS `shop_offer`;
DROP TABLE IF EXISTS `offer`;
DROP TABLE IF EXISTS `product_model`;
