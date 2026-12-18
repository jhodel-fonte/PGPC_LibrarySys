<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

class DatabaseConflicts
{
    /** Translate only recognized unique-key conflicts. Never expose SQL or exception text. */
    public static function rethrow(\Throwable $exception, array $fields): never
    {
        if ($exception instanceof QueryException && in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23505', '23000'], true)) {
            $detail = strtolower((string) ($exception->errorInfo[2] ?? ''));
            foreach ($fields as $column => $field) {
                if (str_contains($detail, $column)) {
                    throw ValidationException::withMessages([$field => 'This value is already in use.']);
                }
            }
        }
        throw $exception;
    }
}
