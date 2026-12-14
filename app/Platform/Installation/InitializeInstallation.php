<?php

namespace App\Platform\Installation;

use App\Models\User;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Trusted CLI or ownership-verified installer only; never creates central authority or Core rights. */
final class InitializeInstallation
{
    public function create(string $email, string $password, string $name, string $tenantName, ?string $bootstrapId = null): User
    {
        Validator::make(compact('email', 'password', 'name', 'tenantName'), ['email' => 'required|email|max:254', 'password' => 'required|string|min:12|max:1024', 'name' => 'required|string|max:120', 'tenantName' => 'required|string|max:120'])->validate();

        return DB::transaction(function () use ($email, $password, $name, $tenantName, $bootstrapId) {
            DB::statement('LOCK TABLE users IN EXCLUSIVE MODE');
            if ($bootstrapId !== null) {
                $receipt = DB::table('installation_initializations')->where('id', $bootstrapId)->first();
                if ($receipt) {
                    return User::whereKey((int) $receipt->user_id)->firstOrFail();
                }
            }
            abort_if(DB::table('users')->exists(), 409, 'installation_already_initialized');
            $user = User::create(['name' => $name, 'email' => Str::lower($email), 'password' => $password]);
            $user->forceFill(['is_operator' => true, 'language' => config('localization.default_locale', config('app.locale'))])->save();
            $tenant = (string) Str::uuid();
            $workspace = (string) Str::uuid();
            DB::table('tenants')->insert(['id' => $tenant, 'name' => $tenantName, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role' => 'admin']);
            app(TenantContext::class)->run($user->id, $tenant, function () use ($tenant, $workspace, $user) {
                DB::table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'Workspace', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $user->id]);
            });
            if ($bootstrapId !== null) {
                DB::table('installation_initializations')->insert(['id' => $bootstrapId, 'user_id' => $user->id, 'created_at' => now()]);
            }

            return $user;
        });
    }
}
