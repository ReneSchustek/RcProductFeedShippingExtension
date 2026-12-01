<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Tests\Unit\Quote;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteException;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteRequest;
use Symfony\Component\HttpFoundation\Request;

/**
 * Die Abfrage ist ohne Anmeldung erreichbar. Was hier durchkommt, landet im Warenkorbrechner des Kerns; deshalb prüfen
 * diese Tests vor allem die Grenzen.
 */
#[CoversClass(ShippingQuoteRequest::class)]
#[CoversClass(ShippingQuoteException::class)]
final class ShippingQuoteRequestTest extends TestCase
{
    public function testItemsAreParsedWithSpacesInTheNumberAndSummedUp(): void
    {
        $request = ShippingQuoteRequest::fromRequest(new Request([
            'country' => 'de',
            'zip' => ' 96253 ',
            'items' => 'E 604:2, CN2600100 ,E 604:3',
        ]));

        self::assertSame('DE', $request->countryIso);
        self::assertSame('96253', $request->zipCode);
        self::assertSame(['E 604' => 5, 'CN2600100' => 1], $request->items);
        self::assertFalse($request->isEstimate());
    }

    public function testAQuantityAboveTheLimitIsCapped(): void
    {
        $request = ShippingQuoteRequest::fromRequest(new Request(['country' => 'DE', 'zip' => '96253', 'items' => 'A:999,A:999']));

        self::assertSame(['A' => ShippingQuoteRequest::MAX_QUANTITY], $request->items);
    }

    public function testTheEstimateTakesCommaDecimalsAndDefaults(): void
    {
        $request = ShippingQuoteRequest::fromRequest(new Request([
            'country' => 'AT',
            'zip' => '1010',
            'weight' => '3,5',
            'length' => '1500',
            'value' => '49,90',
            'kind' => 'long',
            'feature' => 'welded',
        ]));

        self::assertTrue($request->isEstimate());
        self::assertSame(3.5, $request->weightKg);
        self::assertSame(1500.0, $request->lengthMm);
        self::assertSame(49.9, $request->value);
        self::assertSame(1, $request->quantity);
        self::assertSame('long', $request->kind);
        self::assertSame('welded', $request->feature);
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider('invalidQueries')]
    public function testInvalidInputIsRejectedWithItsField(array $query, string $field): void
    {
        try {
            ShippingQuoteRequest::fromRequest(new Request($query));
            self::fail('Erwartet wurde eine Ablehnung.');
        } catch (ShippingQuoteException $error) {
            self::assertSame($field, $error->field);
            self::assertNotSame('', $error->getMessage());
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidQueries(): iterable
    {
        $base = ['country' => 'DE', 'zip' => '96253'];

        yield 'kein Land' => [['zip' => '96253', 'items' => 'A:1'], 'country'];
        yield 'Land dreistellig' => [['country' => 'DEU', 'zip' => '96253', 'items' => 'A:1'], 'country'];
        yield 'Postleitzahl mit Zeichen' => [['country' => 'DE', 'zip' => '96<253', 'items' => 'A:1'], 'zip'];
        yield 'Menge keine Zahl' => [$base + ['items' => 'A:zwei'], 'items'];
        yield 'Menge vierstellig' => [$base + ['items' => 'A:1000'], 'items'];
        yield 'nur Kommas' => [$base + ['items' => ',,'], 'items'];
        yield 'zu viele Artikel' => [$base + ['items' => implode(',', array_map(static fn (int $i): string => 'A' . $i, range(1, 31)))], 'items'];
        yield 'Nummer zu lang' => [$base + ['items' => str_repeat('x', 65)], 'items'];
        yield 'Art unbekannt' => [$base + ['weight' => '1', 'length' => '1', 'value' => '1', 'kind' => 'rakete'], 'kind'];
        yield 'Merkmal unbekannt' => [$base + ['weight' => '1', 'length' => '1', 'value' => '1', 'feature' => 'gold'], 'feature'];
        yield 'Gewicht fehlt' => [$base + ['length' => '1', 'value' => '1'], 'weight'];
        yield 'Gewicht zu hoch' => [$base + ['weight' => '5001', 'length' => '1', 'value' => '1'], 'weight'];
        yield 'Länge negativ' => [$base + ['weight' => '1', 'length' => '-1', 'value' => '1'], 'length'];
        yield 'Menge null' => [$base + ['weight' => '1', 'length' => '1', 'value' => '1', 'quantity' => '0'], 'quantity'];
    }
}
