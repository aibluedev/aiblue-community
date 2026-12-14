<?php

namespace App\Platform\AI;

/** Trusted adapter signal: cancellation was observed before issuing any HTTP request. */
final class DispatchCancelled extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('cancelled_before_dispatch');
    }

    /** @param \Closure():bool $cancelled
     * @phpstan-impure */
    public static function check(\Closure $cancelled): void
    {
        if ($cancelled()) {
            throw new self;
        }
    }
}
