<?php
namespace kabachello\Shopper\Interfaces\OfferSources;

/**
 * Normalized snapshot of an ad in a shop - the data an offer source extracts for a shop offer
 * 
 * Offer sources first produce snapshots from search results (preview data only) and may
 * later load the details of the ad page into the same snapshot (see `hasDetails()`).
 * 
 * @author Andrej Kabachnik
 */
interface ShopOfferSnapshotInterface
{
    /**
     * Identifier of the ad in the shop (not necessarily unique over time!)
     * 
     * @return string
     */
    public function getAdNo() : string;
    
    /**
     * @return string|null
     */
    public function getUrl() : ?string;
    
    /**
     * @return string|null
     */
    public function getTitle() : ?string;
    
    /**
     * Price as number or NULL if the ad has no numeric price (e.g. "VB" or "Zu verschenken")
     * 
     * @return float|null
     */
    public function getPrice() : ?float;
    
    /**
     * @return string|null
     */
    public function getSellerName() : ?string;
    
    /**
     * @return string|null
     */
    public function getSellerAddress() : ?string;
    
    /**
     * Description text as-is: shortened preview text or the full description if details were loaded
     * 
     * @return string|null
     */
    public function getDescription() : ?string;
    
    /**
     * Structured properties provided by the shop as-is (e.g. `Kilometerstand`, `Erstzulassung`)
     * 
     * @return array<string, mixed>
     */
    public function getMetadata() : array;
    
    /**
     * URLs of all images of the ad in their original order
     * 
     * @return string[]
     */
    public function getImageUrls() : array;
    
    /**
     * Returns TRUE if the details page of the ad was already read into this snapshot
     * 
     * @return bool
     */
    public function hasDetails() : bool;
}
