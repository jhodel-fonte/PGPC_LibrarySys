<?php

namespace App\Providers;

use App\Services\EmployeeRoleService;
use App\Services\StudentRoleService;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\ConnectionEstablished::class,
            fn ($event) => \App\Services\DatabaseIdentity::initialize($event->connection));
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\MigrationsStarted::class, function () {
            if (\Illuminate\Support\Facades\DB::getDriverName() !== 'pgsql') return;
            $roles = \Illuminate\Support\Facades\DB::selectOne("SELECT count(*) AS total FROM pg_roles WHERE rolname IN ('web_app_user', 'db_admin_user')");
            if ((int) $roles->total !== 2) {
                throw new \LogicException('Provision web_app_user with a secure password and db_admin_user with NOLOGIN before migrating. See docs/backend-remediation-rollout.md.');
            }
        });
        \App\Services\AuditTrail::register();
        \App\Models\Account::updated(function ($account) {
            if ($account->wasChanged('password_hash') && config('session.driver') === 'database') {
                \Illuminate\Support\Facades\DB::connection(config('session.connection'))
                    ->table(config('session.table', 'sessions'))->where('user_id', $account->id)->delete();
            }
        });
        \Livewire\Livewire::addPersistentMiddleware([
            \Illuminate\Session\Middleware\AuthenticateSession::class,
            \App\Http\Middleware\EnsureEmailVerified::class,
            \App\Http\Middleware\EnsureAccountEnabled::class,
            \App\Http\Middleware\SetDatabaseIdentity::class,
            \App\Http\Middleware\RoleMiddleware::class,
            \App\Http\Middleware\PermissionMiddleware::class,
            \App\Http\Middleware\EnsureStudentSetup::class,
            \App\Http\Middleware\EnsureStudentIsVerified::class,
        ]);
        \App\Models\Book::updated(function (\App\Models\Book $book) {
            if (! $book->trashed() && $book->wasChanged('status') && $book->status === 'available' && $book->book_detail_id) {
                $detailId = $book->book_detail_id;
                \Illuminate\Support\Facades\DB::afterCommit(function () use ($detailId) {
                    try {
                        app(\App\Services\ReservationWaitlistService::class)->allocate($detailId);
                    } catch (\Throwable $e) {
                        // The scheduled allocator retries; a committed return must stay successful.
                        report($e);
                    }
                });
            }
        });

        if (config('app.env') === 'production') {
            URL::forceScheme('https');
        }

        // Synchronize password reset token expiration with settings configuration
        if ($expiration = config('settings.email.reset_link_expiration')) {
            config(['auth.passwords.users.expire' => (int) $expiration]);
        }

        // ---------------------------------------------------------------------
        // Global Gate Authorization Hooks
        // ---------------------------------------------------------------------

        // Admin role automatically bypasses all individual permission checks
        Gate::before(function ($user, $ability) {
            if ($user && method_exists($user, 'hasRole') && $user->hasRole(EmployeeRoleService::ROLE_ADMIN)) {
                return true;
            }
            return null;
        });

        // Evaluate application permissions if no model policy handled the ability
        Gate::after(function ($user, $ability, $result, $arguments = []) {
            if ($result !== null) {
                return $result;
            }

            if ($user && method_exists($user, 'hasPermission')) {
                return $user->hasPermission($ability);
            }

            return null;
        });

        // ---------------------------------------------------------------------
        // Custom Blade Directives for Roles & Permissions
        // ---------------------------------------------------------------------

        Blade::if('role', function (string|array $roles) {
            $user = auth()->user();
            return $user && method_exists($user, 'hasRole') && $user->hasRole($roles);
        });

        Blade::if('staff', function () {
            return EmployeeRoleService::isStaff();
        });

        Blade::if('student', function () {
            return StudentRoleService::isStudent();
        });

        Blade::if('admin', function () {
            return EmployeeRoleService::isAdmin();
        });

        Blade::if('librarian', function () {
            return EmployeeRoleService::isLibrarian();
        });

        Blade::if('headLibrarian', function () {
            return EmployeeRoleService::isHeadLibrarian();
        });

        Blade::if('permission', function (string|array $permissions) {
            return EmployeeRoleService::can($permissions);
        });
    }
}
