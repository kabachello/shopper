<?php
namespace kabachello\Shopper\ETLPrototypes;

use axenox\ETL\Interfaces\ETLStepDataInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\DataTypes\DateTimeDataType;
use exface\Core\DataTypes\MessageTypeDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use kabachello\Shopper\Common\ETL\AbstractShopperStep;
use kabachello\Shopper\Common\OfferSources\ShopOfferSnapshot;
use kabachello\Shopper\Exceptions\OfferSourceBlockedError;
use kabachello\Shopper\Factories\OfferSourceFactory;
use kabachello\Shopper\Interfaces\OfferSources\ShopOfferSnapshotInterface;

/**
 * Reads all enabled offer sources and saves the ads found there as shop offers
 * 
 * This is the first (extract) step of the Shopper offer flow. Use `kabachello.Shopper.offer_source` as
 * from-object and `kabachello.Shopper.shop_offer` as to-object. For every enabled offer source the step 
 * instantiates the prototype (see `kabachello.Shopper.offer_source_prototype`) with its `uxon_config` and processes all ads found:
 * 
 * - **new ads** (no shop offer with the same project, shop and ad number yet) - the details page is 
 * read and a new shop offer is created with status `10 imported`.
 * - **changed ads** (title, price or description differ from the latest shop offer of the same ad) - a 
 * new shop offer is created for the same offer, so the history of every ad remains visible.
 * - **unchanged ads** - only `last_seen_on` of the latest shop offer is updated.
 * 
 * To keep the load on the shops low, the details page is only read for new or changed ads and at most 
 * `max_details_per_source` times per source and run. Remaining ads are processed in the next run.
 * 
 * Every source produces a success note with the numbers of ads read, created and updated. Errors are 
 * saved as separate notes - an error in one ad or source does not stop the others.
 * 
 * ## Examples
 * 
 * ```json
 * {
 *     "max_details_per_source": 25
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 */
class OfferSourcing extends AbstractShopperStep
{
    const STATUS_IMPORTED = 10;
    
    private int $maxDetailsPerSource = 25;
    
    /**
     * {@inheritDoc}
     * @see \axenox\ETL\Interfaces\DataFlowStepInterface::run()
     */
    public function run(ETLStepDataInterface $stepData) : \Generator
    {
        if (! $this->getFromObject()->is('kabachello.Shopper.offer_source')) {
            throw new RuntimeException('OfferSourcing requires `kabachello.Shopper.offer_source` as from-object, got ' . $this->getFromObject()->getAliasWithNamespace());
        }
        $sources = $this->readOfferSources();
        yield 'Found ' . $sources->countRows() . ' enabled offer sources' . PHP_EOL;
        
        $cntAds = 0;
        foreach ($sources->getRows() as $row) {
            $label = 'Offer source "' . $row['name'] . '" (ID ' . $row['id'] . ')';
            yield $label . PHP_EOL;
            try {
                $stats = yield from $this->processSource($row, $stepData);
                $cntAds += $stats['read'];
                $msg = "{$label}: read {$stats['read']} ads, created {$stats['created']} new shop offers, "
                    . "{$stats['changed']} new versions of changed ads, {$stats['unchanged']} unchanged";
                if ($stats['postponed'] > 0) {
                    $msg .= ", {$stats['postponed']} postponed to next run";
                }
                if ($stats['errors'] > 0) {
                    $msg .= ", {$stats['errors']} errors";
                }
                $this->takeNote($stepData, $msg, $stats['errors'] > 0 ? MessageTypeDataType::WARNING : MessageTypeDataType::SUCCESS, [
                    'reads' => $stats['read'],
                    'creates' => $stats['created'] + $stats['changed'],
                    'updates' => $stats['unchanged'],
                    'errors' => $stats['errors']
                ]);
                yield '  ' . $msg . PHP_EOL;
            } catch (\Throwable $e) {
                $this->takeErrorNote($stepData, $e, $label . ' failed');
                yield '  ERROR: ' . $e->getMessage() . PHP_EOL;
            }
        }
        
        return $this->createResult($stepData, $cntAds);
    }
    
    /**
     * Processes all ads of a single offer source and returns statistics
     * 
     * @param array $sourceRow
     * @param ETLStepDataInterface $stepData
     * @return \Generator yields progress messages, returns `[read, created, changed, unchanged, postponed, errors]`
     */
    protected function processSource(array $sourceRow, ETLStepDataInterface $stepData) : \Generator
    {
        $config = trim($sourceRow['uxon_config'] ?? '');
        $source = OfferSourceFactory::createFromPrototypePath(
            $this->getWorkbench(), 
            $sourceRow['prototype'], 
            UxonObject::fromJson($config !== '' ? $config : '{}')
        );
        
        $previews = [];
        foreach ($source->readSearchResults() as $preview) {
            $previews[$preview->getAdNo()] = $preview;
        }
        yield '  found ' . count($previews) . ' ads' . PHP_EOL;
        
        $stats = ['read' => count($previews), 'created' => 0, 'changed' => 0, 'unchanged' => 0, 'postponed' => 0, 'errors' => 0];
        $existingSheet = $this->readLatestShopOffers($sourceRow['project'], $sourceRow['shop'], array_keys($previews));
        $existing = [];
        foreach ($existingSheet->getRows() as $row) {
            // Rows are sorted by id descending, so the first row of every ad number is the latest one
            $existing[$row['ad_no']] = $existing[$row['ad_no']] ?? $row;
        }
        
        $seenRows = [];
        $detailsRead = 0;
        try {
            foreach ($previews as $adNo => $preview) {
                $previousRow = $existing[$adNo] ?? null;
                $previous = $previousRow !== null ? $this->createSnapshotFromRow($previousRow) : null;
                try {
                    if ($previous !== null && ! $source->isChanged($previous, $preview)) {
                        $seenRows[] = $previousRow;
                        $stats['unchanged']++;
                        continue;
                    }
                    if ($detailsRead >= $this->maxDetailsPerSource) {
                        $stats['postponed']++;
                        continue;
                    }
                    $detailsRead++;
                    $full = $source->readDetails($preview);
                    if ($previous !== null && ! $source->isChanged($previous, $full)) {
                        $seenRows[] = $previousRow;
                        $stats['unchanged']++;
                        continue;
                    }
                    $this->createShopOffer($full, $sourceRow, $previousRow['offer'] ?? null, $stepData);
                    $stats[$previous === null ? 'created' : 'changed']++;
                    yield '  ' . ($previous === null ? 'new' : 'changed') . ': ' . $full->getTitle() . PHP_EOL;
                } catch (OfferSourceBlockedError $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    $this->takeErrorNote($stepData, $e, 'Ad ' . $adNo . ' (' . ($preview->getUrl() ?? '') . ') of offer source "' . $sourceRow['name'] . '"');
                    yield '  ERROR in ad ' . $adNo . ': ' . $e->getMessage() . PHP_EOL;
                }
            }
        } finally {
            // Save the last-seen time even if the shop blocked further requests
            $this->updateLastSeen($existingSheet, $seenRows, $stepData);
        }
        return $stats;
    }
    
    /**
     * @return DataSheetInterface
     */
    protected function readOfferSources() : DataSheetInterface
    {
        $ds = DataSheetFactory::createFromObject($this->getFromObject());
        $ds->getColumns()->addMultiple(['id', 'name', 'project', 'shop', 'prototype', 'uxon_config']);
        $ds->getFilters()->addConditionFromString('disabled_flag', 0, '==');
        $ds->getSorters()->addFromString('id', 'ASC');
        $ds->dataRead();
        return $ds;
    }
    
    /**
     * Reads all shop offers with the given ad numbers - newest first
     * 
     * @param mixed $projectId
     * @param mixed $shopId
     * @param string[] $adNos
     * @return DataSheetInterface
     */
    protected function readLatestShopOffers($projectId, $shopId, array $adNos) : DataSheetInterface
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.shop_offer');
        $ds->getColumns()->addFromSystemAttributes();
        $ds->getColumns()->addMultiple(['ad_no', 'title', 'price', 'description', 'offer', 'last_seen_on']);
        if (empty($adNos)) {
            return $ds;
        }
        $ds->getFilters()->addConditionFromString('project', $projectId, '==');
        $ds->getFilters()->addConditionFromString('shop', $shopId, '==');
        $ds->getFilters()->addConditionFromValueArray('ad_no', $adNos);
        $ds->getSorters()->addFromString('id', 'DESC');
        $ds->dataRead();
        return $ds;
    }
    
    /**
     * Creates a snapshot from a saved shop offer to compare it with the current state of the ad
     * 
     * @param array $row
     * @return ShopOfferSnapshotInterface
     */
    protected function createSnapshotFromRow(array $row) : ShopOfferSnapshotInterface
    {
        return (new ShopOfferSnapshot($row['ad_no']))
            ->setTitle($row['title'])
            ->setPrice($row['price'] !== null && $row['price'] !== '' ? (float) $row['price'] : null)
            ->setDescription($row['description'])
            ->setHasDetails(true);
    }
    
    /**
     * Saves a new shop offer with its images in a single transaction
     * 
     * @param ShopOfferSnapshotInterface $snapshot
     * @param array $sourceRow
     * @param mixed $offerId offer of the previous version of this ad (if any)
     * @param ETLStepDataInterface $stepData
     * @return void
     */
    protected function createShopOffer(ShopOfferSnapshotInterface $snapshot, array $sourceRow, $offerId, ETLStepDataInterface $stepData) : void
    {
        $now = DateTimeDataType::now();
        $transaction = $this->getWorkbench()->data()->startTransaction();
        try {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.shop_offer');
            $ds->addRow([
                'project' => $sourceRow['project'],
                'offer_source' => $sourceRow['id'],
                'shop' => $sourceRow['shop'],
                'ad_no' => $snapshot->getAdNo(),
                'url' => $snapshot->getUrl(),
                'title' => $snapshot->getTitle(),
                'price' => $snapshot->getPrice(),
                'seller_name' => $snapshot->getSellerName(),
                'seller_address' => $snapshot->getSellerAddress(),
                'description' => $snapshot->getDescription(),
                'metadata_json' => empty($snapshot->getMetadata()) ? null : static::encodeJson($snapshot->getMetadata()),
                'status' => self::STATUS_IMPORTED,
                'last_seen_on' => $now,
                'offer' => $offerId,
                'created_by_flow_run_oid' => $stepData->getFlowRunUid(),
                'modified_by_flow_run_oid' => $stepData->getFlowRunUid()
            ]);
            $ds->dataCreate(false, $transaction);
            $shopOfferId = $ds->getUidColumn()->getValue(0);
            
            $images = $snapshot->getImageUrls();
            if (! empty($images)) {
                $imgSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer_image');
                foreach ($images as $i => $url) {
                    $imgSheet->addRow([
                        'shop_offer' => $shopOfferId,
                        'offer' => $offerId,
                        'image_url' => $url,
                        'sorter' => $i + 1
                    ]);
                }
                $imgSheet->dataCreate(false, $transaction);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollback();
            throw $e;
        }
    }
    
    /**
     * Updates `last_seen_on` of all given shop offer rows
     * 
     * @param DataSheetInterface $existingSheet
     * @param array $rows
     * @param ETLStepDataInterface $stepData
     * @return void
     */
    protected function updateLastSeen(DataSheetInterface $existingSheet, array $rows, ETLStepDataInterface $stepData) : void
    {
        if (empty($rows)) {
            return;
        }
        $now = DateTimeDataType::now();
        $ds = $existingSheet->extractSystemColumns();
        $ds->removeRows();
        $ds->getColumns()->addMultiple(['last_seen_on', 'modified_by_flow_run_oid']);
        foreach ($rows as $row) {
            $update = [];
            foreach ($ds->getColumns() as $col) {
                $update[$col->getName()] = $row[$col->getName()] ?? null;
            }
            $update['last_seen_on'] = $now;
            $update['modified_by_flow_run_oid'] = $stepData->getFlowRunUid();
            $ds->addRow($update);
        }
        $ds->dataUpdate();
    }
    
    /**
     * Maximum number of ad detail pages to read per offer source and run
     * 
     * Reading details requires a separate request to the shop for every new or changed ad. 
     * Limit the number of these requests to avoid being blocked. Ads exceeding the limit will 
     * be processed in the next run.
     * 
     * @uxon-property max_details_per_source
     * @uxon-type integer
     * @uxon-default 25
     * 
     * @param int $number
     * @return OfferSourcing
     */
    protected function setMaxDetailsPerSource(int $number) : OfferSourcing
    {
        $this->maxDetailsPerSource = max(0, $number);
        return $this;
    }
}
