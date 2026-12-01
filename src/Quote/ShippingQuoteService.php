<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Quote;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ruhrcoder\RcProductFeedShippingExtension\Configuration\ConfigurationService;
use Ruhrcoder\RcProductFeedShippingExtension\Service\CalculationContextBuilder;
use Ruhrcoder\RcProductFeedShippingExtension\Service\PriceTierSelector;
use Ruhrcoder\RcProductFeedShippingExtension\Service\VirtualCartBuilderService;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryInformation;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Shipping\ShippingMethodCollection;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Rechnet für den Rechner im Firmen-Wiki, welche Versandarten eine Sendung bekommt und was sie kosten.
 *
 * Derselbe Weg wie der Feed: ein Warenkorb nur im Speicher, durch den Rechner des Kerns, danach je Versandart die
 * Verfügbarkeitsregel und das Preisband ({@see PriceTierSelector}). Anders als der Feed nennt die Abfrage jede aktive
 * Versandart des Kanals, auch die Abholung, und den Grund, warum eine ausscheidet. Was der Feed ausschließt (die
 * Abholung), steht mit `delivery: false` in der Antwort und zählt nicht als günstigste Lieferung. Nichts wird zwischengespeichert:
 * Regeln mit Zeitraum gelten zum Zeitpunkt der Abfrage.
 *
 * Den Warenkorb schreibt der Kern beim Berechnen weg; {@see VirtualCartBuilderService::removeTrace()} löscht die Zeile
 * nach jeder Abfrage wieder, auch wenn die Rechnung scheitert.
 *
 * Im Überschlag steht eine freie Position (`custom`) mit den eingegebenen Lieferangaben im Warenkorb. Die Art der
 * Sendung bringt die Tags mit, das Merkmal die Eigenschaft, die eine echte Position dieser Art trägt; so greifen
 * dieselben Regeln. Fehlt ein Tag oder eine Eigenschaft im Shop, sagt das ein Hinweis in der Antwort.
 */
// Bewusst nicht `final`: Der Controller wird in seinen Tests gegen ein Test-Double dieses Dienstes geprüft.
class ShippingQuoteService
{
    /**
     * @param EntityRepository<ShippingMethodCollection> $shippingMethodRepository
     */
    public function __construct(
        private readonly CalculationContextBuilder $contextBuilder,
        private readonly VirtualCartBuilderService $cartBuilder,
        private readonly PriceTierSelector $priceTierSelector,
        private readonly EntityRepository $shippingMethodRepository,
        private readonly Connection $connection,
        private readonly ConfigurationService $configuration,
    ) {
    }

    public function quote(ShippingQuoteRequest $request, string $salesChannelId): ShippingQuote
    {
        $context = $this->contextBuilder->contextForAddress($salesChannelId, $request->countryIso, $request->zipCode);
        if ($context === null) {
            throw ShippingQuoteException::invalid('country', 'Dieses Land kennt der Shop nicht.');
        }

        $notes = [];
        $unknown = [];
        $lineItems = [];
        $numberByLineItem = [];

        if ($request->isEstimate()) {
            $lineItems[] = $this->estimateLineItem($request, $context, $notes);
            $notes[] = 'Überschlag aus Gewicht, Länge und Warenwert; der Warenkorb mit den echten Artikeln kann abweichen.';
        } else {
            $productIds = $this->productIds(array_keys($request->items));
            foreach ($request->items as $number => $quantity) {
                $number = (string) $number;
                if (!isset($productIds[$number])) {
                    $unknown[] = $number;

                    continue;
                }

                $lineItem = new LineItem(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE, $productIds[$number], $quantity);
                $lineItem->setStackable(true);
                $lineItems[] = $lineItem;
                $numberByLineItem[$lineItem->getId()] = $number;
            }
        }

        if ($lineItems === []) {
            return new ShippingQuote($request, $context->getCurrency()->getIsoCode(), [], $unknown, [], $notes);
        }

        try {
            $cart = $this->cartBuilder->buildCalculatedCartFromLineItems($lineItems, $context);
        } finally {
            $this->cartBuilder->removeTrace();
        }

        // Was sich nicht bestellen lässt, nimmt der Kern aus dem Warenkorb (unsichtbar im Kanal, Abverkauf ohne Bestand,
        // Hauptartikel mit Varianten); die Rechnung gilt dann ohne diese Artikel.
        $unavailable = [];
        foreach ($numberByLineItem as $lineItemId => $number) {
            if (!$cart->getLineItems()->has($lineItemId)) {
                $unavailable[] = $number;
            }
        }

        $methods = $cart->getLineItems()->count() === 0 ? [] : $this->evaluateMethods($cart, $context, $salesChannelId);

        return new ShippingQuote($request, $context->getCurrency()->getIsoCode(), $methods, $unknown, $unavailable, $notes);
    }

    /**
     * @return list<array{name: string, available: bool, price: float|null, reason: string|null, delivery: bool}>
     */
    private function evaluateMethods(Cart $cart, SalesChannelContext $context, string $salesChannelId): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('active', true));
        $criteria->addFilter(new EqualsFilter('salesChannels.id', $salesChannelId));
        $criteria->addAssociation('prices');
        $criteria->addSorting(new FieldSorting('position'), new FieldSorting('name'));

        $deliveryValues = $this->priceTierSelector->extractDeliveryValues($cart);
        $matchedRuleIds = $context->getRuleIds();
        $taxStatus = $cart->getPrice()->getTaxStatus();
        $excludedIds = $this->configuration->getExcludedShippingMethodIds($salesChannelId);
        $excludedNames = array_map('strtolower', $this->configuration->getExcludedShippingMethods($salesChannelId));

        $shippingMethods = $this->shippingMethodRepository->search($criteria, $context->getContext())->getEntities();

        $methods = [];
        foreach ($shippingMethods as $method) {
            /** @var ShippingMethodEntity $method */
            $name = (string) ($method->getTranslated()['name'] ?? $method->getName() ?? '');
            $ruleId = $method->getAvailabilityRuleId();
            $delivery = !\in_array(strtolower($method->getId()), $excludedIds, true)
                && array_filter($excludedNames, static fn (string $part): bool => $part !== '' && str_contains(strtolower($name), $part)) === [];

            if ($ruleId !== null && !\in_array($ruleId, $matchedRuleIds, true)) {
                $methods[] = ['name' => $name, 'available' => false, 'price' => null, 'reason' => ShippingQuote::REASON_RULE, 'delivery' => $delivery];

                continue;
            }

            // Nichts zu versenden (nur versandkostenfreie Positionen): Der Kern setzt 0,00 € an.
            $price = $deliveryValues === null
                ? 0.0
                : $this->priceTierSelector->resolveApplicablePriceTier($method, $matchedRuleIds, $context, $deliveryValues, $taxStatus);

            $methods[] = $price === null
                ? ['name' => $name, 'available' => false, 'price' => null, 'reason' => ShippingQuote::REASON_PRICE, 'delivery' => $delivery]
                : ['name' => $name, 'available' => true, 'price' => round($price, 2), 'reason' => null, 'delivery' => $delivery];
        }

        return $methods;
    }

    /**
     * @param list<string> $notes
     */
    private function estimateLineItem(ShippingQuoteRequest $request, SalesChannelContext $context, array &$notes): LineItem
    {
        $quantity = $request->quantity;

        $tagNames = ShippingQuoteRequest::KINDS[$request->kind];
        $tagIds = $this->tagIds($tagNames);
        foreach (array_diff($tagNames, array_keys($tagIds)) as $missing) {
            $notes[] = \sprintf('Tag „%s“ gibt es im Shop nicht; der Überschlag rechnet ohne ihn.', $missing);
        }

        $optionIds = [];
        if ($request->feature !== null) {
            $optionName = ShippingQuoteRequest::FEATURES[$request->feature];
            $optionIds = $this->optionIds($optionName);
            if ($optionIds === []) {
                $notes[] = \sprintf('Eigenschaft „%s“ gibt es im Shop nicht; der Überschlag rechnet ohne sie.', $optionName);
            }
        }

        $lineItem = new LineItem(Uuid::randomHex(), LineItem::CUSTOM_LINE_ITEM_TYPE, null, $quantity);
        $lineItem->setLabel('Überschlag');
        $lineItem->setGood(true);
        $lineItem->setStackable(true);
        $lineItem->setPriceDefinition(new QuantityPriceDefinition(
            $request->value / $quantity,
            $context->buildTaxRules($this->standardTaxId()),
            $quantity,
        ));
        // Gewicht je Stück; der Kern rechnet es mit der Menge hoch. Länge je Stück in Millimetern wie am Artikel.
        $lineItem->setDeliveryInformation(new DeliveryInformation(
            stock: 999999,
            weight: $request->weightKg / $quantity,
            freeDelivery: false,
            length: $request->lengthMm > 0 ? $request->lengthMm : null,
        ));
        $lineItem->setPayload([
            'tagIds' => array_values($tagIds),
            'propertyIds' => $optionIds,
            'optionIds' => [],
        ]);

        return $lineItem;
    }

    /**
     * @param list<string> $numbers
     *
     * @return array<string, string> Artikelnummer => Id (hex)
     */
    private function productIds(array $numbers): array
    {
        /** @var array<string, string> $ids */
        $ids = $this->connection->fetchAllKeyValue(
            'SELECT `product_number`, LOWER(HEX(`id`)) FROM `product`
              WHERE `product_number` IN (:numbers) AND `version_id` = :version',
            ['numbers' => $numbers, 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['numbers' => ArrayParameterType::STRING],
        );

        return $ids;
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, string> Name => Id (hex)
     */
    private function tagIds(array $names): array
    {
        if ($names === []) {
            return [];
        }

        /** @var array<string, string> $ids */
        $ids = $this->connection->fetchAllKeyValue(
            'SELECT `name`, LOWER(HEX(`id`)) FROM `tag` WHERE `name` IN (:names)',
            ['names' => $names],
            ['names' => ArrayParameterType::STRING],
        );

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function optionIds(string $name): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(`property_group_option_id`)) FROM `property_group_option_translation` WHERE `name` = :name',
            ['name' => $name],
        );

        return $ids;
    }

    /** Der Steuersatz mit der kleinsten Position, wie in der Verwaltung der Standard ganz oben. */
    private function standardTaxId(): string
    {
        $id = $this->connection->fetchOne('SELECT LOWER(HEX(`id`)) FROM `tax` ORDER BY `position`, `tax_rate` DESC LIMIT 1');

        return \is_string($id) ? $id : '';
    }
}
