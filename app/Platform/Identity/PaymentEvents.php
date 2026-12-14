<?php

namespace App\Platform\Identity;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Record-only foundation. No credit, plan, payment-received or receipt is invented. */
final class PaymentEvents
{
    /** @param array<string,mixed> $event */
    public function record(array $event): string
    {
        AuthenticationSettings::authorize();
        $d = Validator::make($event, ['schema_version' => ['required', 'in:1'], 'provider' => ['required', 'regex:/\A[a-z][a-z0-9_-]{1,59}\z/'], 'external_id' => ['required', 'string', 'max:100'], 'type' => ['required', 'in:payment.reported,refund.reported'], 'user_id' => ['required', 'integer', 'exists:users,id'], 'scope' => ['required', 'in:installation,tenant,workspace'], 'workspace' => ['nullable', 'uuid'], 'amount_minor' => ['required', 'integer', 'min:0', 'max:1000000000000'], 'currency' => ['required', 'regex:/\A[A-Z]{3}\z/']])->validate();

        $d = [...$d, 'schema_version' => 1, 'user_id' => (int) $d['user_id'], 'amount_minor' => (int) $d['amount_minor'], 'workspace' => $d['workspace'] ?? null];

        return DB::transaction(function () use ($d) {
            $scope = app(PlanFoundation::class)->scope($d['scope'], $d['workspace'] ?? null, $d['user_id']);
            DB::table('user_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $hash = hash('sha256', json_encode($d, JSON_THROW_ON_ERROR));
            $old = DB::table('foundation_payment_events')->where('provider', $d['provider'])->where('external_id', $d['external_id'])->first();
            if ($old) {
                abort_unless(hash_equals($old->request_hash, $hash), 409, 'payment_event_conflict');

                return $old->id;
            }
            $id = (string) Str::uuid();
            DB::table('foundation_payment_events')->insert(['id' => $id, 'provider' => $d['provider'], 'external_id' => $d['external_id'], 'subject_user_id' => $d['user_id'], 'tenant_id' => $scope['tenant'], 'workspace_id' => $scope['workspace'], 'request_hash' => $hash, 'data' => json_encode($d, JSON_THROW_ON_ERROR), 'created_at' => now()]);
            ManagementEvents::record('payment_event.recorded', $d['user_id'], ['record_id' => $id, 'financially_verified' => false, 'entitlements_changed' => false], $scope['tenant'], $scope['workspace'], 'payment:'.$id);

            return $id;
        });
    }
}
