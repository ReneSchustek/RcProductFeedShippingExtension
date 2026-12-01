<?php

declare(strict_types=1);

namespace Ruhrcoder\RcProductFeedShippingExtension\Quote;

/**
 * Eine Eingabe der Versandabfrage passt nicht. Die Meldung geht so an den Aufrufer; sie nennt nur das Feld und die
 * erlaubte Form, nie Daten aus dem Shop.
 */
final class ShippingQuoteException extends \InvalidArgumentException
{
    private function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }

    public static function invalid(string $field, string $message): self
    {
        return new self($field, $message);
    }
}
