<?php
declare(strict_types=1);

namespace App\Dav;

/** Fehler mit HTTP-Status und optionaler Vorbedingung (RFC 4918 16, RFC 4791 5.3.2). */
final class DavException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly ?string $condition = null, public readonly string $conditionInner = '')
    {
        parent::__construct($message, $status);
    }
}
