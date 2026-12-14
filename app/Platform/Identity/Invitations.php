<?php

namespace App\Platform\Identity;

use App\Models\User;
use App\Platform\AI\Scope;
use App\Platform\Localization\LanguagePacks;
use App\Platform\Participation\Participation;
use App\Platform\Privacy\TermsAcceptance;
use App\Platform\Tenancy\TenantContext;
use App\Policies\WorkspacePolicy;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;
use Illuminate\Validation\ValidationException;

final class Invitations
{
    use Localizable;

    public function issue(string $workspace, string $email): void
    {
        $invitation = $this->prepare($workspace, $email);
        DB::afterCommit(fn () => $this->deliver($invitation['email'], $invitation['token']));
    }

    public function issueProject(string $workspace, string $project, string $email, string $role): void
    {
        $invitation = $this->prepare($workspace, $email, $project, $role);
        DB::afterCommit(fn () => $this->deliver($invitation['email'], $invitation['token'], true));
    }

    /** Server-only envelope; never expose the bearer token through an API.
     * @return array{id:string,email:string,token:string} */
    public function prepare(string $workspace, string $email, ?string $project = null, ?string $role = null): array
    {
        $context = app(TenantContext::class);
        app(Participation::class)->lock($workspace);
        if ($project !== null) {
            app(Scope::class)->get('ai_projects', $workspace, $project);
            app(Participation::class)->authorize($workspace, $project, true);
            abort_unless(in_array($role, ['member', 'manager'], true), 422);
        } else {
            abort_unless(app(WorkspacePolicy::class)->manageMembers($context->userId(), $context->tenantId(), $workspace), 403);
            abort_unless($role === null, 422);
        }
        $token = Str::random(64);
        $id = (string) Str::uuid();
        DB::table('invitations')->insert([
            'id' => $id, 'tenant_id' => $context->tenantId(), 'workspace_id' => $workspace, 'project_id' => $project, 'project_role' => $role,
            'email' => Str::lower($email), 'token_hash' => hash('sha256', $token),
            'invited_by' => $context->userId(), 'expires_at' => now()->addDays(2),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'email' => Str::lower($email), 'token' => $token];
    }

    public function deliver(string $email, string $token, bool $project = false): void
    {
        $url = url('/invitations/'.$token);
        // A known recipient's enabled preference wins; new invitees use the
        // installation default. Never infer a language from an email/domain.
        $locale = app(LanguagePacks::class)->resolve(User::where('email', Str::lower($email))->value('language'));
        $this->withLocale($locale, function () use ($email, $url, $project) {
            $brand = config('app.name');
            Mail::raw($brand."\n\n".__($project ? 'You have been invited to a project. This does not grant access to other projects or workspace administration. This link expires in :hours hours.' : 'You have been invited to a workspace. This link expires in :hours hours.', ['hours' => 48])."\n".$url, fn ($message) => $message->to($email)->subject($brand.' — '.__($project ? 'Project invitation' : 'Workspace invitation')));
        });
    }

    public function inspect(string $token): \stdClass
    {
        $invitation = DB::table('invitations')->where('token_hash', hash('sha256', $token))
            ->whereNull('accepted_at')->whereNull('declined_at')->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        abort_unless($invitation !== null, 404);
        // A revoked inviter cannot create new memberships through an outstanding link.
        app(TenantContext::class)->run($invitation->invited_by, $invitation->tenant_id, function () use ($invitation) {
            if ($invitation->project_id !== null) {
                app(Participation::class)->authorize($invitation->workspace_id, $invitation->project_id, true);
            } else {
                abort_unless(app(WorkspacePolicy::class)->manageMembers($invitation->invited_by, $invitation->tenant_id, $invitation->workspace_id), 403);
            }
        });

        return $invitation;
    }

    /** @param array<string,mixed> $legalData */
    public function accept(string $token, string $name, string $password, ?User $principal, array $legalData = []): void
    {
        DB::transaction(function () use ($token, $name, $password, $principal, $legalData) {
            $invitation = $this->lockedInvitation($token);
            $user = User::where('email', $invitation->email)->first();
            $created = $user === null;
            if ($user && $principal?->id !== $user->id) {
                throw ValidationException::withMessages(['email' => __('Sign in with the invited account.')]);
            }
            $terms = app(TermsAcceptance::class);
            $accepted = $terms->validate(request(), $legalData, $user);
            if (! $user) {
                $user = User::create(['name' => $name, 'email' => $invitation->email, 'password' => $password]);
            }
            $terms->record($user, $accepted);
            abort_unless($user->isActive(), 403);
            $user->forceFill(['email_verified_at' => now()])->save();
            DB::table('tenant_memberships')->insertOrIgnore(['tenant_id' => $invitation->tenant_id, 'user_id' => $user->id, 'role' => 'member']);
            app(TenantContext::class)->run($invitation->invited_by, $invitation->tenant_id, function () use ($user, $invitation) {
                $access = app(Participation::class);
                $access->lock($invitation->workspace_id);
                if ($invitation->project_id !== null) {
                    $access->grant($invitation->workspace_id, $invitation->project_id, $user->id, $invitation->project_role, 'invitation');
                } else {
                    abort_unless(app(WorkspacePolicy::class)->manageMembers($invitation->invited_by, $invitation->tenant_id, $invitation->workspace_id), 403);
                    DB::table('workspace_memberships')->insertOrIgnore(['tenant_id' => $invitation->tenant_id, 'workspace_id' => $invitation->workspace_id, 'user_id' => $user->id]);
                    abort_unless(DB::table('workspace_memberships')->where('workspace_id', $invitation->workspace_id)->where('user_id', $user->id)->where('access_status', 'active')->exists(), 403);
                    DB::table('workspace_memberships')->where('workspace_id', $invitation->workspace_id)->where('user_id', $user->id)->update(['access_scope' => 'full']);
                    $access->audit($invitation->workspace_id, 'workspace.invitation.accepted', ['user_id' => $user->id, 'invitation_id' => $invitation->id, 'projects_granted' => 0]);
                }
            });
            DB::table('invitations')->where('id', $invitation->id)->update(['accepted_at' => now(), 'updated_at' => now()]);
            if ($created) {
                // Attribution observes the server's new-account event only. It grants
                // neither membership nor commission; those retain their own policies.
                DB::afterCommit(fn () => event(new Registered($user)));
            }
        });
    }

    public function decline(string $token, User $user): void
    {
        DB::transaction(function () use ($token, $user) {
            $invitation = $this->lockedInvitation($token);
            abort_unless($user->isActive() && hash_equals($invitation->email, Str::lower($user->email)), 403);
            DB::table('invitations')->where('id', $invitation->id)->update(['declined_at' => now(), 'updated_at' => now()]);
        });
    }

    /** Same workspace → invitation lock order as issuance and revocation.
     * The opaque token resolves trusted scope; authority is rechecked after locking. */
    private function lockedInvitation(string $token): \stdClass
    {
        $query = DB::table('invitations')->where('token_hash', hash('sha256', $token));
        $scope = (clone $query)->first();
        abort_unless($scope !== null, 404);
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['project-participation:'.$scope->tenant_id.':'.$scope->workspace_id]);
        $query->lockForUpdate()->firstOrFail();

        return $this->inspect($token);
    }

    public function revoke(string $workspace, string $project, string $id): void
    {
        $access = app(Participation::class);
        $access->lock($workspace);
        $access->authorize($workspace, $project, true);
        $q = DB::table('invitations')->where('tenant_id', app(TenantContext::class)->tenantId())->where('workspace_id', $workspace)->where('project_id', $project)->where('id', $id);
        $row = $q->lockForUpdate()->firstOrFail();
        if ($row->revoked_at !== null) {
            return;
        }
        if ($row->accepted_at !== null) {
            throw ValidationException::withMessages(['invitation' => __('Invitation was already accepted. Change project participation instead.')]);
        }
        $q->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        $access->audit($workspace, 'project.invitation.revoked', ['project_id' => $project, 'invitation_id' => $id]);
    }
}
