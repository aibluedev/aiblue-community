<?php

/** Native predecessor/upgrade checkpoint. The migrations and code come from the host and verified layer. */
use App\Models\User;
use App\Platform\AI\Profiles;
use App\Platform\AI\Projects;
use App\Platform\Modules\ModuleRights;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

[$script, $root, $operation, $fixture] = $argv;
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = DB::connection('migrator');
$edition = getenv('COUNSEL_UPGRADE_EDITION');
abort_unless(in_array($edition, ['community', 'full'], true)
    && $db->getDatabaseName() === 'aiblue_counsel_f5_'.$edition.'_upgrade'
    && app()->environment('testing'), 403);
$id = 'official.f5-existing-synthetic';
config(['ai.installation_id' => 'counsel-f5-upgrade-synthetic']);

if ($operation === 'seed') {
    abort_unless(! $db->getSchemaBuilder()->hasTable('counsel_analyses'), 409);
    $user = User::factory()->create(['name' => 'Existing F5 '.$edition]);
    $tenant = (string) Str::uuid();
    $workspace = (string) Str::uuid();
    $db->table('tenants')->insert(['id' => $tenant, 'name' => 'Existing tenant']);
    $db->table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'Existing workspace']);
    $db->table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $user->id, 'role' => 'admin']);
    $db->table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $user->id]);
    DB::setDefaultConnection('pgsql');
    $project = app(TenantContext::class)->run($user->id, $tenant, fn () => app(Profiles::class)->create($workspace, 'Existing project', 'writing'));
    $revision = (string) Str::uuid();
    $db->table('official_module_states')->insert(['id' => $id, 'version' => '1.0.0', 'active' => true, 'revision' => $revision, 'updated_at' => now()]);
    $key = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($key);
    $claim = json_encode(['schema_version' => 2, 'product' => 'official-module', 'module_id' => $id, 'installation_id' => config('ai.installation_id'),
        'versions' => ['1.0.0'], 'not_before' => time() - 10, 'expires_at' => time() + 7200, 'revoked' => false,
        'scope' => ['tenant_ids' => [$tenant], 'workspace_ids' => [$workspace], 'project_ids' => [$project]]], JSON_THROW_ON_ERROR);
    $proof = json_encode(['payload' => base64_encode($claim), 'signature' => base64_encode(sodium_crypto_sign_detached($claim, sodium_crypto_sign_secretkey($key)))], JSON_THROW_ON_ERROR);
    file_put_contents($fixture.'.right', $proof);
    chmod($fixture.'.right', 0600);
    $record = ['user' => $user->id, 'tenant' => $tenant, 'workspace' => $workspace, 'project' => $project, 'revision' => $revision,
        'public' => base64_encode($public), 'pin' => hash('sha256', $public), 'right_sha256' => hash('sha256', $proof),
        'migrations' => $db->table('migrations')->orderBy('id')->pluck('migration')->all()];
    file_put_contents($fixture, json_encode($record, JSON_THROW_ON_ERROR));
}

$record = json_decode(file_get_contents($fixture), true, 32, JSON_THROW_ON_ERROR);
if ($operation === 'collision' || $operation === 'clear-collision') {
    $schema = $db->getSchemaBuilder();
    if ($operation === 'collision') {
        $schema->create('counsel_analyses', fn ($table) => $table->integer('synthetic_collision'));
    } else {
        abort_unless($schema->getColumnListing('counsel_analyses') === ['synthetic_collision'], 409);
        $schema->drop('counsel_analyses');
    }

    exit;
}
abort_unless(in_array($operation, ['seed', 'verify'], true), 422);
$migrations = $db->table('migrations')->orderBy('id')->pluck('migration')->all();
abort_unless(array_slice($migrations, 0, count($record['migrations'])) === $record['migrations'], 409, 'predecessor_migration_history_changed');
if ($operation === 'verify') {
    abort_unless(array_slice($migrations, count($record['migrations'])) === [
        '2026_11_22_190000_create_counsel_analyses', '2026_11_22_191000_add_validated_counsel_artifacts',
        '2026_11_22_200000_index_counsel_run_wake',
    ], 409, 'counsel_migration_inventory_changed');
}
$row = $db->table('official_module_states')->where('id', $id)->sole();
abort_unless($row->active && $row->revision === $record['revision'] && $row->version === '1.0.0'
    && $db->table('users')->where('id', $record['user'])->value('name') === 'Existing F5 '.$edition
    && $db->table('workspaces')->where('id', $record['workspace'])->value('name') === 'Existing workspace'
    && hash_file('sha256', $fixture.'.right') === $record['right_sha256'], 409);
config(['official_modules.rights' => [$id => $fixture.'.right'],
    'official_modules.issuer_key' => $record['public'], 'official_modules.issuer_sha256' => $record['pin']]);
DB::setDefaultConnection('pgsql');
app(TenantContext::class)->run($record['user'], $record['tenant'], function () use ($id, $record): void {
    app(ModuleRights::class)->assertAllowed($id, '1.0.0', $record['workspace'], $record['project']);
    abort_unless(app(Projects::class)->directory($record['workspace'])[0]['id'] === $record['project'], 409);
});
echo json_encode(['edition' => $edition, 'checkpoint' => $operation, 'preserved_migrations' => count($record['migrations']),
    'counsel_migrations' => count($migrations) - count($record['migrations']), 'old_data' => 'verified', 'old_signed_right' => 'verified'], JSON_THROW_ON_ERROR).PHP_EOL;
