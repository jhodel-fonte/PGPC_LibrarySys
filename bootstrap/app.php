<?php

use App\Exceptions\AccountDeactivatedException;
use App\Http\Middleware\CheckPolicyAcknowledgements;
use App\Http\Middleware\EnsureAccountEnabled;
use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\EnsureStudentIsVerified;
use App\Http\Middleware\EnsureStudentSetup;
use App\Http\Middleware\PermissionMiddleware;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\SetDatabaseIdentity;
use App\Services\AuditTrail;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->authenticateSessions();
        $middleware->web(append: [EnsureAccountEnabled::class, SetDatabaseIdentity::class]);
        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->is('admin*') || $request->is('librarian*') || $request->is('staff*') || $request->is('employee*')) {
                return route('employee.login');
            }

            return route('login');
        });

        $middleware->redirectUsersTo(function (Request $request) {
            $user = auth()->user();
            if ($user) {
                $roleName = strtolower(str_replace(' ', '', $user->role?->name ?? ''));
                if ($roleName === 'admin') {
                    return route('admin.dashboard');
                } elseif (in_array($roleName, ['librarian', 'headlibrarian'])) {
                    return route('librarian.dashboard');
                }
                if (method_exists($user, 'isApprovedStudent') && ! $user->isApprovedStudent()) {
                    return $user->getVerificationRedirectRoute();
                }

                return route('student.dashboard');
            }

            return '/';
        });

        $middleware->alias([
            'verified' => EnsureEmailVerified::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'check_policy' => CheckPolicyAcknowledgements::class,
            'unauthenticated' => RedirectIfAuthenticated::class,
            'student.verified' => EnsureStudentIsVerified::class,
            'student.setup' => EnsureStudentSetup::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if ($exception->getStatusCode() === 403 && ! $request->attributes->get('audit.denial_recorded')) {
                AuditTrail::security('access.denied', 'denied', $request->user(), ['reason' => 'forbidden']);
                $request->attributes->set('audit.denial_recorded', true);
            }

            return null;
        });

        $exceptions->render(function (AccountDeactivatedException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => [
                        'type' => $e->errorType,
                        'code' => $e->errorCode,
                        'message' => $e->getMessage(),
                    ],
                ], 401);
            }

            return response()->view('errors.401', [
                'code' => 401,
                'errorCode' => $e->errorCode,
                'errorType' => $e->errorType,
                'title' => 'Account Deactivated',
                'bodyTitle' => 'Account Deactivated',
                'message' => $e->getMessage(),
            ], 401);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
