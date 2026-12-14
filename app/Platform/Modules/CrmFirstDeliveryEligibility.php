<?php

namespace App\Platform\Modules;

/** Product-specific authority for CRM V2 on the existing Community receiver. */
final class CrmFirstDeliveryEligibility
{
    public const PRODUCT = 'official.vertical-crm';

    public const VERSION = '0.2.0';

    public const PURPOSE = 'aiblue.crm.independent-first-delivery.v1';

    public const OWNER_AUTHORIZATION = 'e7fdead8d80c7d147a958ab91e81b4bfa83ec8512850aec567004b74ec9dc1ed';

    /** @param array<string,mixed> $request */
    public function assertAllowed(array $request): void
    {
        app(ScopedFirstDeliveryEligibility::class)
            ->assertAllowed($request, self::PRODUCT, self::VERSION, self::PURPOSE, self::OWNER_AUTHORIZATION);
    }
}
