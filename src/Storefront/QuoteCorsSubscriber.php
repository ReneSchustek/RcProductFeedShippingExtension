<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Storefront;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Erlaubt dem Wiki, die Antwort der Versandabfrage im Browser zu lesen.
 *
 * Der Controller kann den Kopf nicht selbst setzen: Die Storefront streicht `Access-Control-Allow-Origin` aus jeder
 * Antwort ihrer Routen (`ResponseHeaderListener`, Rang -10). Dieser Zuhörer läuft danach und setzt ihn für genau die
 * Herkunft, die der Controller geprüft und am Request vermerkt hat.
 */
final class QuoteCorsSubscriber implements EventSubscriberInterface
{
    public const ATTRIBUTE = '_rc_shipping_quote_origin';

    public static function getSubscribedEvents(): array
    {
        return [ResponseEvent::class => ['onResponse', -20]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $origin = $event->getRequest()->attributes->get(self::ATTRIBUTE);
        if (!\is_string($origin) || $origin === '') {
            return;
        }

        $event->getResponse()->headers->set('Access-Control-Allow-Origin', $origin);
    }
}
