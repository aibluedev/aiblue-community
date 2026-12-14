<?php

namespace Tests\Feature\Platform;

use App\Contracts\ChatCrmRecords;
use App\Models\User;
use App\Platform\AI\ChatCrm;
use App\Platform\AI\Credentials;
use App\Platform\AI\Gateway;
use App\Platform\AI\Profiles;
use App\Platform\AI\Projects;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\Documents\Library;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ChatCrmTest extends TestCase
{
    use DatabaseMigrations;

    public function test_explicit_native_document_context_is_untrusted_and_revocation_stops_a_queued_run(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        $actor = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->actingAs($actor)->withSession(['auth.password_confirmed_at' => time()]);
        $tenant = (string) Str::uuid();
        $workspace = (string) Str::uuid();
        $record = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $tenant, 'name' => 'Synthetic CRM']);
        DB::table('workspaces')->insert(['id' => $workspace, 'tenant_id' => $tenant, 'name' => 'Synthetic workspace']);
        DB::table('tenant_memberships')->insert(['tenant_id' => $tenant, 'user_id' => $actor->id, 'role' => 'admin']);
        DB::table('workspace_memberships')->insert(['tenant_id' => $tenant, 'workspace_id' => $workspace, 'user_id' => $actor->id]);
        DB::setDefaultConnection('pgsql');
        try {
            $context = app(TenantContext::class);
            [$project, $runId] = $context->run($actor->id, $tenant, function () use ($tenant, $workspace, $record) {
                $project = app(Profiles::class)->create($workspace, 'Synthetic project', 'writing');
                $conversation = app(Projects::class)->conversation($workspace, $project, 'Synthetic conversation');
                $library = app(Library::class);
                $link = $library->create($workspace, $project, ['title' => 'Synthetic report', 'content' => 'SYNTHETIC_ONLY_SELECTED_EXCERPT'], (string) Str::uuid());
                $other = $library->create($workspace, $project, ['title' => 'Unselected', 'content' => 'SYNTHETIC_MUST_NOT_APPEAR'], (string) Str::uuid());
                $crm = new class("/tenants/$tenant/workspaces/$workspace/projects/$project/crm/en", $record, [$link['id'], $other['id']]) implements ChatCrmRecords
                {
                    public bool $active = true;

                    public function __construct(private string $url, private string $id, private array $documents) {}

                    public function landing(string $workspace, string $project, string $locale): ?string
                    {
                        return $this->active ? $this->url : null;
                    }

                    public function search(string $workspace, string $project, string $query, string $locale): array
                    {
                        $record = $this->resolve($workspace, $project, $this->id, $locale);

                        return $record === null ? [] : [$record];
                    }

                    public function resolve(string $workspace, string $project, string $id, string $locale): ?array
                    {
                        return $id === $this->id ? ['id' => $id, 'label' => 'Synthetic record', 'kind' => 'demand', 'revision' => 1, 'return_url' => $this->url.'/'.$id] : null;
                    }

                    public function linkedDocuments(string $workspace, string $project, string $id): array
                    {
                        return $this->documents;
                    }
                };
                $this->assertNull(app(ChatCrm::class)->landing($workspace, $project));
                app()->instance(ChatCrmRecords::class, $crm);
                $this->assertCount(2, app(ChatCrm::class)->choices($workspace, $project, $record));
                $this->assertSame(0, app(Scope::class)->table('ai_messages', $workspace)->count());
                app(Credentials::class)->write($workspace, 'synthetic-crm-credential', [['id' => 'synthetic-crm-model', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 100]], true);
                app(Scope::class)->table('ai_credentials', $workspace)->update(['verified_at' => now()]);
                $run = app(Gateway::class)->submit($workspace, $project, [
                    'conversation_id' => $conversation, 'input' => 'Summarize the selected source', 'model' => 'synthetic-crm-model',
                    'crm_record' => ['id' => $record, 'revision' => 1], 'crm_documents' => [['id' => $link['id'], 'revision' => $link['revision']['id']]],
                ], (string) Str::uuid());
                $snapshot = Scope::decode(Crypt::decryptString($run->snapshot));
                $this->assertSame([$link['revision']['id']], array_column($snapshot['evidence'], 'source_version'));
                $this->assertSame('crm_linked_document', $snapshot['evidence'][0]['purpose']);
                $this->assertStringNotContainsString('SYNTHETIC_ONLY_SELECTED_EXCERPT', $snapshot['request']['instructions']);
                $serialized = Scope::json($snapshot['request']['messages']);
                $this->assertStringContainsString('SYNTHETIC_ONLY_SELECTED_EXCERPT', $serialized);
                $this->assertStringContainsString('Synthetic record', $serialized);
                $this->assertStringNotContainsString('SYNTHETIC_MUST_NOT_APPEAR', $serialized);
                $crm->active = false;

                return [$project, $run->id];
            });
            app(Runtime::class)->execute($actor->id, $tenant, $workspace, $runId);
            $context->run($actor->id, $tenant, function () use ($workspace, $project, $runId) {
                $scope = app(Scope::class);
                $run = $scope->get('ai_runs', $workspace, $runId);
                $this->assertSame($project, $run->project_id);
                $this->assertSame('failed', $run->state);
                $this->assertFalse($scope->table('ai_events', $workspace)->where('run_id', $runId)->where('type', 'citation.added')->exists());
            });
            Http::assertNothingSent();
        } finally {
            DB::setDefaultConnection('migrator');
        }
    }
}
