<?php
namespace kabachello\Shopper\Tests\PHPUnit\Unit\OfferSources;

use exface\Core\CommonLogic\Workbench;
use kabachello\Shopper\Common\OfferSources\AbstractOfferSource;
use kabachello\Shopper\Common\OfferSources\ShopOfferSnapshot;
use kabachello\Shopper\Exceptions\OfferSourceError;
use kabachello\Shopper\Factories\OfferSourceFactory;
use kabachello\Shopper\OfferSources\KleinanzeigenDeScraper;
use PHPUnit\Framework\TestCase;

/**
 * Parses real (trimmed) Kleinanzeigen pages saved in `Fixtures/` - no HTTP requests are made.
 */
class KleinanzeigenDeScraperTest extends TestCase
{
    const SEARCH_URL = 'https://www.kleinanzeigen.de/s-autos/01445/sortierung:empfohlen/preis:10000:25000/5008/k0c216l4057r150+autos.km_i:%2C100000';
    
    private function createScraper() : KleinanzeigenDeScraper
    {
        return OfferSourceFactory::createFromClass(new Workbench(), KleinanzeigenDeScraper::class);
    }
    
    private function readFixture(string $name) : string
    {
        return file_get_contents(__DIR__ . '/Fixtures/' . $name);
    }
    
    public function testParseSearchResultsExtractsPreviewOfEveryAd() : void
    {
        $results = $this->createScraper()->parseSearchResults($this->readFixture('kleinanzeigen_search.html'), self::SEARCH_URL);
        
        $this->assertSame(['3560237092', '3502096268', '3502096687'], array_map(fn($s) => $s->getAdNo(), $results));
        $first = $results[1];
        $this->assertSame('https://www.kleinanzeigen.de/s-anzeige/peugeot-5008-gt-1-2-pt-130-autom-7s-kamera-shz-led/3502096268-216-23486', $first->getUrl());
        $this->assertStringStartsWith('Peugeot 5008 GT 1.2 PT 130', $first->getTitle());
        $this->assertSame(20930.0, $first->getPrice());
        $this->assertNotEmpty($first->getSellerAddress());
        $this->assertNotEmpty($first->getDescription());
        $this->assertCount(1, $first->getImageUrls());
        $this->assertFalse($first->hasDetails());
        $this->assertFalse($first->getMetadata()[KleinanzeigenDeScraper::META_TOP_AD]);
    }
    
    public function testFindNextPageUrlReturnsFollowingPage() : void
    {
        $scraper = $this->createScraper();
        $html = $this->readFixture('kleinanzeigen_search.html');
        
        $next = $scraper->findNextPageUrl($html, self::SEARCH_URL);
        
        $this->assertSame('https://www.kleinanzeigen.de/s-autos/01445/sortierung:empfohlen/preis:10000:25000/seite:2/5008/k0c216l4057r150+autos.km_i:%2C100000', $next);
        $this->assertNull($scraper->findNextPageUrl($html, $next), 'The fixture only links page 2, so there is no page after it');
    }
    
    public function testParseDetailsOfDealerAd() : void
    {
        $preview = (new ShopOfferSnapshot('3502096268'))
            ->setUrl('https://www.kleinanzeigen.de/s-anzeige/peugeot-5008-gt-1-2-pt-130-autom-7s-kamera-shz-led/3502096268-216-23486')
            ->setMetadata([KleinanzeigenDeScraper::META_TOP_AD => true]);
        
        $details = $this->createScraper()->parseDetails($this->readFixture('kleinanzeigen_detail_dealer.html'), $preview);
        $meta = $details->getMetadata();
        
        $this->assertTrue($details->hasDetails());
        $this->assertSame('3502096268', $details->getAdNo());
        $this->assertSame('Peugeot 5008 GT 1.2 PT 130 Autom. 7S Kamera SHZ LED', $details->getTitle());
        $this->assertSame(20930.0, $details->getPrice());
        $this->assertSame('Stellantis &You Deutschland GmbH Spoticar Stand Alone', $details->getSellerName());
        $this->assertSame('Marie-Wittich-Str 1, 01237 Dresden - Leubnitz-Neuostra', $details->getSellerAddress());
        $this->assertSame('Gewerblicher Nutzer', $meta[KleinanzeigenDeScraper::META_SELLER_TYPE]);
        $this->assertSame('129899993', $meta[KleinanzeigenDeScraper::META_SELLER_ID]);
        $this->assertSame('21.498 km', $meta['Kilometerstand']);
        $this->assertSame('Dezember 2023', $meta['Erstzulassung']);
        $this->assertSame('Automatik', $meta['Getriebe']);
        $this->assertCount(13, $meta[KleinanzeigenDeScraper::META_EQUIPMENT]);
        $this->assertTrue($meta[KleinanzeigenDeScraper::META_TOP_AD], 'Top-ad flag must be kept from the preview');
        $this->assertCount(20, $details->getImageUrls());
        $this->assertStringStartsWith('https://img.kleinanzeigen.de/', $details->getImageUrls()[0]);
    }
    
    public function testParseDetailsOfPrivateAdKeepsLineBreaksInDescription() : void
    {
        $preview = (new ShopOfferSnapshot('3606637379'))->setUrl('https://www.kleinanzeigen.de/s-anzeige/golf-5-plus-1-9-tdi-sondermodell-united/3606637379-216-9385');
        
        $details = $this->createScraper()->parseDetails($this->readFixture('kleinanzeigen_detail_private.html'), $preview);
        
        $this->assertSame(3800.0, $details->getPrice());
        $this->assertSame('Privat', $details->getSellerName());
        $this->assertSame('79674 Baden-Württemberg - Todtnau', $details->getSellerAddress());
        $this->assertStringContainsString("Fahrzeugdaten:\n", $details->getDescription());
        $this->assertStringNotContainsString('<br', $details->getDescription());
        $this->assertSame('Volkswagen', $details->getMetadata()['Marke']);
        $this->assertCount(6, $details->getImageUrls());
    }
    
    public function testParseDetailsFailsIfPageHasNoAd() : void
    {
        $this->expectException(OfferSourceError::class);
        $this->createScraper()->parseDetails('<html><body><p>Die Anzeige ist nicht mehr verfügbar</p></body></html>', new ShopOfferSnapshot('1'));
    }
    
    public function testParseGermanPrice() : void
    {
        $this->assertSame(3800.0, AbstractOfferSource::parseGermanPrice('3.800 €'));
        $this->assertSame(20930.0, AbstractOfferSource::parseGermanPrice('20.930 € VB'));
        $this->assertSame(1234.5, AbstractOfferSource::parseGermanPrice('1.234,50 €'));
        $this->assertNull(AbstractOfferSource::parseGermanPrice('VB'));
        $this->assertNull(AbstractOfferSource::parseGermanPrice('Zu verschenken'));
        $this->assertNull(AbstractOfferSource::parseGermanPrice(null));
    }
    
    public function testFindAdNoInUrl() : void
    {
        $this->assertSame('3606637379', AbstractOfferSource::findAdNoInUrl('https://www.kleinanzeigen.de/s-anzeige/golf-5-plus-1-9-tdi-sondermodell-united/3606637379-216-9385'));
        $this->assertSame('453765159', AbstractOfferSource::findAdNoInUrl('https://suchen.mobile.de/fahrzeuge/details.html?id=453765159&dam=false&s=Car'));
        $this->assertNull(AbstractOfferSource::findAdNoInUrl('https://www.example.com/car?id=123'));
    }
    
    public function testIsChangedComparesTitlePriceAndDescriptionOfDetails() : void
    {
        $scraper = $this->createScraper();
        $saved = (new ShopOfferSnapshot('1'))->setTitle('Peugeot 5008')->setPrice(15000.0)->setDescription("Top Zustand\nScheckheft")->setHasDetails(true);
        $preview = (new ShopOfferSnapshot('1'))->setTitle(' Peugeot  5008 ')->setPrice(15000.0)->setDescription('Top Zustand...');
        
        $this->assertFalse($scraper->isChanged($saved, $preview), 'Whitespace and shortened preview descriptions must not count as changes');
        $this->assertTrue($scraper->isChanged($saved, (clone $preview)->setPrice(14500.0)));
        $this->assertTrue($scraper->isChanged($saved, (clone $preview)->setTitle('Peugeot 5008 GT')));
        $this->assertFalse($scraper->isChanged($saved, (clone $saved)->setDescription("Top Zustand Scheckheft")));
        $this->assertTrue($scraper->isChanged($saved, (clone $saved)->setDescription('Unfallwagen')));
    }
}
