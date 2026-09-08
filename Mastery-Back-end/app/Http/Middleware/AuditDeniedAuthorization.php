<?php

namespace App\Http\Middleware;

use App\Services\Security\AuditService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AuditDeniedAuthorization
{
    public function __construct(private readonly AuditService $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            if (($exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 403)
                || $exception instanceof AuthorizationException) {
                $this->record($request);
            }
            throw $exception;
        }
        if ($response->getStatusCode() === 403) {
            $this->record($request);
        }

        return $response;
    }

    private function record(Request $request): void
    {
        $this->audit->record($request, 'authorization_denied', $request->method().' '.$request->path(), 'denied', $request->user());
    }
}
