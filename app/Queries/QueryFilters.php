<?php

namespace App\Queries;

use Illuminate\Support\Facades\Validator;

class QueryFilters
{
    /** Whitelist and validate the common filter shapes shared by page reads and workers. */
    public static function normalize(array $input, array $defaults): array
    {
        $values = array_replace($defaults, array_intersect_key($input, $defaults));
        $rules = [];
        foreach ($defaults as $key => $default) {
            if (is_string($default)) {
                $rules[$key] = 'nullable|string|max:255';
            } elseif (is_bool($default)) {
                $rules[$key] = 'boolean';
            } elseif (is_int($default)) {
                $rules[$key] = 'integer|min:1';
            } elseif (is_array($default)) {
                $rules[$key] = 'array|max:5000';
            } elseif ($default === null && str_ends_with($key, 'Id')) {
                $rules[$key] = 'nullable|integer|min:1';
            }
        }
        Validator::make($values, $rules)->validate();
        if (isset($defaults['sort'])) {
            $values['sort'] = array_replace($defaults['sort'], array_intersect_key($values['sort'], $defaults['sort']));
            Validator::make($values, ['sort.column' => 'string|max:60', 'sort.direction' => 'string|max:10'])->validate();
        }

        return $values;
    }
}
