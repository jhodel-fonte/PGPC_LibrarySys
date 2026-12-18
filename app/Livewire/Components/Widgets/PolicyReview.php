<?php

namespace App\Livewire\Components\Widgets;

use App\Services\PolicyAcknowledgement;
use Livewire\Component;

class PolicyReview extends Component
{
    public $policiesToReview = [];

    public $termsAcknowledged = false;

    public $privacyAcknowledged = false;

    public $cookieAcknowledged = false;

    public function mount(): void
    {
        abort_unless(auth()->user(), 403);
        $this->policiesToReview = app(PolicyAcknowledgement::class)->pending(auth()->user());
        if (! $this->policiesToReview) {
            $this->redirect(route('dashboard'), navigate: true);
        }
    }

    public function acknowledge()
    {
        app(PolicyAcknowledgement::class)->acknowledge(auth()->user(), ['terms' => $this->termsAcknowledged, 'privacy' => $this->privacyAcknowledged, 'cookie' => $this->cookieAcknowledged]);

        return redirect()->intended(route('dashboard'));
    }

    public function render()
    {
        return view('livewire.components.widgets.policy-review')->layout('layouts.guest');
    }
}
