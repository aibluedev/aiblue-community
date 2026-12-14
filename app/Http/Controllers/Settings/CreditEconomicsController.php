<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Platform\AI\Operator;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditEngine;
use App\Platform\Credits\CreditReports;
use App\Platform\Credits\CreditSettings;
use App\Platform\Credits\Decimal;
use App\Platform\Credits\FreePlanEstimate;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\PublicChatOnboarding;
use App\Platform\Identity\UserDirectory;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class CreditEconomicsController extends Controller
{
    private const CONFIGURATION = '/operator/credit-economics';

    private const PRICING_SOURCES = [
        'openai' => 'https://developers.openai.com/api/docs/pricing',
        'anthropic' => 'https://platform.claude.com/docs/en/about-claude/pricing',
        'gemini' => 'https://ai.google.dev/gemini-api/docs/pricing',
        'xai' => 'https://docs.x.ai/developers/models',
    ];

    private const UUID = '[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';

    private const PROJECT = '~\A'.self::UUID.'/'.self::UUID.'/'.self::UUID.'\z~';

    public function personal(Request $r): Response
    {
        return Inertia::render('settings/usage', ['usage' => app(CreditReports::class)->personal($r->user()->id)]);
    }

    public function configuration(): Response
    {
        $users = app(UserDirectory::class);

        return Inertia::render('management/economics', [
            ...app(CreditSettings::class)->catalog(),
            'workspaces' => $users->workspaces(),
            'publicChat' => app(PublicChatOnboarding::class)->operatorOptions($users),
            'pricingSources' => self::PRICING_SOURCES,
        ]);
    }

    public function estimate(Request $request, FreePlanEstimate $estimate): JsonResponse
    {
        AuthenticationSettings::authorize();
        $d = $request->validate([
            'project' => ['required', 'regex:'.self::PROJECT],
            'credits' => ['required', 'integer', 'between:0,1000000000'],
            'input_tokens' => ['required', 'integer', 'between:1,1000000'],
            'output_tokens' => ['required', 'integer', 'between:1,1000000'],
            'cached_tokens' => ['required', 'integer', 'min:0', 'lte:input_tokens'],
            'web_calls' => ['required', 'integer', 'between:0,1'],
            'messages_per_conversation' => ['required', 'integer', 'between:1,100'],
            'conversations' => ['required', 'integer', 'between:1,100'],
            'monthly_signups' => ['required', 'integer', 'between:1,100000'],
            'max_subsidy' => ['nullable', 'regex:/\A\d{1,9}(?:\.\d{1,9})?\z/'],
            'draft' => ['nullable', 'array:policy_id,provider,api,model,prices,currency,input_ceiling,service_tier,effective_from,effective_until'],
            'draft.policy_id' => ['required_with:draft', 'uuid'],
        ]);
        $input = [
            'credits' => (int) $d['credits'],
            'input_tokens' => (int) $d['input_tokens'],
            'output_tokens' => (int) $d['output_tokens'],
            'cached_tokens' => (int) $d['cached_tokens'],
            'web_calls' => (int) $d['web_calls'],
            'messages_per_conversation' => (int) $d['messages_per_conversation'],
            'conversations' => (int) $d['conversations'],
            'monthly_signups' => (int) $d['monthly_signups'],
            'max_subsidy' => $d['max_subsidy'] ?? null,
        ];
        $result = $this->starterProject($d['project'], function ($workspace, $models) use ($estimate, $input, $d) {
            $draft = null;
            if (isset($d['draft'])) {
                $published = app(CreditSettings::class)->policy($d['draft']['policy_id']);
                $rate = $this->validateDraft($d['draft'], $models);
                abort_unless($published['currency'] === $rate['currency'] && now()->greaterThanOrEqualTo($published['effective_from'])
                    && now()->lessThan($published['effective_until']), 422, 'credit_policy_not_effective');
                $prices = array_map(fn ($value) => $value !== null ? Decimal::nanos($value) : null, $rate['prices']);
                $draft = ['rate' => [...$rate, 'prices' => $prices, 'synthetic' => false,
                    'response_models' => [$rate['model']], 'id' => null, 'version' => null, 'created_at' => null],
                    'policy' => $published, 'provider' => $rate['provider'], 'debit_enabled' => $published['debit_enabled']];
            }

            return $estimate->forModels($workspace, $models, $input, $draft);
        });

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }

    public function guidedRate(Request $request, CreditSettings $settings): RedirectResponse
    {
        AuthenticationSettings::authorize();
        $d = $request->validate([
            'project' => ['required', 'regex:'.self::PROJECT],
            'provider' => ['required', 'in:'.implode(',', array_keys(self::PRICING_SOURCES))],
            'api' => ['required', 'string', 'max:80'],
            'model' => ['required', 'string', 'max:160'],
            'source_verified' => ['required', 'accepted'],
            'confirm_publication' => ['required', 'accepted'],
        ]);
        $this->starterProject($d['project'], function ($workspace, $models) use ($d, $request, $settings) {
            $rate = $this->validateDraft($request->all(), $models);
            // Existing creation metadata records the authenticating operator and verification instant.
            $settings->publishRate([...$rate, 'source_reference' => self::PRICING_SOURCES[$d['provider']], 'synthetic' => false]);
        });

        return redirect(self::CONFIGURATION)->with('status', 'Rate card version published. Existing executions keep their frozen prices.');
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $models
     * @return array<string, mixed>
     */
    private function validateDraft(array $input, array $models): array
    {
        $draft = $this->validateRateValues($input);
        $selected = collect($models)->first(fn ($model) => $model['provider'] === $draft['provider']
            && $model['api'] === $draft['api'] && $model['id'] === $draft['model']);
        abort_unless($selected !== null, 422, 'credit_model_not_authorized');
        $required = ['input', 'cached_input', 'output'];
        if ($selected['provider'] === 'anthropic') {
            array_push($required, 'cache_write_5m', 'cache_write_1h');
        }
        if ($selected['web_search']) {
            $required[] = 'web_search_call';
            if ($selected['provider'] === 'xai') {
                array_push($required, 'x_posts_fetched', 'x_users_fetched');
            }
        }
        $requiredRules = array_fill_keys(array_map(fn ($field) => 'prices.'.$field, $required), ['required']);
        validator($draft, $requiredRules)->validate();

        return $draft;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validateRateValues(array $input): array
    {
        return validator($input, [
            'provider' => ['required', 'string'],
            'api' => ['required', 'string', 'max:80'],
            'model' => ['required', 'string', 'max:160'],
            'prices' => ['required', 'array:'.implode(',', CreditSettings::COMPONENTS)],
            'prices.*' => ['nullable', 'regex:/\A\d{1,12}(?:\.\d{1,9})?\z/'],
            'currency' => ['required', 'regex:/\A[A-Z]{3}\z/'],
            'input_ceiling' => ['required', 'integer', 'between:1,100000000'],
            'service_tier' => ['required', 'in:standard,default,priority,flex,auto'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['required', 'date', 'after:effective_from'],
        ])->validate();
    }

    private function starterProject(string $selection, callable $action): mixed
    {
        [$tenant, $workspace, $project] = explode('/', $selection);

        return app(TenantContext::class)->run((int) auth()->id(), $tenant, function () use ($workspace, $project, $action) {
            app(TenantContext::class)->authorizeAdmin();
            app(Participation::class)->authorize($workspace, $project, true);

            return $action($workspace, app(PublicChatOnboarding::class)->pricingModels($workspace, $project));
        });
    }

    public function report(string $tenant, string $workspace): Response
    {
        return Inertia::render('management/credit-report', ['report' => app(CreditReports::class)->administrative($workspace), 'workspace' => DB::table('workspaces')->where('id', $workspace)->first(['id', 'tenant_id', 'name']), 'policies' => app(CreditSettings::class)->catalog()['policies']]);
    }

    public function rate(Request $r): RedirectResponse
    {
        $data = $r->all();
        if (! app()->environment('testing') && $r->boolean('synthetic')) {
            throw ValidationException::withMessages(['synthetic' => 'Synthetic rate cards may only be used in isolated tests.'])->redirectTo(self::CONFIGURATION);
        }
        $data['response_models'] = preg_split('/\R/u', trim((string) $r->input('response_models_text', '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        try {
            if (! $r->boolean('synthetic')) {
                $required = match ($r->input('api')) {
                    'audio-transcriptions/v1' => ['audio_second'],
                    'embeddings/v1' => ['input'],
                    default => ['input', 'cached_input', 'output'],
                };
                $r->validate([
                    'source_verified' => ['required', 'accepted'],
                    ...array_fill_keys(array_map(fn ($field) => 'prices.'.$field, $required), ['required']),
                ]);
            }
            app(CreditSettings::class)->publishRate($data);
        } catch (ValidationException $failure) {
            throw $failure->redirectTo(self::CONFIGURATION);
        } catch (HttpExceptionInterface $failure) {
            $errors = match ($failure->getMessage()) {
                'credit_api_provider_mismatch' => ['api' => 'Select an API supported by the chosen provider.'],
                'credit_rate_official_reference_required' => ['source_reference' => 'Use an HTTPS reference from an official provider documentation site.'],
                'credit_rate_identity_immutable' => ['model' => 'Keep the provider, API, model and currency of the existing rate when publishing a new version.'],
                'credit_effective_date_precedes_previous_version' => ['effective_from' => 'Set a start time at or after the previous version.'],
                'credit_rate_overlaps_existing_family' => ['effective_from' => 'The selected dates overlap an existing rate for this provider, API, model and currency.'],
                default => [],
            };
            if ($failure->getStatusCode() === 422 && $errors !== [] && ! $r->expectsJson()) {
                throw ValidationException::withMessages($errors)->redirectTo(self::CONFIGURATION);
            }
            throw $failure;
        }

        return redirect(self::CONFIGURATION)->with('status', 'Rate card version published. Existing executions keep their frozen prices.');
    }

    public function policy(Request $r): RedirectResponse
    {
        $data = $r->all();
        $r->validate(['markup_percent' => ['required', 'string', 'regex:/\A\d{1,5}(?:\.\d{1,2})?\z/']]);
        $data['markup_bps'] = (int) bcmul($data['markup_percent'], '100', 0);
        $data['excluded_costs'] = array_keys(array_filter($data['excluded'] ?? [], fn ($v) => $v === '1' || $v === true));
        app(CreditSettings::class)->publishPolicy($data);

        return redirect(self::CONFIGURATION)->with('status', 'Pricing policy version published. It does not activate a Core license or confirm a payment.');
    }

    public function bind(Request $r, string $tenant, string $workspace): RedirectResponse
    {
        $d = $r->validate(['policy_id' => ['nullable', 'uuid'], 'version' => ['required', 'integer'], 'authorized' => ['required', 'accepted']]);
        app(CreditSettings::class)->bind($workspace, $d['policy_id'] ?? null, (int) $d['version']);

        return back()->with('status', 'Workspace credit policy updated for subsequent executions. Existing holds remain intact.');
    }

    public function review(Request $r, string $tenant, string $workspace, string $execution): RedirectResponse
    {
        Operator::authorize();
        $d = $r->validate(['attempt_id' => ['required', 'uuid'], 'usage_receipt' => ['required', 'string', 'json', 'max:20000'], 'reference' => ['required', 'string', 'min:8', 'max:240'], 'confirmed' => ['required', 'accepted']]);
        $raw = json_decode($d['usage_receipt'], true, 12, JSON_THROW_ON_ERROR);
        abort_unless(is_array($raw), 422);
        $allowed = ['provider_usage', 'input_tokens', 'output_tokens', 'total_tokens', 'input_tokens_details', 'output_tokens_details', 'cached_tokens', 'reasoning_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens', 'cache_creation', 'ephemeral_5m_input_tokens', 'ephemeral_1h_input_tokens', 'promptTokenCount', 'cachedContentTokenCount', 'candidatesTokenCount', 'toolUsePromptTokenCount', 'thoughtsTokenCount', 'totalTokenCount', 'server_tool_use', 'web_search_requests', 'server_side_tool_usage_details', 'web_search_calls', 'x_posts_fetched', 'x_users_fetched', 'search_usage', 'billable_calls'];
        $validate = function (array $values) use (&$validate, $allowed): void {
            foreach ($values as $key => $value) {
                abort_unless(is_string($key) && in_array($key, $allowed, true), 422, 'credit_receipt_metadata_only');
                if (is_array($value)) {
                    $validate($value);
                } else {
                    abort_unless($value === null || (is_int($value) && $value >= 0 && $value <= 1000000000), 422, 'credit_receipt_metadata_only');
                }
            }
        };
        $validate($raw);
        $e = app(Scope::class)->get('credit_executions', $workspace, $execution);
        abort_unless($e->run_id !== null, 422, 'credit_processing_review_requires_provider_receipt');
        $a = app(Scope::class)->get('ai_attempts', $workspace, $d['attempt_id']);
        abort_unless($a->run_id === $e->run_id, 404);
        abort_unless(app(Scope::class)->table('ai_usage', $workspace)->where('attempt_id', $a->id)->exists(), 409, 'Reconcile the original provider usage through the existing run workflow first.');
        app(CreditEngine::class)->receiveRun($workspace, $e->run_id, $a->id, $raw, 'operator_reviewed', $d['reference']);

        return back()->with('status', 'Credit receipt reviewed without repeating a provider request.');
    }
}
