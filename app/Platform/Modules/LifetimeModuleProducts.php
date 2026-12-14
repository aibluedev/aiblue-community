<?php

namespace App\Platform\Modules;

/** Sandbox offer pins and supported license versions. These entries do not publish offers. */
final class LifetimeModuleProducts
{
    public const SKILLS = 'official.skills';

    public const CALENDAR = 'official.connector.google_calendar';

    /** @return array{category: string, version: string, amount: int, stripe_product: string, stripe_price: string}|null */
    public static function definition(string $product): ?array
    {
        return self::PRODUCTS[$product] ?? null;
    }

    public const PRODUCTS = [
        self::SKILLS => ['category' => 'skill', 'version' => '1.0.0', 'amount' => 6900,
            'stripe_product' => 'prod_VcNSjFWkZya1uz', 'stripe_price' => 'price_1UbCTkGSyZ9QnbDFdo5bbtMK'],
        self::CALENDAR => ['category' => 'connector', 'version' => '0.1.0', 'amount' => 3900,
            'stripe_product' => 'prod_VaPbosu0GEC2Kf', 'stripe_price' => 'price_1UbCUPGSyZ9QnbDF6Sh0Rqqr'],
    ];
}
