<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Tests\Unit\Quote;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuote;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteRequest;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(ShippingQuote::class)]
final class ShippingQuoteTest extends TestCase
{
    /**
     * Was: Abholung zu 0 €, zwei Lieferungen, eine davon ohne Preis.
     * Warum: Die Abholung wäre immer die günstigste; der Rechner sucht die günstigste Lieferung.
     */
    public function testTheCheapestIsTheCheapestAvailableDelivery(): void
    {
        $quote = new ShippingQuote($this->request(), 'EUR', [
            ['name' => 'Selbstabholer', 'available' => true, 'price' => 0.0, 'reason' => null, 'delivery' => false],
            ['name' => 'Spedition', 'available' => true, 'price' => 172.55, 'reason' => null, 'delivery' => true],
            ['name' => 'Paketversand', 'available' => true, 'price' => 8.93, 'reason' => null, 'delivery' => true],
            ['name' => 'Langgut', 'available' => false, 'price' => null, 'reason' => ShippingQuote::REASON_RULE, 'delivery' => true],
        ]);

        self::assertSame(['name' => 'Paketversand', 'price' => 8.93], $quote->cheapest());
    }

    public function testWithoutAnyDeliveryThereIsNoCheapest(): void
    {
        $quote = new ShippingQuote($this->request(), 'EUR', [
            ['name' => 'Selbstabholer', 'available' => true, 'price' => 0.0, 'reason' => null, 'delivery' => false],
        ]);

        self::assertNull($quote->cheapest());
    }

    public function testTheArrayNamesModeInputsAndLists(): void
    {
        $quote = new ShippingQuote($this->request(), 'EUR', [], ['X1'], ['X2'], ['Hinweis']);

        $array = $quote->toArray(new \DateTimeImmutable('2026-12-01 12:00:00+00:00'));

        self::assertSame('items', $array['mode']);
        self::assertFalse($array['estimate']);
        self::assertSame('DE', $array['country']);
        self::assertSame('96253', $array['zipCode']);
        self::assertSame('2026-12-01T12:00:00+00:00', $array['calculatedAt']);
        self::assertSame(['X1'], $array['unknownItems']);
        self::assertSame(['X2'], $array['unavailableItems']);
        self::assertSame(['Hinweis'], $array['notes']);
        self::assertNull($array['cheapest']);
    }

    private function request(): ShippingQuoteRequest
    {
        return ShippingQuoteRequest::fromRequest(new Request(['country' => 'DE', 'zip' => '96253', 'items' => 'E 604:1']));
    }
}
