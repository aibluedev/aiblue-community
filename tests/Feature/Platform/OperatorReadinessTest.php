<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class OperatorReadinessTest extends TestCase
{
    use DatabaseMigrations;

    public function test_clean_installation_owner_has_local_operating_authority_but_no_core_rights(): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->artisan('platform:initialize', ['email' => 'operator@example.test', '--tenant' => 'SIMULATED operator'])
            ->expectsQuestion('Operator password (at least 12 characters)', 'synthetic-local-password-2026')->assertSuccessful();
        $owner = User::firstOrFail();
        $this->assertTrue($owner->is_operator);
        $this->assertNull($owner->two_factor_confirmed_at);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('ai_core_entitlements', 0);
        $workspace = DB::table('workspaces')->first();
        $this->assertNotNull($workspace);
        $base = '/tenants/'.$workspace->tenant_id.'/workspaces/'.$workspace->id;
        $owner->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($owner)->get($base)->assertOk()->assertInertia(fn (Assert $p) => $p->where('canAdminister', true));
        $this->get($base.'/integrations')->assertRedirect('/settings/security')->assertSessionHas('operator.setup_destination.path', $base.'/integrations');
        $this->postJson($base.'/credentials/openai', [])->assertRedirect('/settings/security');
        // Synthetic confirmation isolates authority from the real MFA enrollment journey.
        $owner->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_secret' => Crypt::encryptString('SYNTHETIC-NOT-A-REAL-MFA-SECRET')])->save();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->get('/settings/security')->assertRedirect($base.'/integrations')->assertSessionMissing('operator.setup_destination');
        $this->get('/operator')->assertOk()->assertInertia(fn (Assert $p) => $p->has('operatorWorkspaces', 1)->where('operatorWorkspaces.0.id', $workspace->id));
        $this->get($base.'/integrations')->assertOk();
        $key = 'synthetic-operator-readiness-not-a-key';
        $this->postJson($base.'/credentials/openai', ['key' => $key, 'models' => [['id' => 'synthetic-readiness-model', 'context_tokens' => 16000, 'max_output_tokens' => 200, 'tools' => false, 'web_search' => false]], 'spending_enabled' => false, 'token_limit' => 16000])->assertOk()->assertDontSee($key);
        $credential = DB::connection('migrator')->table('ai_credentials')->first();
        $this->assertNotSame($key, $credential->secret);
        $this->assertSame($key, Crypt::decryptString($credential->secret));
        $this->assertSame(16000, $credential->token_limit);
        $this->get($base.'/integrations')->assertOk()->assertDontSee($key)->assertDontSee($credential->secret);
        foreach (['/operator/users', '/operator/plans', '/operator/installation', '/operator/affiliates'] as $path) {
            $this->get($path)->assertOk();
        }
        $this->assertDatabaseCount('ai_core_entitlements', 0);
        Http::assertNothingSent();
    }
}
