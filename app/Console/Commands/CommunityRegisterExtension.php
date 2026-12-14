<?php

namespace App\Console\Commands;

use App\Platform\Modules\InstalledPackages;
use App\Platform\Modules\OfficialModules;
use Illuminate\Console\Command;
use Throwable;

/** Called by the host transaction after the signed package has been mounted. */
final class CommunityRegisterExtension extends Command
{
    protected $signature = 'community:register-extension {sku} {plan} {installation}';

    protected $description = 'Register the selected independent extension inactive during an admitted host transaction';

    public function handle(InstalledPackages $packages, OfficialModules $modules): int
    {
        try {
            $sku = $this->input->getArgument('sku');
            $plan = $this->input->getArgument('plan');
            $installation = $this->input->getArgument('installation');
            $registry = getenv('AIBLUE_PACKAGE_REGISTRY');
            $digest = getenv('AIBLUE_PACKAGE_REGISTRY_SHA256');
            if (! is_string($sku) || ! is_string($plan) || preg_match('/\A[a-f0-9]{64}\z/', $plan) !== 1
                || ! is_string($installation) || config('ai.installation_id') !== $installation
                || $registry !== '/opt/aiblue/official-packages.registry.json' || ! is_string($digest)
                || ! app()->isDownForMaintenance()) {
                return $this->rejected();
            }
            $composition = $packages->inspect($registry, $digest, '/opt/aiblue/official-packages', $plan);
            $entry = $composition['extensions'][$sku] ?? null;
            if (! $entry instanceof \stdClass) {
                return $this->rejected();
            }
            $modules->registerIndependentInactive($sku, $entry);
        } catch (Throwable) {
            return $this->rejected();
        }

        $this->line('independent_extension_registered');

        return self::SUCCESS;
    }

    private function rejected(): int
    {
        $this->line('independent_extension_registration_rejected');

        return self::FAILURE;
    }
}
