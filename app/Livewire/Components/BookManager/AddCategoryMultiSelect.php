<?php

namespace App\Livewire\Components\BookManager;

use App\Queries\CatalogLookupQuery;
use App\Services\CatalogMetadata;
use Livewire\Attributes\Modelable;
use Livewire\Component;

class AddCategoryMultiSelect extends Component
{
    #[Modelable]
    public array $selected = [];

    public function createAndSelectCategory(string $name): array
    {
        $record = app(CatalogMetadata::class)->create(auth()->user(), 'category', $name);
        if ($record && ! in_array($record['id'], $this->selected)) {
            $this->selected[] = $record['id'];
        }

        return $record;
    }

    public function render()
    {
        $categories = app(CatalogLookupQuery::class)->categories(auth()->user());

        return view('livewire.components.book-manager.add-category-multi-select', [
            'categories' => $categories,
        ]);
    }
}
