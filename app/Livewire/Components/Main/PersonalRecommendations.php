<?php

namespace App\Livewire\Components\Main;

use Livewire\Attributes\Locked;
use Livewire\Component;

class PersonalRecommendations extends Component
{
    #[Locked]
    public ?int $bookDetailId = null;

    public bool $loaded = false;

    public array $books = [];

    public function mount(?int $bookDetailId = null): void
    {
        $this->bookDetailId = $bookDetailId;
    }

    public function loadRecommendations(): void
    {
        $result = app(\App\Services\PersonalRecommendations::class)->load(auth()->user(), $this->bookDetailId);
        $this->books = $result['books'];
        if ($result['response']) {
            $this->dispatch('ml-recommendation-response', response: $result['response']);
        }
        $this->loaded = true;
    }

    public function render()
    {
        return view('livewire.components.main.personal-recommendations');
    }
}
