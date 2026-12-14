<?php

namespace Tests\Support\CoreApiGateway;

use AiBlue\HostedGateway\Authority;
use App\Contracts\HostedGatewayPolicy;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class SandboxController
{
    public function create(Request $request, string $project, SandboxExecution $execution): JsonResponse
    {
        return $this->authorized($request, $project, function (array $grant) use ($request, $execution) {
            $key = $request->header('Idempotency-Key');
            abort_unless(is_string($key) && preg_match('/\A[A-Za-z0-9_-]{16,80}\z/', $key), 422, 'invalid_idempotency_key');

            try {
                $data = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                abort(422, 'invalid_request');
            }

            abort_unless($request->isJson() && is_array($data)
                && array_diff(array_keys($data), ['input', 'routing_mode', 'model']) === []
                && is_string($data['input'] ?? null) && trim($data['input']) !== '' && strlen($data['input']) <= 6000
                && in_array($data['routing_mode'] ?? null, ['manual', 'auto'], true)
                && ($data['routing_mode'] === 'manual'
                    ? is_string($data['model'] ?? null) && preg_match('/\A[a-z]+:[a-z0-9.-]{1,100}\z/', $data['model'])
                    : ! array_key_exists('model', $data)), 422, 'invalid_request');

            return $execution->admit($grant, $key, $data['input'], $data['routing_mode'], $data['model'] ?? null);
        }, 202);
    }

    public function show(Request $request, string $project, string $run, SandboxExecution $execution): JsonResponse
    {
        return $this->authorized($request, $project, function (array $grant) use ($run, $execution) {
            abort_unless(Str::isUuid($run), 404);

            return $execution->view($grant, $run);
        });
    }

    private function authorized(Request $request, string $project, Closure $action, int $status = 200): JsonResponse
    {
        abort_unless(app()->environment('testing'), 404);
        try {
            $grant = config('core_api_sandbox.grant');
            $token = $request->bearerToken();
            if (app()->bound(HostedGatewayPolicy::class)) {
                abort_unless(is_array($grant) && is_string($token), 401, 'invalid_credential');
                $data = app(Authority::class)->authenticated($token, $project, fn (array $identity) => $action([...$grant, ...$identity]));
            } else {
                abort_unless(is_array($grant) && is_string($token) && preg_match('/\Aab_sbx_[a-f0-9]{64}\z/', $token)
                    && config('core_api_sandbox.credential_active') === true
                    && hash_equals($grant['digest'], hash('sha256', $token)), 401, 'invalid_credential');
                abort_unless($grant['project'] === $project, 404);
                $data = app(TenantContext::class)->run($grant['user'], $grant['tenant'], fn () => $action($grant));
            }
        } catch (RecordNotFoundException) {
            return $this->json(['error' => ['code' => 'not_found']], 404);
        } catch (HttpExceptionInterface $error) {
            $code = match ($error->getMessage()) {
                'invalid_credential', 'invalid_request', 'invalid_idempotency_key', 'idempotency_conflict',
                'hosted_access_revoked', 'no_permitted_route', 'route_cost_ceiling_exceeded', 'funding_scope_mismatch' => $error->getMessage(),
                'hosted_provider_connection_required', 'hosted_execution_funding_required' => 'funding_scope_mismatch',
                'hosted_paid_period_required', 'hosted_execution_funding_changed', 'hosted_gateway_scope_changed' => 'hosted_access_revoked',
                'hosted_gateway_cost_ceiling' => 'route_cost_ceiling_exceeded',
                'credit_balance_insufficient', 'project_budget_exhausted', 'provider_budget_exhausted' => 'insufficient_allowance',
                default => match ($error->getStatusCode()) {
                    403 => 'access_denied',
                    404 => 'not_found',
                    default => 'execution_rejected',
                },
            };

            return $this->json(['error' => ['code' => $code]], $error->getStatusCode());
        }

        return $this->json($data, $status);
    }

    private function json(array $data, int $status): JsonResponse
    {
        return response()->json(['simulation' => true, ...$data], $status)->header('Cache-Control', 'no-store');
    }
}
