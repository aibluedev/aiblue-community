<?php

namespace App\Platform\AI;

use Illuminate\Support\Facades\Validator;

final class Blueprints
{
    /** Data-only versioned blueprint. References must already be approved in this workspace.
     * @param  array<string, mixed>  $blueprint
     */
    public function import(string $w, array $blueprint): string
    {
        Operator::authorize();
        $allowed = ['schema_version', 'id', 'version', 'name', 'profile', 'modules', 'branding', 'knowledge_requirements', 'identity_options', 'commercial'];
        abort_unless(array_diff(array_keys($blueprint), $allowed) === [], 422, 'unknown_blueprint_field');
        $d = Validator::make($blueprint, [
            'schema_version' => ['required', 'in:1'], 'id' => ['required', 'string', 'max:100', 'regex:/\A[a-z0-9.-]+\z/'], 'version' => ['required', 'regex:/\A\d+\.\d+\.\d+\z/'], 'name' => ['required', 'string', 'max:100'],
            'profile' => ['required', 'array:id,digest'], 'profile.id' => ['required', 'uuid'], 'profile.digest' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
            'modules' => ['required', 'array', 'min:1', 'max:4'], 'modules.*' => ['in:chat,knowledge,declarative-skills'],
            'branding' => ['required', 'array:title,theme,mark'], 'branding.title' => ['required', 'string', 'max:100'], 'branding.theme' => ['required', 'in:neutral,blue'], 'branding.mark' => ['required', 'in:chat,book'],
            'knowledge_requirements' => ['present', 'array', 'max:20'], 'knowledge_requirements.*' => ['string', 'max:200'],
            'identity_options' => ['required', 'array', 'min:1'], 'identity_options.*' => ['in:invitation'],
            'commercial' => ['required', 'array:entitlement'], 'commercial.entitlement' => ['required', 'in:unpaid-local'],
        ])->validate();
        abort_unless($d['knowledge_requirements'] === [], 422, 'blueprint_knowledge_mapping_required');
        $scope = app(Scope::class);
        $profiles = app(Profiles::class);
        $version = $scope->get('ai_profiles', $w, $d['profile']['id']);
        abort_unless(hash_equals($version->digest, $d['profile']['digest']), 422, 'blueprint_profile_digest_mismatch');
        $config = $profiles->configuration($version);
        $profiles->packages($w, $config);
        $project = $profiles->create($w, $d['name'], 'writing');
        $draft = $profiles->advanced($w, $project, $config);
        $profiles->publish($w, $project, $draft);
        $scope->table('ai_projects', $w)->where('id', $project)->update(['brand' => Scope::json($d['branding'])]);

        return $project;
    }
}
