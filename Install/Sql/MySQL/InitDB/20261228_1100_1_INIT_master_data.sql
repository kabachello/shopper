/*
 * Initial tables for master data: product categories, shops and manufacturers
 *
 * All tables share the structure of the `shopper_base` meta object: integer
 * auto-increment `id`, timestamps and binary user UIDs.
 *
 * @author Andrej Kabachnik
 */
-- UP

-- Product categories: car, TV, insurance, etc.
CREATE TABLE IF NOT EXISTS `product_category` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `name` varchar(100) NOT NULL,
  `description` text,
  PRIMARY KEY (`id`),
  CONSTRAINT `UQ_product_category_name` UNIQUE (`name`)
);

-- Shops and market places to monitor
CREATE TABLE IF NOT EXISTS `shop` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `name` varchar(100) NOT NULL,
  `url` varchar(400) DEFAULT NULL,
  `description` text,
  PRIMARY KEY (`id`),
  CONSTRAINT `UQ_shop_name` UNIQUE (`name`)
);

-- Manufacturers of product models
CREATE TABLE IF NOT EXISTS `manufacturer` (
  `id` int NOT NULL AUTO_INCREMENT,
  `created_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `modified_on` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by_user_oid` binary(16) DEFAULT NULL,
  `modified_by_user_oid` binary(16) DEFAULT NULL,
  `name` varchar(100) NOT NULL,
  `description` text,
  PRIMARY KEY (`id`),
  CONSTRAINT `UQ_manufacturer_name` UNIQUE (`name`)
);

-- DOWN

DROP TABLE IF EXISTS `manufacturer`;
DROP TABLE IF EXISTS `shop`;
DROP TABLE IF EXISTS `product_category`;
