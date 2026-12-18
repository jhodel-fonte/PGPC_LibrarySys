<?php

namespace App\Services;

use App\Models\Account;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

class DatabaseIdentity
{
    private static ?array $current = null;

    public static function initialize(Connection $connection): void
    {
        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }
        self::set($connection, self::$current ?? ['guest', ''], false);
    }

    public static function forActor(?Account $actor, callable $callback): mixed
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            return $callback();
        }
        $previous = self::read($connection);
        $previousCurrent = self::$current;
        $role = 'guest';
        $studentId = '';
        if ($actor && ! $actor->isDeactivated()) {
            if ($actor->isAdmin()) {
                $role = 'admin';
            } elseif ($actor->hasRole(EmployeeRoleService::STAFF_ROLES)) {
                $role = 'librarian';
            } elseif ($actor->isStudent() && $actor->isApprovedStudent()) {
                $role = 'student';
                $studentId = (string) ($actor->student?->id ?? '');
            }
        }
        self::$current = [$role, $studentId];
        self::set($connection, self::$current, false);
        try {
            return $callback();
        } finally {
            self::$current = $previousCurrent;
            try {
                self::set($connection, $previous, false);
            } catch (\Throwable $e) {
                // Never return a connection carrying the previous request's identity.
                DB::purge($connection->getName());
                report($e);
            }
        }
    }

    public static function system(callable $callback): mixed
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            return $callback();
        }

        return $connection->transaction(function () use ($connection, $callback) {
            $previous = self::read($connection);
            $previousCurrent = self::$current;
            self::$current = ['system', ''];
            self::set($connection, self::$current, true);
            try {
                $result = $callback();
                self::set($connection, $previous, true);

                return $result;
            } finally {
                // Failed transactions restore SET LOCAL on rollback, including savepoints.
                self::$current = $previousCurrent;
            }
        });
    }

    private static function read(Connection $connection): array
    {
        $row = $connection->selectOne("SELECT current_setting('app.current_user_role', true) AS role, current_setting('app.current_student_id', true) AS student_id");

        return [$row->role ?? '', $row->student_id ?? ''];
    }

    private static function set(Connection $connection, array $identity, bool $local): void
    {
        $connection->selectOne("SELECT set_config('app.current_user_role', ?, ?), set_config('app.current_student_id', ?, ?)",
            [$identity[0], $local, $identity[1], $local]);
    }
}
