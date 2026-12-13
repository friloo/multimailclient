<?php
declare(strict_types=1);

namespace App\Update;

/** Fehler mit einer für Anwender verständlichen Meldung. */
final class UpdateException extends \RuntimeException
{
    public function __construct(string $message, private ?int $retryAfter = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }
}
