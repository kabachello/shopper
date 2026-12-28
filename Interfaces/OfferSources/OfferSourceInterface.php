<?php
namespace kabachello\Shopper\Interfaces\OfferSources;

use exface\Core\Interfaces\iCanBeConvertedToUxon;
use exface\Core\Interfaces\WorkbenchDependantInterface;

/**
 * Prototype for sources of shop offers: saved searches in web shops, market places, mailboxes, etc.
 * 
 * Each offer source (`kabachello.Shopper.offer_source`) references a prototype class implementing
 * this interface via `prototype` and configures it via `uxon_config`. All prototypes in the `OfferSources`
 * folder of any app are listed in `kabachello.Shopper.offer_source_prototype`. The `OfferSourcing` ETL
 * step instantiates the prototypes and uses them as follows:
 * 
 * 1. `readSearchResults()` to get preview snapshots of all ads currently listed
 * 2. `isChanged()` to compare each preview with the last saved shop offer with the same ad number
 * 3. `readDetails()` for new or changed ads only to keep the load on the shop low
 * 4. `isChanged()` again to compare the full details with the last saved shop offer
 * 
 * @author Andrej Kabachnik
 */
interface OfferSourceInterface extends WorkbenchDependantInterface, iCanBeConvertedToUxon
{
    /**
     * Reads the search results and yields a preview snapshot for every ad found
     * 
     * @throws \kabachello\Shopper\Exceptions\OfferSourceError
     * @return \Generator<ShopOfferSnapshotInterface>
     */
    public function readSearchResults() : \Generator;
    
    /**
     * Loads the details page of the given ad and returns a snapshot with full information
     * 
     * @param ShopOfferSnapshotInterface $preview
     * @throws \kabachello\Shopper\Exceptions\OfferSourceError
     * @return ShopOfferSnapshotInterface
     */
    public function readDetails(ShopOfferSnapshotInterface $preview) : ShopOfferSnapshotInterface;
    
    /**
     * Returns TRUE if the current snapshot differs substantially from a previous one of the same ad
     * 
     * Only data available in both snapshots is compared: e.g. the description is only
     * compared if both snapshots contain details.
     * 
     * @param ShopOfferSnapshotInterface $previous
     * @param ShopOfferSnapshotInterface $current
     * @return bool
     */
    public function isChanged(ShopOfferSnapshotInterface $previous, ShopOfferSnapshotInterface $current) : bool;
}
