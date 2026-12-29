<?php

namespace MercadoPago\Woocommerce\Tests\Helpers;

use MercadoPago\Woocommerce\Configs\Seller;
use MercadoPago\Woocommerce\Helpers\Country;
use MercadoPago\Woocommerce\Gateways\BasicGateway;
use MercadoPago\Woocommerce\Gateways\CreditsGateway;
use MercadoPago\Woocommerce\Gateways\CustomGateway;
use MercadoPago\Woocommerce\Gateways\PixGateway;
use MercadoPago\Woocommerce\Gateways\PseGateway;
use MercadoPago\Woocommerce\Gateways\TicketGateway;
use MercadoPago\Woocommerce\Gateways\YapeGateway;
use Mockery;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class CountryTest extends TestCase
{
    public function setUp(): void
    {
        WP_Mock::setUp();
    }

    public function tearDown(): void
    {
        WP_Mock::tearDown();
        Mockery::close();
    }

    /** @dataProvider pluginLanguages */
    public function testLanguageSupportUsesTheWordpressLocale(string $locale, bool $supported): void
    {
        WP_Mock::userFunction('get_locale')->once()->withNoArgs()->andReturn($locale);
        $country = new Country(Mockery::mock(Seller::class));

        $this->assertSame($supported, $country->isLanguageSupportedByPlugin());
    }

    public function pluginLanguages(): array
    {
        return [
            'Argentina' => ['es_AR', true],
            'Chile' => ['es_CL', true],
            'Colombia' => ['es_CO', true],
            'Mexico' => ['es_MX', true],
            'Peru' => ['es_PE', true],
            'Uruguay' => ['es_UY', true],
            'Brazil' => ['pt_BR', true],
            'English' => ['en_US', true],
            'Spain' => ['es_ES', true],
            'unsupported locale' => ['fr_FR', false],
            'language without region' => ['pt', false],
        ];
    }

    /** @dataProvider countryGatewayOrders */
    public function testGatewayOrderPreservesEachMarketAndTheFallback(string $siteId, array $expected): void
    {
        $seller = Mockery::mock(Seller::class);
        $seller->shouldReceive('getSiteId')->once()->withNoArgs()->andReturn($siteId);
        if ($siteId === '') {
            WP_Mock::userFunction('get_option')->once()->with('woocommerce_default_country', '')->andReturn('US:CA');
        } else {
            WP_Mock::userFunction('get_option')->never();
        }

        $this->assertSame($expected, (new Country($seller))->getGatewayOrder());
    }

    public function countryGatewayOrders(): array
    {
        return [
            'MLA' => ['MLA', [BasicGateway::class, CustomGateway::class, TicketGateway::class, CreditsGateway::class]],
            'MLB' => ['MLB', [CustomGateway::class, PixGateway::class, TicketGateway::class, BasicGateway::class, CreditsGateway::class]],
            'MLC' => ['MLC', [BasicGateway::class, CustomGateway::class, TicketGateway::class]],
            'MCO' => ['MCO', [BasicGateway::class, CustomGateway::class, TicketGateway::class, PseGateway::class]],
            'MLM' => ['MLM', [BasicGateway::class, CustomGateway::class, TicketGateway::class, CreditsGateway::class]],
            'MPE' => ['MPE', [CustomGateway::class, YapeGateway::class, TicketGateway::class, BasicGateway::class]],
            'MLU' => ['MLU', [BasicGateway::class, CustomGateway::class, TicketGateway::class]],
            'unconfigured seller uses WC fallback' => ['', [BasicGateway::class, CustomGateway::class, CreditsGateway::class, PixGateway::class, PseGateway::class, TicketGateway::class]],
        ];
    }

    /**
     * @dataProvider siteIdCountryCodeList
     */
    public function testSiteIdToCountry(string $siteId, string $countryCode)
    {
        $this->assertEquals(
            Country::siteIdToCountry($siteId),
            $countryCode
        );
    }

    public function testSiteIdToCountryDefault()
    {
        $this->assertEquals(
            Country::siteIdToCountry('FK'),
            Country::COUNTRY_CODE_MLA
        );
    }

    /**
     * @dataProvider siteIdCountryCodeList
     */
    public function testCountryToSiteId(string $siteId, string $countryCode)
    {
        $this->assertEquals(
            Country::countryToSiteId($countryCode),
            $siteId
        );
    }

    public function testCountryToSiteIdDefault()
    {
        $this->assertEquals(
            Country::countryToSiteId('FK'),
            ''
        );
    }

    /**
     * @dataProvider siteIdCountryCodeList
     */
    public function testIsValidSiteIdAcceptsSupportedMarketplaces(string $siteId, string $countryCode)
    {
        $this->assertTrue(Country::isValidSiteId($siteId));
    }

    /**
     * @dataProvider invalidSiteIdList
     */
    public function testIsValidSiteIdRejectsUnknownValues(string $siteId)
    {
        $this->assertFalse(Country::isValidSiteId($siteId));
    }

    public function invalidSiteIdList()
    {
        return [
            'empty'          => [''],
            'unknown site'   => ['FK'],
            'lowercase'      => ['mlb'],
            'path traversal' => ['../../admin'],
        ];
    }

    public function siteIdCountryCodeList()
    {
        return [
            [Country::SITE_ID_MLA, Country::COUNTRY_CODE_MLA],
            [Country::SITE_ID_MLB, Country::COUNTRY_CODE_MLB],
            [Country::SITE_ID_MLM, Country::COUNTRY_CODE_MLM],
            [Country::SITE_ID_MLC, Country::COUNTRY_CODE_MLC],
            [Country::SITE_ID_MLU, Country::COUNTRY_CODE_MLU],
            [Country::SITE_ID_MCO, Country::COUNTRY_CODE_MCO],
            [Country::SITE_ID_MPE, Country::COUNTRY_CODE_MPE],
        ];
    }
}
