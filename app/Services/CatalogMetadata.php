<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Book;
use App\Models\Category;
use App\Models\Language;
use Illuminate\Support\Facades\Validator;

class CatalogMetadata
{
    public function create(Account $actor, string $kind, string $name): array
    {
        return AuditTrail::forActor($actor, function () use ($actor, $kind, $name) {
            abort_unless(! $actor->isDeactivated() && ($actor->can('create', Book::class) || $actor->can('update', Book::class)), 403);
            $name = trim($name);
            if ($name === '') {
                return [];
            }
            Validator::make(compact('kind', 'name'), ['kind' => 'required|in:category,language', 'name' => 'required|string|max:150'])->validate();

            return AuditTrail::transaction('Catalog metadata created', function () use ($kind, $name) {
                $record = $kind === 'category' ? Category::firstOrCreate(['name' => $name]) : Language::firstOrCreate(['lang' => $name]);

                return ['id' => $record->id, 'name' => $kind === 'category' ? $record->name : $record->lang];
            });
        }, 'catalog.metadata.create');
    }
}
