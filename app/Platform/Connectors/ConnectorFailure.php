<?php

namespace App\Platform\Connectors;

/** Safe codes only; provider bodies, URLs, tokens and exceptions never escape. */
final class ConnectorFailure extends \RuntimeException
{
    public function __construct(string $reason = 'connector_unavailable')
    {
        parent::__construct($reason);
    }
}
