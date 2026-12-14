<?php

namespace App\Platform\Processing;

use App\Platform\AI\Credentials;
use App\Platform\AI\Operator;
use App\Platform\AI\Scope;
use Illuminate\Support\Facades\Validator;

final class Settings
{
    public function __construct(private Scope $scope) {}

    public function get(string $w, string $feature): ?\stdClass
    {
        abort_unless(in_array($feature, ['embedding', 'voice', 'hosted', 'transcription'], true), 422);

        return $this->scope->table('ai_processing_settings', $w)->where('feature', $feature)->first();
    }

    /** @return array<string,mixed> */
    public function metadata(string $w): array
    {
        $out = [];
        foreach (['embedding', 'voice', 'hosted', 'transcription'] as $f) {
            $r = $this->get($w, $f);
            $out[$f] = $r ? array_intersect_key((array) $r, array_flip(['backend', 'model', 'dimensions', 'generation', 'enabled', 'budget_limit', 'used', 'reserved'])) : ['enabled' => false, 'backend' => 'openai', 'model' => $f === 'embedding' ? 'text-embedding-3-small' : (in_array($f, ['voice', 'transcription'], true) ? 'gpt-transcribe' : 'openai-vector-store'), 'dimensions' => 512, 'budget_limit' => 0, 'used' => 0, 'reserved' => 0];
        }

        return $out;
    }

    /** @param array<string,mixed> $d */
    public function save(string $w, string $feature, array $d): void
    {
        Operator::authorize();
        $old = $this->get($w, $feature);
        Validator::make($d, ['enabled' => ['required', 'boolean'], 'backend' => ['required', 'in:openai,local'], 'model' => ['required', 'string', 'max:100'], 'dimensions' => ['required', 'integer', 'min:128', 'max:1536'], 'budget_limit' => ['required', 'integer', 'min:0', 'max:100000000'], 'authorized' => ['required', 'boolean']])->validate();
        abort_unless(array_diff(array_keys($d), ['enabled', 'backend', 'model', 'dimensions', 'budget_limit', 'authorized']) === [], 422);
        abort_unless(! $d['enabled'] || ($d['authorized'] && $d['budget_limit'] > 0), 422, 'processing_spending_authorization_required');
        abort_unless($feature === 'embedding' ? in_array($d['model'], ['text-embedding-3-small', 'text-embedding-3-large'], true) || $d['backend'] === 'local' : ($d['backend'] === 'openai' && $d['model'] === (in_array($feature, ['voice', 'transcription'], true) ? 'gpt-transcribe' : 'openai-vector-store')), 422, 'processing_model_not_supported');
        abort_unless($d['backend'] !== 'local' || config('processing.local_embeddings_url'), 422, 'local_embedding_endpoint_not_configured');
        if ($d['enabled'] && $d['backend'] === 'openai') {
            $c = app(Credentials::class)->metadata($w);
            abort_unless($c['verified_at'] && $c['spending_enabled'], 422, 'provider_not_ready');
        }
        $q = $this->scope->table('ai_processing_settings', $w)->where('feature', $feature);
        $locked = $q->lockForUpdate()->first();
        abort_unless($d['budget_limit'] >= ($locked->used ?? 0) + ($locked->reserved ?? 0), 422, 'processing_limit_below_committed_usage');
        $values = array_intersect_key($d, array_flip(['enabled', 'backend', 'model', 'dimensions', 'budget_limit']));
        $changed = $locked && ($locked->backend !== $d['backend'] || $locked->model !== $d['model'] || $locked->dimensions !== $d['dimensions'] || $locked->enabled !== $d['enabled']);
        if ($locked) {
            $q->update([...$values, 'generation' => $locked->generation + ($changed ? 1 : 0), 'updated_at' => now()]);
        } else {
            $this->scope->insert('ai_processing_settings', $w, ['feature' => $feature, ...$values]);
        }
    }
}
