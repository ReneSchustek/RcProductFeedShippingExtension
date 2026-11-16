<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Tests\Unit\Command;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Ruhrcoder\RcProductFeedShippingExtension\Command\ShippingCheckCommand;
use Ruhrcoder\RcProductFeedShippingExtension\Configuration\ConfigurationService;
use Ruhrcoder\RcProductFeedShippingExtension\Service\ActiveProductProviderService;
use Ruhrcoder\RcProductFeedShippingExtension\Service\CalculationChannelProvider;
use Ruhrcoder\RcProductFeedShippingExtension\Service\FeedChannelProviderService;
use Ruhrcoder\RcProductFeedShippingExtension\Service\ShippingCostCalculatorService;
use Ruhrcoder\RcProductFeedShippingExtension\Struct\FallbackReason;
use Ruhrcoder\RcProductFeedShippingExtension\Struct\ShippingCalculationResult;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Ruhrcoder\RcProductFeedShippingExtension\Service\VirtualCartBuilderService;

/**
 * Das Diagnose-Kommando: Wo greift kein regulärer Versandpreis, und warum?
 *
 * Es ist der Weg, den man geht, wenn im Feed Ersatzwerte auftauchen; die Warnung des
 * Warmup-Kommandos verweist ausdrücklich darauf. Ein Diagnosewerkzeug, das selbst falsch
 * zählt oder den falschen Exitcode liefert, schickt die Suche in die falsche Richtung.
 */
class ShippingCheckCommandTest extends TestCase
{
    private ShippingCostCalculatorService&MockObject $calculator;
    private ConfigurationService&MockObject $configurationService;
    private AbstractSalesChannelContextFactory&MockObject $contextFactory;
    private EntityRepository&MockObject $salesChannelRepository;
    private ActiveProductProviderService&MockObject $activeProductProvider;
    private FeedChannelProviderService&MockObject $feedChannelProvider;

    private VirtualCartBuilderService&MockObject $cartBuilder;

    protected function setUp(): void
    {
        $this->calculator = $this->createMock(ShippingCostCalculatorService::class);
        $this->configurationService = $this->createMock(ConfigurationService::class);
        $this->contextFactory = $this->createMock(AbstractSalesChannelContextFactory::class);
        $this->salesChannelRepository = $this->createMock(EntityRepository::class);
        $this->activeProductProvider = $this->createMock(ActiveProductProviderService::class);
        $this->feedChannelProvider = $this->createMock(FeedChannelProviderService::class);
        $this->cartBuilder = $this->createMock(VirtualCartBuilderService::class);
    }

    /**
     * Was: Alle Kombinationen haben einen gerechneten Preis.
     * Warum: Der gute Fall muss mit 0 enden, sonst schlägt jede Überwachung ohne Anlass an.
     * Erwartet: Exitcode 0 und eine klare Aussage; die Warenkorbzeile der Berechnung wird abgeräumt.
     */
    public function testAllRegularPricesResultInSuccess(): void
    {
        $this->cartBuilder->expects(self::once())->method('removeTrace');
        $this->givenOneEnabledChannel(['DE']);
        $this->activeProductProvider->method('loadActiveProductIds')->willReturn(['p1', 'p2']);
        $this->calculator->method('calculate')
            ->willReturn(new ShippingCalculationResult('p1', 'DE', 17.26, 'EUR', false));

        $tester = $this->execute();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('reguläre Versandkosten', $tester->getDisplay());
    }

    /**
     * Was: Einzelne Kombinationen fallen auf den Ersatzwert.
     * Warum: Das ist der Anlass, aus dem man das Kommando überhaupt aufruft. Es muss die Zahl
     *        nennen und mit 1 enden, damit eine Überwachung anschlägt.
     * Erwartet: Exitcode 1, die Zahl im Klartext.
     */
    public function testFallbacksAreCountedAndFailTheCommand(): void
    {
        $this->givenOneEnabledChannel(['DE', 'AT']);
        $this->activeProductProvider->method('loadActiveProductIds')->willReturn(['p1']);
        $this->calculator->method('calculate')->willReturn(
            new ShippingCalculationResult('p1', 'DE', 4.95, 'EUR', true, FallbackReason::CalculationFailed)
        );

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('2 Kombination', $tester->getDisplay());
    }

    /**
     * Was: Ersatzwerte nur aus den Gründen „keine Versandart“ und „nicht bestellbar“.
     * Warum: Beides sind richtige Ergebnisse. Mit Exit 1 meldete der Befehl in jedem Shop einen Fehler.
     * Erwartet: Exit 0, die Zahl steht trotzdem da.
     */
    public function testFallbacksWithARightfulReasonDoNotFailTheCommand(): void
    {
        $this->givenOneEnabledChannel(['DE', 'AT']);
        $this->activeProductProvider->method('loadActiveProductIds')->willReturn(['p1']);
        $this->calculator->method('calculate')->willReturnOnConsecutiveCalls(
            new ShippingCalculationResult('p1', 'DE', 4.95, 'EUR', true, FallbackReason::NotPurchasable),
            new ShippingCalculationResult('p1', 'AT', 14.95, 'EUR', true, FallbackReason::NoShippingMethod),
        );

        $tester = $this->execute();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('2 Kombination', $tester->getDisplay());
    }

    /**
     * Was: Die Aufschlüsselung nach Grund.
     * Warum: „100 Ersatzwerte" allein sagt nichts. „Davon 100-mal keine Versandart" heißt: Der
     *        Shop versendet dorthin nicht. Kein Fehler. „Davon 100-mal nicht vorberechnet"
     *        heißt: Der Warmup läuft nicht. Zwei völlig verschiedene Suchen.
     * Erwartet: Jeder Grund erscheint mit seiner Anzahl.
     */
    public function testReasonsAreBrokenDownByCount(): void
    {
        $this->givenOneEnabledChannel(['DE', 'AT']);
        $this->activeProductProvider->method('loadActiveProductIds')->willReturn(['p1']);

        $this->calculator->method('calculate')->willReturnOnConsecutiveCalls(
            new ShippingCalculationResult('p1', 'DE', 4.95, 'EUR', true, FallbackReason::NoShippingMethod),
            new ShippingCalculationResult('p1', 'AT', 4.95, 'EUR', true, FallbackReason::NotPrecomputed),
        );

        $display = $this->execute()->getDisplay();

        self::assertStringContainsString(FallbackReason::NoShippingMethod->label(), $display);
        self::assertStringContainsString(FallbackReason::NotPrecomputed->label(), $display);
    }

    /**
     * Was: Ein Kanal, dessen Berechnungs-Kanal keinen Context liefert.
     * Warum: Ein Kanal kann eine Sprache zugewiesen haben, die es nicht gibt. Ohne deutlichen
     *        Hinweis sucht man den Fehler bei
     *        den Versandarten statt bei der Kanalkonfiguration.
     * Erwartet: Warnung mit Kanalnamen, keine Berechnung.
     */
    public function testAChannelWithoutAUsableContextIsReportedNotCalculated(): void
    {
        $this->givenOneEnabledChannel(['DE'], 'Google Shopping');
        $this->contextFactory->method('create')->willThrowException(new \RuntimeException('keine Sprache'));
        $this->calculator->expects(self::never())->method('calculate');

        $tester = $this->execute();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Google Shopping', $tester->getDisplay());
    }

    /**
     * Was: Ein Kanal, in dem das Plugin abgeschaltet ist.
     * Warum: Abschalten muss auch die Diagnose stilllegen, sonst meldet sie Ersatzwerte für
     *        einen Kanal, der die Werte gar nicht benutzt.
     * Erwartet: keine Berechnung, Exitcode 0.
     */
    public function testADisabledChannelIsNotChecked(): void
    {
        $this->givenSalesChannels(['kanal' => 'Abgeschaltet']);
        $this->configurationService->method('isEnabled')->willReturn(false);
        $this->calculator->expects(self::never())->method('calculate');

        self::assertSame(Command::SUCCESS, $this->execute()->getStatusCode());
    }

    /** @param array<int, string> $countries */
    /**
     * Was: Ein Kanal ohne konfigurierte Länder.
     * Warum: Ohne Land gibt es keine Kombination. Ein Lauf, der hier trotzdem rechnete, prüfte
     *        gegen einen leeren Ländersatz und meldete „alles in Ordnung" über nichts.
     * Erwartet: kein Rechenversuch.
     */
    public function testAChannelWithoutCountriesIsNotChecked(): void
    {
        $this->givenSalesChannels(['ohne-land' => 'Ohne Land']);
        $this->configurationService->method('isEnabled')->willReturn(true);
        $this->configurationService->method('getCountries')->willReturn([]);

        $this->calculator->expects(self::never())->method('calculate');

        self::assertSame(Command::SUCCESS, $this->execute()->getStatusCode());
    }

    /**
     * Was: Zwei Kanäle, die sich denselben Berechnungs-Kanal teilen.
     * Warum: Dieselbe Merkliste wie im Warmup. Ohne sie liefe die Prüfung zweimal über denselben
     *        Bestand und nennte jede Kombination doppelt. Die Gesamtzahl wäre das Doppelte des
     *        Wahren, und genau diese Zahl steht am Ende im Bericht.
     * Erwartet: nur ein Durchgang über die eine Kombination.
     */
    public function testASharedCalculationChannelIsCheckedOnlyOnce(): void
    {
        $this->givenSalesChannels(['feed-a' => 'Google Shopping', 'feed-b' => 'Headless']);
        $this->configurationService->method('isEnabled')->willReturn(true);
        $this->configurationService->method('getCountries')->willReturn(['DE']);
        $this->configurationService->method('getCalculationSalesChannelId')->willReturn('gemeinsamer-kanal');
        $this->activeProductProvider->method('loadActiveProductIds')->willReturn(['produkt-1']);

        $this->calculator->expects(self::once())
            ->method('calculate')
            ->willReturn(new ShippingCalculationResult('produkt-1', 'DE', 8.93, 'EUR', false));

        self::assertSame(Command::SUCCESS, $this->execute()->getStatusCode());
    }

    /**
     * Was: Ein eingeschalteter Kanal, den kein Produktexport ausliest.
     * Warum: Die Prüfung muss dieselbe Menge sehen wie der Warmup. Zählte sie den Kanal „Headless"
     *        mit, stünden dort Ersatzwerte, die im Warenstrom nie erscheinen, und die Fehlersuche
     *        suchte am falschen Ort.
     * Erwartet: kein Rechenversuch, dafür ein Hinweis mit Grund.
     */
    public function testAChannelNoFeedReadsIsSkippedWithAReason(): void
    {
        $this->givenSalesChannels(['ohne-feed' => 'Headless'], []);
        $this->configurationService->method('isEnabled')->willReturn(true);
        $this->configurationService->method('getCountries')->willReturn(['DE']);
        $this->configurationService->method('getCalculationSalesChannelId')->willReturn(null);

        $this->calculator->expects(self::never())->method('calculate');

        $tester = $this->execute();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('kein Produktexport liest diesen Kanal aus', $tester->getDisplay());
    }

    private function givenOneEnabledChannel(array $countries, string $name = 'Beispielshop'): void
    {
        $this->givenSalesChannels(['kanal' => $name]);
        $this->configurationService->method('isEnabled')->willReturn(true);
        $this->configurationService->method('getCountries')->willReturn($countries);
        $this->configurationService->method('getCalculationSalesChannelId')->willReturn(null);
    }

    /**
     * @param array<string, string>   $channels    Kennung => Name
     * @param array<int, string>|null $readByAFeed Kennungen, die ein Produktexport ausliest.
     *                                             `null` heißt: alle (der Regelfall der Tests).
     */
    private function givenSalesChannels(array $channels, ?array $readByAFeed = null): void
    {
        $entities = [];
        foreach ($channels as $id => $name) {
            $entity = new SalesChannelEntity();
            $entity->setUniqueIdentifier($id);
            $entity->setId($id);
            $entity->setName($name);
            $entities[$id] = $entity;
        }

        $outcome = $this->createMock(EntitySearchResult::class);
        $outcome->method('getEntities')->willReturn(new SalesChannelCollection($entities));
        $this->salesChannelRepository->method('search')->willReturn($outcome);

        $this->feedChannelProvider->method('loadReadingChannelIds')
            ->willReturn(array_fill_keys($readByAFeed ?? array_keys($channels), true));
    }

    private function execute(): CommandTester
    {
        $command = new ShippingCheckCommand(
            $this->calculator,
            $this->configurationService,
            $this->activeProductProvider,
            new CalculationChannelProvider($this->configurationService, $this->contextFactory, $this->salesChannelRepository, $this->feedChannelProvider),
            $this->cartBuilder,
        );

        $tester = new CommandTester($command);
        $tester->execute([]);

        return $tester;
    }
}
