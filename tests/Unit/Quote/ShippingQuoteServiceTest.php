<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Tests\Unit\Quote;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Ruhrcoder\RcProductFeedShippingExtension\Configuration\ConfigurationService;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuote;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteException;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteRequest;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteService;
use Ruhrcoder\RcProductFeedShippingExtension\Service\CalculationContextBuilder;
use Ruhrcoder\RcProductFeedShippingExtension\Service\PriceTierSelector;
use Ruhrcoder\RcProductFeedShippingExtension\Service\ShippingAddressProviderService;
use Ruhrcoder\RcProductFeedShippingExtension\Service\VirtualCartBuilderService;
use Ruhrcoder\RcProductFeedShippingExtension\Struct\ShippingAddress;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryDate;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryInformation;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPosition;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPositionCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceCollection;
use Shopware\Core\Checkout\Shipping\Aggregate\ShippingMethodPrice\ShippingMethodPriceEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\PriceCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryCollection;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * Die Abfrage rechnet wie der Feed, nennt aber jede Versandart samt Grund und darf nichts liegen lassen.
 */
#[CoversClass(ShippingQuoteService::class)]
final class ShippingQuoteServiceTest extends TestCase
{
    private const CURRENCY_ID = 'b7d2554b0ce847cd82f3ac9bd1c0dfca';

    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';

    private const PARCEL_RULE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private VirtualCartBuilderService&MockObject $cartBuilder;

    private Connection&MockObject $connection;

    private ConfigurationService&MockObject $configuration;

    private AbstractSalesChannelContextFactory&MockObject $contextFactory;

    private EntityRepository&MockObject $countryRepository;

    private EntityRepository&MockObject $shippingMethodRepository;

    /** @var list<LineItem> */
    private array $lineItemsSeen = [];

    protected function setUp(): void
    {
        $this->cartBuilder = $this->createMock(VirtualCartBuilderService::class);
        $this->connection = $this->createMock(Connection::class);
        $this->configuration = $this->createMock(ConfigurationService::class);
        $this->contextFactory = $this->createMock(AbstractSalesChannelContextFactory::class);
        $this->countryRepository = $this->createMock(EntityRepository::class);
        $this->shippingMethodRepository = $this->createMock(EntityRepository::class);

        $this->configuration->method('getExcludedShippingMethodIds')->willReturn([]);
        $this->configuration->method('getExcludedShippingMethods')->willReturn(['abhol']);

        $this->cartBuilder->method('buildCalculatedCartFromLineItems')->willReturnCallback(
            function (array $lineItems): Cart {
                $this->lineItemsSeen = $lineItems;

                return $this->cartFor($lineItems);
            }
        );

        $this->setUpMethods([
            $this->method('Paketversand', self::PARCEL_RULE, 8.93),
            $this->method('Spedition', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 172.55),
            $this->method('Selbstabholer', null, 0.0),
        ]);
    }

    /**
     * Was: Zwei Artikel, einer davon unbekannt.
     * Erwartet: je Versandart Preis oder Grund, die unbekannte Nummer zurück, die Abholung nicht als Lieferung.
     */
    public function testItemsAreQuotedPerShippingMethod(): void
    {
        $this->connection->method('fetchAllKeyValue')->willReturn(['E 604' => Uuid::randomHex()]);

        $quote = $this->service()->quote($this->request(['items' => 'E 604:2,GIBTESNICHT:1']), self::SALES_CHANNEL_ID);

        self::assertSame(['GIBTESNICHT'], $quote->unknownItems);
        self::assertSame([], $quote->unavailableItems);
        self::assertSame([
            ['name' => 'Paketversand', 'available' => true, 'price' => 8.93, 'reason' => null, 'delivery' => true],
            ['name' => 'Spedition', 'available' => false, 'price' => null, 'reason' => ShippingQuote::REASON_RULE, 'delivery' => true],
            ['name' => 'Selbstabholer', 'available' => true, 'price' => 0.0, 'reason' => null, 'delivery' => false],
        ], $quote->methods);
        self::assertSame(['name' => 'Paketversand', 'price' => 8.93], $quote->cheapest());
        self::assertSame(2, $this->lineItemsSeen[0]->getQuantity());
    }

    /**
     * Was: Nur unbekannte Artikelnummern.
     * Erwartet: kein Warenkorb, keine Versandarten.
     */
    public function testOnlyUnknownItemsCalculateNothing(): void
    {
        $this->connection->method('fetchAllKeyValue')->willReturn([]);
        $this->cartBuilder->expects(self::never())->method('buildCalculatedCartFromLineItems');

        $quote = $this->service()->quote($this->request(['items' => 'X:1']), self::SALES_CHANNEL_ID);

        self::assertSame(['X'], $quote->unknownItems);
        self::assertSame([], $quote->methods);
    }

    /**
     * Was: Der Kern nimmt einen Artikel aus dem Warenkorb, etwa einen Hauptartikel mit Varianten.
     * Erwartet: Die Nummer steht als nicht bestellbar in der Antwort; ohne Position wird nichts gerechnet.
     */
    public function testAnItemTheCoreRemovesIsReportedAsUnavailable(): void
    {
        $this->connection->method('fetchAllKeyValue')->willReturn(['HLT6000' => Uuid::randomHex()]);
        $this->cartBuilder = $this->createMock(VirtualCartBuilderService::class);
        $this->cartBuilder->method('buildCalculatedCartFromLineItems')->willReturn(new Cart('leer'));

        $quote = $this->service()->quote($this->request(['items' => 'HLT6000:1']), self::SALES_CHANNEL_ID);

        self::assertSame(['HLT6000'], $quote->unavailableItems);
        self::assertSame([], $quote->methods);
    }

    /**
     * Was: Der Rechner des Kerns scheitert.
     * Warum: Der Kern hat den Warenkorb vielleicht schon geschrieben; die Zeile muss trotzdem weg.
     */
    public function testTheCartTraceIsRemovedEvenWhenTheCalculationFails(): void
    {
        $this->connection->method('fetchAllKeyValue')->willReturn(['E 604' => Uuid::randomHex()]);
        $this->cartBuilder = $this->createMock(VirtualCartBuilderService::class);
        $this->cartBuilder->method('buildCalculatedCartFromLineItems')->willThrowException(new \RuntimeException('kaputt'));
        $this->cartBuilder->expects(self::once())->method('removeTrace');

        $this->expectException(\RuntimeException::class);

        $this->service()->quote($this->request(['items' => 'E 604:1']), self::SALES_CHANNEL_ID);
    }

    /**
     * Was: Ein Land, das der Shop nicht kennt.
     */
    public function testAnUnknownCountryIsRejected(): void
    {
        $this->countryRepository = $this->createMock(EntityRepository::class);
        $empty = $this->createMock(EntitySearchResult::class);
        $empty->method('getEntities')->willReturn(new CountryCollection());
        $this->countryRepository->method('search')->willReturn($empty);

        $this->expectException(ShippingQuoteException::class);

        $this->service(withCountry: false)->quote($this->request(['items' => 'E 604:1']), self::SALES_CHANNEL_ID);
    }

    /**
     * Was: Überschlag mit Spedition-Art und Merkmal „geschweißt“, 2 Stück, 200 kg, 2 m, 500 €.
     * Warum: Die freie Position muss die Lieferangaben, Tags und Eigenschaften einer echten Position tragen, sonst
     *        greifen die Regeln nicht.
     */
    public function testTheEstimateCarriesDeliveryValuesTagsAndProperties(): void
    {
        $tagId = Uuid::randomHex();
        $optionId = Uuid::randomHex();
        $this->connection->method('fetchAllKeyValue')->willReturn(['Versand: Spedition' => $tagId]);
        $this->connection->method('fetchFirstColumn')->willReturn([$optionId]);
        $this->connection->method('fetchOne')->willReturn(Uuid::randomHex());

        $quote = $this->service()->quote($this->request([
            'weight' => '200', 'length' => '2000', 'value' => '500', 'quantity' => '2', 'kind' => 'freight', 'feature' => 'welded',
        ]), self::SALES_CHANNEL_ID);

        $lineItem = $this->lineItemsSeen[0];
        self::assertSame(LineItem::CUSTOM_LINE_ITEM_TYPE, $lineItem->getType());
        self::assertSame(2, $lineItem->getQuantity());
        self::assertSame(100.0, $lineItem->getDeliveryInformation()?->getWeight());
        self::assertSame(2000.0, $lineItem->getDeliveryInformation()?->getLength());
        $definition = $lineItem->getPriceDefinition();
        self::assertInstanceOf(QuantityPriceDefinition::class, $definition);
        self::assertSame(250.0, $definition->getPrice());
        self::assertSame([$tagId], $lineItem->getPayloadValue('tagIds'));
        self::assertSame([$optionId], $lineItem->getPayloadValue('propertyIds'));
        self::assertCount(1, $quote->notes);
    }

    /**
     * Was: Überschlag mit einer Art, deren Tag es im Shop nicht gibt, und einem Merkmal ohne Eigenschaft.
     * Erwartet: Die Rechnung läuft, die Antwort sagt, was fehlte.
     */
    public function testMissingTagsAndPropertiesAreNamedInTheNotes(): void
    {
        $this->connection->method('fetchAllKeyValue')->willReturn([]);
        $this->connection->method('fetchFirstColumn')->willReturn([]);
        $this->connection->method('fetchOne')->willReturn(Uuid::randomHex());

        $quote = $this->service()->quote($this->request([
            'weight' => '3', 'length' => '0', 'value' => '50', 'kind' => 'garden-gate', 'feature' => 'clear-glass',
        ]), self::SALES_CHANNEL_ID);

        self::assertCount(3, $quote->notes);
        self::assertStringContainsString('Gartentor', $quote->notes[0]);
        self::assertStringContainsString('Klarglas', $quote->notes[1]);
        self::assertNull($this->lineItemsSeen[0]->getDeliveryInformation()?->getLength());
    }

    /**
     * Was: Nur versandkostenfreie Positionen.
     * Erwartet: Jede verfügbare Versandart kostet 0 €, wie im Kern.
     */
    public function testNothingToShipCostsNothing(): void
    {
        $this->connection->method('fetchAllKeyValue')->willReturn(['K1' => Uuid::randomHex()]);
        $this->cartBuilder = $this->createMock(VirtualCartBuilderService::class);
        $this->cartBuilder->method('buildCalculatedCartFromLineItems')->willReturnCallback(
            function (array $lineItems): Cart {
                $cart = $this->cartFor($lineItems);
                $cart->setDeliveries(new DeliveryCollection());

                return $cart;
            }
        );

        $quote = $this->service()->quote($this->request(['items' => 'K1:1']), self::SALES_CHANNEL_ID);

        self::assertSame(0.0, $quote->methods[0]['price']);
    }

    private function service(bool $withCountry = true): ShippingQuoteService
    {
        $currency = new CurrencyEntity();
        $currency->setId(self::CURRENCY_ID);
        $currency->setIsoCode('EUR');

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getRuleIds')->willReturn([self::PARCEL_RULE]);
        $context->method('getCurrency')->willReturn($currency);
        $context->method('getContext')->willReturn(Context::createDefaultContext());
        $context->method('buildTaxRules')->willReturn(new TaxRuleCollection());
        $this->contextFactory->method('create')->willReturn($context);

        $addressProvider = $this->createMock(ShippingAddressProviderService::class);
        $addressProvider->method('getReferenceAddress')->willReturn(new ShippingAddress('DE', 'Kassel', '34117', 'Königsplatz 1'));

        if ($withCountry) {
            $country = new CountryEntity();
            $country->setId(Uuid::randomHex());
            $result = $this->createMock(EntitySearchResult::class);
            $result->method('getEntities')->willReturn(new CountryCollection([$country]));
            $this->countryRepository->method('search')->willReturn($result);
        }

        return new ShippingQuoteService(
            new CalculationContextBuilder($this->contextFactory, $addressProvider, $this->countryRepository, $this->createStub(LoggerInterface::class)),
            $this->cartBuilder,
            new PriceTierSelector(),
            $this->shippingMethodRepository,
            $this->connection,
            $this->configuration,
        );
    }

    /**
     * @param array<string, string> $query
     */
    private function request(array $query): ShippingQuoteRequest
    {
        return ShippingQuoteRequest::fromRequest(new Request(['country' => 'DE', 'zip' => '96253'] + $query));
    }

    /**
     * @param list<ShippingMethodEntity> $methods
     */
    private function setUpMethods(array $methods): void
    {
        $result = $this->createMock(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ShippingMethodCollection($methods));
        $this->shippingMethodRepository->method('search')->willReturn($result);
    }

    private function method(string $name, ?string $availabilityRuleId, float $amount): ShippingMethodEntity
    {
        $method = new ShippingMethodEntity();
        $method->setId(Uuid::randomHex());
        $method->setName($name);
        $method->setTranslated(['name' => $name]);
        $method->setActive(true);
        $method->setAvailabilityRuleId($availabilityRuleId);

        $price = new ShippingMethodPriceEntity();
        $price->setId(Uuid::randomHex());
        $price->setCurrencyPrice(new PriceCollection([new Price(self::CURRENCY_ID, $amount, $amount, false)]));
        $method->setPrices(new ShippingMethodPriceCollection([$price]));

        return $method;
    }

    /**
     * @param list<LineItem> $lineItems
     */
    private function cartFor(array $lineItems): Cart
    {
        $cart = new Cart('quote');
        $positions = [];
        $date = new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable());
        foreach ($lineItems as $lineItem) {
            $lineItem->setDeliveryInformation($lineItem->getDeliveryInformation() ?? new DeliveryInformation(100, 1.0, false));
            $cart->add($lineItem);
            $price = new CalculatedPrice(10.0, 10.0 * $lineItem->getQuantity(), new CalculatedTaxCollection(), new TaxRuleCollection(), $lineItem->getQuantity());
            $positions[] = new DeliveryPosition($lineItem->getId(), $lineItem, $lineItem->getQuantity(), $price, $date);
        }

        $country = new CountryEntity();
        $country->setId(Uuid::randomHex());
        $shippingMethod = new ShippingMethodEntity();
        $shippingMethod->setId(Uuid::randomHex());
        $price = new CalculatedPrice(0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection());

        $cart->setDeliveries(new DeliveryCollection([new Delivery(
            new DeliveryPositionCollection($positions),
            $date,
            $shippingMethod,
            ShippingLocation::createFromCountry($country),
            $price,
        )]));
        $cart->setPrice(new CartPrice(0.0, 0.0, 0.0, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        return $cart;
    }
}
