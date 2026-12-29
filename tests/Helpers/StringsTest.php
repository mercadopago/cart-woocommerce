<?php

namespace MercadoPago\Woocommerce\Tests\Helpers;

use MercadoPago\Woocommerce\Helpers\Strings;
use PHPUnit\Framework\TestCase;
use WP_Mock;

class StringsTest extends TestCase
{
    public function setUp(): void
    {
        WP_Mock::setUp();
    }

    public function tearDown(): void
    {
        WP_Mock::tearDown();
    }

    public function testContains()
    {
        $this->assertTrue(Strings::contains('abc', 'bc'));
        $this->assertTrue(Strings::contains('abc', 'ab'));
        $this->assertTrue(Strings::contains('abc', 'b'));
        $this->assertFalse(Strings::contains('abc', 'n'));
        $this->assertFalse(Strings::contains('abc', 'cba'));
        $this->assertFalse(Strings::contains('abc', 'cb'));
        $this->assertTrue(Strings::contains('', ''));
        $this->assertFalse(Strings::contains('', 'a'));
    }

    public function testFixUrlAmpersandPreservesQueryAndUnescapesSlashes(): void
    {
        $this->assertSame(
            'https://shop.example.test/return?order=15&key=abc&lang=pt',
            (new Strings())->fixUrlAmpersand('https:\\/\\/shop.example.test\\/return?order=15&#038;key=abc&lang=pt')
        );
    }

    /** @dataProvider descriptionsAtTheTruncationBoundary */
    public function testDescriptionIsDecodedAndSanitizedAfterApplyingItsLimit(string $text, ?int $limit, string $decoded, bool $truncated): void
    {
        WP_Mock::userFunction('sanitize_file_name')->once()->with($decoded)->andReturn('sanitized-description');
        $strings = new Strings();
        $description = $limit === null
            ? $strings->sanitizeAndTruncateText($text)
            : $strings->sanitizeAndTruncateText($text, $limit);

        $this->assertSame(
            'sanitized-description' . ($truncated ? '...' : ''),
            $description
        );
    }

    public function descriptionsAtTheTruncationBoundary(): array
    {
        return [
            'below limit decodes entities' => ['A&amp;B', 80, 'A&B', false],
            'exactly at limit has no ellipsis' => [str_repeat('x', 80), 80, str_repeat('x', 80), false],
            'above limit appends ellipsis' => [str_repeat('x', 81), 80, str_repeat('x', 80), true],
            'default limit is eighty characters' => [str_repeat('x', 81), null, str_repeat('x', 80), true],
            'custom limit applies before decoding' => ['A&amp;B!', 7, 'A&B', true],
            'empty description' => ['', 80, '', false],
        ];
    }

    /** @dataProvider addressNumbers */
    public function testStreetNumberUsesTheFirstNumberOrTheProvidedFallback(string $address, string $expected): void
    {
        $this->assertSame($expected, (new Strings())->getStreetNumberInFullAddress($address, 'S/N'));
    }

    public function addressNumbers(): array
    {
        return [
            'number at end' => ['Avenida Siempre Viva 742', '742'],
            'number with suffix' => ['Calle Central 12B, piso 3', '12B'],
            'number at start' => ['123 Main Street', '123'],
            'no number' => ['Calle Central', 'S/N'],
            'empty address' => ['', 'S/N'],
        ];
    }

    public function testAllowedHtmlTagsRetainTheirExactAttributeContract(): void
    {
        $this->assertSame([
            'br' => [],
            'b' => [],
            'a' => ['href' => [], 'target' => [], 'class' => [], 'id' => []],
            'span' => ['id' => [], 'class' => [], 'onclick' => []],
        ], (new Strings())->getAllowedHtmlTags());
    }

    /** @dataProvider stringsBeforeSeparators */
    public function testBeforeUsesOnlyTheFirstSeparator(string $string, string $separator, string $expected): void
    {
        $this->assertSame($expected, Strings::before($string, $separator));
    }

    public function stringsBeforeSeparators(): array
    {
        return [
            'first separator' => ['visa_atm_branch', '_', 'visa'],
            'no separator' => ['visa', '_', 'visa'],
            'empty separator' => ['visa_atm', '', 'visa_atm'],
            'leading separator' => ['_atm', '_', ''],
        ];
    }
}
