<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Rule\DateRangeRule;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Rule\RuleScope;
use Shopware\Core\Framework\Rule\TimeRangeRule;
use Shopware\Core\Framework\Rule\WeekdayRule;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Bildet je Produkt einen Prüfwert über alles, was die Versandkosten bestimmt.
 *
 * Warum es ihn gibt
 * -----------------
 * Ohne ihn rechnet der Warmup bei jedem Lauf jede Kombination aus Produkt und Land neu, viermal am
 * Tag mit demselben Ergebnis. Bei einem großen Sortiment sind das über 21 000 Berechnungen am Tag,
 * auch an einem Tag mit einer einzigen Bestellung. Google verlangt korrekte Werte im Feed, keine
 * ständige Neuberechnung. Ist der Prüfwert unverändert, liefert eine Neuberechnung dasselbe Ergebnis.
 *
 * Was in den Prüfwert eingeht
 * ---------------------------
 * Gewicht und Abmessungen sind die offensichtlichen Größen, leicht übersehen wird der Preis. Wo es
 * „versandkostenfrei ab X" gibt, ändert eine Preisänderung die Versandkosten, obwohl das Gewicht
 * gleich blieb. Dazu Steuersatz, das Kennzeichen für Versandkostenfreiheit und das Aktiv-Merkmal,
 * ob sich der Artikel überhaupt bestellen lässt (Abverkauf ohne Bestand), und alles, worauf eine
 * Versandregel schauen kann: Kategorien, Tags, Eigenschaften und Hersteller. Den Bestand selbst
 * nimmt er nicht auf; er schwankt täglich und ändert die Versandkosten nicht.
 *
 * Varianten erben ihre Werte vom Elternartikel: Steht dort `NULL`, gilt der Wert des Elternteils.
 * Ein Prüfwert, der das übergeht, hielte jede Variante für unverändert, sobald ihr eigenes Feld
 * leer ist.
 *
 * Die Versandkonfiguration steckt mit drin
 * ----------------------------------------
 * Ändert sich eine Versandart, ihre Preismatrix oder eine Regel, ist der Prüfwert aller Produkte
 * hinfällig. Statt eines Sonderwegs geht der Stand der Konfiguration als Stempel in jeden einzelnen
 * Prüfwert ein: Ändert er sich, ändern sich alle Prüfwerte, und der nächste Lauf rechnet alles neu.
 *
 * In den Stempel gehört auch die Anzahl der Zeilen. Ein `MAX(updated_at)` allein merkt kein
 * Löschen, denn wer eine Versandart entfernt, hinterlässt keinen neueren Zeitstempel, wohl aber eine
 * Zeile weniger.
 *
 * Warum `rule` nur gezählt und nicht datiert wird
 * -----------------------------------------------
 * Shopware kompiliert beim Berechnen eines Warenkorbs die Regel-Nutzlast und schreibt dabei
 * `rule.updated_at`. Zählte dieser Zeitstempel mit, verschöbe jeder Lauf seinen eigenen Prüfwert,
 * und kein Eintrag könnte je unverändert sein.
 *
 * Von `rule` geht deshalb nur die Anzahl in den Stempel ein; sie merkt eine hinzugefügte oder
 * gelöschte Regel. Eine inhaltliche Änderung fängt `rule_condition` ab: Dort stehen die Bedingungen
 * selbst, und diese Tabelle schreibt niemand nebenbei.
 *
 * Auch der Ausschluss gehört in den Stempel
 * -----------------------------------------
 * Welche Versandarten der Feed nie nehmen darf, steht in der Plugin-Konfiguration, nicht in den
 * Versandtabellen. Ohne diese Werte im Stempel bliebe eine geänderte Auswahl wirkungslos, bis ein
 * Lauf mit `--full` alles neu rechnet, und eine ausgeschlossene Abholung für 0,00 € stünde weiter
 * im Speicher. Eingelesen werden die Werte aller Kanäle; ändert sich einer,
 * rechnet der nächste Lauf alles neu, selten genug, dass die Unschärfe nicht zählt.
 *
 * Zeitregeln gehören in den Stempel
 * ---------------------------------
 * Eine Bedingung „Datumsbereich“, „Uhrzeit“ oder „Wochentag“ ändert ihr Ergebnis, ohne dass jemand eine Zeile schreibt.
 * Am 01.12.2026 begann um 00:00 die Preisregel der Weihnachtsaktion; die Kasse rechnete versandfrei, der Feed nannte
 * weiter 8,93 €, weil Zeitstempel und Zeilenzahlen gleich blieben. Deshalb geht von jeder solchen Bedingung einer Regel,
 * die eine Versandart nutzt, ein, ob sie gerade zutrifft. Ausgewertet wird mit den Regelklassen des Kerns, also mit
 * derselben Zeitzone und denselben Grenzen wie in der Kasse. Kippt eine Bedingung, rechnet der nächste Lauf alles neu.
 * Eine Regel, die nur über eine andere Regel auf eine Zeitbedingung schaut, erfasst das nicht.
 *
 * Bewusst nicht `final`: Tests ersetzen diese Klasse durch ein Test-Double, und PHPUnit kann finale
 * Klassen nicht nachbilden.
 */
class ShippingFingerprintService implements ResetInterface
{
    /**
     * Tabellen, deren Stand die Versandkosten aller Produkte bestimmt.
     *
     * Der Wert sagt, ob der Zeitstempel mitzählt. Bei `rule` tut er das nicht. Shopware
     * schreibt ihn beim Berechnen selbst; die Begründung steht im Klassenkommentar.
     */
    private const CONFIGURATION_SOURCES = [
        'shipping_method' => true,
        // Die Ausschlussliste arbeitet auf dem übersetzten Namen; eine Umbenennung muss den Stempel ändern.
        'shipping_method_translation' => true,
        'shipping_method_price' => true,
        'rule_condition' => true,
        'rule' => false,
    ];

    /** Einstellungen, die bestimmen, welche Versandarten überhaupt in Frage kommen. */
    private const CONFIGURATION_KEYS = [
        'RcProductFeedShippingExtension.config.excludedShippingMethodIds',
        'RcProductFeedShippingExtension.config.excludedShippingMethods',
    ];

    /**
     * Bedingungen, deren Ergebnis allein mit der Zeit wechselt, mit der Regelklasse des Kerns, die sie auswertet.
     *
     * @var array<string, class-string<Rule>>
     */
    private const TIME_CONDITIONS = [
        DateRangeRule::RULE_NAME => DateRangeRule::class,
        TimeRangeRule::RULE_NAME => TimeRangeRule::class,
        WeekdayRule::RULE_NAME => WeekdayRule::class,
    ];

    /** Produkte je Abfrage, denn eine `IN`-Liste mit mehreren tausend Werten will niemand. */
    private const CHUNK_SIZE = 500;

    private ?string $configurationStamp = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Der Stand der Versandkonfiguration, einmal je Lauf ermittelt.
     *
     * Wird zwischengespeichert: Innerhalb eines Warmup-Laufs ändert sie sich nicht, und die Abfrage
     * für jedes der mehreren tausend Produkte zu wiederholen wäre genau die Art von Aufwand, die
     * dieser Dienst beseitigen soll.
     */
    public function configurationStamp(): string
    {
        if ($this->configurationStamp !== null) {
            return $this->configurationStamp;
        }

        $parts = [];

        foreach (self::CONFIGURATION_SOURCES as $table => $withTimestamp) {
            $columns = $withTimestamp
                ? 'COUNT(*) AS count, MAX(COALESCE(`updated_at`, `created_at`)) AS latest'
                : 'COUNT(*) AS count, "-" AS latest';

            $row = $this->connection->fetchAssociative('SELECT ' . $columns . ' FROM `' . $table . '`');

            $parts[] = $table . ':' . (string) ($row['count'] ?? '0') . ':' . (string) ($row['latest'] ?? '-');
        }

        $settings = $this->connection->fetchAllNumeric(
            'SELECT `configuration_key`, COALESCE(LOWER(HEX(`sales_channel_id`)), "-"), `configuration_value`
               FROM `system_config`
              WHERE `configuration_key` IN (:keys)
              ORDER BY 1, 2',
            ['keys' => self::CONFIGURATION_KEYS],
            ['keys' => ArrayParameterType::STRING],
        );

        foreach ($settings as $setting) {
            $parts[] = implode(':', array_map(static fn (mixed $value): string => (string) $value, $setting));
        }

        foreach ($this->timeConditionStates() as $conditionId => $state) {
            $parts[] = 'time:' . $conditionId . ':' . $state;
        }

        return $this->configurationStamp = sha1(implode('|', $parts));
    }

    /**
     * Ob jede Zeitbedingung einer Regel, die eine Versandart nutzt, gerade zutrifft.
     *
     * @return array<string, string> Bedingungs-Id (hex) => `1`, `0` oder `?`, wenn sie sich nicht auswerten lässt
     */
    private function timeConditionStates(): array
    {
        $conditions = $this->connection->fetchAllAssociativeIndexed(
            'SELECT LOWER(HEX(rc.`id`)) AS id, rc.`type`, rc.`value`
               FROM `rule_condition` rc
              WHERE rc.`type` IN (:types)
                AND rc.`rule_id` IN (
                    SELECT `availability_rule_id` FROM `shipping_method` WHERE `availability_rule_id` IS NOT NULL
                    UNION SELECT `rule_id` FROM `shipping_method_price` WHERE `rule_id` IS NOT NULL
                    UNION SELECT `calculation_rule_id` FROM `shipping_method_price` WHERE `calculation_rule_id` IS NOT NULL
                )
              ORDER BY 1',
            ['types' => array_keys(self::TIME_CONDITIONS)],
            ['types' => ArrayParameterType::STRING],
        );

        $scope = self::timeOnlyScope();
        $states = [];
        foreach ($conditions as $conditionId => $condition) {
            $states[(string) $conditionId] = self::matches($condition, $scope);
        }

        return $states;
    }

    /**
     * @param array<string, mixed> $condition
     */
    private static function matches(array $condition, RuleScope $scope): string
    {
        $class = self::TIME_CONDITIONS[(string) ($condition['type'] ?? '')] ?? null;
        $value = json_decode((string) ($condition['value'] ?? ''), true);
        if ($class === null || !\is_array($value)) {
            return '?';
        }

        try {
            $rule = new $class();
            $rule->assign($value);
            // Der Kern bekommt die Regel serialisiert und wandelt die Datumsangaben beim Auspacken um.
            if (method_exists($rule, '__wakeup')) {
                $rule->__wakeup();
            }

            return $rule->match($scope) ? '1' : '0';
        } catch (\Throwable) {
            // Eine kaputte Bedingung schlägt auch in der Kasse fehl; sie soll hier keinen Lauf abbrechen.
            return '?';
        }
    }

    /**
     * Die Zeitregeln lesen vom Geltungsbereich nur die Uhr; Kontext und Kanal brauchen sie nicht.
     */
    private static function timeOnlyScope(): RuleScope
    {
        return new class () extends RuleScope {
            public function getContext(): Context
            {
                throw new \LogicException('Eine Zeitregel braucht keinen Kontext.');
            }

            public function getSalesChannelContext(): SalesChannelContext
            {
                throw new \LogicException('Eine Zeitregel braucht keinen Verkaufskanal.');
            }
        };
    }

    /**
     * Liefert je Produkt-Id den Prüfwert, in einer Abfrage je Stapel, nicht je Produkt.
     *
     * @param array<int, string> $productIds
     *
     * @return array<string, string> Produkt-Id (hex) => Prüfwert
     */
    public function loadFingerprints(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $stamp = $this->configurationStamp();
        $fingerprints = [];

        foreach (array_chunk($productIds, self::CHUNK_SIZE) as $chunk) {
            $bytes = array_map(static fn (string $id): string => Uuid::fromHexToBytes($id), $chunk);

            $rows = $this->connection->fetchAllAssociative(
                'SELECT LOWER(HEX(p.id)) AS id,
                        CONCAT_WS("|",
                            COALESCE(p.weight, parent.weight, ""),
                            COALESCE(p.width, parent.width, ""),
                            COALESCE(p.height, parent.height, ""),
                            COALESCE(p.length, parent.length, ""),
                            COALESCE(p.price, parent.price, ""),
                            LOWER(HEX(COALESCE(p.tax_id, parent.tax_id))),
                            COALESCE(p.shipping_free, parent.shipping_free, 0),
                            COALESCE(p.active, parent.active, 0),
                            COALESCE(p.is_closeout, parent.is_closeout, 0) = 1 AND p.available_stock <= 0,
                            COALESCE(p.category_tree, parent.category_tree, ""),
                            COALESCE(p.tag_ids, parent.tag_ids, ""),
                            COALESCE(p.property_ids, parent.property_ids, ""),
                            COALESCE(LOWER(HEX(COALESCE(p.product_manufacturer_id, parent.product_manufacturer_id))), "")
                        ) AS source
                 FROM `product` p
                 LEFT JOIN `product` parent
                        ON parent.id = p.parent_id
                       AND parent.version_id = p.version_id
                 WHERE p.id IN (:ids)
                   AND p.version_id = :version',
                [
                    'ids' => $bytes,
                    'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                ],
                [
                    'ids' => ArrayParameterType::BINARY,
                ]
            );

            foreach ($rows as $row) {
                $fingerprints[(string) $row['id']] = sha1($stamp . '|' . (string) $row['source']);
            }
        }

        return $fingerprints;
    }

    /**
     * Leert die Zwischenspeicher zwischen zwei Nachrichten eines langlebigen Workers (`kernel.reset`). Sonst rechnete der
     * nächste Warmup mit Versandarten, Ländern und Einstellungen aus dem Lauf davor.
     */
    public function reset(): void
    {
        $this->configurationStamp = null;
    }
}
