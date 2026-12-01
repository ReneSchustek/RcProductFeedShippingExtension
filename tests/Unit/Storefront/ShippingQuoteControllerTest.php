<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Tests\Unit\Storefront;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Ruhrcoder\RcProductFeedShippingExtension\Configuration\ConfigurationService;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuote;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteRequest;
use Ruhrcoder\RcProductFeedShippingExtension\Quote\ShippingQuoteService;
use Ruhrcoder\RcProductFeedShippingExtension\Storefront\Controller\ShippingQuoteController;
use Ruhrcoder\RcProductFeedShippingExtension\Storefront\QuoteCorsSubscriber;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[CoversClass(ShippingQuoteController::class)]
final class ShippingQuoteControllerTest extends TestCase
{
    private const WIKI = 'https://wiki.edelstahl-trummer.de';

    private ShippingQuoteService&MockObject $quoteService;

    private ConfigurationService&MockObject $configuration;

    protected function setUp(): void
    {
        $this->quoteService = $this->createMock(ShippingQuoteService::class);
        $this->configuration = $this->createMock(ConfigurationService::class);
        $this->configuration->method('getQuoteAllowedOrigins')->willReturn([self::WIKI]);
    }

    public function testAQuoteIsAnsweredUncachedAndOnlyTheWikiMayReadIt(): void
    {
        $this->configuration->method('isQuoteEnabled')->willReturn(true);
        $this->quoteService->method('quote')->willReturnCallback(
            static fn (ShippingQuoteRequest $request): ShippingQuote => new ShippingQuote($request, 'EUR', [])
        );

        $request = $this->request(self::WIKI);
        $response = $this->controller()->quote($request, $this->context());

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame(self::WIKI, $request->attributes->get(QuoteCorsSubscriber::ATTRIBUTE));
        self::assertStringContainsString('"mode":"items"', (string) $response->getContent());
    }

    public function testAnotherOriginGetsNoPermission(): void
    {
        $this->configuration->method('isQuoteEnabled')->willReturn(true);
        $this->quoteService->method('quote')->willReturnCallback(
            static fn (ShippingQuoteRequest $request): ShippingQuote => new ShippingQuote($request, 'EUR', [])
        );

        $request = $this->request('https://fremd.example');
        $this->controller()->quote($request, $this->context());

        self::assertFalse($request->attributes->has(QuoteCorsSubscriber::ATTRIBUTE));
    }

    public function testSwitchedOffItAnswersNotFound(): void
    {
        $this->configuration->method('isQuoteEnabled')->willReturn(false);
        $this->quoteService->expects(self::never())->method('quote');

        self::assertSame(404, $this->controller()->quote($this->request(self::WIKI), $this->context())->getStatusCode());
    }

    public function testInvalidInputAnswersBadRequestWithTheField(): void
    {
        $this->configuration->method('isQuoteEnabled')->willReturn(true);

        $response = $this->controller()->quote(new Request(['country' => 'DE']), $this->context());

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('"field":"zip"', (string) $response->getContent());
    }

    /**
     * Was: Der Rechner scheitert unerwartet.
     * Erwartet: 500 ohne Einzelheiten nach außen, die Einzelheiten ins Protokoll.
     */
    public function testAFailureIsLoggedAndAnsweredWithoutDetails(): void
    {
        $this->configuration->method('isQuoteEnabled')->willReturn(true);
        $this->quoteService->method('quote')->willThrowException(new \RuntimeException('Tabelle cart fehlt'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $response = $this->controller(logger: $logger)->quote($this->request(self::WIKI), $this->context());

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('cart', (string) $response->getContent());
    }

    /**
     * Was: Mehr Abfragen von einer Adresse als erlaubt.
     * Warum: Die Abfrage ist ohne Anmeldung erreichbar und rechnet jedes Mal einen Warenkorb.
     */
    public function testTooManyRequestsAreThrottled(): void
    {
        $this->configuration->method('isQuoteEnabled')->willReturn(true);
        $this->quoteService->method('quote')->willReturnCallback(
            static fn (ShippingQuoteRequest $request): ShippingQuote => new ShippingQuote($request, 'EUR', [])
        );
        $controller = $this->controller(limit: 2);

        $controller->quote($this->request(self::WIKI), $this->context());
        $controller->quote($this->request(self::WIKI), $this->context());
        $third = $controller->quote($this->request(self::WIKI), $this->context());

        self::assertSame(429, $third->getStatusCode());
        self::assertTrue($third->headers->has('Retry-After'));
    }

    private function controller(int $limit = 30, ?LoggerInterface $logger = null): ShippingQuoteController
    {
        $limiter = new RateLimiterFactory(
            ['id' => 'test', 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 minute'],
            new InMemoryStorage(),
        );

        return new ShippingQuoteController($this->quoteService, $this->configuration, $limiter, $logger ?? $this->createStub(LoggerInterface::class));
    }

    private function request(string $origin): Request
    {
        $request = new Request(['country' => 'DE', 'zip' => '96253', 'items' => 'E 604:1']);
        $request->headers->set('Origin', $origin);
        $request->server->set('REMOTE_ADDR', '192.0.2.1');

        return $request;
    }

    private function context(): SalesChannelContext
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannelId')->willReturn('98432def39fc4624b33213a56b8c944d');

        return $context;
    }
}
