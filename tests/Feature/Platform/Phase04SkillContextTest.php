<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Platform\AI\AdmissionFailure;
use App\Platform\AI\ContextEngine;
use App\Platform\AI\Credentials;
use App\Platform\AI\Gateway;
use App\Platform\AI\Profiles;
use App\Platform\AI\Scope;
use App\Platform\AI\SkillContext;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class Phase04SkillContextTest extends TestCase
{
    use DatabaseMigrations;

    private User $owner;

    private User $member;

    private string $tenant;

    private string $w;

    private string $project;

    private string $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        $this->owner = User::factory()->create(['is_operator' => true, 'two_factor_confirmed_at' => now()]);
        $this->member = User::factory()->create();
        $this->tenant = (string) Str::uuid();
        $this->w = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $this->tenant, 'name' => 'Synthetic memory tenant']);
        DB::table('workspaces')->insert(['id' => $this->w, 'tenant_id' => $this->tenant, 'name' => 'Synthetic memory workspace']);
        foreach ([$this->owner, $this->member] as $u) {
            DB::table('tenant_memberships')->insert(['tenant_id' => $this->tenant, 'user_id' => $u->id, 'role' => $u->id === $this->owner->id ? 'admin' : 'member']);
            DB::table('workspace_memberships')->insert(['tenant_id' => $this->tenant, 'workspace_id' => $this->w, 'user_id' => $u->id]);
        }
        $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
        DB::setDefaultConnection('pgsql');
        $this->within(function () {
            $this->project = app(Profiles::class)->create($this->w, 'Synthetic memory project', 'writing');
            $this->conversation = app(Scope::class)->insert('ai_conversations', $this->w, ['project_id' => $this->project, 'created_by' => $this->owner->id, 'title' => 'Synthetic']);
            app(Credentials::class)->write($this->w, 'synthetic-memory-credential', [['id' => 'synthetic-memory-model', 'tools' => true, 'web_search' => false, 'context_tokens' => 16000, 'max_output_tokens' => 100]], true);
            app(Scope::class)->table('ai_credentials', $this->w)->update(['verified_at' => now()]);
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('migrator');
        parent::tearDown();
    }

    private function within(Closure $f): mixed
    {
        return app(TenantContext::class)->run(auth()->id(), $this->tenant, $f);
    }

    public function test_skill_references_remain_untrusted_and_agent_identity_is_actually_assembled(): void
    {
        $this->within(function () {
            $profiles = app(Profiles::class);
            $skill = $profiles->package($this->w, ['name' => 'SIMULATED reference boundary', 'kind' => 'skill', 'version' => '1', 'instructions' => 'SYNTHETIC_SKILL_INSTRUCTION', 'references' => ['SYNTHETIC_REFERENCE_IS_NOT_A_PERMISSION']]);
            $configuration = [...$profiles->template('writing'), 'identity' => 'SYNTHETIC_AGENT_IDENTITY', 'skills' => [$skill]];
            $profiles->publish($this->w, $this->project, $profiles->advanced($this->w, $this->project, $configuration));
            $run = app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'SYNTHETIC_CURRENT_QUESTION', 'model' => 'synthetic-memory-model'], (string) Str::uuid());
            $frozen = Scope::decode(Crypt::decryptString($run->snapshot));
            $this->assertStringContainsString('SYNTHETIC_AGENT_IDENTITY', $frozen['request']['instructions']);
            $this->assertStringContainsString('SYNTHETIC_SKILL_INSTRUCTION', $frozen['request']['instructions']);
            $this->assertStringNotContainsString('SYNTHETIC_REFERENCE_IS_NOT_A_PERMISSION', $frozen['request']['instructions']);
            $messages = $frozen['request']['messages'];
            $this->assertSame('SYNTHETIC_CURRENT_QUESTION', $messages[array_key_last($messages)]['content']);
            $this->assertSame(1, $frozen['skill_context']['reference_count']);
            $this->assertFalse($frozen['skill_context']['grants_expanded']);
            app(SkillContext::class)->assertSnapshot($frozen);
            $references = array_values(array_filter($messages, fn ($message) => str_contains($message['content'], 'SYNTHETIC_REFERENCE_IS_NOT_A_PERMISSION')));
            $this->assertCount(1, $references);
            $this->assertSame('user', $references[0]['role']);
            $this->assertNull($frozen['core']);
        });
        Http::assertNothingSent();
    }

    public function test_skill_tool_requirement_cannot_expand_the_project_grant(): void
    {
        $this->within(function () {
            $profiles = app(Profiles::class);
            $before = app(Scope::class)->get('ai_projects', $this->w, $this->project)->published_profile;
            $skill = $profiles->package($this->w, ['name' => 'SIMULATED tool requirement', 'kind' => 'skill', 'version' => '1', 'instructions' => 'Use the required authorized tool.', 'references' => [], 'requirements' => ['tools' => ['project_context']]]);
            $draft = $profiles->advanced($this->w, $this->project, [...$profiles->template('writing'), 'tools' => [], 'skills' => [$skill]]);
            try {
                $profiles->publish($this->w, $this->project, $draft);
                $this->fail('Incompatible Skill must fail before dispatch');
            } catch (AdmissionFailure $failure) {
                $this->assertSame('skill_requirements_incompatible', $failure->getMessage());
                $this->assertContains('required_tool_not_authorized_or_supported', $failure->diagnostics['reasons']);
            }
            $this->assertSame($before, app(Scope::class)->get('ai_projects', $this->w, $this->project)->published_profile);
            $this->assertSame(0, app(Scope::class)->table('ai_runs', $this->w)->count());
        });
        Http::assertNothingSent();
    }

    public function test_unavailable_skill_capabilities_are_explicit_and_do_not_expand_grants(): void
    {
        foreach ([['vision' => true], ['connectors' => ['drive']], ['web_search' => true], ['models' => ['anthropic:claude-haiku-5-5']]] as $requirements) {
            try {
                app(SkillContext::class)->resolve([['id' => (string) Str::uuid(), 'version' => '1', 'kind' => 'skill', 'digest' => str_repeat('a', 64), 'content' => ['instructions' => 'SIMULATED', 'references' => [], 'requirements' => $requirements]]], 'openai', ['id' => 'synthetic-memory-model', 'tools' => false, 'web_search' => false], [], false);
                $this->fail('Missing capabilities cannot be simulated');
            } catch (AdmissionFailure $error) {
                $this->assertSame('skill_requirements_incompatible', $error->getMessage());
                $this->assertFalse($error->diagnostics['generation_started']);
                $this->assertNotEmpty($error->diagnostics['reasons']);
            }
        }
        Http::assertNothingSent();
    }

    public function test_context_engine_detects_reordering_or_privileged_fact_promotion(): void
    {
        $engine = app(ContextEngine::class);
        $built = $engine->messages([['role' => 'assistant', 'content' => 'SIMULATED hypothesis']], ['project_facts' => 'SIMULATED facts'], 'SIMULATED current request');
        $snapshot = ['context_engine' => $built['manifest'], 'request' => ['messages' => $built['messages']]];
        $engine->assertSnapshot($snapshot);
        $this->assertFalse($built['manifest']['hidden_reasoning_transferred']);
        $this->assertFalse($built['manifest']['essential_context_truncated']);
        $snapshot['request']['messages'][1]['role'] = 'system';
        try {
            $engine->assertSnapshot($snapshot);
            $this->fail('Trust lane changes must fail');
        } catch (HttpException $e) {
            $this->assertSame('context_engine_integrity_failed', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_context_pressure_fails_explicitly_without_removing_essential_instructions(): void
    {
        $this->within(function () {
            $s = app(Scope::class);
            $p = $s->get('ai_projects', $this->w, $this->project);
            $models = Scope::decode($s->table('ai_credentials', $this->w)->value('models'));
            $models[0]['context_tokens'] = 1024;
            $s->table('ai_credentials', $this->w)->update(['models' => Scope::json($models)]);
            try {
                app(Gateway::class)->submit($this->w, $this->project, ['conversation_id' => $this->conversation, 'input' => 'Preserve all essential context.', 'model' => 'synthetic-memory-model'], (string) Str::uuid());
                $this->fail('Do not silently trim essential instructions');
            } catch (AdmissionFailure $e) {
                $this->assertSame('context_limit_review_configuration', $e->getMessage());
                $this->assertFalse($e->diagnostics['model_tokenizer_measurement']);
                $this->assertNull($e->diagnostics['measured_tokens']);
                $this->assertGreaterThan(1024, $e->diagnostics['estimated_admission_units']);
                $this->assertFalse($e->diagnostics['fits']);
            }
            $this->assertSame($p->published_profile, $s->get('ai_projects', $this->w, $this->project)->published_profile);
            $this->assertSame(0, $s->table('ai_runs', $this->w)->count());
            $this->assertSame(0, $s->table('ai_holds', $this->w)->count());
        });
        Http::assertNothingSent();
    }
}
