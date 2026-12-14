<?php

namespace App\Platform\Products;

use App\Platform\Modules\LifetimeModuleProducts;

final class ProductCatalog
{
    public const CORE = ['core.basic', 'core.plus'];

    public const HOSTED = ['hosted.standard', 'hosted.pro'];

    /** Display metadata only. Commerce and package admission decide availability separately. */
    public const ACADEMY_EXTENSION = ['name' => 'aiBlue Academy', 'category' => 'learning', 'version' => '0.1.0'];

    /** @return array{workspaces:int,projects:int} */
    public static function capacity(string $plan): array
    {
        abort_unless(in_array($plan, [...self::CORE, ...self::HOSTED], true), 503, 'product_plan_unknown');
        $limit = config('product_capacity')[$plan];
        abort_unless(is_int($limit['workspaces'] ?? null) && $limit['workspaces'] > 0 && is_int($limit['projects'] ?? null) && $limit['projects'] > 0, 503, 'product_capacity_invalid');

        return $limit;
    }

    public static function annualAmount(string $plan): ?int
    {
        return match ($plan) {
            'core.basic' => 99900,
            'core.plus' => 299900,
            default => null,
        };
    }

    /** @return array<string,array{amount:int,currency:string,months:int|null}> */
    public static function extensionPreviewPrices(): array
    {
        $extension = ['amount' => 6900, 'currency' => 'USD', 'months' => 12];

        return [
            ...array_map(
                static fn (array $product): array => ['amount' => $product['amount'], 'currency' => 'USD', 'months' => null],
                LifetimeModuleProducts::PRODUCTS,
            ),
            'official.connector.notion' => $extension,
            'official.connector.slack' => $extension,
            'official.meeting-intelligence' => $extension,
            'official.billing' => ['amount' => 11900, 'currency' => 'USD', 'months' => null],
            'core.basic' => ['amount' => self::annualAmount('core.basic'), 'currency' => 'USD', 'months' => 12],
            'core.plus' => ['amount' => self::annualAmount('core.plus'), 'currency' => 'USD', 'months' => 12],
        ];
    }

    /** @return array<string,mixed> */
    public static function coreDefinition(string $plan): array
    {
        abort_unless(in_array($plan, self::CORE, true), 422, 'commerce_core_annual_terms_invalid');

        return [
            'plan_id' => $plan,
            'capacity' => self::capacity($plan),
            'inference' => 'operator_credentials',
            'support' => $plan === 'core.plus' ? ['onboarding', 'priority'] : [],
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function drafts(): array
    {
        $core = ['domain' => 'self_hosted', 'published' => false, 'currency' => 'USD', 'period_months' => 12, 'inference' => 'operator_credentials'];
        $hosted = ['domain' => 'hosted', 'published' => false, 'currency' => 'BRL', 'period_months' => 1, 'inference' => 'aiblue_funded', 'separate_core_license' => false];

        return [
            [...$core, 'id' => 'core.basic', 'name' => 'Core Basic', 'amount' => self::annualAmount('core.basic'), 'capacity' => self::capacity('core.basic')],
            [...$core, 'id' => 'core.plus', 'name' => 'Core Plus', 'amount' => self::annualAmount('core.plus'), 'capacity' => self::capacity('core.plus'), 'support' => ['onboarding', 'priority'], 'proposed_benefits' => ['linked_staging', 'advanced_policy_and_audit']],
            [...$hosted, 'id' => 'hosted.standard', 'name' => 'Hosted Standard', 'draft_amount' => 39900, 'monthly_credits' => 500, 'model_target' => 20, 'capacity' => self::capacity('hosted.standard')],
            [...$hosted, 'id' => 'hosted.pro', 'name' => 'Hosted Pro', 'proposed_minimum_amount' => 99900, 'monthly_credits' => 2500, 'extension_selections' => 2, 'premium_model_eligibility' => true, 'candidate_model_labels' => ['Astra 6', 'Fable 5.1'], 'capacity' => self::capacity('hosted.pro')],
        ];
    }
}
