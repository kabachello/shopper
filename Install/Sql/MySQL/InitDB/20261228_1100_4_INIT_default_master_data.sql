/*
 * Default master data: product categories and shops
 *
 * The first use case targets used cars in Germany, so master data is German.
 * Inserts are idempotent (unique names). DOWN only removes rows, that are
 * not referenced by projects, models, sources or shop offers yet.
 *
 * @author Andrej Kabachnik
 */
-- UP
-- BATCH-DELIMITER /;\R/

-- Product categories
INSERT INTO `product_category` (`name`, `description`)
SELECT 'Auto', 'Gebrauchte und neue PKW'
WHERE NOT EXISTS (SELECT 1 FROM `product_category` WHERE `name` = 'Auto');

-- Shops with offer source prototypes
INSERT INTO `shop` (`name`, `url`, `description`)
SELECT 'Kleinanzeigen', 'https://www.kleinanzeigen.de', 'Kleinanzeigen-Marktplatz (ehemals eBay Kleinanzeigen)'
WHERE NOT EXISTS (SELECT 1 FROM `shop` WHERE `name` = 'Kleinanzeigen');

-- mobile.de blocks automatic imports - shop offers are created manually
INSERT INTO `shop` (`name`, `url`, `description`)
SELECT 'mobile.de', 'https://www.mobile.de', 'Fahrzeugmarkt mobile.de - Angebote werden manuell erfasst'
WHERE NOT EXISTS (SELECT 1 FROM `shop` WHERE `name` = 'mobile.de');

-- DOWN
-- BATCH-DELIMITER /;\R/

DELETE FROM `shop`
WHERE `name` IN ('Kleinanzeigen', 'mobile.de')
  AND NOT EXISTS (SELECT 1 FROM `offer_source` s WHERE s.`shop_id` = `shop`.`id`)
  AND NOT EXISTS (SELECT 1 FROM `shop_offer` o WHERE o.`shop_id` = `shop`.`id`);

DELETE FROM `product_category`
WHERE `name` = 'Auto'
  AND NOT EXISTS (SELECT 1 FROM `project` p WHERE p.`product_category_id` = `product_category`.`id`)
  AND NOT EXISTS (SELECT 1 FROM `product_model` m WHERE m.`product_category_id` = `product_category`.`id`);
