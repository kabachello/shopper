<?php
namespace kabachello\Shopper\OfferSources;

use kabachello\Shopper\Common\OfferSources\AbstractOfferSource;
use kabachello\Shopper\Common\OfferSources\ShopOfferSnapshot;
use kabachello\Shopper\Exceptions\OfferSourceError;
use kabachello\Shopper\Interfaces\OfferSources\ShopOfferSnapshotInterface;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Monitors a saved search on kleinanzeigen.de and reads the ads found there
 * 
 * Run a search on kleinanzeigen.de in your browser with all the filters you need (category,
 * location, radius, price range, etc.) and copy the URL of the result page into `search_url`.
 * The source will read the results page by page (up to `max_pages`) and open the details page
 * of every new or changed ad to read the full description, the vehicle data, the equipment list,
 * the seller and all images.
 * 
 * Kleinanzeigen often shows paid "top ads" on top of the results. They match your search, but 
 * appear on every run. Set `exclude_top_ads` to `true` to ignore them.
 * 
 * ## Examples
 * 
 * ### Peugeot 5008 within 150 km around Radebeul, 10.000 - 25.000 EUR, max. 100.000 km
 * 
 * ```json
 * {
 *     "search_url": "https://www.kleinanzeigen.de/s-autos/01445/sortierung:empfohlen/preis:10000:25000/5008/k0c216l4057r150+autos.km_i:%2C100000",
 *     "max_pages": 3,
 *     "exclude_top_ads": true
 * }
 *  
 * ```
 * 
 * @author Andrej Kabachnik
 */
class KleinanzeigenDeScraper extends AbstractOfferSource
{
    const META_LISTING_TAGS = 'Merkmale';
    const META_EQUIPMENT = 'Ausstattung';
    const META_SELLER_TYPE = 'Anbieter';
    const META_SELLER_ID = 'Anbieter-ID';
    const META_PUBLISHED = 'Online seit';
    const META_PRICE_TEXT = 'Preis';
    const META_TOP_AD = 'Top-Anzeige';
    
    private ?string $searchUrl = null;
    private int $maxPages = 3;
    private bool $excludeTopAds = false;
    
    /**
     * {@inheritDoc}
     * @see \kabachello\Shopper\Interfaces\OfferSources\OfferSourceInterface::readSearchResults()
     */
    public function readSearchResults() : \Generator
    {
        $url = $this->getSearchUrl();
        $visited = [];
        $page = 1;
        while ($url !== null && $page <= $this->maxPages) {
            $visited[] = $url;
            $html = $this->requestHtml($url);
            $snapshots = $this->parseSearchResults($html, $url);
            if (empty($snapshots) && $page === 1 && stripos($html, 'data-adid') === false && stripos($html, 'srchrslt') === false) {
                throw new OfferSourceError($this, 'No search results found - the HTML structure of Kleinanzeigen probably changed', $url);
            }
            foreach ($snapshots as $snapshot) {
                if ($this->excludeTopAds && ($snapshot->getMetadata()[self::META_TOP_AD] ?? false) === true) {
                    continue;
                }
                yield $snapshot;
            }
            $url = $this->findNextPageUrl($html, $url);
            if ($url !== null && in_array($url, $visited, true)) {
                $url = null;
            }
            $page++;
        }
    }
    
    /**
     * {@inheritDoc}
     * @see \kabachello\Shopper\Interfaces\OfferSources\OfferSourceInterface::readDetails()
     */
    public function readDetails(ShopOfferSnapshotInterface $preview) : ShopOfferSnapshotInterface
    {
        if ($preview->getUrl() === null) {
            throw new OfferSourceError($this, 'Cannot read details of ad ' . $preview->getAdNo() . ': no URL known');
        }
        $html = $this->requestHtml($preview->getUrl());
        return $this->parseDetails($html, $preview);
    }
    
    /**
     * Extracts preview snapshots of all ads on a search results page
     * 
     * Ads in the "more results in other locations" block at the end of the list are ignored as
     * they do not match the search filters.
     * 
     * @param string $html
     * @param string $pageUrl
     * @return ShopOfferSnapshot[]
     */
    public function parseSearchResults(string $html, string $pageUrl) : array
    {
        $crawler = new Crawler($html, $pageUrl);
        $excluded = $crawler->filter('#srchrslt-adtable-altads article[data-adid]')->each(fn(Crawler $node) => $node->attr('data-adid'));
        $topAdIds = $this->findTopAdIds($html);
        $results = [];
        foreach ($crawler->filter('article[data-adid]') as $node) {
            $article = new Crawler($node, $pageUrl);
            $adNo = trim((string) $article->attr('data-adid'));
            if ($adNo === '' || in_array($adNo, $excluded, true) || array_key_exists($adNo, $results)) {
                continue;
            }
            $snapshot = new ShopOfferSnapshot($adNo);
            $href = $article->attr('data-href');
            if ($href) {
                $snapshot->setUrl(static::buildAbsoluteUrl($href, $pageUrl));
            }
            $snapshot->setTitle($this->findText($article, 'h3'));
            $snapshot->setDescription($this->findText($article, 'h3 + p'));
            $priceText = $this->findText($article, 'p.text-title3.font-strong');
            $snapshot->setPrice(static::parseGermanPrice($priceText));
            $snapshot->setSellerAddress($this->findText($article, '[data-title="locationOutline"] + span'));
            $image = $article->filter('[data-image-container] img');
            if ($image->count() > 0 && $image->attr('src')) {
                $snapshot->setImageUrls([$image->attr('src')]);
            }
            $tags = $article->filter('span[data-dhl-promotion]')->each(fn(Crawler $tag) => static::normalizeText($tag->text('')));
            $snapshot->setMetadata([
                self::META_PRICE_TEXT => $priceText,
                self::META_LISTING_TAGS => array_values(array_filter($tags)),
                self::META_TOP_AD => in_array($adNo, $topAdIds, true)
            ]);
            $results[$adNo] = $snapshot;
        }
        return array_values($results);
    }
    
    /**
     * Returns the URL of the next results page or NULL if this is the last page
     * 
     * @param string $html
     * @param string $pageUrl
     * @return string|null
     */
    public function findNextPageUrl(string $html, string $pageUrl) : ?string
    {
        $current = $this->findPageNumberInUrl($pageUrl);
        $crawler = new Crawler($html, $pageUrl);
        $candidates = [];
        foreach ($crawler->filter('a[href*="seite:"]') as $node) {
            $href = $node->getAttribute('href');
            $no = $this->findPageNumberInUrl($href);
            if ($no > $current) {
                $candidates[$no] = static::buildAbsoluteUrl($href, $pageUrl);
            }
        }
        if (empty($candidates)) {
            return null;
        }
        ksort($candidates);
        return reset($candidates);
    }
    
    /**
     * Reads the details page of an ad into a new snapshot, that keeps preview data missing on the details page
     * 
     * @param string $html
     * @param ShopOfferSnapshotInterface $preview
     * @return ShopOfferSnapshot
     */
    public function parseDetails(string $html, ShopOfferSnapshotInterface $preview) : ShopOfferSnapshot
    {
        $crawler = new Crawler($html, $preview->getUrl() ?? 'https://www.kleinanzeigen.de/');
        $title = $this->findText($crawler, '#viewad-title');
        if ($title === null) {
            throw new OfferSourceError($this, 'Cannot read details of ad ' . $preview->getAdNo() . ': no title found - the ad may be deleted or the HTML structure changed', $preview->getUrl());
        }
        
        $snapshot = (new ShopOfferSnapshot($preview->getAdNo()))
            ->setUrl($preview->getUrl())
            ->setTitle($title)
            ->setHasDetails(true);
        
        // Price: prefer the machine readable price, the text may contain "VB" or other remarks
        $priceText = $this->findText($crawler, '#viewad-price');
        $priceMeta = $crawler->filter('#viewad-main-info meta[itemprop="price"]');
        $price = $priceMeta->count() > 0 && is_numeric($priceMeta->attr('content')) ? (float) $priceMeta->attr('content') : null;
        $snapshot->setPrice($price ?: static::parseGermanPrice($priceText));
        
        // Seller
        $street = $this->findText($crawler, '#street-address');
        $street = $street !== null ? rtrim($street, " ,\u{00A0}") : null;
        $locality = $this->findText($crawler, '#viewad-locality');
        $address = implode(', ', array_filter([$street, $locality]));
        $snapshot->setSellerAddress($address !== '' ? $address : $preview->getSellerAddress());
        $sellerLink = $crawler->filter('#viewad-contact .userprofile-vip a');
        $snapshot->setSellerName($sellerLink->count() > 0 ? static::normalizeText($sellerLink->text('')) : null);
        
        $snapshot->setDescription($this->findMultilineText($crawler, '#viewad-description-text') ?? $preview->getDescription());
        
        // Metadata: vehicle details, equipment, seller info
        $meta = [self::META_PRICE_TEXT => $priceText];
        foreach ($crawler->filter('li.addetailslist--detail') as $node) {
            // The label is the text directly inside the <li>, the value is in a nested <span>
            $label = '';
            foreach ($node->childNodes as $child) {
                if ($child->nodeType === XML_TEXT_NODE) {
                    $label .= $child->textContent;
                }
            }
            $label = static::normalizeText($label);
            $valueNode = (new Crawler($node))->filter('.addetailslist--detail--value');
            if ($label !== '') {
                $meta[$label] = $valueNode->count() > 0 ? static::normalizeText($valueNode->text('')) : null;
            }
        }
        $equipment = $crawler->filter('#viewad-configuration .checktag')->each(fn(Crawler $tag) => static::normalizeText($tag->text('')));
        if (! empty($equipment)) {
            $meta[self::META_EQUIPMENT] = $equipment;
        }
        $sellerType = $this->findText($crawler, '#viewad-contact .userprofile-vip-details-text');
        $meta[self::META_SELLER_TYPE] = $sellerType ?? 'Privat';
        if ($sellerLink->count() > 0 && preg_match('/userId=(\d+)/', (string) $sellerLink->attr('href'), $matches)) {
            $meta[self::META_SELLER_ID] = $matches[1];
        }
        $published = $this->findText($crawler, '#viewad-extra-info span');
        if ($published !== null) {
            $meta[self::META_PUBLISHED] = $published;
        }
        $meta[self::META_TOP_AD] = $preview->getMetadata()[self::META_TOP_AD] ?? false;
        $snapshot->setMetadata($meta);
        
        // Images in the order of the gallery
        $images = $crawler->filter('.galleryimage-element img')->each(fn(Crawler $img) => $img->attr('data-imgsrc') ?: $img->attr('src'));
        $snapshot->setImageUrls(! empty($images) ? $images : $preview->getImageUrls());
        
        return $snapshot;
    }
    
    /**
     * Finds the ids of paid top ads in the serialized search result data embedded in the page
     * 
     * @param string $html
     * @return string[]
     */
    protected function findTopAdIds(string $html) : array
    {
        if (! preg_match_all('/&quot;id&quot;:\[0,(\d+)\][^{}]*?&quot;topAd&quot;:\[0,true\]|"id":\[0,(\d+)\][^{}]*?"topAd":\[0,true\]/', $html, $matches)) {
            return [];
        }
        return array_values(array_filter(array_merge($matches[1], $matches[2])));
    }
    
    /**
     * @param string $url
     * @return int
     */
    protected function findPageNumberInUrl(string $url) : int
    {
        return preg_match('/seite:(\d+)/', $url, $matches) ? (int) $matches[1] : 1;
    }
    
    /**
     * Returns the normalized text of the first node matching the CSS selector or NULL if not found or empty
     * 
     * @param Crawler $crawler
     * @param string $selector
     * @return string|null
     */
    protected function findText(Crawler $crawler, string $selector) : ?string
    {
        $node = $crawler->filter($selector);
        if ($node->count() === 0) {
            return null;
        }
        $text = static::normalizeText($node->text(''));
        return $text === '' ? null : $text;
    }
    
    /**
     * Returns the text of the first matching node keeping line breaks (`<br>` and paragraphs)
     * 
     * @param Crawler $crawler
     * @param string $selector
     * @return string|null
     */
    protected function findMultilineText(Crawler $crawler, string $selector) : ?string
    {
        $node = $crawler->filter($selector);
        if ($node->count() === 0) {
            return null;
        }
        $html = preg_replace('/<br\s*\/?>/i', "\n", $node->html(''));
        $html = preg_replace('/<\/p>\s*/i', "\n\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(fn($line) => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $line)), explode("\n", $text));
        $text = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
        return $text === '' ? null : $text;
    }
    
    /**
     * @throws OfferSourceError
     * @return string
     */
    protected function getSearchUrl() : string
    {
        if ($this->searchUrl === null) {
            throw new OfferSourceError($this, 'No `search_url` configured for Kleinanzeigen offer source');
        }
        return $this->searchUrl;
    }
    
    /**
     * URL of the search results page on kleinanzeigen.de - copy it from the browser after setting all filters
     * 
     * @uxon-property search_url
     * @uxon-type uri
     * @uxon-required true
     * 
     * @param string $url
     * @return KleinanzeigenDeScraper
     */
    protected function setSearchUrl(string $url) : KleinanzeigenDeScraper
    {
        $this->searchUrl = trim($url);
        return $this;
    }
    
    /**
     * Maximum number of result pages to read (25 ads per page)
     * 
     * @uxon-property max_pages
     * @uxon-type integer
     * @uxon-default 3
     * 
     * @param int $number
     * @return KleinanzeigenDeScraper
     */
    protected function setMaxPages(int $number) : KleinanzeigenDeScraper
    {
        $this->maxPages = max(1, $number);
        return $this;
    }
    
    /**
     * Set to TRUE to ignore paid top ads shown on top of the results
     * 
     * @uxon-property exclude_top_ads
     * @uxon-type boolean
     * @uxon-default false
     * 
     * @param bool $trueOrFalse
     * @return KleinanzeigenDeScraper
     */
    protected function setExcludeTopAds(bool $trueOrFalse) : KleinanzeigenDeScraper
    {
        $this->excludeTopAds = $trueOrFalse;
        return $this;
    }
}
