<?php
namespace kabachello\Shopper\ETLPrototypes;

use axenox\ETL\Interfaces\ETLStepDataInterface;
use exface\Core\DataTypes\MessageTypeDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;
use kabachello\Shopper\Common\ETL\AbstractAiStep;
use kabachello\Shopper\Common\OfferSources\AbstractOfferSource;
use kabachello\Shopper\Common\RequirementAssessment;

/**
 * Lets an AI agent check the relevance of shop offers, extract their requirement values and assign product models
 * 
 * This is the third step of the Shopper offer flow. Use `kabachello.Shopper.shop_offer` as from-object and 
 * `kabachello.Shopper.offer` as to-object. The step processes shop offers in status `30 offer updated` (and 
 * retries those in `70 analysis failed`). It works with imported and manually created shop offers alike - 
 * if there is no structured metadata, the agent relies on the description only.
 * 
 * For every shop offer the agent (`agent_alias`, default `kabachello.Shopper.offer_enrichment`) receives the
 * project description, the requirements of the project, the known product models and the ad. It answers with:
 * 
 * - whether the offer is relevant for the project at all - irrelevant offers get status `20 irrelevant` and
 * are excluded from the analysis step
 * - general data of the ad (title, price, seller) - only used to fill empty fields of the shop offer and the
 * offer, which is important for manually entered ads
 * - the city from the seller address or ad data - saved directly on the offer only if its city is empty
 * - requirement values, fulfilment percentages and important comments - saved in `offer_requirement_score`
 * - unknown fulfilment remains NULL and counts as 25% in ranking; user overrides with feedback are preserved
 * - the product model: either an existing one or the data for a new one, which is then created automatically
 * (including the manufacturer if needed)
 * 
 * The project is passed as input context. The default agent's `category_offer_enrichment` concept reads
 * `offer_enrichment_instructions` from its product category. Use those instructions for category-specific
 * identification rules. Model revisions are separate from technical variants: different revisions, or a
 * known and an unknown revision, never match even through an explicit model ID or shared model number.
 * 
 * Requirements marked as model properties are copied from the offer to the model if the model does not know 
 * them yet - and vice versa: offers inherit missing values from their model.
 * 
 * Shop offers of offers rejected by the user are skipped and marked as processed without calling the AI.
 * 
 * ## Examples
 * 
 * ```json
 * {
 *     "agent_alias": "kabachello.Shopper.offer_enrichment",
 *     "max_rows_per_run": 20
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 */
class OfferAiEnrichment extends AbstractAiStep
{
    const SHOP_OFFER_UPDATED = 30;
    const SHOP_OFFER_ANALYSED = 60;
    const SHOP_OFFER_FAILED = 70;
    const SHOP_OFFER_PROCESSED = 100;
    
    const OFFER_ACTIVE = 10;
    const OFFER_IRRELEVANT = 20;
    const OFFER_REJECTED = 80;
    
    /**
     * {@inheritDoc}
     * @see \kabachello\Shopper\Common\ETL\AbstractAiStep::getAgentAliasDefault()
     */
    protected function getAgentAliasDefault() : string
    {
        return 'kabachello.Shopper.offer_enrichment';
    }
    
    /**
     * {@inheritDoc}
     * @see \axenox\ETL\Interfaces\DataFlowStepInterface::run()
     */
    public function run(ETLStepDataInterface $stepData) : \Generator
    {
        if (! $this->getFromObject()->is('kabachello.Shopper.shop_offer')) {
            throw new RuntimeException('OfferAiEnrichment requires `kabachello.Shopper.shop_offer` as from-object, got ' . $this->getFromObject()->getAliasWithNamespace());
        }
        
        $shopOffers = $this->readShopOffersToProcess();
        yield 'Found ' . $shopOffers->countRows() . ' shop offers to analyse' . PHP_EOL;
        
        $stats = ['relevant' => 0, 'irrelevant' => 0, 'skipped' => 0, 'errors' => 0];
        foreach (array_keys($shopOffers->getRows()) as $idx) {
            $row = $shopOffers->getRow($idx);
            $label = 'Shop offer ' . $row['id'] . ' "' . ($row['title'] ?? $row['url'] ?? '') . '"';
            if ((int) $row['offer__status'] === self::OFFER_REJECTED) {
                $this->updateShopOfferStatus($shopOffers, $idx, self::SHOP_OFFER_PROCESSED, $stepData);
                $stats['skipped']++;
                continue;
            }
            try {
                yield '  analysing ' . $label . '...';
                $adValues = [];
                $relevant = $this->processShopOffer($row, $adValues);
                $this->updateShopOfferStatus($shopOffers, $idx, self::SHOP_OFFER_ANALYSED, $stepData, $adValues);
                $stats[$relevant ? 'relevant' : 'irrelevant']++;
                yield ($relevant ? ' relevant' : ' NOT relevant') . PHP_EOL;
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->takeErrorNote($stepData, $e, $label . ' could not be analysed by AI');
                $this->updateShopOfferStatus($shopOffers, $idx, self::SHOP_OFFER_FAILED, $stepData);
                yield ' ERROR: ' . $e->getMessage() . PHP_EOL;
            }
        }
        
        $msg = "Analysed requirements of " . ($stats['relevant'] + $stats['irrelevant']) . " shop offers: "
            . "{$stats['relevant']} relevant, {$stats['irrelevant']} irrelevant"
            . ($stats['skipped'] > 0 ? ", {$stats['skipped']} skipped (offer rejected)" : '')
            . ($stats['errors'] > 0 ? ", {$stats['errors']} errors" : '');
        $this->takeNote($stepData, $msg, $stats['errors'] > 0 ? MessageTypeDataType::WARNING : MessageTypeDataType::SUCCESS, [
            'reads' => $shopOffers->countRows(),
            'updates' => $stats['relevant'] + $stats['irrelevant'] + $stats['skipped'],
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
            'project', 'shop__name', 'ad_no', 'url', 'title', 'description', 'metadata_json', 'price',
            'seller_name', 'seller_address', 'offer', 'offer__status', 'status'
        ]);
        $ds->getFilters()->addConditionFromValueArray('status', [self::SHOP_OFFER_UPDATED, self::SHOP_OFFER_FAILED]);
        $ds->getSorters()->addFromString('status', 'ASC');
        $ds->getSorters()->addFromString('id', 'ASC');
        if ($this->getMaxRowsPerRun() > 0) {
            $ds->setRowsLimit($this->getMaxRowsPerRun());
        }
        $ds->dataRead();
        return $ds;
    }
    
    /**
     * Asks the AI about a single shop offer and saves the results - returns TRUE if the offer is relevant
     * 
     * General ad data found by the AI (title, price, seller) is returned in `$adValues` for all fields,
     * that are empty in the shop offer - e.g. for manually entered ads. The caller saves them together
     * with the new status of the shop offer.
     * 
     * @param array $row
     * @param array $adValues
     * @return bool
     */
    protected function processShopOffer(array $row, array &$adValues = []) : bool
    {
        if (($row['offer'] ?? '') === '' || $row['offer'] === null) {
            throw new RuntimeException('Shop offer is not linked to an offer yet - run the OfferConstruction step first');
        }
        $project = $this->getProject($row['project']);
        $requirements = $this->getRequirements($row['project']);
        $offer = $this->readOffer($row['offer']);
        $offer['requirement_assessments'] = $this->readRequirementAssessments($row['offer']);
        $models = $this->readProductModels($row['project']);
        
        $context = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.project');
        // Zero cannot identify a category and prevents an empty filter from loading unrelated guidance.
        $context->addRow(['id' => $project['id'], 'product_category' => $project['product_category'] ?: 0]);
        $response = $this->callAgent($this->buildPrompt($project, $requirements, $models, $row, $offer), $context);
        $json = $response->getJson();
        $this->linkConversation($row['offer'], $response->getConversationId());
        
        // General ad data - only fill gaps, never overwrite data from the shop or the user
        $adValues = [];
        $ad = $json['ad'] ?? [];
        foreach (['title' => 400, 'seller_name' => 200, 'seller_address' => 400] as $col => $maxLength) {
            $value = AbstractOfferSource::normalizeText($ad[$col] ?? '');
            if ($value !== '' && ($row[$col] ?? '') === '') {
                $adValues[$col] = mb_substr($value, 0, $maxLength);
            }
        }
        if (is_numeric($ad['price'] ?? null) && ($row['price'] ?? '') === '') {
            $adValues['price'] = (float) $ad['price'];
        }
        
        $transaction = $this->getWorkbench()->data()->startTransaction();
        try {
            // Requirement values
            $assessments = $offer['requirement_assessments'];
            $definitions = array_column($requirements, null, 'alias');
            foreach (($json['requirements'] ?? []) as $item) {
                $alias = $item['alias'] ?? null;
                if ($alias === null || ! array_key_exists($alias, $definitions)) {
                    throw new RuntimeException('AI returned an unknown requirement alias');
                }
                $assessments[$alias] = RequirementAssessment::mergeAgentResult(
                    $assessments[$alias] ?? [],
                    static::castRequirementValue($definitions[$alias]['data_type'], $item['value'] ?? null),
                    $definitions[$alias]['weight'] > 0 ? ($item['score'] ?? null) : null,
                    $item['comment'] ?? null
                );
            }
            $values = [];
            foreach ($assessments as $alias => $assessment) {
                $values[$alias] = RequirementAssessment::restoreValue($definitions[$alias]['data_type'], $assessment['value'] ?? null);
            }
            
            // Product model
            $modelId = $this->findOrCreateProductModel($project, $models, $json['product_model'] ?? null, $transaction);
            if ($modelId !== null) {
                $values = $this->syncModelProperties($modelId, $requirements, $values, $transaction);
            }
            $this->saveRequirementAssessments($offer['id'], $requirements, $assessments, $values, $transaction);
            
            // Offer
            $relevant = ($json['relevant'] ?? true) !== false;
            $offerRow = [
                'id' => $offer['id'],
                'modified_on' => $offer['modified_on'],
                'product_model' => $modelId ?? $offer['product_model'],
                'status' => $this->getNextOfferStatus((int) $offer['status'], $relevant)
            ];
            // Offers created from ads without title got a placeholder name - replace it with the title found
            if (($adValues['title'] ?? '') !== '' && $offer['name'] === OfferConstruction::buildOfferName($row)) {
                $offerRow['name'] = $adValues['title'];
            }
            foreach (['price', 'seller_name', 'seller_address'] as $col) {
                if (array_key_exists($col, $adValues) && ($offer[$col] ?? '') === '') {
                    $offerRow[$col] = $adValues[$col];
                }
            }
            $city = AbstractOfferSource::normalizeText($ad['city'] ?? '');
            if ($city !== '' && ($offer['city'] ?? '') === '') {
                $offerRow['city'] = mb_substr($city, 0, 100);
            }
            $update = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer');
            $update->getColumns()->addFromSystemAttributes();
            $update->addRow($offerRow);
            $update->dataUpdate(false, $transaction);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollback();
            throw $e;
        }
        return $relevant;
    }
    
    /**
     * Irrelevant offers become `20 irrelevant`, irrelevant offers found relevant again become `10 active`
     * 
     * @param int $current
     * @param bool $relevant
     * @return int
     */
    protected function getNextOfferStatus(int $current, bool $relevant) : int
    {
        if (! $relevant && $current < self::OFFER_REJECTED) {
            return self::OFFER_IRRELEVANT;
        }
        if ($relevant && $current === self::OFFER_IRRELEVANT) {
            return self::OFFER_ACTIVE;
        }
        return $current;
    }
    
    /**
     * @param mixed $offerId
     * @return array
     */
    protected function readOffer($offerId) : array
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer');
        $ds->getColumns()->addFromSystemAttributes();
        $ds->getColumns()->addMultiple(['name', 'price', 'seller_name', 'seller_address', 'city', 'product_model', 'status']);
        $ds->getFilters()->addConditionFromString('id', $offerId, '==');
        $ds->dataRead();
        if ($ds->countRows() !== 1) {
            throw new RuntimeException('Offer ' . $offerId . ' not found');
        }
        return $ds->getRow(0);
    }
    
    /**
     * @param mixed $projectId
     * @return array[]
     */
    protected function readProductModels($projectId) : array
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.product_model');
        $ds->getColumns()->addMultiple([
            'id', 'label', 'model_number', 'model_name', 'model_revision', 'model_suffix', 'manufacturer__name',
            'manufactured_from_year', 'manufactured_to_year'
        ]);
        $ds->getFilters()->addConditionFromString('project', $projectId, '==');
        $ds->getSorters()->addFromString('label', 'ASC');
        $ds->dataRead();
        return $ds->getRows();
    }
    
    /**
     * Builds the prompt for the AI agent
     * 
     * @param array $project
     * @param array $requirements
     * @param array $models
     * @param array $shopOffer
     * @param array $offer
     * @return string
     */
    protected function buildPrompt(array $project, array $requirements, array $models, array $shopOffer, array $offer) : string
    {
        // The first line becomes the title of the conversation
        $md = 'Ad ' . ($shopOffer['ad_no'] ?? $shopOffer['id']) . ' (' . ($shopOffer['shop__name'] ?? '') . '): ' . ($shopOffer['title'] ?? $shopOffer['url'] ?? '') . "\n\n";
        $md .= $this->buildMarkdownProject($project);
        
        $md .= "\n## Requirements to fill\n\n"
            . "Return each requirement with its value, score (0-100 or null if unknown), and an optional important comment. "
            . "Evaluate the condition: 100 = fulfilled, 0 = definitely not fulfilled, intermediate scores = partial fulfilment. "
            . "Explain partial/non-fulfilment and uncertainty. Unknown is ranked as 25%, but return null, not 25. "
            . "Requirements with weight 0 are informational only. User overrides with feedback are authoritative.\n\n"
            . "| alias | name | type | condition | weight | description |\n|---|---|---|---|---|---|\n";
        foreach ($requirements as $req) {
            $md .= '| ' . implode(' | ', [
                $req['alias'], 
                $req['name'], 
                $req['data_type'], 
                $req['condition'] ?? '', 
                $req['weight'],
                str_replace(["\n", '|'], [' ', '/'], $req['description'] ?? '')
            ]) . " |\n";
        }
        
        $md .= "\n## Known product models\n\n";
        if (empty($models)) {
            $md .= "No product models known yet.\n";
        } else {
            $md .= "| id | model | revision | model number | built from | built to |\n|---|---|---|---|---|---|\n";
            foreach ($models as $model) {
                $revision = str_replace(["\n", '|'], [' ', '/'], $model['model_revision'] ?? '(unknown / not applicable)');
                $md .= "| {$model['id']} | {$model['label']} | {$revision} | " . ($model['model_number'] ?? '') . ' | '
                    . ($model['manufactured_from_year'] ?? '') . ' | ' . ($model['manufactured_to_year'] ?? '') . " |\n";
            }
        }
        
        $known = $offer['requirement_assessments'] ?? [];
        if (! empty($known)) {
            $md .= "\n## Values already known from other shops listing the same offer\n\n```json\n" . static::encodeJson($known) . "\n```\n";
        }
        
        $md .= "\n## The ad to analyse\n\n"
            . '- Shop: ' . ($shopOffer['shop__name'] ?? '') . "\n"
            . '- URL: ' . ($shopOffer['url'] ?? '') . "\n"
            . '- Title: ' . ($shopOffer['title'] ?? '') . "\n"
            . '- Price: ' . (($shopOffer['price'] ?? '') !== '' ? $shopOffer['price'] . ' EUR' : 'unknown') . "\n"
            . '- Seller: ' . AbstractOfferSource::normalizeText(($shopOffer['seller_name'] ?? '') . ', ' . ($shopOffer['seller_address'] ?? '')) . "\n";
        if (($shopOffer['metadata_json'] ?? '') !== '') {
            $md .= "\n### Structured data provided by the shop\n\n```json\n" . $shopOffer['metadata_json'] . "\n```\n";
        }
        $md .= "\n### Description\n\n" . trim($shopOffer['description'] ?? '(no description)') . "\n";
        return $md;
    }

    /**
     * Persists every requirement, including unknowns, without replacing user overrides.
     *
     * @param mixed $offerId
     * @param array $requirements
     * @param array $assessments
     * @param array $values model-enriched values
     * @param mixed $transaction
     * @return void
     */
    protected function saveRequirementAssessments($offerId, array $requirements, array $assessments, array $values, $transaction) : void
    {
        $updates = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer_requirement_score');
        $creates = $updates->copy();
        foreach ($requirements as $req) {
            $assessment = $assessments[$req['alias']] ?? [];
            if (trim($assessment['feedback'] ?? '') !== '') {
                continue;
            }
            $row = [
                'offer' => $offerId,
                'project_requirement' => $req['id'],
                'value' => RequirementAssessment::stringifyValue($values[$req['alias']] ?? null),
                'score' => $req['weight'] > 0 ? ($assessment['score'] ?? null) : null,
                'comment' => $assessment['comment'] ?? null
            ];
            if (isset($assessment['id'])) {
                $row['id'] = $assessment['id'];
                $row['modified_on'] = $assessment['modified_on'];
                $updates->addRow($row);
            } else {
                $creates->addRow($row);
            }
        }
        if (! $updates->isEmpty()) {
            $updates->dataUpdate(false, $transaction);
        }
        if (! $creates->isEmpty()) {
            $creates->dataCreate(false, $transaction);
        }
    }
    
    /**
     * Returns the id of the product model described by the AI - creating the model (and manufacturer) if needed
     * 
     * @param array $project
     * @param array $models
     * @param array|null $data
     * @param mixed $transaction
     * @return mixed|null
     */
    protected function findOrCreateProductModel(array $project, array $models, ?array $data, $transaction)
    {
        if (empty($data)) {
            return null;
        }
        $existingId = static::findMatchingProductModelId($models, $data);
        if ($existingId !== null) {
            return $existingId;
        }
        $modelName = AbstractOfferSource::normalizeText($data['model_name'] ?? '');
        if ($modelName === '') {
            return null;
        }
        $manufacturer = AbstractOfferSource::normalizeText($data['manufacturer'] ?? '');
        $revision = AbstractOfferSource::normalizeText($data['model_revision'] ?? '');
        $suffix = AbstractOfferSource::normalizeText($data['model_suffix'] ?? '');
        $number = AbstractOfferSource::normalizeText($data['model_number'] ?? '');
        
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.product_model');
        $ds->addRow([
            'project' => $project['id'],
            'product_category' => $project['product_category'] ?? null,
            'manufacturer' => $manufacturer !== '' ? $this->findOrCreateManufacturer($manufacturer, $transaction) : null,
            'model_name' => mb_substr($modelName, 0, 100),
            'model_revision' => $revision !== '' ? $revision : null,
            'model_suffix' => $suffix !== '' ? mb_substr($suffix, 0, 200) : null,
            'model_number' => $number !== '' ? mb_substr($number, 0, 50) : null,
            'manufactured_from_year' => $data['manufactured_from_year'] ?? null,
            'manufactured_to_year' => $data['manufactured_to_year'] ?? null
        ]);
        $ds->dataCreate(false, $transaction);
        return $ds->getUidColumn()->getValue(0);
    }

    /**
     * Finds a known model without merging different or unknown revisions.
     *
     * Explicit IDs and model numbers are shortcuts only within the same revision.
     * Empty revisions remain compatible with legacy models, but never with a known revision.
     *
     * @param array[] $models Models from the current project
     * @param array $data Model identity returned by the agent
     * @return mixed|null
     */
    protected static function findMatchingProductModelId(array $models, array $data)
    {
        $revision = mb_strtolower(AbstractOfferSource::normalizeText($data['model_revision'] ?? ''));
        $models = array_filter($models, static function (array $model) use ($revision) : bool {
            return $revision === mb_strtolower(AbstractOfferSource::normalizeText($model['model_revision'] ?? ''));
        });
        foreach ($models as $model) {
            if (isset($data['existing_model_id']) && (string) $data['existing_model_id'] === (string) $model['id']) {
                return $model['id'];
            }
        }
        $name = AbstractOfferSource::normalizeText($data['model_name'] ?? '');
        if ($name === '') {
            return null;
        }
        $manufacturer = AbstractOfferSource::normalizeText($data['manufacturer'] ?? '');
        $suffix = AbstractOfferSource::normalizeText($data['model_suffix'] ?? '');
        $number = AbstractOfferSource::normalizeText($data['model_number'] ?? '');
        foreach ($models as $model) {
            if ($number !== '' && mb_strtolower($number) === mb_strtolower($model['model_number'] ?? '')) {
                return $model['id'];
            }
            if (mb_strtolower($name) === mb_strtolower($model['model_name'] ?? '')
                && mb_strtolower($suffix) === mb_strtolower($model['model_suffix'] ?? '')
                && mb_strtolower($manufacturer) === mb_strtolower($model['manufacturer__name'] ?? '')
            ) {
                return $model['id'];
            }
        }
        return null;
    }
    
    /**
     * @param string $name
     * @param mixed $transaction
     * @return mixed
     */
    protected function findOrCreateManufacturer(string $name, $transaction)
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.manufacturer');
        $ds->getColumns()->addMultiple(['id', 'name']);
        $ds->getFilters()->addConditionFromString('name', $name, '==');
        $ds->dataRead();
        if ($ds->countRows() > 0) {
            return $ds->getCellValue('id', 0);
        }
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.manufacturer');
        $ds->addRow(['name' => mb_substr($name, 0, 100)]);
        $ds->dataCreate(false, $transaction);
        return $ds->getUidColumn()->getValue(0);
    }
    
    /**
     * Copies model properties from the offer to the model and vice versa - only filling missing values
     * 
     * @param mixed $modelId
     * @param array $requirements
     * @param array $offerValues
     * @param mixed $transaction
     * @return array the offer values enriched with model properties
     */
    protected function syncModelProperties($modelId, array $requirements, array $offerValues, $transaction) : array
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.product_model');
        $ds->getColumns()->addFromSystemAttributes();
        $ds->getColumns()->addMultiple(['properties_json']);
        $ds->getFilters()->addConditionFromString('id', $modelId, '==');
        $ds->dataRead();
        if ($ds->countRows() !== 1) {
            return $offerValues;
        }
        $modelValues = json_decode($ds->getCellValue('properties_json', 0) ?? '', true) ?: [];
        $modelChanged = false;
        foreach ($requirements as $req) {
            if (! $req['model_property_flag']) {
                continue;
            }
            $alias = $req['alias'];
            $offerHas = array_key_exists($alias, $offerValues) && $offerValues[$alias] !== null;
            $modelHas = array_key_exists($alias, $modelValues) && $modelValues[$alias] !== null;
            if ($offerHas && ! $modelHas) {
                $modelValues[$alias] = $offerValues[$alias];
                $modelChanged = true;
            } elseif ($modelHas && ! $offerHas) {
                $offerValues[$alias] = $modelValues[$alias];
            }
        }
        if ($modelChanged) {
            $ds->setCellValue('properties_json', 0, static::encodeJson($modelValues));
            $ds->dataUpdate(false, $transaction);
        }
        return $offerValues;
    }
    
    /**
     * Saves the new status of a shop offer together with additional values (e.g. data found by the AI)
     * 
     * @param DataSheetInterface $shopOffers
     * @param int $idx
     * @param int $status
     * @param ETLStepDataInterface $stepData
     * @param array $values
     * @return void
     */
    protected function updateShopOfferStatus(DataSheetInterface $shopOffers, int $idx, int $status, ETLStepDataInterface $stepData, array $values = []) : void
    {
        try {
            $update = $shopOffers->extractSystemColumns();
            $update->removeRows(array_values(array_diff(array_keys($shopOffers->getRows()), [$idx])));
            $update->getColumns()->addFromExpression('status')->setValueOnAllRows($status);
            $update->getColumns()->addFromExpression('modified_by_flow_run_oid')->setValueOnAllRows($stepData->getFlowRunUid());
            foreach ($values as $col => $value) {
                $update->getColumns()->addFromExpression($col)->setValueOnAllRows($value);
            }
            $update->dataUpdate();
        } catch (\Throwable $e) {
            $this->getWorkbench()->getLogger()->logException($e);
        }
    }
}
