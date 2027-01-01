<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf;

/** Podpisový certifikát už neplatí; nese konec platnosti přečtený přímo z certifikátu. */
final class CertificateExpiredException extends \RuntimeException
{
    public function __construct(public readonly \DateTimeImmutable $validTo)
    {
        parent::__construct('Podpisový certifikát vypršel ' . $validTo->format('j. n. Y') . '.');
    }
}
