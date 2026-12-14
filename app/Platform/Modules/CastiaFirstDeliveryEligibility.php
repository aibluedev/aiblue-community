<?php

namespace App\Platform\Modules;

/** Product-specific authority for CASTIA V1 on the existing Community receiver. */
final class CastiaFirstDeliveryEligibility
{
    public const PRODUCT = 'official.castia-ct';

    public const VERSION = '0.1.0';

    public const PURPOSE = 'aiblue.castia.independent-first-delivery.v1';

    public const OWNER_AUTHORIZATION = '8c725538f4c37769802ed5c566c5b6fc65fdcdf6c27fbce03782270966ad895f';

    /** @param array<string,mixed> $request */
    public function assertAllowed(array $request): void
    {
        app(ScopedFirstDeliveryEligibility::class)
            ->assertAllowed($request, self::PRODUCT, self::VERSION, self::PURPOSE, self::OWNER_AUTHORIZATION);
    }
}
