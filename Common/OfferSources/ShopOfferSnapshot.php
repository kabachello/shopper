<?php
namespace kabachello\Shopper\Common\OfferSources;

use kabachello\Shopper\Interfaces\OfferSources\ShopOfferSnapshotInterface;

/**
 * Default implementation of a shop offer snapshot - a simple data container filled by offer sources
 * 
 * @author Andrej Kabachnik
 */
class ShopOfferSnapshot implements ShopOfferSnapshotInterface
{
    private string $adNo;
    private ?string $url = null;
    private ?string $title = null;
    private ?float $price = null;
    private ?string $sellerName = null;
    private ?string $sellerAddress = null;
    private ?string $description = null;
    private array $metadata = [];
    private array $imageUrls = [];
    private bool $details = false;
    
    /**
     * @param string $adNo
     */
    public function __construct(string $adNo)
    {
        $this->adNo = $adNo;
    }
    
    /**
     * {@inheritDoc}
     * @see ShopOfferSnapshotInterface::getAdNo()
     */
    public function getAdNo() : string
    {
        return $this->adNo;
    }
    
    /**
     * {@inheritDoc}
     * @see ShopOfferSnapshotInterface::getUrl()
     */
    public function getUrl() : ?string
    {
        return $this->url;
    }
    
    /**
     * @param string|null $url
     * @return ShopOfferSnapshot
     */
    public function setUrl(?string $url) : ShopOfferSnapshot
    {
        $this->url = $url;
        return $this;
    }
    
    /**
     * {@inheritDoc}
     * @see ShopOfferSnapshotInterface::getTitle()
     */
    public function getTitle() : ?string
    {
        return $this->title;
    }
    
    /**
     * @param string|null $title
     * @return ShopOfferSnapshot
     */
    public function setTitle(?string $title) : ShopOfferSnapshot
    {
        $this->title = $title;
        return $this;
    }
    
    /**
     * {@inheritDoc}
     * @see ShopOfferSnapshotInterface::getPrice()
     */
    public function getPrice() : ?float
    {
        return $this->price;
    }
    
    /**
     * @param float|null $price
     * @return ShopOfferSnapshot
     */
    public function setPrice(?float $price) : ShopOfferSnapshot
    {
        $this->price = $price;
        return $this;
    }
    
    /**
     * {@inheritDoc}
     * @see ShopOfferSnapshotInterface::getSellerName()
     */
    public function getSellerName() : ?string
    {
        return $this->sellerName;
    }
    
    /**
     * @param string|null $name
     * @return ShopOfferSnapshot
     */
    public function setSellerName(?string $name) : ShopOfferSnapshot
    {
        $this->sellerName = $name;
        return $this;
    }
    
    /**
     * {@inheritDoc}
     * @see ShopOfferSnapshotInterface::getSellerAddress()
     */
    public function getSellerAddress() : ?string
    {
        return $this->sellerAddress;
    }
    
    /**
     * @param string|null $address
     * @return ShopOfferSnapshot
     */
    public function setSellerAddress(?string $address) : ShopOfferSnapshot
    {
        $this->sellerAddress = $address;
        return $this;
    }
    
    /**
     * {@inheritDoc}
     * @see ShopOfferSnapshotInterface::getDescription()
     */
    public function getDescription() : ?string
    {
        return $this->description;
    }
    
    /**
     * @param string|null $text
     * @return ShopOfferSnapshot
     */
    public function setDescription(?string $text) : ShopOfferSnapshot
    {
        $this->description = $text;
        return $this;
    }
    
    /**
     * {@inheritDoc}
     * @see ShopOfferSnapshotInterface::getMetadata()
     */
    public function getMetadata() : array
    {
        return $this->metadata;
    }
    
    /**
     * @param array<string, mixed> $metadata
     * @return ShopOfferSnapshot
     */
    public function setMetadata(array $metadata) : ShopOfferSnapshot
    {
        $this->metadata = $metadata;
        return $this;
    }
    
    /**
     * Adds or replaces a single metadata property
     * 
     * @param string $key
     * @param mixed $value
     * @return ShopOfferSnapshot
     */
    public function setMetadataValue(string $key, $value) : ShopOfferSnapshot
    {
        $this->metadata[$key] = $value;
        return $this;
    }
    
    /**
     * {@inheritDoc}
     * @see ShopOfferSnapshotInterface::getImageUrls()
     */
    public function getImageUrls() : array
    {
        return $this->imageUrls;
    }
    
    /**
     * @param string[] $urls
     * @return ShopOfferSnapshot
     */
    public function setImageUrls(array $urls) : ShopOfferSnapshot
    {
        $this->imageUrls = array_values(array_unique(array_filter($urls)));
        return $this;
    }
    
    /**
     * {@inheritDoc}
     * @see ShopOfferSnapshotInterface::hasDetails()
     */
    public function hasDetails() : bool
    {
        return $this->details;
    }
    
    /**
     * Marks this snapshot as containing the information from the details page of the ad
     * 
     * @param bool $trueOrFalse
     * @return ShopOfferSnapshot
     */
    public function setHasDetails(bool $trueOrFalse) : ShopOfferSnapshot
    {
        $this->details = $trueOrFalse;
        return $this;
    }
}
