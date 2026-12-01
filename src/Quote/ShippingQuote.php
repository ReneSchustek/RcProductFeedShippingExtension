<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Quote;

/**
 * Das Ergebnis einer Versandabfrage: je Versandart Preis oder der Grund, warum sie ausscheidet.
 *
 * Gibt nur Versandarten, Preise und die eigenen Eingaben zurück (unbekannte oder nicht bestellbare Artikelnummern), keine
 * weiteren Artikeldaten.
 */
final readonly class ShippingQuote
{
    public const REASON_RULE = 'Für diese Sendung nicht verfügbar';

    public const REASON_PRICE = 'Kein Preis für diese Sendung hinterlegt';

    /**
     * @param list<array{name: string, available: bool, price: float|null, reason: string|null, delivery: bool}> $methods
     * @param list<string>                                                                    $unknownItems
     * @param list<string>                                                                    $unavailableItems
     * @param list<string>                                                                    $notes
     */
    public function __construct(
        public ShippingQuoteRequest $request,
        public string $currency,
        public array $methods,
        public array $unknownItems = [],
        public array $unavailableItems = [],
        public array $notes = [],
    ) {
    }

    /**
     * @return array{name: string, price: float}|null
     */
    public function cheapest(): ?array
    {
        $cheapest = null;
        foreach ($this->methods as $method) {
            // Die Abholung kostet nichts und wäre immer die günstigste; gesucht ist die günstigste Lieferung.
            if ($method['available'] && $method['delivery'] && $method['price'] !== null
                && ($cheapest === null || $method['price'] < $cheapest['price'])) {
                $cheapest = ['name' => $method['name'], 'price' => $method['price']];
            }
        }

        return $cheapest;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(\DateTimeInterface $calculatedAt): array
    {
        return [
            'mode' => $this->request->isEstimate() ? 'estimate' : 'items',
            'estimate' => $this->request->isEstimate(),
            'country' => $this->request->countryIso,
            'zipCode' => $this->request->zipCode,
            'currency' => $this->currency,
            'calculatedAt' => $calculatedAt->format(\DATE_ATOM),
            'cheapest' => $this->cheapest(),
            'methods' => $this->methods,
            'unknownItems' => $this->unknownItems,
            'unavailableItems' => $this->unavailableItems,
            'notes' => $this->notes,
        ];
    }
}
