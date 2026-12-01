<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Storefront\Controller;

use Psr\Log\LoggerInterface;
use Ruhrcoder\RcProductFeedShippingExtension\Configuration\ConfigurationService;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteException;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteRequest;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteService;
use Ruhrcoder\RcProductFeedShippingExtension\Storefront\QuoteCorsSubscriber;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Die Versandabfrage für den Rechner im Firmen-Wiki: `GET /rc-shipping-quote?country=DE&zip=96253&items=E 604:2`.
 *
 * Ohne Anmeldung und ohne Schlüssel im Seitencode erreichbar, deshalb eng gefasst: nur lesen, je Adresse gedrosselt,
 * Antworten werden nie zwischengespeichert, und nur die eingestellten Herkünfte (Vorgabe das Wiki) dürfen sie im
 * Browser lesen. Die Antwort nennt Versandarten, Preise und Gründe, keine Artikeldaten.
 */
final readonly class ShippingQuoteController
{
    public function __construct(
        private ShippingQuoteService $quoteService,
        private ConfigurationService $configuration,
        private RateLimiterFactory $rateLimiter,
        private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/rc-shipping-quote',
        name: 'frontend.rc_shipping_quote',
        defaults: ['_routeScope' => ['storefront'], '_httpCache' => false],
        methods: ['GET'],
    )]
    public function quote(Request $request, SalesChannelContext $context): Response
    {
        $salesChannelId = $context->getSalesChannelId();
        if (!$this->configuration->isQuoteEnabled($salesChannelId)) {
            return $this->respond($request, $salesChannelId, ['error' => ['message' => 'Die Versandabfrage ist ausgeschaltet.']], Response::HTTP_NOT_FOUND);
        }

        $limit = $this->rateLimiter->create('ip-' . ($request->getClientIp() ?? 'unbekannt'))->consume();
        if (!$limit->isAccepted()) {
            $response = $this->respond($request, $salesChannelId, ['error' => ['message' => 'Zu viele Abfragen, bitte kurz warten.']], Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }

        try {
            $quote = $this->quoteService->quote(ShippingQuoteRequest::fromRequest($request), $salesChannelId);
        } catch (ShippingQuoteException $error) {
            return $this->respond($request, $salesChannelId, ['error' => ['field' => $error->field, 'message' => $error->getMessage()]], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $error) {
            $this->logger->error('RcProductFeedShipping: Versandabfrage gescheitert.', [
                'exception' => $error::class,
                'message' => $error->getMessage(),
                'metric' => 'shipping_quote_failed',
            ]);

            return $this->respond($request, $salesChannelId, ['error' => ['message' => 'Die Abfrage ließ sich nicht rechnen.']], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->respond($request, $salesChannelId, $quote->toArray(Clock::get()->now()), Response::HTTP_OK);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respond(Request $request, string $salesChannelId, array $body, int $status): JsonResponse
    {
        $response = new JsonResponse($body, $status);
        $response->setEncodingOptions(\JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Vary', 'Origin');

        // Gesetzt wird der Kopf erst nach der Storefront, die ihn sonst wieder streicht ({@see QuoteCorsSubscriber}).
        $origin = $request->headers->get('Origin');
        if ($origin !== null && \in_array($origin, $this->configuration->getQuoteAllowedOrigins($salesChannelId), true)) {
            $request->attributes->set(QuoteCorsSubscriber::ATTRIBUTE, $origin);
        }

        return $response;
    }
}
