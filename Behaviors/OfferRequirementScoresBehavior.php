<?php
namespace kabachello\Shopper\Behaviors;

use exface\Core\CommonLogic\Model\Behaviors\AbstractBehavior;
use exface\Core\Events\DataSheet\OnCreateDataEvent;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Interfaces\Model\BehaviorInterface;

/**
 * Creates unknown assessments when an offer or project requirement is added.
 *
 * Attach this behavior to both `offer` and `project_requirement` so that every
 * requirement appears immediately, even before AI enrichment has run. Existing
 * assessments and manual overrides are never changed.
 *
 * Example configuration on either object:
 *
 * ```json
 * {
 *     "name": "Initialize requirement assessments"
 * }
 *
 * ```
 */
class OfferRequirementScoresBehavior extends AbstractBehavior
{
    /**
     * {@inheritDoc}
     * @see AbstractBehavior::registerEventListeners()
     */
    protected function registerEventListeners() : BehaviorInterface
    {
        $this->getWorkbench()->eventManager()->addListener(
            OnCreateDataEvent::getEventName(),
            [$this, 'onCreateInitializeScores'],
            $this->getPriority()
        );
        return $this;
    }

    /**
     * {@inheritDoc}
     * @see AbstractBehavior::unregisterEventListeners()
     */
    protected function unregisterEventListeners() : BehaviorInterface
    {
        $this->getWorkbench()->eventManager()->removeListener(
            OnCreateDataEvent::getEventName(),
            [$this, 'onCreateInitializeScores']
        );
        return $this;
    }

    /**
     * Creates the new offer/requirement pairs in the caller's transaction.
     *
     * @param OnCreateDataEvent $event
     * @return void
     */
    public function onCreateInitializeScores(OnCreateDataEvent $event) : void
    {
        $input = $event->getDataSheet();
        if ($this->isDisabled() || ! $input->getMetaObject()->isExactly($this->getObject()) || $input->isEmpty()) {
            return;
        }
        $logbook = $this->createLogBook($event);
        if (! $this->beginWork($event, $logbook)) {
            return;
        }
        try {
            $created = $input->extractSystemColumns();
            $created->getColumns()->addFromExpression('project');
            $created->getFilters()->addConditionFromColumnValues($input->getUidColumn());
            $created->removeRows()->dataRead();
            $newOffer = $this->getObject()->is('kabachello.Shopper.offer');
            $other = DataSheetFactory::createFromObjectIdOrAlias(
                $this->getWorkbench(),
                $newOffer ? 'kabachello.Shopper.project_requirement' : 'kabachello.Shopper.offer'
            );
            $other->getColumns()->addMultiple(['id', 'project']);
            $other->getFilters()->addConditionFromValueArray('project', $created->getColumnValues('project'));
            $other->dataRead();
            $scores = DataSheetFactory::createFromObjectIdOrAlias($this->getWorkbench(), 'kabachello.Shopper.offer_requirement_score');
            foreach ($created->getRows() as $row) {
                foreach ($other->getRows() as $related) {
                    if ((string) $related['project'] !== (string) $row['project']) {
                        continue;
                    }
                    $scores->addRow([
                        'offer' => $newOffer ? $row['id'] : $related['id'],
                        'project_requirement' => $newOffer ? $related['id'] : $row['id']
                    ]);
                }
            }
            if (! $scores->isEmpty()) {
                $scores->dataCreate(false, $event->getTransaction());
            }
            $logbook->addLine('Created ' . $scores->countRows() . ' unknown requirement assessments');
        } finally {
            $this->finishWork($event, $logbook);
        }
    }
}
