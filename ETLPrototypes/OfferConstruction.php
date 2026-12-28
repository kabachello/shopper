<?php
namespace kabachello\Shopper\ETLPrototypes;

use axenox\ETL\Interfaces\ETLStepDataInterface;
use exface\Core\DataTypes\MessageTypeDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use kabachello\Shopper\Common\ETL\AbstractShopperStep;
use kabachello\Shopper\Common\OfferSources\AbstractOfferSource;

/**
 * Combines shop offers into offers - one offer for every buying opportunity even if listed in multiple shops
 * 
 * This is the second step of the Shopper offer flow. Use `kabachello.Shopper.shop_offer` as from-object and 
 * `kabachello.Shopper.offer` as to-object. The step processes all shop offers in status `10 imported` or
 * `20 offer update failed` - imported by offer sources or created manually:
 * 
 * 1. If the shop offer has no ad number, it is derived from its URL if possible (e.g. for manual shop offers)
 * 2. If the shop offer is not linked to an offer yet, the step looks for an existing offer of the same project:
 *      - an offer of another shop offer with the same shop and ad number (a previous version of the same ad)
 *      - an offer with the same title and the same seller address (or seller name if no address is known) - unless 
 *      that offer already has a different ad in the same shop, that is still listed (dealers often list multiple 
 *      similar items with identical titles)
 *      - if nothing is found, a new offer is created
 * 3. The global fields of the offer are merged: the price is always taken from the latest shop offer, while
 * name, description and seller data are only filled if empty (or if the new description is longer)
 * 4. The images of the shop offer are linked to the offer
 * 5. The shop offer gets status `30 offer updated` (or `20 offer update failed` on errors)
 * 
 * Finally, offers are marked as `100 obsolete` if all their shop offers from offer sources were not seen for
 * `obsolete_after_days`. Offers with manual shop offers are never marked obsolete automatically. Obsolete offers
 * become `10 active` again as soon as a new shop offer is found.
 * 
 * ## Examples
 * 
 * ```json
 * {
 *     "obsolete_after_days": 7
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 */
class OfferConstruction extends AbstractShopperStep
{
    const SHOP_OFFER_IMPORTED = 10;
    const SHOP_OFFER_UPDATE_FAILED = 20;
    const SHOP_OFFER_UPDATED = 30;
    
    const OFFER_ACTIVE = 10;
    const OFFER_ANALYSED = 50;
    const OFFER_OBSOLETE = 100;
    
    private int $obsoleteAfterDays = 7;
    
    /**
     * {@inheritDoc}
     * @see \axenox\ETL\Interfaces\DataFlowStepInterface::run()
     */
    public function run(ETLStepDataInterface $stepData) : \Generator
    {
        if (! $this->getFromObject()->is('kabachello.Shopper.shop_offer')) {
            throw new RuntimeException('OfferConstruction requires `kabachello.Shopper.shop_offer` as from-object, got ' . $this->getFromObject()->getAliasWithNamespace());
        }
        
        $shopOffers = $this->readShopOffersToProcess();
        yield 'Found ' . $shopOffers->countRows() . ' shop offers to combine into offers' . PHP_EOL;
        
        $stats = ['created' => 0, 'updated' => 0, 'errors' => 0];
        foreach (array_keys($shopOffers->getRows()) as $idx) {
            $row = $shopOffers->getRow($idx);
            $label = 'Shop offer ' . $row['id'] . ' "' . ($row['title'] ?? $row['url'] ?? '') . '"';
            try {
                $created = $this->processShopOffer($shopOffers, $idx, $stepData);
                $stats[$created ? 'created' : 'updated']++;
                yield '  ' . ($created ? 'new offer' : 'merged') . ': ' . $label . PHP_EOL;
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->takeErrorNote($stepData, $e, $label . ' could not be combined into an offer');
                $this->updateShopOfferStatus($shopOffers, $idx, self::SHOP_OFFER_UPDATE_FAILED);
                yield '  ERROR: ' . $label . ': ' . $e->getMessage() . PHP_EOL;
            }
        }
        
        $obsolete = $this->markObsoleteOffers();
        $msg = "Processed {$shopOffers->countRows()} shop offers: created {$stats['created']} offers, "
            . "updated {$stats['updated']} offers, marked {$obsolete} offers as obsolete"
            . ($stats['errors'] > 0 ? ", {$stats['errors']} errors" : '');
        $this->takeNote($stepData, $msg, $stats['errors'] > 0 ? MessageTypeDataType::WARNING : MessageTypeDataType::SUCCESS, [
            'reads' => $shopOffers->countRows(),
            'creates' => $stats['created'],
            'updates' => $stats['updated'] + $obsolete,
            'errors' => $stats['errors']
        ]);
        yield $msg . PHP_EOL;
        
        return $this->createResult($stepData, $shopOffers->countRows());
    }
    
    /**
     * @return DataSheetInterface
     */
    protected function readShopOffersToProcess() : DataSheetInterface
    {
        $ds = DataSheetFactory::createFromObject($this->getFromObject());
        $ds->getColumns()->addFromSystemAttributes();
        $ds->getColumns()->addMultiple([
            'project', 'shop', 'ad_no', 'url', 'title', 'description', 'price', 
            'seller_name', 'seller_address', 'offer', 'status'
        ]);
        $ds->getFilters()->addConditionFromValueArray('status', [self::SHOP_OFFER_IMPORTED, self::SHOP_OFFER_UPDATE_FAILED]);
        $ds->getSorters()->addFromString('id', 'ASC');
        $ds->dataRead();
        return $ds;
    }
    
    /**
     * Links a single shop offer to an offer and returns TRUE if a new offer was created
     * 
     * @param DataSheetInterface $shopOffers
     * @param int $idx
     * @param ETLStepDataInterface $stepData
     * @return bool
     */
    protected function processShopOffer(DataSheetInterface $shopOffers, int $idx, ETLStepDataInterface $stepData) : bool
    {
        $row = $shopOffers->getRow($idx);
        if (($row['ad_no'] ?? '') === '' && ($row['url'] ?? '') !== '') {
            $row['ad_no'] = AbstractOfferSource::findAdNoInUrl($row['url']);
        }
        
        $offerId = $row['offer'] ?? null;
        if ($offerId === null || $offerId === '') {
            $offerId = $this->findMatchingOffer($row);
        }
        
        $transaction = $this->getWorkbench()->data()->startTransaction();
        try {
            if ($offerId === null) {
                $offerId = $this->createOffer($row, $transaction);
                $created = true;
            } else {
                $this->mergeIntoOffer($offerId, $row, $transaction);
                $created = false;
            }
            
            // Link images of the shop offer to the offer
            $images = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer_image');
            $images->getColumns()->addFromSystemAttributes();
            $images->getFilters()->addConditionFromString('shop_offer', $row['id'], '==');
            $images->dataRead();
            if ($images->countRows() > 0) {
                $images->getColumns()->addFromExpression('offer')->setValueOnAllRows($offerId);
                $images->dataUpdate(false, $transaction);
            }
            
            // Update the shop offer
            $update = $shopOffers->extractSystemColumns();
            $update->removeRows(array_values(array_diff(array_keys($shopOffers->getRows()), [$idx])));
            $update->getColumns()->addMultiple(['offer', 'status', 'ad_no', 'modified_by_flow_run_oid']);
            $update->setCellValue('offer', 0, $offerId);
            $update->setCellValue('status', 0, self::SHOP_OFFER_UPDATED);
            $update->setCellValue('ad_no', 0, $row['ad_no']);
            $update->setCellValue('modified_by_flow_run_oid', 0, $stepData->getFlowRunUid());
            $update->dataUpdate(false, $transaction);
            
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollback();
            throw $e;
        }
        return $created;
    }
    
    /**
     * Looks for an existing offer for a shop offer not linked to an offer yet - returns NULL if nothing found
     * 
     * @param array $row
     * @return mixed
     */
    protected function findMatchingOffer(array $row)
    {
        // A previous version of the same ad (e.g. a manual shop offer entered twice)
        if (($row['ad_no'] ?? '') !== '') {
            $same = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.shop_offer');
            $same->getColumns()->addMultiple(['offer']);
            $same->getFilters()->addConditionFromString('project', $row['project'], '==');
            $same->getFilters()->addConditionFromString('shop', $row['shop'], '==');
            $same->getFilters()->addConditionFromString('ad_no', $row['ad_no'], '==');
            $same->getFilters()->addConditionFromString('id', $row['id'], '!==');
            $same->getSorters()->addFromString('id', 'DESC');
            $same->dataRead();
            foreach ($same->getColumnValues('offer') as $offerId) {
                if ($offerId !== null && $offerId !== '') {
                    return $offerId;
                }
            }
        }
        
        // An offer with the same title and seller
        $title = AbstractOfferSource::normalizeText($row['title'] ?? '');
        $address = AbstractOfferSource::normalizeText($row['seller_address'] ?? '');
        $seller = AbstractOfferSource::normalizeText($row['seller_name'] ?? '');
        if ($title === '' || ($address === '' && $seller === '')) {
            return null;
        }
        $offers = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer');
        $offers->getColumns()->addMultiple(['id', 'name', 'seller_name', 'seller_address']);
        $offers->getFilters()->addConditionFromString('project', $row['project'], '==');
        $offers->dataRead();
        foreach ($offers->getRows() as $offer) {
            if (mb_strtolower(AbstractOfferSource::normalizeText($offer['name'])) !== mb_strtolower($title)) {
                continue;
            }
            $offerAddress = AbstractOfferSource::normalizeText($offer['seller_address'] ?? '');
            if ($address !== '' && $offerAddress !== '') {
                $sameSeller = mb_strtolower($offerAddress) === mb_strtolower($address);
            } else {
                // Seller names may differ between shops, so only compare them if no address is known
                $sameSeller = $seller !== '' && mb_strtolower(AbstractOfferSource::normalizeText($offer['seller_name'] ?? '')) === mb_strtolower($seller);
            }
            if ($sameSeller && ! $this->hasOtherCurrentAdInShop($offer['id'], $row)) {
                return $offer['id'];
            }
        }
        return null;
    }
    
    /**
     * Returns TRUE if the offer already has a different ad in the same shop, that is still listed or was entered manually
     * 
     * Dealers often list multiple similar items with identical titles and prices. Two ads listed in the
     * same shop at the same time are different items. A re-posted ad, on the other hand, replaces the old
     * one, which is then not seen in the shop anymore.
     * 
     * @param mixed $offerId
     * @param array $row
     * @return bool
     */
    protected function hasOtherCurrentAdInShop($offerId, array $row) : bool
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.shop_offer');
        $ds->getColumns()->addMultiple(['ad_no', 'offer_source', 'last_seen_on']);
        $ds->getFilters()->addConditionFromString('offer', $offerId, '==');
        $ds->getFilters()->addConditionFromString('shop', $row['shop'], '==');
        $ds->getFilters()->addConditionFromString('id', $row['id'], '!==');
        $ds->dataRead();
        $limit = (new \DateTime())->modify('-' . max(1, $this->obsoleteAfterDays) . ' days');
        foreach ($ds->getRows() as $other) {
            if (($row['ad_no'] ?? '') !== '' && $other['ad_no'] === $row['ad_no']) {
                continue;
            }
            $isManual = ($other['offer_source'] ?? '') === '' || $other['offer_source'] === null;
            $isCurrent = ($other['last_seen_on'] ?? '') !== '' && new \DateTime($other['last_seen_on']) >= $limit;
            if ($isManual || $isCurrent) {
                return true;
            }
        }
        return false;
    }
    
    /**
     * Creates a new offer from a shop offer and returns its id
     * 
     * @param array $row
     * @param mixed $transaction
     * @return mixed
     */
    protected function createOffer(array $row, $transaction)
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer');
        $ds->addRow([
            'project' => $row['project'],
            'name' => static::buildOfferName($row),
            'description' => $row['description'],
            'price' => $row['price'],
            'seller_name' => $row['seller_name'],
            'seller_address' => $row['seller_address'],
            'status' => self::OFFER_ACTIVE
        ]);
        $ds->dataCreate(false, $transaction);
        return $ds->getUidColumn()->getValue(0);
    }
    
    /**
     * Returns the name for a new offer: the title of the shop offer or a placeholder built from its description/URL
     * 
     * Shop offers entered manually often have no title. Their offers get a placeholder name, that is replaced
     * by the title found by the AI later (see `OfferAiEnrichment`).
     * 
     * @param array $shopOfferRow
     * @return string
     */
    public static function buildOfferName(array $shopOfferRow) : string
    {
        $name = AbstractOfferSource::normalizeText($shopOfferRow['title'] ?? '');
        if ($name === '') {
            $name = mb_substr(AbstractOfferSource::normalizeText($shopOfferRow['description'] ?? ''), 0, 100);
        }
        if ($name === '') {
            $name = $shopOfferRow['url'] ?? '';
        }
        if ($name === '') {
            $name = 'Shop offer ' . ($shopOfferRow['id'] ?? '');
        }
        return mb_substr($name, 0, 400);
    }
    
    /**
     * Merges the global fields of a shop offer into an existing offer
     * 
     * @param mixed $offerId
     * @param array $row
     * @param mixed $transaction
     * @return void
     */
    protected function mergeIntoOffer($offerId, array $row, $transaction) : void
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer');
        $ds->getColumns()->addFromSystemAttributes();
        $ds->getColumns()->addMultiple(['name', 'description', 'price', 'seller_name', 'seller_address', 'status']);
        $ds->getFilters()->addConditionFromString('id', $offerId, '==');
        $ds->dataRead();
        if ($ds->countRows() !== 1) {
            throw new RuntimeException('Offer ' . $offerId . ' not found');
        }
        $offer = $ds->getRow(0);
        if (($row['price'] ?? '') !== '' && $row['price'] !== null) {
            $ds->setCellValue('price', 0, $row['price']);
        }
        foreach (['name' => 'title', 'seller_name' => 'seller_name', 'seller_address' => 'seller_address'] as $offerCol => $shopCol) {
            if (($offer[$offerCol] ?? '') === '' && ($row[$shopCol] ?? '') !== '') {
                $ds->setCellValue($offerCol, 0, $row[$shopCol]);
            }
        }
        if (mb_strlen($row['description'] ?? '') > mb_strlen($offer['description'] ?? '')) {
            $ds->setCellValue('description', 0, $row['description']);
        }
        if ((int) $offer['status'] === self::OFFER_OBSOLETE) {
            $ds->setCellValue('status', 0, self::OFFER_ACTIVE);
        }
        $ds->dataUpdate(false, $transaction);
    }
    
    /**
     * @param DataSheetInterface $shopOffers
     * @param int $idx
     * @param int $status
     * @return void
     */
    protected function updateShopOfferStatus(DataSheetInterface $shopOffers, int $idx, int $status) : void
    {
        try {
            $update = $shopOffers->extractSystemColumns();
            $update->removeRows(array_values(array_diff(array_keys($shopOffers->getRows()), [$idx])));
            $update->getColumns()->addFromExpression('status')->setValueOnAllRows($status);
            $update->dataUpdate();
        } catch (\Throwable $e) {
            $this->getWorkbench()->getLogger()->logException($e);
        }
    }
    
    /**
     * Marks active offers as obsolete if none of their sourced shop offers was seen recently - returns the count
     * 
     * @return int
     */
    protected function markObsoleteOffers() : int
    {
        if ($this->obsoleteAfterDays <= 0) {
            return 0;
        }
        $limit = (new \DateTime())->modify('-' . $this->obsoleteAfterDays . ' days');
        $shopOffers = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.shop_offer');
        $shopOffers->getColumns()->addMultiple(['offer', 'offer_source', 'last_seen_on']);
        $shopOffers->getFilters()->addConditionFromValueArray('offer__status', [self::OFFER_ACTIVE, self::OFFER_ANALYSED]);
        $shopOffers->dataRead();
        
        $candidates = [];
        foreach ($shopOffers->getRows() as $row) {
            $offerId = $row['offer'];
            $candidates[$offerId] = $candidates[$offerId] ?? true;
            $isManual = ($row['offer_source'] ?? '') === '' || $row['offer_source'] === null;
            $seenRecently = ($row['last_seen_on'] ?? '') !== '' && new \DateTime($row['last_seen_on']) >= $limit;
            if ($isManual || $seenRecently) {
                $candidates[$offerId] = false;
            }
        }
        $obsoleteIds = array_keys(array_filter($candidates));
        if (empty($obsoleteIds)) {
            return 0;
        }
        
        $offers = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer');
        $offers->getColumns()->addFromSystemAttributes();
        $offers->getFilters()->addConditionFromValueArray('id', $obsoleteIds);
        $offers->dataRead();
        $offers->getColumns()->addFromExpression('status')->setValueOnAllRows(self::OFFER_OBSOLETE);
        $offers->dataUpdate();
        return $offers->countRows();
    }
    
    /**
     * Mark offers as obsolete if none of their imported shop offers was seen in a source for this number of days
     * 
     * Set to `0` to never mark offers as obsolete automatically.
     * 
     * @uxon-property obsolete_after_days
     * @uxon-type integer
     * @uxon-default 7
     * 
     * @param int $days
     * @return OfferConstruction
     */
    protected function setObsoleteAfterDays(int $days) : OfferConstruction
    {
        $this->obsoleteAfterDays = $days;
        return $this;
    }
}
