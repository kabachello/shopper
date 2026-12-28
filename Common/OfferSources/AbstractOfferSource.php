<?php
namespace kabachello\Shopper\Common\OfferSources;

use exface\Core\CommonLogic\Traits\ICanBeConvertedToUxonTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Interfaces\WorkbenchInterface;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use kabachello\Shopper\Exceptions\OfferSourceBlockedError;
use kabachello\Shopper\Exceptions\OfferSourceError;
use kabachello\Shopper\Interfaces\OfferSources\OfferSourceInterface;
use kabachello\Shopper\Interfaces\OfferSources\ShopOfferSnapshotInterface;

/**
 * Base class for offer source prototypes with polite HTTP requests and common parsing helpers
 * 
 * All offer sources based on this class share the following options:
 * 
 * - `request_delay_ms` - minimum time between two requests to the shop to avoid being blocked
 * - `request_timeout_seconds` - max. time to wait for a response
 * - `user_agent` - the browser identification to send to the shop
 * 
 * By default, two snapshots of the same ad are considered different if their titles or prices
 * differ or - if both contain the details of the ad - their descriptions differ. Whitespace
 * is ignored when comparing texts.
 * 
 * @author Andrej Kabachnik
 */
abstract class AbstractOfferSource implements OfferSourceInterface
{
    use ICanBeConvertedToUxonTrait;
    
    const DEFAULT_USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
    
    private WorkbenchInterface $workbench;
    private ?ClientInterface $httpClient = null;
    private int $requestDelayMs = 3000;
    private int $requestTimeout = 30;
    private string $userAgent = self::DEFAULT_USER_AGENT;
    private ?float $lastRequestTime = null;
    
    /**
     * @deprecated use OfferSourceFactory instead
     * 
     * @param WorkbenchInterface $workbench
     * @param UxonObject|null $uxon
     */
    public function __construct(WorkbenchInterface $workbench, ?UxonObject $uxon = null)
    {
        $this->workbench = $workbench;
        if ($uxon !== null) {
            $this->importUxonObject($uxon);
        }
    }
    
    /**
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\WorkbenchDependantInterface::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->workbench;
    }
    
    /**
     * {@inheritDoc}
     * @see OfferSourceInterface::isChanged()
     */
    public function isChanged(ShopOfferSnapshotInterface $previous, ShopOfferSnapshotInterface $current) : bool
    {
        if (static::normalizeText($previous->getTitle()) !== static::normalizeText($current->getTitle())) {
            return true;
        }
        if ($previous->getPrice() !== $current->getPrice()) {
            return true;
        }
        if ($previous->hasDetails() && $current->hasDetails()) {
            if (static::normalizeText($previous->getDescription()) !== static::normalizeText($current->getDescription())) {
                return true;
            }
        }
        return false;
    }
    
    /**
     * Fetches the HTML of the given URL waiting at least `request_delay_ms` since the previous request
     * 
     * @param string $url
     * @throws OfferSourceBlockedError if the shop refuses to answer (HTTP 403/429)
     * @throws OfferSourceError on any other error
     * @return string
     */
    protected function requestHtml(string $url) : string
    {
        $this->waitForNextRequest();
        try {
            $response = $this->getHttpClient()->request('GET', $url);
        } catch (GuzzleException $e) {
            throw new OfferSourceError($this, 'Request to shop failed: ' . $e->getMessage(), $url, null, $e);
        } finally {
            $this->lastRequestTime = microtime(true);
        }
        $status = $response->getStatusCode();
        if ($status === 403 || $status === 429) {
            throw new OfferSourceBlockedError($this, 'Shop refused the request with HTTP ' . $status . ' - the IP is probably blocked temporarily', $url);
        }
        if ($status >= 400) {
            throw new OfferSourceError($this, 'Shop responded with HTTP ' . $status, $url);
        }
        return (string) $response->getBody();
    }
    
    /**
     * Sleeps until `request_delay_ms` have passed since the last request
     * 
     * @return void
     */
    protected function waitForNextRequest() : void
    {
        if ($this->lastRequestTime === null) {
            return;
        }
        $waitMs = $this->requestDelayMs - (int) round((microtime(true) - $this->lastRequestTime) * 1000);
        if ($waitMs > 0) {
            usleep($waitMs * 1000);
        }
    }
    
    /**
     * @return ClientInterface
     */
    protected function getHttpClient() : ClientInterface
    {
        if ($this->httpClient === null) {
            $this->httpClient = new Client([
                'timeout' => $this->requestTimeout,
                'http_errors' => false,
                'headers' => [
                    'User-Agent' => $this->userAgent,
                    'Accept' => 'text/html,application/xhtml+xml',
                    'Accept-Language' => 'de-DE,de;q=0.9,en;q=0.5'
                ]
            ]);
        }
        return $this->httpClient;
    }
    
    /**
     * Minimum delay between two requests to the shop in milliseconds
     * 
     * Shops tend to block clients, that send too many requests. Keep the delay at least
     * at a couple of seconds.
     * 
     * @uxon-property request_delay_ms
     * @uxon-type integer
     * @uxon-default 3000
     * 
     * @param int $milliseconds
     * @return AbstractOfferSource
     */
    protected function setRequestDelayMs(int $milliseconds) : AbstractOfferSource
    {
        $this->requestDelayMs = max(0, $milliseconds);
        return $this;
    }
    
    /**
     * Maximum time to wait for a response of the shop in seconds
     * 
     * @uxon-property request_timeout_seconds
     * @uxon-type integer
     * @uxon-default 30
     * 
     * @param int $seconds
     * @return AbstractOfferSource
     */
    protected function setRequestTimeoutSeconds(int $seconds) : AbstractOfferSource
    {
        $this->requestTimeout = $seconds;
        $this->httpClient = null;
        return $this;
    }
    
    /**
     * Browser identification (HTTP header `User-Agent`) to send to the shop
     * 
     * @uxon-property user_agent
     * @uxon-type string
     * 
     * @param string $value
     * @return AbstractOfferSource
     */
    protected function setUserAgent(string $value) : AbstractOfferSource
    {
        $this->userAgent = $value;
        $this->httpClient = null;
        return $this;
    }
    
    /**
     * Parses a price in German notation (e.g. `3.800 €`, `1.234,50 € VB`) - returns NULL if there is no number
     * 
     * @param string|null $text
     * @return float|null
     */
    public static function parseGermanPrice(?string $text) : ?float
    {
        if ($text === null || ! preg_match('/\d[\d.\s]*(,\d+)?/u', $text, $matches)) {
            return null;
        }
        $number = str_replace(['.', ' ', "\u{00A0}"], '', $matches[0]);
        $number = str_replace(',', '.', $number);
        return is_numeric($number) ? (float) $number : null;
    }
    
    /**
     * Finds the ad number in the URL of an ad of a known shop - returns NULL for unknown URLs
     * 
     * Supported URL formats:
     * 
     * - kleinanzeigen.de: `https://www.kleinanzeigen.de/s-anzeige/<slug>/<ad_no>-<category>-<location>`
     * - mobile.de: `https://suchen.mobile.de/fahrzeuge/details.html?id=<ad_no>&...`
     * 
     * @param string $url
     * @return string|null
     */
    public static function findAdNoInUrl(string $url) : ?string
    {
        if (preg_match('/kleinanzeigen\.de\/s-anzeige\/[^\/]+\/(\d+)-\d+-\d+/i', $url, $matches)) {
            return $matches[1];
        }
        if (stripos($url, 'mobile.de') !== false && preg_match('/[?&]id=(\d+)/i', $url, $matches)) {
            return $matches[1];
        }
        return null;
    }
    
    /**
     * Collapses all whitespace to single spaces and trims the text to compare texts ignoring formatting
     * 
     * @param string|null $text
     * @return string
     */
    public static function normalizeText(?string $text) : string
    {
        if ($text === null) {
            return '';
        }
        return trim(preg_replace('/\s+/u', ' ', $text));
    }
    
    /**
     * Turns a relative URL into an absolute one using the scheme and host of the base URL
     * 
     * @param string $url
     * @param string $baseUrl
     * @return string
     */
    protected static function buildAbsoluteUrl(string $url, string $baseUrl) : string
    {
        if (preg_match('/^https?:\/\//i', $url)) {
            return $url;
        }
        $parts = parse_url($baseUrl);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        return $origin . '/' . ltrim($url, '/');
    }
}
