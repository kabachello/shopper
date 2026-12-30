<?php
namespace kabachello\Shopper\ETLPrototypes;

use axenox\ETL\Interfaces\ETLStepDataInterface;
use exface\Core\DataTypes\MessageTypeDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Factories\DataSheetFactory;
use kabachello\Shopper\Common\ETL\AbstractAiStep;

/**
 * Lets an AI agent analyse complete offers: write a summary and risks, score every criteria and update model knowledge
 * 
 * This is the last (load) step of the Shopper offer flow. Use `kabachello.Shopper.offer` as from-object and
 * `kabachello.Shopper.offer_score` as to-object. The step processes all offers, that have shop offers in status 
 * `60 requirements analysed` - i.e. new offers and offers with new or changed ads. Offers in status `20 irrelevant`,
 * `80 rejected` or `100 obsolete` are skipped.
 * 
 * The agent (`agent_alias`, default `kabachello.Shopper.offer_analysis`) receives the project with its criteria,
 * the offer with all requirement values, all its shop offers (history of ads), the knowledge about the product 
 * model and all user feedback. It answers with:
 * 
 * - a summary and the risks of the offer
 * - a score (0-100%) with a reasoning for every criteria of the project - saved in `kabachello.Shopper.offer_score`
 * - updated knowledge about the product model (summary, verdict, relevance, risks, notes) if a model is assigned
 * 
 * The offer gets status `50 analysed` and its shop offers `100 processed`. The weighted average of all scores 
 * is available in `score_criteria`. `score_requirements` ranks fulfilment separately,
 * and `score_total` combines both with double weight for criteria.
 * 
 * ## Examples
 * 
 * ```json
 * {
 *     "agent_alias": "kabachello.Shopper.offer_analysis",
 *     "max_rows_per_run": 10
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 */
class OfferAiAnalysis extends AbstractAiStep
{
    const SHOP_OFFER_ANALYSED = 60;
    const SHOP_OFFER_PROCESSED = 100;
    
    const OFFER_ACTIVE = 10;
    const OFFER_IRRELEVANT = 20;
    const OFFER_ANALYSED = 50;
    const OFFER_REJECTED = 80;
    const OFFER_OBSOLETE = 100;
    
    const MAX_DESCRIPTION_LENGTH = 6000;
    
    /**
     * {@inheritDoc}
     * @see \kabachello\Shopper\Common\ETL\AbstractAiStep::getAgentAliasDefault()
     */
    protected function getAgentAliasDefault() : string
    {
        return 'kabachello.Shopper.offer_analysis';
    }
    
    /**
     * {@inheritDoc}
     * @see \axenox\ETL\Interfaces\DataFlowStepInterface::run()
     */
    public function run(ETLStepDataInterface $stepData) : \Generator
    {
        if (! $this->getFromObject()->is('kabachello.Shopper.offer')) {
            throw new RuntimeException('OfferAiAnalysis requires `kabachello.Shopper.offer` as from-object, got ' . $this->getFromObject()->getAliasWithNamespace());
        }
        
        $offerIds = $this->findOffersToAnalyse();
        yield 'Found ' . count($offerIds) . ' offers to analyse' . PHP_EOL;
        
        $stats = ['analysed' => 0, 'scores' => 0, 'errors' => 0];
        foreach ($offerIds as $offerId) {
            $label = 'Offer ' . $offerId;
            try {
                yield '  analysing ' . $label . '...';
                $stats['scores'] += $this->analyseOffer($offerId, $stepData);
                $stats['analysed']++;
                yield ' done' . PHP_EOL;
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->takeErrorNote($stepData, $e, $label . ' could not be analysed by AI');
                $this->postponeOffer($offerId, $stepData);
                yield ' ERROR: ' . $e->getMessage() . PHP_EOL;
            }
        }
        
        $msg = "Analysed {$stats['analysed']} offers and saved {$stats['scores']} criteria scores"
            . ($stats['errors'] > 0 ? ", {$stats['errors']} errors" : '');
        $this->takeNote($stepData, $msg, $stats['errors'] > 0 ? MessageTypeDataType::WARNING : MessageTypeDataType::SUCCESS, [
            'reads' => count($offerIds),
            'writes' => $stats['scores'],
            'errors' => $stats['errors']
        ]);
        yield $msg . PHP_EOL;
        
        return $this->createResult($stepData, count($offerIds));
    }
    
    /**
     * Returns ids of offers with shop offers in status `60 requirements analysed` - least recently attempted first
     * 
     * Failed attempts touch the shop offers (see `postponeOffer()`), so offers failing repeatedly move to the end 
     * of the queue and cannot block others.
     * 
     * @return array
     */
    protected function findOffersToAnalyse() : array
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.shop_offer');
        $ds->getColumns()->addMultiple(['offer']);
        $ds->getFilters()->addConditionFromString('status', self::SHOP_OFFER_ANALYSED, '==');
        $ds->getFilters()->addConditionFromValueArray('offer__status', [self::OFFER_ACTIVE, self::OFFER_ANALYSED]);
        $ds->getSorters()->addFromString('modified_on', 'ASC');
        $ds->getSorters()->addFromString('id', 'ASC');
        $ds->dataRead();
        $ids = array_values(array_unique(array_filter($ds->getColumnValues('offer'), fn($v) => $v !== null && $v !== '')));
        if ($this->getMaxRowsPerRun() > 0) {
            $ids = array_slice($ids, 0, $this->getMaxRowsPerRun());
        }
        return $ids;
    }
    
    /**
     * Analyses a single offer and returns the number of scores saved
     * 
     * @param mixed $offerId
     * @param ETLStepDataInterface $stepData
     * @return int
     */
    protected function analyseOffer($offerId, ETLStepDataInterface $stepData) : int
    {
        $offerSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer');
        $offerSheet->getColumns()->addFromSystemAttributes();
        $offerSheet->getColumns()->addMultiple([
            'project', 'name', 'description', 'price', 'seller_name', 'seller_address', 'status',
            'summary', 'risks', 'feedback', 'product_model', 'product_model__label', 'product_model__model_number',
            'product_model__summary', 'product_model__verdict', 'product_model__relevance', 'product_model__risks',
            'product_model__notes', 'product_model__properties_json'
        ]);
        $offerSheet->getFilters()->addConditionFromString('id', $offerId, '==');
        $offerSheet->dataRead();
        if ($offerSheet->countRows() !== 1) {
            throw new RuntimeException('Offer ' . $offerId . ' not found');
        }
        $offer = $offerSheet->getRow(0);
        $offer['requirement_assessments'] = $this->readRequirementAssessments($offerId);
        $project = $this->getProject($offer['project']);
        $requirements = $this->getRequirements($offer['project']);
        $criteria = $this->readCriteria($offer['project'], $offerId);
        if (empty($criteria)) {
            throw new RuntimeException('Project ' . $project['name'] . ' has no criteria - nothing to score');
        }
        $shopOffers = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.shop_offer');
        $shopOffers->getColumns()->addFromSystemAttributes();
        $shopOffers->getColumns()->addMultiple([
            'shop__name', 'url', 'title', 'price', 'description', 'metadata_json', 'last_seen_on', 'status'
        ]);
        $shopOffers->getFilters()->addConditionFromString('offer', $offerId, '==');
        $shopOffers->getSorters()->addFromString('id', 'ASC');
        $shopOffers->dataRead();
        
        $response = $this->callAgent($this->buildPrompt($project, $requirements, $criteria, $offer, $shopOffers->getRows()));
        $json = $response->getJson();
        $this->linkConversation($offerId, $response->getConversationId());
        
        $transaction = $this->getWorkbench()->data()->startTransaction();
        try {
            // Scores
            $scoreSheet = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer_score');
            $scoreSheet->getColumns()->addFromSystemAttributes();
            $scoreSheet->getColumns()->addMultiple(['offer', 'criteria', 'score', 'reasoning']);
            $newScores = $scoreSheet->copy();
            $cnt = 0;
            foreach (($json['scores'] ?? []) as $item) {
                $criteriaId = (string) ($item['criteria_id'] ?? '');
                if (! array_key_exists($criteriaId, $criteria) || ! is_numeric($item['score'] ?? null)) {
                    continue;
                }
                $score = max(0, min(100, (float) $item['score']));
                $existing = $criteria[$criteriaId]['score_row'];
                if ($existing !== null) {
                    $scoreSheet->addRow([
                        'id' => $existing['id'],
                        'modified_on' => $existing['modified_on'],
                        'offer' => $offerId,
                        'criteria' => $criteriaId,
                        'score' => $score,
                        'reasoning' => $item['reasoning'] ?? null
                    ]);
                } else {
                    $newScores->addRow([
                        'offer' => $offerId,
                        'criteria' => $criteriaId,
                        'score' => $score,
                        'reasoning' => $item['reasoning'] ?? null
                    ]);
                }
                $cnt++;
            }
            if ($scoreSheet->countRows() > 0) {
                $scoreSheet->dataUpdate(false, $transaction);
            }
            if ($newScores->countRows() > 0) {
                $newScores->getColumns()->removeByKey('id');
                $newScores->getColumns()->removeByKey('modified_on');
                $newScores->dataCreate(false, $transaction);
            }
            
            // Product model knowledge
            $modelData = $json['product_model'] ?? null;
            if (! empty($modelData) && ($offer['product_model'] ?? '') !== '' && $offer['product_model'] !== null) {
                $this->updateProductModel($offer['product_model'], $modelData, $transaction);
            }
            
            // Offer
            $offerUpdate = $offerSheet->extractSystemColumns();
            $offerUpdate->getColumns()->addMultiple(['summary', 'risks', 'status']);
            $offerUpdate->setCellValue('summary', 0, $json['summary'] ?? $offer['summary']);
            $offerUpdate->setCellValue('risks', 0, $json['risks'] ?? $offer['risks']);
            $offerUpdate->setCellValue('status', 0, (int) $offer['status'] === self::OFFER_ACTIVE ? self::OFFER_ANALYSED : $offer['status']);
            $offerUpdate->dataUpdate(false, $transaction);
            
            // Shop offers
            $processed = $shopOffers->extractSystemColumns();
            $notAnalysed = [];
            foreach ($shopOffers->getRows() as $idx => $row) {
                if ((int) $row['status'] !== self::SHOP_OFFER_ANALYSED) {
                    $notAnalysed[] = $idx;
                }
            }
            $processed->removeRows($notAnalysed);
            if ($processed->countRows() > 0) {
                $processed->getColumns()->addFromExpression('status')->setValueOnAllRows(self::SHOP_OFFER_PROCESSED);
                $processed->getColumns()->addFromExpression('modified_by_flow_run_oid')->setValueOnAllRows($stepData->getFlowRunUid());
                $processed->dataUpdate(false, $transaction);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollback();
            throw $e;
        }
        return $cnt;
    }
    
    /**
     * Moves an offer to the end of the analysis queue by touching its waiting shop offers
     * 
     * The shop offers stay in status `60 requirements analysed`, so the analysis is retried in later runs, but
     * only after all other waiting offers had their turn.
     * 
     * @param mixed $offerId
     * @param ETLStepDataInterface $stepData
     * @return void
     */
    protected function postponeOffer($offerId, ETLStepDataInterface $stepData) : void
    {
        try {
            $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.shop_offer');
            $ds->getColumns()->addFromSystemAttributes();
            $ds->getFilters()->addConditionFromString('offer', $offerId, '==');
            $ds->getFilters()->addConditionFromString('status', self::SHOP_OFFER_ANALYSED, '==');
            $ds->dataRead();
            if ($ds->countRows() > 0) {
                $ds->getColumns()->addFromExpression('modified_by_flow_run_oid')->setValueOnAllRows($stepData->getFlowRunUid());
                $ds->dataUpdate();
            }
        } catch (\Throwable $e) {
            $this->getWorkbench()->getLogger()->logException($e);
        }
    }
    
    /**
     * Returns the criteria of the project with their current score for the offer, keyed by criteria id
     * 
     * @param mixed $projectId
     * @param mixed $offerId
     * @return array<string, array> each with `name`, `description`, `weight` and `score_row` (existing score or NULL)
     */
    protected function readCriteria($projectId, $offerId) : array
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.project_criteria');
        $ds->getColumns()->addMultiple(['id', 'name', 'description', 'weight']);
        $ds->getFilters()->addConditionFromString('project', $projectId, '==');
        $ds->getSorters()->addFromString('sorter', 'ASC');
        $ds->dataRead();
        $criteria = [];
        foreach ($ds->getRows() as $row) {
            $row['score_row'] = null;
            $criteria[(string) $row['id']] = $row;
        }
        
        $scores = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer_score');
        $scores->getColumns()->addFromSystemAttributes();
        $scores->getColumns()->addMultiple(['criteria', 'score', 'reasoning', 'feedback']);
        $scores->getFilters()->addConditionFromString('offer', $offerId, '==');
        $scores->dataRead();
        foreach ($scores->getRows() as $row) {
            if (array_key_exists((string) $row['criteria'], $criteria)) {
                $criteria[(string) $row['criteria']]['score_row'] = $row;
            }
        }
        return $criteria;
    }
    
    /**
     * Builds the prompt for the AI agent
     * 
     * @param array $project
     * @param array $requirements
     * @param array $criteria
     * @param array $offer
     * @param array $shopOffers
     * @return string
     */
    protected function buildPrompt(array $project, array $requirements, array $criteria, array $offer, array $shopOffers) : string
    {
        // The first line becomes the title of the conversation
        $md = 'Analysis of offer ' . $offer['id'] . ': ' . $offer['name'] . "\n\n";
        $md .= $this->buildMarkdownProject($project);
        
        $md .= "\n## Criteria to score\n\n"
            . "Weights: 0 = not ranked, 1 = low, 2 = medium, 3 = high, 4 = critical.\n\n"
            . "| criteria_id | name | weight | description | previous score | user feedback |\n|---|---|---|---|---|---|\n";
        foreach ($criteria as $id => $crit) {
            $prev = $crit['score_row'];
            $md .= '| ' . implode(' | ', [
                $id,
                $crit['name'],
                $crit['weight'],
                str_replace(["\n", '|'], [' ', '/'], $crit['description'] ?? ''),
                $prev !== null && $prev['score'] !== null ? $prev['score'] : '',
                $prev !== null ? str_replace(["\n", '|'], [' ', '/'], $prev['feedback'] ?? '') : ''
            ]) . " |\n";
        }
        
        $assessments = $offer['requirement_assessments'] ?? [];
        $md .= "\n## Requirements and the values of this offer\n\n"
            . "Weights: 0 = not ranked (informational only - do not take into account when scoring), 1 = low, 2 = medium, 3 = high, 4 = critical.\n\n"
            . "Unknown fulfilment counts as 25% for ranking, not as evidence of fulfilment. User feedback marks authoritative manual overrides.\n\n"
            . "| requirement | condition | weight | value | fulfilment % | AI comment | user feedback |\n|---|---|---|---|---|---|---|\n";
        foreach ($requirements as $req) {
            $assessment = $assessments[$req['alias']] ?? [];
            $value = $assessment['value'] ?? null;
            $md .= '| ' . $req['name'] . ' | ' . ($req['condition'] ?? '') . ' | ' . $req['weight'] . ' | '
                . str_replace(["\n", '|'], [' ', '/'], $value ?? 'unknown') . ' | '
                . ($assessment['score'] ?? 'unknown') . ' | '
                . str_replace(["\n", '|'], [' ', '/'], $assessment['comment'] ?? '') . ' | '
                . str_replace(["\n", '|'], [' ', '/'], $assessment['feedback'] ?? '') . " |\n";
        }
        
        $md .= "\n## Offer\n\n"
            . '- Title: ' . $offer['name'] . "\n"
            . '- Price: ' . (($offer['price'] ?? '') !== '' ? $offer['price'] . ' EUR' : 'unknown') . "\n"
            . '- Seller: ' . ($offer['seller_name'] ?? '') . ', ' . ($offer['seller_address'] ?? '') . "\n";
        if (($offer['feedback'] ?? '') !== '') {
            $md .= "\n### Feedback of the user about this offer\n\n" . $offer['feedback'] . "\n";
        }
        if (($offer['summary'] ?? '') !== '') {
            $md .= "\n### Your previous summary\n\n" . $offer['summary'] . "\n";
        }
        
        $md .= "\n## Product model\n\n";
        if (($offer['product_model'] ?? '') === '' || $offer['product_model'] === null) {
            $md .= "No product model assigned. Set `product_model` to null in your answer.\n";
        } else {
            $md .= '- Model: ' . $offer['product_model__label'] . "\n"
                . '- Model number: ' . ($offer['product_model__model_number'] ?? '') . "\n"
                . '- Known properties: `' . ($offer['product_model__properties_json'] ?? '{}') . "`\n"
                . "\n### Current knowledge about the model\n\n"
                . "Summary: " . ($offer['product_model__summary'] ?? '-') . "\n\n"
                . "Verdict: " . ($offer['product_model__verdict'] ?? '-') . "\n\n"
                . "Relevance: " . ($offer['product_model__relevance'] ?? '-') . "\n\n"
                . "Risks: " . ($offer['product_model__risks'] ?? '-') . "\n\n"
                . "Notes: " . ($offer['product_model__notes'] ?? '-') . "\n";
        }
        
        $md .= "\n## Ads of this offer in shops (oldest first)\n";
        foreach ($shopOffers as $so) {
            $description = trim($so['description'] ?? '');
            if (mb_strlen($description) > self::MAX_DESCRIPTION_LENGTH) {
                $description = mb_substr($description, 0, self::MAX_DESCRIPTION_LENGTH) . ' [...]';
            }
            $md .= "\n### " . ($so['shop__name'] ?? '') . ': ' . ($so['title'] ?? '') . "\n\n"
                . '- URL: ' . ($so['url'] ?? '') . "\n"
                . '- Price: ' . (($so['price'] ?? '') !== '' ? $so['price'] . ' EUR' : 'unknown') . "\n"
                . '- Last seen: ' . ($so['last_seen_on'] ?? 'unknown (manual entry)') . "\n";
            if (($so['metadata_json'] ?? '') !== '') {
                $md .= "\nStructured data from the shop:\n\n```json\n" . $so['metadata_json'] . "\n```\n";
            }
            $md .= "\nDescription:\n\n" . ($description !== '' ? $description : '(no description)') . "\n";
        }
        return $md;
    }
    
    /**
     * Saves the knowledge about the product model returned by the AI
     * 
     * @param mixed $modelId
     * @param array $data
     * @param mixed $transaction
     * @return void
     */
    protected function updateProductModel($modelId, array $data, $transaction) : void
    {
        $ds = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.product_model');
        $ds->getColumns()->addFromSystemAttributes();
        $ds->getFilters()->addConditionFromString('id', $modelId, '==');
        $ds->dataRead();
        if ($ds->countRows() !== 1) {
            return;
        }
        foreach (['summary', 'verdict', 'risks', 'notes'] as $col) {
            if (($data[$col] ?? '') !== '') {
                $ds->getColumns()->addFromExpression($col)->setValue(0, $data[$col]);
            }
        }
        if (is_numeric($data['relevance'] ?? null)) {
            $ds->getColumns()->addFromExpression('relevance')->setValue(0, max(-2, min(2, (int) $data['relevance'])));
        }
        $ds->dataUpdate(false, $transaction);
    }
}
