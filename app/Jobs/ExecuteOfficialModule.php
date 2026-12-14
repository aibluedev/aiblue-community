<?php

namespace App\Jobs;

use App\Platform\AI\Projects;
use App\Platform\Modules\OfficialModules;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Internal compiled operations only. Module handlers retain their own ACL/idempotency. */
final class ExecuteOfficialModule implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** @param array<string,mixed> $payload */
    public function __construct(public int $user, public string $tenant, public string $workspace, public string $project, public string $module, public string $operation, public array $payload = []) {}

    public function handle(): void
    {
        app(TenantContext::class)->run($this->user, $this->tenant, function () {
            app(Projects::class)->assertActive($this->workspace, $this->project);
            app(OfficialModules::class)->assertActive($this->module, $this->workspace, $this->project);
            $handler = config('official_modules.compiled', [])[$this->module]['operations'][$this->operation] ?? null;
            abort_unless(is_string($handler) && class_exists($handler), 403, 'module_operation_unavailable');
            // No user-supplied class or operation can bypass the signed registry.
            app($handler)->handle($this->payload);
        });
    }
}
