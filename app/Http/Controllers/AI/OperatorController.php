<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Platform\AI\Blueprints;
use App\Platform\AI\ConversationShares;
use App\Platform\AI\CoreExecutionDiagnostic;
use App\Platform\AI\CoreRuntime;
use App\Platform\AI\Credentials;
use App\Platform\AI\DocumentBridge;
use App\Platform\AI\Gateway;
use App\Platform\AI\OwnerEvaluationAuthorization;
use App\Platform\AI\Profiles;
use App\Platform\AI\ProviderCatalog;
use App\Platform\AI\Runtime;
use App\Platform\AI\Scope;
use App\Platform\Processing\Recordings;
use App\Platform\Processing\Voice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class OperatorController extends Controller
{
    public function blueprint(Request $r, string $tenant, string $workspace): JsonResponse
    {
        return response()->json(['id' => app(Blueprints::class)->import($workspace, $r->all())], 201);
    }

    public function show(string $tenant, string $workspace, string $project, Scope $s, Profiles $p, Credentials $c): Response
    {
        $row = $s->get('ai_projects', $workspace, $project);
        $evaluation = app(OwnerEvaluationAuthorization::class)->offer($workspace);

        return Inertia::render('ai/advanced', ['workspace' => ['id' => $workspace, 'tenant_id' => $tenant], 'project' => ['id' => $project, 'name' => $row->name, 'brand' => Scope::decode($row->brand), 'budget_limit' => $row->budget_limit], 'members' => DB::table('workspace_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where('m.tenant_id', $tenant)->where('m.workspace_id', $workspace)->get(['u.id', 'u.name']), 'managers' => $s->table('ai_project_managers', $workspace)->where('project_id', $project)->whereNull('revoked_at')->pluck('user_id'), 'configuration' => $p->configuration($s->get('ai_profiles', $workspace, $row->published_profile)), 'credential' => $c->metadata($workspace), 'contextModels' => array_merge(...array_map(fn ($provider) => array_map(fn ($model) => [...$model, 'provider' => $provider], $c->metadata($workspace, $provider)['models']), ProviderCatalog::PROVIDERS)), 'contextConversations' => app(DocumentBridge::class)->conversations($workspace, $project), 'coreApplication' => app(CoreRuntime::class)->applicationStatus($workspace, $project), 'core' => app(CoreRuntime::class)->metadata($workspace, $project), 'privatePilotPackageId' => count($evaluation['packages'] ?? []) === 1 ? $evaluation['packages'][0]['id'] : null, 'evaluationPackages' => $evaluation['packages'] ?? [], 'production' => app()->isProduction(), 'ownerEvaluationAvailable' => $evaluation['available'], 'packages' => $s->table('ai_packages', $workspace)->get(['id', 'name', 'kind', 'version', 'digest']), 'diagnosticRuns' => $s->table('ai_runs', $workspace)->where('project_id', $project)->where('principal_id', auth()->id())->orderByDesc('created_at')->limit(100)->get(['id', 'provider', 'state', 'created_at']), 'unresolved' => $s->table('ai_runs', $workspace)->where('project_id', $project)->where('state', 'reconciling')->get(['id', 'error_code'])]);
    }

    public function integrations(string $tenant, string $workspace, Credentials $c): Response
    {
        return Inertia::render('ai/integrations', ['allowUnlisted' => app(ConversationShares::class)->allowed($workspace), 'workspace' => ['id' => $workspace, 'tenant_id' => $tenant], 'recording' => app(Recordings::class)->metadata($workspace), 'voice' => app(Voice::class)->metadata($workspace), 'credentials' => array_map(fn ($provider) => $c->metadata($workspace, $provider), ProviderCatalog::PROVIDERS)]);
    }

    public function contextBudget(Request $r, string $tenant, string $workspace, string $project): JsonResponse
    {
        $data = $r->validate(['provider' => ['required', 'in:openai,anthropic,gemini,xai'], 'model' => ['required', 'string', 'max:100'], 'conversation_id' => ['nullable', 'uuid'], 'test_profile_id' => ['nullable', 'uuid'], 'input' => ['sometimes', 'nullable', 'string', 'max:6000'], 'web_search' => ['sometimes', 'boolean']]);

        return response()->json(app(Gateway::class)->diagnostics($workspace, $project, $data, chatPresentation: true))->header('Cache-Control', 'no-store');
    }

    public function core(Request $r, string $tenant, string $workspace, string $project, CoreRuntime $core): JsonResponse
    {
        $d = $r->validate(['action' => ['required', 'in:evaluation,licensed,private_pilot,revoke,community'], 'package_id' => ['required_if:action,evaluation,licensed,private_pilot', 'string', 'max:100'], 'acknowledged' => ['required_if:action,evaluation,licensed,private_pilot', 'boolean']]);
        if ($d['action'] === 'licensed') {
            return response()->json($core->activateLicensed($workspace, $project, $d['package_id'], $d['acknowledged']));
        }
        if ($d['action'] === 'private_pilot') {
            return response()->json($core->activatePilot($workspace, $project, $d['package_id'], $d['acknowledged']));
        }
        if ($d['action'] === 'evaluation') {
            return response()->json($core->activateEvaluation($workspace, $project, $d['package_id'], $d['acknowledged']));
        }
        if ($d['action'] === 'revoke') {
            $core->revoke($workspace, $project);
        } else {
            $core->community($workspace, $project);
        }

        return response()->json(['core' => $core->metadata($workspace, $project)]);
    }

    public function draft(Request $r, string $tenant, string $workspace, string $project, Profiles $p): JsonResponse
    {
        $d = $r->validate(['configuration' => ['required', 'array']]);

        return response()->json(['profile_id' => $p->advanced($workspace, $project, $d['configuration'])], 201);
    }

    public function package(Request $r, string $tenant, string $workspace, Profiles $p): JsonResponse
    {
        return response()->json(['id' => $p->package($workspace, $r->all())], 201);
    }

    public function credential(Request $r, string $tenant, string $workspace, string $provider, Credentials $c): JsonResponse
    {
        $d = $r->validate(['key' => ['required', 'string'], 'models' => ['present', 'array'], 'spending_enabled' => ['required', 'boolean'], 'default_model' => ['sometimes', 'nullable', 'string', 'max:100'], 'token_limit' => ['sometimes', 'integer', 'min:0', 'max:100000000']]);
        $c->write($workspace, $d['key'], $d['models'], $d['spending_enabled'], $d['default_model'] ?? null, $provider, $d['token_limit'] ?? null);

        return response()->json($c->metadata($workspace, $provider));
    }

    public function models(Request $r, string $tenant, string $workspace, string $provider, Credentials $c): JsonResponse
    {
        $d = $r->validate(['models' => ['required', 'array'], 'expected_configuration_version' => ['sometimes', 'string', 'size:64'], 'spending_enabled' => ['required', 'boolean'], 'default_model' => ['sometimes', 'nullable', 'string', 'max:100'], 'token_limit' => ['sometimes', 'integer', 'min:0', 'max:100000000']]);
        $c->configureModels($workspace, $d['models'], $d['spending_enabled'], $d['default_model'] ?? null, $provider, $d['token_limit'] ?? null, $d['expected_configuration_version'] ?? null);

        return response()->json($c->metadata($workspace, $provider));
    }

    public function modelReview(Request $r, string $tenant, string $workspace, string $provider, Credentials $c): JsonResponse
    {
        $data = $r->validate(['model' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,99}\z/']]);

        return response()->json($c->reviewOptions($workspace, $provider, $data['model']))->header('Cache-Control', 'private, no-store');
    }

    public function approveModel(Request $r, string $tenant, string $workspace, string $provider, Credentials $c): JsonResponse
    {
        $version = $r->validate(['expected_configuration_version' => ['required', 'string', 'size:64']]);
        $data = $r->except('expected_configuration_version');

        return response()->json($c->approveModel($workspace, $provider, $data, $version['expected_configuration_version']))->header('Cache-Control', 'private, no-store');
    }

    public function discoverySync(Request $r, string $tenant, string $workspace, string $provider, Credentials $c): JsonResponse
    {
        $data = $r->validate(['enabled' => ['required', 'boolean'], 'interval_seconds' => ['required', 'integer', 'in:3600,21600,86400'],
            'expected_configuration_version' => ['required', 'string', 'size:64'], 'expected_sync_revision' => ['present', 'nullable', 'uuid']]);

        return response()->json($c->configureDiscoverySync($workspace, $provider, $data['enabled'], $data['interval_seconds'],
            $data['expected_configuration_version'], $data['expected_sync_revision']))->header('Cache-Control', 'private, no-store');
    }

    public function verify(string $tenant, string $workspace, string $provider, Credentials $c): JsonResponse
    {
        return response()->json($c->inspect($workspace, $provider));
    }

    public function snapshot(string $tenant, string $workspace, string $run, Scope $s): JsonResponse
    {
        return response()->json(app(CoreExecutionDiagnostic::class)->show($workspace, $run))->header('Cache-Control', 'no-store');
    }

    public function reconcile(Request $r, string $tenant, string $workspace, string $run, Runtime $runtime): JsonResponse
    {
        $d = $r->validate(['attempt_id' => ['required', 'uuid'], 'input_tokens' => ['required', 'integer', 'min:0'], 'output_tokens' => ['required', 'integer', 'min:0'], 'reason' => ['required', 'string', 'min:8', 'max:200']]);
        $runtime->reconcile($workspace, $run, $d['attempt_id'], ['input_tokens' => $d['input_tokens'], 'output_tokens' => $d['output_tokens']], $d['reason']);

        return response()->json(['resolved' => true]);
    }
}
