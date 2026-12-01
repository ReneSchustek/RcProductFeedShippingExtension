<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Ruhrcoder\RcProductFeedShippingExtension\Service\ShippingFingerprintService;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * Der Prüfwert entscheidet, ob überhaupt gerechnet wird.
 *
 * Was hier schiefgehen kann, geht leise schief: Ein Prüfwert, der eine Änderung nicht erfasst, hält
 * ein geändertes Produkt für unverändert, und im Feed steht wochenlang ein falscher Betrag, ohne
 * dass irgendwo ein Fehler auftaucht. Deshalb prüfen diese Tests nicht, *dass* gehasht wird,
 * sondern *worüber*.
 */
class ShippingFingerprintServiceTest extends TestCase
{
    private Connection&MockObject $connection;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
    }

    /**
     * Was: Zweimal derselbe Aufruf.
     * Warum: Der Stempel wird für jedes der mehreren tausend Produkte gebraucht. Fragte ihn der
     *        Dienst jedes Mal neu ab, ersetzte er tausende Berechnungen durch tausende Abfragen.
     * Erwartet: fünf Abfragen für fünf Quellen, beim zweiten Aufruf keine weitere.
     */
    public function testTheConfigurationStampIsQueriedOnlyOnce(): void
    {
        $this->connection->expects(self::exactly(5))
            ->method('fetchAssociative')
            ->willReturn(['count' => '4', 'latest' => '2026-09-09 10:00:00']);

        $service = new ShippingFingerprintService($this->connection);

        self::assertSame($service->configurationStamp(), $service->configurationStamp());
    }

    /**
     * Was: Zwei Läufe mit unterschiedlichem Stand der Versandkonfiguration.
     * Warum: Ändert sich eine Versandart oder ihre Preismatrix, sind die Werte aller Produkte
     *        hinfällig. Der Stempel steckt deshalb in jedem einzelnen Prüfwert, sonst bliebe der
     *        Feed nach einer Preisanpassung so lange falsch, bis jedes Produkt zufällig altert.
     * Erwartet: derselbe Artikel bekommt einen anderen Prüfwert.
     */
    public function testAChangedShippingConfigurationChangesEveryFingerprint(): void
    {
        $productId = Uuid::randomHex();
        $line = [['id' => $productId, 'source' => '5.4|100|200|300|{"net":10}|abc|0|1']];

        $before = $this->serviceWithStamp('2026-09-09 10:00:00', $line)->loadFingerprints([$productId]);
        $after = $this->serviceWithStamp('2026-09-09 11:30:00', $line)->loadFingerprints([$productId]);

        self::assertNotSame($before[$productId], $after[$productId]);
    }

    /**
     * Was: Eine gelöschte Versandart: gleicher Zeitstempel, eine Zeile weniger.
     * Warum: `MAX(updated_at)` merkt kein Löschen. Ohne die Anzahl im Stempel bliebe der Wegfall
     *        einer Versandart unsichtbar, und der Feed nennte weiter ihre Preise.
     * Erwartet: der Prüfwert ändert sich trotzdem.
     */
    public function testARemovedShippingMethodChangesTheStamp(): void
    {
        $productId = Uuid::randomHex();
        $line = [['id' => $productId, 'source' => '5.4|100|200|300|{"net":10}|abc|0|1']];

        $four = $this->serviceWithStamp('2026-09-09 10:00:00', $line, '4')->loadFingerprints([$productId]);
        $three = $this->serviceWithStamp('2026-09-09 10:00:00', $line, '3')->loadFingerprints([$productId]);

        self::assertNotSame($four[$productId], $three[$productId]);
    }

    /**
     * Was: Die Auswahl der ausgeschlossenen Versandarten ändert sich, sonst nichts.
     * Warum: Die Auswahl steht in der Plugin-Konfiguration, nicht in den Versandtabellen. Ohne sie im Stempel stünde die
     *        eben ausgeschlossene Abholung für 0,00 € weiter im Speicher.
     * Erwartet: ein anderer Stempel.
     */
    public function testAChangedExclusionChangesTheStamp(): void
    {
        $key = 'RcProductFeedShippingExtension.config.excludedShippingMethodIds';

        $without = $this->serviceWithSettings([])->configurationStamp();
        $with = $this->serviceWithSettings([[$key, '-', '{"_value": ["0190abc"]}']])->configurationStamp();
        $other = $this->serviceWithSettings([[$key, '-', '{"_value": ["0190def"]}']])->configurationStamp();

        self::assertNotSame($without, $with);
        self::assertNotSame($with, $other);
    }

    /**
     * Was: Zwei Produkte, die sich nur im Preis unterscheiden.
     * Warum: Der Preis ist die übersehene Eingangsgröße. Wo es „versandkostenfrei ab X" gibt,
     *        ändert eine Preisänderung die Versandkosten, obwohl das Gewicht gleich blieb.
     * Erwartet: unterschiedliche Prüfwerte.
     */
    public function testProductsDifferingOnlyInPriceGetDifferentFingerprints(): void
    {
        $one = Uuid::randomHex();
        $two = Uuid::randomHex();

        $fingerprints = $this->serviceWithStamp('2026-09-09 10:00:00', [
            ['id' => $one, 'source' => '5.4|100|200|300|{"net":10}|abc|0|1'],
            ['id' => $two, 'source' => '5.4|100|200|300|{"net":99}|abc|0|1'],
        ])->loadFingerprints([$one, $two]);

        self::assertNotSame($fingerprints[$one], $fingerprints[$two]);
    }

    /**
     * Was: Ein Aufruf ohne Produkte.
     * Warum: Ein Kanal ohne aktive Produkte ist ein zulässiger Zustand, kein Fehler. Eine
     *        `IN ()`-Abfrage wäre an dieser Stelle ein Syntaxfehler in der Datenbank.
     * Erwartet: leeres Ergebnis, keine einzige Abfrage.
     */
    public function testAnEmptyProductListQueriesNothing(): void
    {
        $this->connection->expects(self::never())->method('fetchAllAssociative');
        $this->connection->expects(self::never())->method('fetchAssociative');

        self::assertSame([], (new ShippingFingerprintService($this->connection))->loadFingerprints([]));
    }

    /**
     * Was: Ein Produkt, das die Abfrage nicht zurückliefert.
     * Warum: Zwischen dem Einlesen der Produktliste und dem Prüfwert kann ein Produkt gelöscht
     *        worden sein. Ohne Prüfwert muss gerechnet werden; ein erfundener Wert hielte die
     *        Kombination fälschlich für unverändert.
     * Erwartet: es fehlt einfach, statt einen Wert zu erfinden.
     */
    public function testAProductWithoutARowHasNoFingerprint(): void
    {
        $present = Uuid::randomHex();
        $vanished = Uuid::randomHex();

        $fingerprints = $this->serviceWithStamp('2026-09-09 10:00:00', [
            ['id' => $present, 'source' => '5.4|100|200|300|{"net":10}|abc|0|1'],
        ])->loadFingerprints([$present, $vanished]);

        self::assertArrayHasKey($present, $fingerprints);
        self::assertArrayNotHasKey($vanished, $fingerprints);
    }

    /**
     * Was: Die Regeltabelle wird während des Laufs geschrieben.
     * Warum: Shopware kompiliert beim Berechnen eines
     *        Warenkorbs die Regel-Nutzlast und schreibt dabei `rule.updated_at`. Zählte dieser
     *        Zeitstempel mit, verschöbe der Lauf seinen eigenen Prüfwert. Kein Eintrag wäre je
     *        unverändert, und die ganze Ersparnis fiele lautlos aus.
     * Erwartet: ein neuer Zeitstempel in `rule` ändert den Stempel nicht.
     */
    public function testTheRuleTableIsCountedButNotDated(): void
    {
        $queries = [];

        $this->connection->method('fetchAssociative')->willReturnCallback(
            static function (string $sql) use (&$queries): array {
                $queries[] = $sql;

                return ['count' => '297', 'latest' => '2026-09-09 10:42:08'];
            }
        );

        (new ShippingFingerprintService($this->connection))->configurationStamp();

        $ruleQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => str_contains($sql, 'FROM `rule`')
        ));

        self::assertCount(1, $ruleQueries);
        self::assertStringNotContainsString('MAX(', $ruleQueries[0]);
        self::assertStringContainsString('COUNT(*)', $ruleQueries[0]);
    }

    /**
     * Was: Eine Preisregel mit Datumsbereich; der Bereich beginnt zwischen zwei Läufen und endet später.
     * Warum: Am 01.12.2026 begann die Weihnachtsaktion um 00:00. Zeitstempel und Zeilenzahlen blieben gleich, der Feed
     *        nannte weiter 8,93 €, während die Kasse versandfrei rechnete.
     * Erwartet: Der Stempel wechselt mit dem Beginn und mit dem Ende, dazwischen nicht.
     */
    public function testAStartingAndEndingDateRangeChangesTheStamp(): void
    {
        $range = ['c0000000000000000000000000000001' => [
            'type' => 'dateRange',
            'value' => '{"fromDate":"2026-12-01T00:00:00","toDate":"2026-12-17T23:59:00","useTime":true}',
        ]];

        $before = $this->stampAt('2026-11-30 23:00:00', $range);
        $early = $this->stampAt('2026-12-01 02:45:00', $range);
        $later = $this->stampAt('2026-12-10 02:45:00', $range);
        $after = $this->stampAt('2026-12-18 02:45:00', $range);

        self::assertNotSame($before, $early);
        self::assertSame($early, $later);
        self::assertNotSame($later, $after);
    }

    /**
     * Was: Die Bedingung genau so, wie sie auf Live steht: Zeitzone als Text „UTC“, Ende 17.12. 23:00 UTC.
     * Warum: Der Kern wandelt die Zeitzone erst beim Auspacken der Regel um; ohne diesen Schritt scheiterte die
     *        Auswertung, und der Stempel bliebe stehen.
     * Erwartet: Vor und nach dem Ende verschiedene Stempel.
     */
    public function testTheLiveConditionWithTimezoneIsEvaluated(): void
    {
        $live = ['c0000000000000000000000000000004' => [
            'type' => 'dateRange',
            'value' => '{"fromDate":"2026-11-30T23:00:00","toDate":"2026-12-17T23:00:00","useTime":true,"timezone":"UTC"}',
        ]];
        $broken = ['c0000000000000000000000000000004' => ['type' => 'dateRange', 'value' => 'kaputt']];

        $during = $this->stampAt('2026-12-17 22:00:00', $live);
        $after = $this->stampAt('2026-12-17 23:30:00', $live);

        self::assertNotSame($during, $after);
        self::assertNotSame($this->stampAt('2026-12-17 22:00:00', $broken), $during);
    }

    /**
     * Was: Eine Bedingung „Wochentag“ an einem Montag und an einem Dienstag.
     * Erwartet: Der Stempel folgt ihrem Ergebnis, wie für die anderen Zeitbedingungen.
     */
    public function testAWeekdayConditionFollowsTheDay(): void
    {
        $weekday = ['c0000000000000000000000000000002' => ['type' => 'dayOfWeek', 'value' => '{"operator":"=","dayOfWeek":1}']];

        self::assertNotSame(
            $this->stampAt('2026-12-07 10:00:00', $weekday),
            $this->stampAt('2026-12-08 10:00:00', $weekday),
        );
    }

    /**
     * Was: Eine Zeitbedingung mit unlesbarem Wert.
     * Warum: Sie darf den Lauf nicht abbrechen; die Kasse scheitert an ihr ohnehin.
     * Erwartet: ein Stempel, der sich mit der Zeit nicht ändert.
     */
    public function testAnUnreadableTimeConditionKeepsTheStampSteady(): void
    {
        $broken = ['c0000000000000000000000000000003' => ['type' => 'dateRange', 'value' => 'kaputt']];

        self::assertSame($this->stampAt('2026-12-01 00:00:00', $broken), $this->stampAt('2027-06-01 00:00:00', $broken));
    }

    /**
     * @param array<string, array<string, string>> $conditions
     */
    private function stampAt(string $now, array $conditions): string
    {
        Clock::set(new MockClock(new \DateTimeImmutable($now)));
        try {
            $connection = $this->createMock(Connection::class);
            $connection->method('fetchAssociative')->willReturn(['count' => '4', 'latest' => '2026-11-30 10:00:00']);
            $connection->method('fetchAllAssociativeIndexed')->willReturn($conditions);

            return (new ShippingFingerprintService($connection))->configurationStamp();
        } finally {
            Clock::set(new NativeClock());
        }
    }

    /** @param array<int, array<int, string>> $settings */
    private function serviceWithSettings(array $settings): ShippingFingerprintService
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(['count' => '4', 'latest' => '2026-10-14 08:00:00']);
        $connection->method('fetchAllNumeric')->willReturn($settings);

        return new ShippingFingerprintService($connection);
    }

    /**
     * @param array<int, array<string, string>> $rows
     */
    private function serviceWithStamp(string $latest, array $rows, string $count = '4'): ShippingFingerprintService
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(['count' => $count, 'latest' => $latest]);
        $connection->method('fetchAllAssociative')->willReturn($rows);

        return new ShippingFingerprintService($connection);
    }
}
