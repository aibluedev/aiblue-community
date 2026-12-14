<?php

namespace App\Platform\Identity;

use App\Models\User;
use App\Platform\AI\Credentials;
use App\Platform\AI\Profiles;
use App\Platform\AI\ProviderCatalog;
use App\Platform\AI\Scope;
use App\Platform\Credits\CreditSettings;
use App\Platform\Credits\Pricing;
use App\Platform\Credits\UsageNormalizer;
use App\Platform\Participation\Participation;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * @phpstan-type StarterModel array{provider:string,id:string}
 * @phpstan-type PublicChatPlan array{id:string,name:string,version:int}
 * @phpstan-type StarterReadiness array{state:'ready'|'not_configured'|'unavailable',reason:?string,checks:array{operator:bool,project:bool,provider:bool,metering:bool,funding:bool},models:list<StarterModel>,blocked_models:list<array{provider:string,id:string,reason:string}>,landing:?string}
 * @phpstan-type PublicChatStatus array{state:'access_required'|'setup_required'|'service_unavailable'|'mfa_required'|'ready'|'enrolled',reason:?string,next_url:?string,can_enroll:bool,plan:?PublicChatPlan,credits:?int,models:list<StarterModel>}
 */
final class PublicChatOnboarding
{
    public function __construct(private TenantContext $context, private Participation $participation, private Scope $scope) {}

    /** @return array{tenant:string,workspace:string,project:string,operator:int,credits:int}|null */
    private function starter(?string $encoded): ?array
    {
        if ($encoded === null) {
            return null;
        }
        try {
            $starter = json_decode($encoded, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($starter) || ! is_int($starter['operator'] ?? null) || $starter['operator'] < 1
            || ! is_int($starter['credits'] ?? null) || $starter['credits'] < 1 || $starter['credits'] > 1000000000) {
            return null;
        }
        foreach (['tenant', 'workspace', 'project'] as $field) {
            if (! is_string($starter[$field] ?? null) || ! Str::isUuid($starter[$field])) {
                return null;
            }
        }

        return $starter;
    }

    /** Read-only public projection. Never exposes a configured private project or operator identity.
     * @return PublicChatStatus */
    public function status(User $user): array
    {
        $settings = DB::table('user_management_settings')->where('id', 1)->firstOrFail();
        $result = ['state' => 'access_required', 'reason' => null, 'next_url' => null, 'can_enroll' => false, 'plan' => null, 'credits' => null, 'models' => []];
        if (! $user->isActive()) {
            return [...$result, 'reason' => $user->account_status === 'pending' ? 'approval_required' : 'account_unavailable'];
        }
        if (! $user->hasVerifiedEmail()) {
            return [...$result, 'reason' => 'email_verification_required'];
        }
        if ($user->public_chat_workspace_id !== null) {
            $landing = $this->enrolledLanding($user);
            if ($landing === null) {
                return [...$result, 'reason' => 'enrolled_access_revoked'];
            }

            return [...$result, 'state' => $user->hasEnabledTwoFactorAuthentication() ? 'enrolled' : 'mfa_required',
                'reason' => $user->hasEnabledTwoFactorAuthentication() ? null : 'mfa_required',
                'next_url' => $user->hasEnabledTwoFactorAuthentication() ? $landing : null];
        }
        if (! $user->public_chat_eligible || $settings->registration_policy !== 'verified') {
            return [...$result, 'reason' => match ($settings->registration_policy) {
                'invitation' => 'invitation_required', 'approval' => 'approval_required', default => 'access_required',
            }];
        }
        if (DB::table('tenant_memberships')->where('user_id', $user->id)->exists()) {
            return [...$result, 'reason' => 'access_required'];
        }
        if ($settings->public_chat_starter === null) {
            return [...$result, 'state' => 'setup_required', 'reason' => 'starter_not_configured'];
        }
        $starter = $this->starter($settings->public_chat_starter);
        $readiness = $this->readiness($starter);
        if ($readiness['state'] !== 'ready') {
            return [...$result, 'state' => 'service_unavailable', 'reason' => 'starter_unavailable'];
        }
        if (! (app(PlanFoundation::class)->summary($user->id, null, false)['capabilities']['chat'] ?? false)) {
            return [...$result, 'reason' => 'plan_feature_unavailable'];
        }
        $ready = $user->hasEnabledTwoFactorAuthentication();

        return [...$result, 'state' => $ready ? 'ready' : 'mfa_required', 'reason' => $ready ? null : 'mfa_required',
            'can_enroll' => $ready, 'plan' => $this->defaultPlan(), 'credits' => $starter['credits'], 'models' => $readiness['models']];
    }

    /** Public registration remains independent of whether the optional Chat offer is configured.
     * @return array{state:string,authentication:array{email:bool,mfa:bool}} */
    public function publicOffer(): array
    {
        $settings = DB::table('user_management_settings')->where('id', 1)->firstOrFail();
        $state = 'not_configured';
        if ($settings->registration_policy === 'verified' && $settings->public_chat_starter !== null) {
            $state = $this->readiness($this->starter($settings->public_chat_starter))['state'] === 'ready' ? 'ready' : 'unavailable';
        }

        return ['state' => $state, 'authentication' => ['email' => true, 'mfa' => true]];
    }

    /** @return array<string,mixed> */
    public function operatorOptions(UserDirectory $users): array
    {
        $settings = DB::table('user_management_settings')->where('id', 1)->firstOrFail();
        $starter = $this->starter($settings->public_chat_starter);
        $projects = [];
        foreach ($users->operatingWorkspaces() as $workspace) {
            $this->context->run((int) auth()->id(), $workspace['tenant_id'], function () use ($workspace, $starter, &$projects) {
                foreach ($this->projects($workspace['id'])->orderBy('name')->limit(100)->get(['id', 'name']) as $project) {
                    $candidate = ['tenant' => $workspace['tenant_id'], 'workspace' => $workspace['id'], 'project' => $project->id,
                        'operator' => (int) auth()->id(), 'credits' => $starter['credits'] ?? null];
                    $projects[] = [
                        'id' => $workspace['tenant_id'].'/'.$workspace['id'].'/'.$project->id,
                        'label' => $workspace['name'].' · '.$project->name,
                        'readiness' => $this->readiness($candidate),
                    ];
                }
            });
        }

        return [
            'version' => $settings->version,
            'registration' => $settings->registration_policy,
            'selection' => $starter ? $starter['tenant'].'/'.$starter['workspace'].'/'.$starter['project'] : null,
            'credits' => $starter['credits'] ?? null,
            'projects' => $projects,
            'default_plan' => $this->defaultPlan(),
            'readiness' => $this->readiness($starter),
            'paid_offer' => ['state' => 'manual_only', 'reason' => 'public_plan_checkout_not_configured'],
        ];
    }

    /** @return PublicChatPlan */
    private function defaultPlan(): array
    {
        $plan = app(PlanFoundation::class)->free();

        return ['id' => $plan['id'], 'name' => $plan['name'], 'version' => $plan['version']];
    }

    /** Local, read-only checks under the explicitly configured operator's existing scope.
     * No Auth impersonation, provider request, balance allocation or new grant occurs here.
     *
     * @param array{tenant:string,workspace:string,project:string,operator:int,credits:int}|null $starter
     * @return StarterReadiness */
    private function readiness(?array $starter): array
    {
        /** @var StarterReadiness $result */
        $result = ['state' => $starter === null ? 'not_configured' : 'unavailable', 'reason' => 'starter_not_configured',
            'checks' => ['operator' => false, 'project' => false, 'provider' => false, 'metering' => false, 'funding' => false],
            'models' => [], 'blocked_models' => [], 'landing' => null];
        if ($starter === null) {
            return $result;
        }
        $operator = User::find($starter['operator']);
        $result['reason'] = 'operator_unavailable';
        if (! $operator?->isActive() || ! $operator->is_operator || ! $operator->hasVerifiedEmail() || ! $operator->hasEnabledTwoFactorAuthentication()) {
            return $result;
        }
        $result['checks']['operator'] = true;
        $inspect = function () use ($starter, &$result) {
            $result['reason'] = 'project_unavailable';
            $this->context->authorizeAdmin();
            $this->participation->authorize($starter['workspace'], $starter['project'], true);
            $profile = $this->projectConfiguration($starter['workspace'], $starter['project']);
            $result['checks']['project'] = true;
            $result['landing'] = '/tenants/'.$starter['tenant'].'/workspaces/'.$starter['workspace'].'/projects/'.$starter['project'];
            $result['reason'] = 'provider_unavailable';
            $blocked = [];
            $models = iterator_to_array($this->eligibleModels($starter['workspace'], $starter['project'], $profile, $blocked), false);
            $result['blocked_models'] = $blocked ?? [];
            $result['checks']['provider'] = $models !== [];
            if (! $models) {
                if ($blocked) {
                    $result['reason'] = 'model_review_required';
                }

                return $result;
            }
            $result['reason'] = 'metering_required';
            $allowance = $starter['credits'];
            $free = app(PlanFoundation::class)->free();
            $bounded = $allowance > 0 && $allowance <= 1000000000 && ($free['capabilities']['chat'] ?? false);
            foreach ($models as $model) {
                $quote = $this->meteredQuote($starter['workspace'], $model['provider'], $model['id']);
                if ($quote === null) {
                    continue;
                }
                $result['checks']['metering'] = true;
                if (! $bounded || $quote['credits'] <= $allowance) {
                    $result['models'][] = ['provider' => $model['provider'], 'id' => $model['id']];
                }
                $result['checks']['funding'] = $result['checks']['funding'] || ($bounded && $quote['credits'] <= $allowance);
            }
            if (! $result['checks']['metering']) {
                return $result;
            }
            if (! $result['checks']['funding']) {
                $result['reason'] = 'starter_funding_required';

                return $result;
            }
            $result['state'] = 'ready';
            $result['reason'] = null;

            return $result;
        };
        try {
            if ($this->context->isActive()) {
                abort_unless($this->context->userId() === $operator->id && $this->context->tenantId() === $starter['tenant'], 403);

                return $inspect();
            }

            return $this->context->run($operator->id, $starter['tenant'], $inspect);
        } catch (HttpExceptionInterface|ValidationException|RecordNotFoundException|DecryptException|\JsonException) {
            return $result;
        }
    }

    /** The original grant's destination is immutable; today's starter selection cannot redirect it.
     */
    private function enrolledLanding(User $user): ?string
    {
        // Tenant memberships are the existing bootstrap contract used by WorkspaceViews.
        // Workspace metadata and the immutable event remain behind their original RLS policies.
        foreach (DB::table('tenant_memberships')->where('user_id', $user->id)->pluck('tenant_id') as $tenant) {
            try {
                $landing = $this->context->run($user->id, $tenant, function () use ($user, $tenant) {
                    $this->context->authorizeWorkspace($user->public_chat_workspace_id);
                    $event = DB::table('management_events')->where('type', 'public_chat.enrolled')->where('subject_user_id', $user->id)
                        ->where('workspace_id', $user->public_chat_workspace_id)->where('idempotency_key', 'public-chat:'.$user->id)->first();
                    if (! $event) {
                        return null;
                    }
                    $project = json_decode($event->data, true, 8, JSON_THROW_ON_ERROR)['project_id'] ?? null;
                    if (! is_string($project) || ! Str::isUuid($project)) {
                        return null;
                    }
                    $this->participation->authorize($user->public_chat_workspace_id, $project);
                    if (! $this->projects($user->public_chat_workspace_id)->where('id', $project)->exists()) {
                        return null;
                    }

                    return '/tenants/'.$tenant.'/workspaces/'.$user->public_chat_workspace_id.'/projects/'.$project;
                });
                if ($landing !== null) {
                    return $landing;
                }
            } catch (HttpExceptionInterface|\JsonException) {
                // A revoked membership cannot fall back to another project or a new enrollment.
            }
        }

        return null;
    }

    private function projects(string $workspace): Builder
    {
        return $this->scope->table('ai_projects', $workspace)->whereNull('archived_at')->whereNull('default_owner_id')->whereNotNull('published_profile');
    }

    public function configure(User $operator, int $version, ?string $selection, ?int $credit): void
    {
        AuthenticationSettings::authorize();
        abort_unless($operator->id === auth()->id(), 403);
        if ($selection !== null && (! is_int($credit) || $credit < 1 || $credit > 1000000000)) {
            throw ValidationException::withMessages(['starter_credits' => __('Provide a bounded starter credit allowance.')]);
        }
        if ($selection !== null && (count(explode('/', $selection)) !== 3 || collect(explode('/', $selection))->contains(fn ($id) => ! Str::isUuid($id)))) {
            throw $this->unavailable();
        }

        DB::transaction(function () use ($operator, $version, $selection, $credit) {
            $settings = DB::table('user_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            abort_unless($settings->version === $version, 409);
            $starter = null;
            if ($selection !== null) {
                if ($settings->registration_policy !== 'verified') {
                    throw ValidationException::withMessages(['starter_project' => __('Enable public registration with email verification first.')]);
                }
                [$tenant, $workspace, $project] = explode('/', $selection);
                $starter = ['tenant' => $tenant, 'workspace' => $workspace, 'project' => $project, 'operator' => $operator->id, 'credits' => $credit];
                if ($this->readiness($starter)['state'] !== 'ready') {
                    throw $this->unavailable();
                }
            }
            DB::table('user_management_settings')->where('id', 1)->update([
                'public_chat_starter' => $starter === null ? null : json_encode($starter, JSON_THROW_ON_ERROR),
                'version' => $version + 1,
            ]);
            ManagementEvents::record('public_chat.configured', null, ['enabled' => $starter !== null]);
        });
    }

    public function enroll(User $user): string
    {
        return DB::transaction(function () use ($user) {
            $settings = DB::table('user_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($user->public_chat_workspace_id !== null) {
                if (! $user->isActive() || ! $user->hasVerifiedEmail() || ! $user->hasEnabledTwoFactorAuthentication() || ($landing = $this->enrolledLanding($user)) === null) {
                    throw $this->unavailable();
                }

                return $landing;
            }
            $starter = $this->starter($settings->public_chat_starter);
            if (! $starter || $settings->registration_policy !== 'verified' || ! $user->public_chat_eligible || ! $user->isActive()
                || ! $user->hasVerifiedEmail() || ! $user->hasEnabledTwoFactorAuthentication()
                || DB::table('tenant_memberships')->where('user_id', $user->id)->exists()
                || ! (app(PlanFoundation::class)->summary($user->id, null, false)['capabilities']['chat'] ?? false)) {
                throw $this->unavailable();
            }
            $operator = User::find($starter['operator']);
            if (! $operator?->isActive() || ! $operator->is_operator || ! $operator->hasVerifiedEmail() || ! $operator->hasEnabledTwoFactorAuthentication()) {
                throw $this->unavailable();
            }
            try {
                return $this->context->run($operator->id, $starter['tenant'], function () use ($starter, $user) {
                    $workspace = $starter['workspace'];
                    $project = $starter['project'];
                    $this->context->authorizeAdmin();
                    $this->participation->lock($workspace);
                    $this->participation->authorize($workspace, $project, true);
                    $this->assertReady($workspace, $project, $starter['credits']);
                    if (DB::table('project_participants')->where('tenant_id', $starter['tenant'])->where('workspace_id', $workspace)->where('project_id', $project)->where('user_id', $user->id)->exists()) {
                        throw $this->unavailable();
                    }
                    $this->participation->grant($workspace, $project, $user->id, 'member', 'public_chat_onboarding');
                    $user->forceFill(['public_chat_workspace_id' => $workspace])->save();
                    app(PlanFoundation::class)->fundPublicChat($user, $workspace);
                    ManagementEvents::record('public_chat.enrolled', $user->id, ['project_id' => $project], $starter['tenant'], $workspace, 'public-chat:'.$user->id);

                    return '/tenants/'.$starter['tenant'].'/workspaces/'.$workspace.'/projects/'.$project;
                });
            } catch (HttpExceptionInterface) {
                throw $this->unavailable();
            }
        });
    }

    private function assertReady(string $workspace, string $project, int $credits): void
    {
        $free = app(PlanFoundation::class)->free();
        if ($credits > 0 && $credits <= 1000000000 && ($free['capabilities']['chat'] ?? false)) {
            foreach ($this->eligibleModels($workspace, $project) as $model) {
                $quote = $this->meteredQuote($workspace, $model['provider'], $model['id']);
                if ($quote !== null && $quote['credits'] <= $credits) {
                    return;
                }
            }
        }

        throw $this->unavailable();
    }

    /**
     * Public starter Chat only offers models enabled for its published profile.
     *
     * @return list<array<string, mixed>>
     */
    public function pricingModels(string $workspace, string $project): array
    {
        return iterator_to_array($this->eligibleModels($workspace, $project), false);
    }

    /** @return array<string,mixed> */
    private function projectConfiguration(string $workspace, string $project): array
    {
        $target = $this->projects($workspace)->where('id', $project)->first();
        if (! $target) {
            throw $this->unavailable();
        }
        $profiles = app(Profiles::class);
        $profile = $profiles->configuration($this->scope->get('ai_profiles', $workspace, $target->published_profile));
        $profiles->packages($workspace, $profile);

        return $profile;
    }

    /**
     * @param  array<string, mixed>|null  $profile
     * @param  list<array{provider:string,id:string,reason:string}>|null  $blocked
     *
     * @param-out list<array{provider:string,id:string,reason:string}>|null $blocked
     *
     * @return \Generator<int, array{provider:string,api:string,id:string,tools:bool,web_search:bool,context_tokens:mixed,max_output_tokens:mixed}>
     */
    private function eligibleModels(string $workspace, string $project, ?array $profile = null, ?array &$blocked = null): \Generator
    {
        $profile ??= $this->projectConfiguration($workspace, $project);
        foreach (ProviderCatalog::PROVIDERS as $provider) {
            $metadata = app(Credentials::class)->metadata($workspace, $provider);
            if (! $metadata['verified_at'] || ! $metadata['spending_enabled'] || $metadata['token_limit'] - $metadata['budget_used'] - $metadata['budget_reserved'] < 2) {
                continue;
            }
            foreach ($metadata['models'] as $model) {
                if (! is_string($model['id'] ?? null)) {
                    continue;
                }
                if ($profile['models'] && ! in_array($provider.':'.$model['id'], $profile['models'], true) && ! ($provider === 'openai' && in_array($model['id'], $profile['models'], true))) {
                    continue;
                }
                if (! $profile['tools'] || $model['tools']) {
                    if (isset($metadata['discovery']['approvals'][$model['id']])) {
                        try {
                            app(Credentials::class)->model($workspace, $model['id'], $provider);
                        } catch (HttpExceptionInterface|RecordNotFoundException $exception) {
                            $reason = in_array($exception->getMessage(), ['model_rate_review_required', 'model_rate_not_effective', 'model_rate_components_missing', 'model_rate_identity_mismatch', 'model_approval_integrity_failed', 'model_rate_response_identity_missing'], true)
                                ? $exception->getMessage() : 'model_review_required';
                            $blocked[] = ['provider' => $provider, 'id' => $model['id'], 'reason' => $reason];

                            continue;
                        }
                    }
                    yield [
                        'provider' => $provider,
                        'api' => UsageNormalizer::api($provider),
                        'id' => $model['id'],
                        'tools' => (bool) $model['tools'],
                        'web_search' => (bool) ($model['web_search'] ?? false),
                        'context_tokens' => $model['context_tokens'] ?? null,
                        'max_output_tokens' => $model['max_output_tokens'] ?? null,
                    ];
                }
            }
        }
    }

    public function modelIsMetered(string $workspace, string $provider, string $model): bool
    {
        return $this->meteredQuote($workspace, $provider, $model) !== null;
    }

    /** @return array<string,mixed>|null */
    private function meteredQuote(string $workspace, string $provider, string $model): ?array
    {
        try {
            $api = UsageNormalizer::api($provider);
            $funding = app(CreditSettings::class)->freeze($workspace, $provider, $api, $model, false);
            if (! self::isBounded($funding)) {
                return null;
            }

            $quote = app(Pricing::class)->reserve($funding, 2, 1, true, false, $api);

            return $quote['credits'] <= $funding['policy']['max_credits_per_attempt'] ? $quote : null;
        } catch (HttpExceptionInterface) {
            // One unavailable rate does not invalidate another enabled model.
            return null;
        }
    }

    /** @param array<string,mixed> $funding */
    public static function isBounded(array $funding): bool
    {
        return (bool) ($funding['debit_enabled'] ?? false)
            && ($funding['policy']['account_scope'] ?? null) === 'workspace'
            && ($funding['policy']['waive_free'] ?? true) === false
            && ($funding['rate'] ?? null) !== null;
    }

    private function unavailable(): ValidationException
    {
        return ValidationException::withMessages(['starter_project' => __('Chat access is not ready. Contact your administrator.')]);
    }
}
