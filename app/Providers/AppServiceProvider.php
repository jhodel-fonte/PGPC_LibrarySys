<?php

namespace App\Providers;

use App\Http\Middleware\EnsureAccountEnabled;
use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\EnsureStudentIsVerified;
use App\Http\Middleware\EnsureStudentSetup;
use App\Http\Middleware\PermissionMiddleware;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\SetDatabaseIdentity;
use App\Models\Account;
use App\Models\Book;
use App\Services\AuditTrail;
use App\Services\DatabaseIdentity;
use App\Services\EmployeeRoleService;
use App\Services\ReservationWaitlistService;
use App\Services\StudentRoleService;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Event::listen(ConnectionEstablished::class,
            fn ($event) => DatabaseIdentity::initialize($event->connection));
        Event::listen(MigrationsStarted::class, function () {
            if (DB::getDriverName() !== 'pgsql') {
                return;
            }
            $roles = DB::selectOne("SELECT count(*) AS total FROM pg_roles WHERE rolname IN ('web_app_user', 'db_admin_user')");
            if ((int) $roles->total !== 2) {
                throw new \LogicException('Provision web_app_user with a secure password and db_admin_user with NOLOGIN before migrating. See docs/backend-remediation-rollout.md.');
            }
        });
        AuditTrail::register();
        Event::listen(Login::class,
            fn ($event) => AuditTrail::security('auth.login', 'success', $event->user));
        Event::listen(Logout::class,
            fn ($event) => AuditTrail::security('auth.logout', 'success', $event->user));
        Account::updated(function ($account) {
            if ($account->wasChanged('password_hash') && config('session.driver') === 'database') {
                DB::connection(config('session.connection'))
                    ->table(config('session.table', 'sessions'))->where('user_id', $account->id)->delete();
            }
        });
        Livewire::addPersistentMiddleware([
            AuthenticateSession::class,
            EnsureEmailVerified::class,
            EnsureAccountEnabled::class,
            SetDatabaseIdentity::class,
            RoleMiddleware::class,
            PermissionMiddleware::class,
            EnsureStudentSetup::class,
            EnsureStudentIsVerified::class,
        ]);
        Book::updated(function (Book $book) {
            if (! $book->trashed() && $book->wasChanged('status') && $book->status === 'available' && $book->book_detail_id) {
                $detailId = $book->book_detail_id;
                DB::afterCommit(function () use ($detailId) {
                    try {
                        app(ReservationWaitlistService::class)->allocate($detailId);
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
