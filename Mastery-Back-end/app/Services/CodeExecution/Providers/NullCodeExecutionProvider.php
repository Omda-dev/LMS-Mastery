<?php

namespace App\Services\CodeExecution\Providers;

use App\Contracts\CodeExecution\CodeExecutionProviderInterface;
use App\Exceptions\CodeExecutionException;

/**
 * The default, always-bound provider. Executes nothing — every call throws
 * CodeExecutionException::disabled(), which CodeExecutionService turns into
 * an "infrastructure unavailable" outcome (REVIEW_REQUIRED, never a zero).
 *
 * This is what keeps this codebase honest in an environment with no
 * Docker/Judge0/sandbox actually deployed (confirmed during the Code V2
 * audit): the architecture is fully wired, but nothing here will ever run a
 * student's program until a real provider is configured and enabled.
 */
class NullCodeExecutionProvider implements CodeExecutionProviderInterface
{
    public function runTestCase(array $request): array
    {
        throw CodeExecutionException::disabled();
    }

    public function isAvailable(): bool
    {
        return false;
    }
}
