<?php

namespace App\Support;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * What the error pages say for each status, for the Blade error views a full
 * page load shows and the React page an Inertia visit shows.
 */
class ErrorPage
{
    /**
     * Everything the page shows comes with it, translated, because the error can
     * come before the shared props (a missing workspace, say).
     *
     * @return array{code: int, title: string, message: string, label: string, retry: string|null, dashboard: string|null, back: string|null, dashboardUrl: string}
     */
    public static function for(int $status): array
    {
        $app = config('app.name');

        [$key, $retry, $dashboard] = match (true) {
            $status === 401 => ['unauthorized', false, true],
            $status === 403 => ['forbidden', false, true],
            $status === 404 => ['not_found', false, true],
            $status === 419 => ['page_expired', false, true],
            $status === 429 => ['too_many_requests', true, true],
            $status === 503 => ['maintenance', true, false],
            $status >= 500 => ['server_error', true, true],
            default => ['request_failed', false, true],
        };

        return [
            'code' => $status,
            'title' => __("errors.{$key}.title"),
            'message' => __("errors.{$key}.message", ['app' => $app]),
            'label' => __('errors.error_code', ['code' => $status]),
            'retry' => $retry ? (string) __('errors.try_again') : null,
            'dashboard' => $dashboard ? (string) __('errors.go_to_the_dashboard') : null,
            'back' => $retry ? null : (string) __('errors.go_back'),
            'dashboardUrl' => route('dashboard'),
        ];
    }

    /**
     * The React error page for an Inertia visit that failed, so it replaces the
     * page as a visit would rather than opening in a dialog. Leaves the response
     * alone for anything else, and while debugging leaves server errors to
     * Laravel's own page.
     */
    public static function forInertia(Response $response, Throwable $exception, Request $request): Response
    {
        $status = $response->getStatusCode();

        if (! $request->header('X-Inertia') || $status < 400 || $status === 422 || $response->isRedirection()) {
            return $response;
        }

        if ($status >= 500 && config('app.debug')) {
            return $response;
        }

        try {
            return Inertia::render('errors/error', self::for($status))
                ->toResponse($request)
                ->setStatusCode($status);
        } catch (Throwable) {
            // The error may come from what the page needs (the database, say); the plain page then stands.
            return $response;
        }
    }
}
