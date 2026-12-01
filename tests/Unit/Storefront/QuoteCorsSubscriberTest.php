<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Tests\Unit\Storefront;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Ruhrcoder\RcProductFeedShippingExtension\Storefront\QuoteCorsSubscriber;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(QuoteCorsSubscriber::class)]
final class QuoteCorsSubscriberTest extends TestCase
{
    /**
     * Was: Der Rang gegenüber dem Zuhörer der Storefront.
     * Warum: Die Storefront streicht den Kopf mit Rang -10; liefe dieser Zuhörer davor, käme beim Wiki nichts an.
     */
    public function testItRunsAfterTheStorefrontRemovesTheHeader(): void
    {
        // Rang von `Shopware\Storefront\Framework\Routing\ResponseHeaderListener` im Kern 6.7.16; die Storefront fehlt in
        // der Testumgebung des Plugins.
        $storefront = -10;

        self::assertLessThan($storefront, QuoteCorsSubscriber::getSubscribedEvents()[ResponseEvent::class][1]);
    }

    public function testItSetsTheCheckedOrigin(): void
    {
        $request = new Request();
        $request->attributes->set(QuoteCorsSubscriber::ATTRIBUTE, 'https://wiki.edelstahl-trummer.de');
        $event = $this->event($request);

        (new QuoteCorsSubscriber())->onResponse($event);

        self::assertSame('https://wiki.edelstahl-trummer.de', $event->getResponse()->headers->get('Access-Control-Allow-Origin'));
    }

    public function testWithoutACheckedOriginNothingIsSet(): void
    {
        $event = $this->event(new Request());

        (new QuoteCorsSubscriber())->onResponse($event);

        self::assertFalse($event->getResponse()->headers->has('Access-Control-Allow-Origin'));
    }

    private function event(Request $request): ResponseEvent
    {
        return new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response());
    }
}
