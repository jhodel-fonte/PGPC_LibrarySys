<?php

namespace App\Livewire\Components\BookManager;

use App\Queries\CatalogLookupQuery;
use App\Services\CatalogMetadata;
use Livewire\Attributes\Modelable;
use Livewire\Component;

class AddLangMultiSelect extends Component
{
    #[Modelable]
    public array $selected = [];

    public function createAndSelectLanguage(string $name): array
    {
        $record = app(CatalogMetadata::class)->create(auth()->user(), 'language', $name);
        if ($record && ! in_array($record['name'], $this->selected)) {
            $this->selected[] = $record['name'];
        }

        return $record;
    }

    public function render()
    {
        $languages = app(CatalogLookupQuery::class)->languages(auth()->user());

        return view('livewire.components.book-manager.add-lang-multi-select', [
            'languages' => $languages,
        ]);
    }
}
