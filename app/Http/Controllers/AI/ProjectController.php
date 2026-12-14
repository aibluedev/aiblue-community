<?php

namespace App\Http\Controllers\AI;

use App\Contracts\ChatSkills;
use App\Contracts\NativeChatWorkspace;
use App\Contracts\RegulatoryContext;
use App\Http\Controllers\Controller;
use App\Platform\AI\AssistantConfiguration;
use App\Platform\AI\ChatCrm;
use App\Platform\AI\Conversations;
use App\Platform\AI\CoreAutoAccess;
use App\Platform\AI\CoreRuntime;
use App\Platform\AI\Credentials;
use App\Platform\AI\DocumentBridge;
use App\Platform\AI\InstructionDrafts;
use App\Platform\AI\Knowledge;
use App\Platform\AI\Profiles;
use App\Platform\AI\ProjectAccess;
use App\Platform\AI\ProjectContext;
use App\Platform\AI\Projects;
use App\Platform\AI\ProviderCatalog;
use App\Platform\AI\Reasoning;
use App\Platform\AI\Scope;
use App\Platform\AI\SourceCapacity;
use App\Platform\Credits\ConsumptionWarnings;
use App\Platform\Documents\Library;
use App\Platform\Identity\PublicChatOnboarding;
use App\Platform\Modules\ProjectTaskPanel;
use App\Platform\Processing\Voice;
use App\Platform\Tenancy\TenantContext;
use App\Policies\WorkspacePolicy;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ProjectController extends Controller
{
    public function index(Request $request, string $tenant, string $workspace, Projects $projects): Response
    {
        $data = $request->validate(['view' => ['sometimes', 'in:archived'], 'q' => ['nullable', 'string', 'max:120'], 'page' => ['sometimes', 'integer', 'min:1', 'max:10000']]);
        $forConnectors = $request->query('entry') === 'connectors';
        $archived = ! $forConnectors && isset($data['view']);
        $search = trim($data['q'] ?? '');

        return Inertia::render('ai/projects', [
            'workspace' => ['id' => $workspace, 'tenant_id' => $tenant],
            ...$projects->listing($workspace, $archived, $search, (int) ($data['page'] ?? 1)),
            'archived' => $archived,
            'search' => $search,
            'canManage' => app(WorkspacePolicy::class)->manageMembers(app(TenantContext::class)->userId(), $tenant, $workspace),
        ]);
    }

    public function create(Request $request, string $tenant, string $workspace, Profiles $p): JsonResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:100'], 'template' => ['required', 'in:writing,research']]);

        return response()->json(['id' => $p->create($workspace, $d['name'], $d['template'])], 201);
    }

    public function archive(Request $request, string $tenant, string $workspace, string $project, Projects $projects): JsonResponse
    {
        $data = $request->validate(['archived' => ['required', 'boolean']]);
        $projects->archive($workspace, $project, (bool) $data['archived']);

        return response()->json(['archived' => (bool) $data['archived']]);
    }

    public function show(Request $request, string $tenant, string $workspace, string $project, Scope $s, Profiles $profiles, Credentials $c): Response
    {
        $draft = $request->validate(['draft' => ['sometimes', 'uuid']])['draft'] ?? null;
        $p = $s->get('ai_projects', $workspace, $project);
        $profile = $s->get('ai_profiles', $workspace, $p->published_profile);
        $config = $profiles->configuration($profile);
        $models = [];
        $default = null;
        foreach (ProviderCatalog::PROVIDERS as $provider) {
            $meta = $c->metadata($workspace, $provider);
            if (! $meta['verified_at'] || ! $meta['spending_enabled']) {
                continue;
            }
            foreach ($meta['models'] as $model) {
                if ($request->user()->public_chat_workspace_id === $workspace
                    && (($config['tools'] && ! $model['tools']) || ! app(PublicChatOnboarding::class)->modelIsMetered($workspace, $provider, $model['id']))) {
                    continue;
                }
                if (! $config['models'] || in_array($provider.':'.$model['id'], $config['models'], true) || ($provider === 'openai' && in_array($model['id'], $config['models'], true))) {
                    $models[] = [...$model, 'response_policy_tokens' => $config['response_tokens'][$provider.':'.$model['id']] ?? $model['max_output_tokens'], 'provider' => $provider, 'selection' => $provider.':'.$model['id'], 'reasoning' => Reasoning::capability($provider, $model['id']), 'search' => ['available' => (bool) ($config['web_search'] && $model['web_search']), 'reason' => ! $model['web_search'] ? 'model_search_unavailable' : (! $config['web_search'] ? 'project_search_disabled' : null)]];
                    if ($default === null && $model['id'] === $meta['default_model']) {
                        $default = $provider.':'.$model['id'];
                    }
                }
            }
        }
        $conversation = $request->route('conversation');
        if ($conversation) {
            app(Knowledge::class)->conversation($workspace, $project, $conversation);
            $lastMessage = $s->table('ai_messages', $workspace)->where('conversation_id', $conversation)->where('role', 'user')->orderByDesc('ordinal')->first(['run_id']);
            $last = $lastMessage?->run_id ? $s->table('ai_runs', $workspace)->where('id', $lastMessage->run_id)->first(['provider', 'snapshot']) : null;
            if ($last) {
                $saved = Scope::decode(Crypt::decryptString($last->snapshot));
                $selection = $last->provider.':'.$saved['model']['id'];
                if (in_array($selection, array_column($models, 'selection'), true)) {
                    $default = $selection;
                }
            }
        }

        $governanceLink = app()->bound(RegulatoryContext::class)
            ? app(RegulatoryContext::class)->managementLink($workspace, $project) : null;

        $taskPanels = [];
        if ($p->archived_at === null) {
            $prefix = "/tenants/{$tenant}/workspaces/{$workspace}/projects/{$project}/";
            foreach (app()->tagged(ProjectTaskPanel::class) as $extension) {
                if (! $extension instanceof ProjectTaskPanel) {
                    continue;
                }
                $panel = $extension->forChat($workspace, $project);
                if ($panel !== null && str_starts_with($panel['url'], $prefix) && preg_match('~\A[a-zA-Z0-9/_-]+\z~', substr($panel['url'], strlen($prefix))) === 1) {
                    $taskPanels[] = $panel;
                }
            }
        }

        $chatSkills = null;
        if (app()->bound(ChatSkills::class)) {
            $skills = app(ChatSkills::class);
            $chatSkills = $skills->choices($workspace, $project);
            if ($chatSkills === []) {
                try {
                    $skills->authorizeAuthoring($workspace, $project);
                } catch (HttpExceptionInterface) {
                    $chatSkills = null;
                }
            }
        }
        $candidate = $request->query('skill_version');
        $selectedSkill = app()->bound(ChatSkills::class) && is_string($candidate) && Str::isUuid($candidate) ? $candidate : null;

        $chatCrm = null;
        $crm = app(ChatCrm::class);
        $crmLocale = $request->query('crm_locale');
        $crmLocale = in_array($crmLocale, ['en', 'pt-br'], true) ? $crmLocale : null;
        if ($p->archived_at === null && ($openUrl = $crm->landing($workspace, $project, $crmLocale)) !== null) {
            $chatCrm = ['openUrl' => $openUrl, 'locale' => $crmLocale, 'preselected' => null, 'unavailable' => false];
            $ref = $request->query('crm_record');
            if (is_string($ref) && Str::isUuid($ref)) {
                try {
                    $chatCrm['preselected'] = $crm->record($workspace, $project, $ref, $crmLocale);
                } catch (RecordNotFoundException) {
                    $chatCrm['unavailable'] = true;
                } catch (HttpExceptionInterface $e) {
                    if (! in_array($e->getStatusCode(), [403, 404], true)) {
                        throw $e;
                    }
                    $chatCrm['unavailable'] = true;
                }
            }
        }

        $nativeWork = is_string($conversation)
            && app(DocumentBridge::class)->managedOrigin($workspace, $project, $conversation)
            ? app(NativeChatWorkspace::class)->panel($workspace, $project, $conversation)
            : null;

        return Inertia::render('ai/project', [
            ...($nativeWork === null ? [] : ['nativeWork' => $nativeWork]),
            ...($chatCrm === null ? [] : ['chatCrm' => $chatCrm]),
            ...($chatSkills === null ? [] : ['chatSkills' => $chatSkills]),
            ...($selectedSkill === null ? [] : ['selectedSkill' => $selectedSkill]),
            ...($taskPanels === [] ? [] : ['taskPanels' => $taskPanels]),
            ...($governanceLink === null ? [] : ['regulatoryGovernance' => $governanceLink]),
            'workspace' => ['id' => $workspace, 'tenant_id' => $tenant],
            'project' => ['id' => $p->id, 'name' => $p->name, 'brand' => Scope::decode($p->brand), 'profile_id' => $profile->id, 'profile_version' => $profile->version, 'archived_at' => $p->archived_at, 'budget_limit' => $p->budget_limit, 'budget_used' => $p->budget_used, 'budget_reserved' => $p->budget_reserved],
            'coreAuto' => [
                ...app(CoreAutoAccess::class)->status($workspace, $project),
                'interactivePreview' => Route::has('private.core-auto.start')
                    && isset(config('ai.core_auto_preview_projects', [])[$project]),
            ],
            'coreApplication' => app(CoreRuntime::class)->applicationStatus($workspace, $project),
            'coreStatus' => app(CoreRuntime::class)->status($workspace, $project)['state'],
            'voice' => app(Voice::class)->metadata($workspace),
            'sourceLimits' => SourceCapacity::limits(),
            'consumption' => app(ConsumptionWarnings::class)->workspace($workspace, app(TenantContext::class)->userId()),
            'projectContextStatus' => app(ProjectContext::class)->status($workspace, $project),
            'settings' => array_intersect_key($config, array_flip(['knowledge', 'web_search'])),
            'versions' => $s->table('ai_profiles', $workspace)->where('project_id', $project)->orderByDesc('version')->get(['id', 'version', 'digest']),
            'conversationId' => $conversation,
            'activeConversation' => is_string($conversation) ? app(Conversations::class)->current($workspace, $project, $conversation) : null,
            'draftId' => $conversation ? null : $draft,
            'conversations' => app(Conversations::class)->listing($workspace, $project),
            'documentFolders' => app(Library::class)->locations($workspace, $project),
            'defaultModel' => $default,
            'reasoningPreferences' => app(Reasoning::class)->preferences($workspace, $project),
            'models' => $models,
            'providerReady' => count($models) > 0, 'canManage' => app(ProjectAccess::class)->canManage($workspace, $project), 'canAdminister' => (bool) auth()->user()?->is_operator && app(TenantContext::class)->canManage(), 'isOperator' => (bool) auth()->user()?->is_operator && app(TenantContext::class)->canManage(),
        ]);
    }

    public function assistant(Request $r, string $tenant, string $workspace, string $project): JsonResponse
    {
        app(ProjectAccess::class)->authorizeManage($workspace, $project);
        if ($r->isMethod('GET')) {
            return response()->json(app(InstructionDrafts::class)->open($workspace, $project, 'assistant'))->header('Cache-Control', 'no-store');
        }
        $d = $r->validate(['action' => ['sometimes', 'in:activate,reload_active'], 'expected_version' => ['required', 'integer', 'min:1'], 'provider' => ['sometimes', 'in:openai,anthropic,gemini,xai'], 'model' => ['required_with:provider', 'string', 'max:100']]);
        abort_unless(array_diff(array_keys($r->all()), array_keys($d)) === [], 422, 'unknown_assistant_setting');

        if (($d['action'] ?? '') === 'reload_active') {
            return response()->json(app(InstructionDrafts::class)->reloadActive($workspace, $project, $d['expected_version']));
        }

        return response()->json(app(AssistantConfiguration::class)->activate($workspace, $project, $d['expected_version'], isset($d['provider']) ? ['provider' => $d['provider'], 'model' => $d['model']] : null));
    }

    public function manager(Request $r, string $tenant, string $workspace, string $project): JsonResponse
    {
        $d = $r->validate(['user_id' => ['required', 'integer'], 'enabled' => ['required', 'boolean']]);
        app(ProjectAccess::class)->grantManager($workspace, $project, $d['user_id'], $d['enabled']);

        return response()->json(['saved' => true]);
    }

    public function reasoning(Request $r, string $tenant, string $workspace, string $project): JsonResponse
    {
        $d = $r->validate(['provider' => ['required', 'in:openai,anthropic,gemini,xai'], 'model' => ['required', 'string', 'max:100'], 'selection' => ['required', 'string', 'max:60']]);
        abort_unless(array_diff(array_keys($r->all()), array_keys($d)) === [], 422, 'unknown_reasoning_field');
        app(Reasoning::class)->save($workspace, $project, $d['provider'], $d['model'], $d['selection']);

        return response()->json(['saved' => true]);
    }

    public function instructionDraft(Request $r, string $tenant, string $workspace, string $project, string $kind): JsonResponse
    {
        $drafts = app(InstructionDrafts::class);
        if ($r->isMethod('GET')) {
            $d = $r->validate(['profile_id' => ['sometimes', 'uuid']]);

            return response()->json(isset($d['profile_id']) ? ['configuration' => $drafts->version($workspace, $project, $kind, $d['profile_id'])] : $drafts->open($workspace, $project, $kind))->header('Cache-Control', 'no-store');
        }
        $d = $r->validate(['configuration' => ['required', 'array'], 'expected_version' => ['required', 'integer', 'min:1']]);
        abort_unless(array_diff(array_keys($r->all()), array_keys($d)) === [], 422, 'unknown_instruction_draft_field');
        $key = $r->header('Idempotency-Key');
        abort_unless(is_string($key), 422, 'idempotency_key_required');

        return response()->json($drafts->save($workspace, $project, $kind, $d['expected_version'], $d['configuration'], $key))->header('Cache-Control', 'no-store');
    }

    public function guided(Request $r, string $tenant, string $workspace, string $project, Profiles $p): JsonResponse
    {
        $d = $r->validate(['goal' => ['present', 'nullable', 'string', 'max:500000'], 'tone' => ['required', 'in:clear,concise,detailed'], 'language' => ['required', 'in:user,pt_BR,en'], 'knowledge' => ['required', 'boolean'], 'web_search' => ['required', 'boolean']]);
        abort_unless(array_diff(array_keys($r->all()), array_keys($d)) === [], 422, 'unknown_guided_setting');

        return response()->json(['profile_id' => $p->guided($workspace, $project, $d)], 201);
    }

    public function publish(Request $r, string $tenant, string $workspace, string $project, Profiles $p): JsonResponse
    {
        $d = $r->validate(['profile_id' => ['required', 'uuid'], 'provider' => ['required_with:model', 'in:openai,anthropic,gemini,xai'], 'model' => ['required_with:provider', 'string', 'max:100']]);
        $p->publish($workspace, $project, $d['profile_id'], isset($d['model']) ? ['provider' => $d['provider'], 'model' => $d['model']] : null);

        return response()->json(['published' => true]);
    }

    public function brand(Request $r, string $tenant, string $workspace, string $project, Scope $s): JsonResponse
    {
        $d = $r->validate(['title' => ['required', 'string', 'max:100'], 'theme' => ['required', 'in:neutral,blue'], 'mark' => ['required', 'in:chat,book'], 'budget_limit' => ['required', 'integer', 'min:0', 'max:100000000']]);
        app(Projects::class)->brand($workspace, $project, $d);

        return response()->json(['saved' => true]);
    }

    public function conversation(Request $r, string $tenant, string $workspace, string $project, Scope $s): JsonResponse
    {
        $d = $r->validate(['title' => ['required', 'string', 'max:100']]);

        return response()->json(['id' => app(Projects::class)->conversation($workspace, $project, $d['title'])], 201);
    }

    public function upload(Request $r, string $tenant, string $workspace, string $project, Knowledge $k): JsonResponse
    {
        if ($r->file('file') && ! $r->file('file')->isValid()) {
            throw ValidationException::withMessages(['file' => 'source_upload_transport_failed:'.$r->file('file')->getError()]);
        }
        $d = $r->validate(['file' => ['required', 'file', 'max:'.(int) ceil(max(SourceCapacity::value('pdf_bytes'), SourceCapacity::value('text_bytes'), SourceCapacity::value('word_bytes')) / 1024)], 'kind' => ['sometimes', 'in:knowledge'], 'conversation_id' => ['nullable', 'uuid']]);

        return response()->json(['id' => $k->upload($workspace, $project, $r->file('file'), 'knowledge', null)], 202);
    }

    public function retrySource(string $tenant, string $workspace, string $project, string $source, Knowledge $k): JsonResponse
    {
        return response()->json(['id' => $k->retry($workspace, $project, $source)], 202);
    }

    public function citation(Request $request, string $tenant, string $workspace, string $chunk, Scope $s): JsonResponse
    {
        $c = $s->get('ai_chunks', $workspace, $chunk);
        $d = $request->validate(['conversation_id' => ['nullable', 'uuid']]);
        $source = app(Knowledge::class)->source($workspace, $c->project_id, $c->source_id, $d['conversation_id'] ?? null);

        return response()->json(['source_version' => $source->id, 'name' => $source->name, 'source_sha256' => $source->checksum, 'page' => $c->page, 'position' => $c->position, 'text' => $c->content, 'coverage' => Scope::decode($source->coverage)])->header('Cache-Control', 'no-store');
    }
}
