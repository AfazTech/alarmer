<?php

namespace App\Modules\Delivery\Domain;

final readonly class Outcome
{
    public function __construct(public string $state, public ?string $error = null, public ?string $providerId = null, public int $retryAfter = 0)
    {
        if (! in_array($state, ['accepted', 'retryable_failure', 'permanent_failure', 'unknown'], true)) {
            throw new \InvalidArgumentException('Invalid provider outcome.');
        }
    }
}
