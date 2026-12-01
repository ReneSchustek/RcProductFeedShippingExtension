<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Quote;

use Symfony\Component\HttpFoundation\Request;

/**
 * Die Eingaben einer Versandabfrage, geprüft und begrenzt.
 *
 * Zwei Wege: nach Artikeln (`items=CN2600100:2,E 604:1`) rechnet mit den echten Artikeln, wie die Kasse; als Überschlag
 * (`weight`, `length`, `value`, `quantity`, `kind`, `feature`) steht eine freie Position mit diesen Lieferangaben im
 * Warenkorb. Die Grenzen halten die Rechnung klein; die Abfrage ist ohne Anmeldung erreichbar.
 */
final readonly class ShippingQuoteRequest
{
    public const MAX_ITEMS = 30;

    public const MAX_QUANTITY = 999;

    /** Art der Sendung im Überschlag, mit den Tags, die eine echte Position dieser Art trägt. */
    public const KINDS = [
        'standard' => [],
        'long' => ['Versand: Paket lang'],
        'freight' => ['Versand: Spedition'],
        'configurator' => ['Versand: Konfigurator'],
        'floor-profile' => ['Bodenprofil'],
        'garden-gate' => ['Gartentor'],
        'glass-kit' => ['Glasgeländer Bausatz'],
    ];

    /** Merkmale im Überschlag, mit dem Namen der Eigenschaft im Shop. */
    public const FEATURES = [
        'welded' => 'Geschweißt',
        'clear-glass' => 'Klarglas',
        'frosted-glass' => 'Milchglas',
        'grey-glass' => 'Grauglas blickdicht',
    ];

    /**
     * @param array<string, int> $items Artikelnummer => Menge, nur nach Artikeln
     */
    private function __construct(
        public string $countryIso,
        public string $zipCode,
        public array $items,
        public float $weightKg,
        public float $lengthMm,
        public float $value,
        public int $quantity,
        public string $kind,
        public ?string $feature,
    ) {
    }

    public function isEstimate(): bool
    {
        return $this->items === [];
    }

    /**
     * @throws ShippingQuoteException mit einer Meldung für den Aufrufer, wenn eine Eingabe nicht passt
     */
    public static function fromRequest(Request $request): self
    {
        $country = strtoupper(trim((string) $request->query->get('country', '')));
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw ShippingQuoteException::invalid('country', 'Land als zweistelliger Ländercode, etwa DE.');
        }

        $zip = trim((string) $request->query->get('zip', ''));
        if (preg_match('/^[A-Za-z0-9 -]{2,10}$/', $zip) !== 1) {
            throw ShippingQuoteException::invalid('zip', 'Postleitzahl mit 2 bis 10 Zeichen.');
        }

        $rawItems = trim((string) $request->query->get('items', ''));
        if ($rawItems !== '') {
            return new self($country, $zip, self::parseItems($rawItems), 0.0, 0.0, 0.0, 1, 'standard', null);
        }

        $kind = (string) $request->query->get('kind', 'standard');
        if (!\array_key_exists($kind, self::KINDS)) {
            throw ShippingQuoteException::invalid('kind', 'Art: ' . implode(', ', array_keys(self::KINDS)) . '.');
        }

        $feature = $request->query->get('feature');
        $feature = \is_string($feature) && $feature !== '' ? $feature : null;
        if ($feature !== null && !\array_key_exists($feature, self::FEATURES)) {
            throw ShippingQuoteException::invalid('feature', 'Merkmal: ' . implode(', ', array_keys(self::FEATURES)) . '.');
        }

        return new self(
            $country,
            $zip,
            [],
            self::number($request, 'weight', 0.0, 5000.0),
            self::number($request, 'length', 0.0, 12000.0),
            self::number($request, 'value', 0.0, 100000.0),
            (int) self::number($request, 'quantity', 1.0, (float) self::MAX_QUANTITY, 1.0),
            $kind,
            $feature,
        );
    }

    /**
     * @return array<string, int>
     */
    private static function parseItems(string $raw): array
    {
        $items = [];
        foreach (explode(',', $raw) as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }

            $separator = strrpos($entry, ':');
            $number = trim($separator === false ? $entry : substr($entry, 0, $separator));
            $quantity = $separator === false ? '1' : trim(substr($entry, $separator + 1));

            if ($number === '' || mb_strlen($number) > 64 || preg_match('/^\d{1,3}$/', $quantity) !== 1) {
                throw ShippingQuoteException::invalid('items', 'Artikel als Nummer:Menge, durch Komma getrennt.');
            }

            $items[$number] = min(self::MAX_QUANTITY, max(1, ($items[$number] ?? 0) + (int) $quantity));
        }

        if ($items === [] || \count($items) > self::MAX_ITEMS) {
            throw ShippingQuoteException::invalid('items', 'Zwischen 1 und ' . self::MAX_ITEMS . ' Artikel.');
        }

        return $items;
    }

    private static function number(Request $request, string $name, float $min, float $max, ?float $default = null): float
    {
        $raw = str_replace(',', '.', trim((string) $request->query->get($name, '')));
        if ($raw === '' && $default !== null) {
            return $default;
        }

        if (!is_numeric($raw) || (float) $raw < $min || (float) $raw > $max) {
            throw ShippingQuoteException::invalid($name, \sprintf('Zahl zwischen %s und %s.', $min, $max));
        }

        return (float) $raw;
    }
}
