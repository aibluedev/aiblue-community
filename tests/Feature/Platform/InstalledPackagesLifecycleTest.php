<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\Modules\InstalledPackages;
use App\Platform\Modules\OfficialModules;
use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Fixtures\InstalledPackageFixture;
use Tests\TestCase;

final class InstalledPackagesLifecycleTest extends TestCase
{
    use DatabaseMigrations;

    public function test_independent_install_uses_the_approved_inactive_revision_and_never_replaces_existing_state(): void
    {
        $maintenance = \Mockery::mock(MaintenanceMode::class);
        $maintenance->shouldReceive('active')->andReturn(false, true, true, true, true, true);
        $this->app->instance(MaintenanceMode::class, $maintenance);
        $sku = 'official.fixture';
        config(['official_modules.compiled' => [$sku => ['id' => $sku, 'version' => '1.0.0']]]);
        $revision = '4969144c-90eb-43d6-bdb9-e7dc5bed8362';
        $entry = (object) ['active' => false, 'version' => '1.0.0', 'revision' => $revision];
        $modules = app(OfficialModules::class);
        $rows = DB::connection('migrator')->table('official_module_states');
        foreach ([$entry, (object) [...(array) $entry, 'active' => true]] as $rejected) {
            try {
                $modules->registerIndependentInactive($sku, $rejected);
                $this->fail('Unauthorized state was registered');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
        }
        $this->assertFalse($rows->where('id', $sku)->exists());
        $migrator = config('database.connections.migrator');
        $this->assertIsArray($migrator);
        $this->assertSame('platform_runtime', config('database.connections.pgsql.username'));
        config(['database.connections.migrator' => [
            ...$migrator,
            'username' => config('database.connections.pgsql.username'),
            'password' => config('database.connections.pgsql.password'),
        ]]);
        DB::purge('migrator');
        try {
            $modules->registerIndependentInactive($sku, $entry);
            $this->fail('A runtime database role registered an independent package');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        } finally {
            config(['database.connections.migrator' => $migrator]);
            DB::purge('migrator');
        }
        $rows = DB::connection('migrator')->table('official_module_states')->where('id', $sku);
        $this->assertFalse($rows->exists());
        $modules->registerIndependentInactive($sku, $entry);
        $modules->registerIndependentInactive($sku, $entry);
        $this->assertSame(1, $rows->count());
        try {
            $modules->registerIndependentInactive($sku, (object) [...(array) $entry,
                'revision' => 'd0bdceaf-f41d-42d4-a69a-8f8ace57c811']);
            $this->fail('Conflicting package revision replaced the current module state');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $observed = $rows->first();
        $this->assertSame($revision, $observed->revision);
        $this->assertSame('1.0.0', $observed->version);
        $this->assertFalse($observed->active);
    }

    public function test_inactive_package_can_activate_deactivate_and_reactivate_with_its_own_right_without_redistribution(): void
    {
        $this->actingAs(User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]))
            ->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
        Queue::fake();
        Http::fake();
        $fixture = new InstalledPackageFixture;
        $loader = new ClassLoader;
        $loader->register();
        $right = $fixture->directory.'/right.json';
        try {
            $registryDigest = $fixture->save();
            $providerDigest = hash_file('sha256', $fixture->root.'/official.fixture/Provider.php');
            $moduleCount = DB::table('official_module_states')->count();
            (new InstalledPackages)->register($this->app, $loader, $fixture->registry, $registryDigest, $fixture->root);
            $this->assertSame($moduleCount, DB::table('official_module_states')->count());
            Queue::assertNothingPushed();
            Http::assertNothingSent();
            $modules = app(OfficialModules::class);
            $modules->install('official.fixture');
            $revision = fn () => DB::table('official_module_states')->where('id', 'official.fixture')->value('revision');
            $this->assertFalse(DB::table('official_module_states')->where('id', 'official.fixture')->value('active'));
            foreach (['use', 'activate'] as $action) {
                try {
                    $action === 'use' ? $modules->assertActive('official.fixture') : $modules->activate('official.fixture', $revision());
                    $this->fail('Unlicensed inactive code became usable');
                } catch (HttpException $e) {
                    $this->assertSame(403, $e->getStatusCode());
                }
            }
            $key = sodium_crypto_sign_keypair();
            $public = sodium_crypto_sign_publickey($key);
            $grant = ['schema_version' => 1, 'product' => 'official-module', 'module_id' => 'official.fixture',
                'installation_id' => '4969144c-90eb-43d6-bdb9-e7dc5bed8362', 'versions' => ['1.0.0'],
                'not_before' => time() - 60, 'expires_at' => time() + 3600, 'revoked' => false];
            $raw = json_encode($grant, JSON_THROW_ON_ERROR);
            file_put_contents($right, json_encode(['payload' => base64_encode($raw),
                'signature' => base64_encode(sodium_crypto_sign_detached($raw, sodium_crypto_sign_secretkey($key)))], JSON_THROW_ON_ERROR));
            chmod($right, 0600);
            $rightDigest = hash_file('sha256', $right);
            config(['ai.installation_id' => $grant['installation_id'], 'official_modules.rights' => ['official.fixture' => $right],
                'official_modules.issuer_key' => base64_encode($public), 'official_modules.issuer_sha256' => hash('sha256', $public)]);
            $modules->activate('official.fixture', $revision());
            $modules->assertActive('official.fixture');
            $modules->deactivate('official.fixture', $revision());
            try {
                $modules->assertActive('official.fixture');
                $this->fail('Deactivated package executed');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
            $modules->activate('official.fixture', $revision());
            $modules->assertActive('official.fixture');
            $this->assertSame($registryDigest, hash_file('sha256', $fixture->registry));
            $this->assertSame($providerDigest, hash_file('sha256', $fixture->root.'/official.fixture/Provider.php'));
            $this->assertSame($rightDigest, hash_file('sha256', $right));
            Queue::assertNothingPushed();
            Http::assertNothingSent();
        } finally {
            $loader->unregister();
            if (is_file($right)) {
                unlink($right);
            }
            $fixture->remove();
            DB::setDefaultConnection('migrator');
        }
    }
}
