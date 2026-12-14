<?php

namespace App\Platform\AI;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class AdmissionFailure extends HttpException
{
    /** @param array<string,mixed>|null $diagnostics
     * @param  array<string,int|string>|null  $allowance
     */
    public function __construct(
        string $reason,
        public readonly ?array $diagnostics,
        public readonly ?array $allowance = null,
    ) {
        parent::__construct(422, $reason);
    }
}
