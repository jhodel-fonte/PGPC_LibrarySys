<?php

namespace App\Livewire\Pages\Dashboard;

use App\Models\Fine;
use App\Queries\FinePaymentQuery;
use App\Services\EmployeeRoleService;
use App\Services\FineService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('livewire.layouts.admin', ['title' => 'Circulation Desk', 'subpage' => 'Process Fine Payment', 'activepageRoute' => 'admin.circulation-desk.index'])]
class ProcessFinePayment extends Component
{
    use WithPagination;

    public string $search = '';

    public ?int $studentId = null;

    public ?int $fineId = null;

    public string $paymentDate = '';

    public string $receiptNumber = '';

    public bool $reviewing = false;

    public ?string $success = null;

    public function mount(): void
    {
        abort_unless(EmployeeRoleService::canManageFines(), 403);
        $this->paymentDate = now('Asia/Manila')->toDateString();
        $this->studentId = request()->integer('student') ?: null;
        $this->fineId = request()->integer('fine') ?: null;
    }

    public function selectStudent(int $id): void
    {
        abort_unless(EmployeeRoleService::canManageFines(), 403);
        $this->studentId = app(FinePaymentQuery::class)->student(auth()->user(), $id)->id;
        $this->resetPage('payment_loans');
        $this->resetPage('payment_fines');
        $this->fineId = null;
        $this->receiptNumber = '';
        $this->reviewing = false;
        $this->resetValidation();
        $this->search = '';
        $this->success = null;
    }

    #[On('code-scanned')]
    public function scanStudent($code, $scanId = null): void
    {
        try {
            abort_unless(EmployeeRoleService::canManageFines(), 403);
            $this->resetValidation('scan');
            if (! is_string($code) && ! is_numeric($code)) {
                $this->addError('scan', 'The scanned code is invalid. Try again or search for the student.');

                return;
            }
            $code = trim((string) $code);
            $student = app(FinePaymentQuery::class)->studentByCode(auth()->user(), $code);
            if (! $student) {
                $this->addError('scan', 'No student matches this QR code. Try again or search for the student.');

                return;
            }
            $this->selectStudent($student->id);
            $this->dispatch('student-qr-selected');
        } finally {
            if ($scanId !== null) {
                $this->dispatch('scan-lookup-completed', scanId: $scanId, message: $this->getErrorBag()->first('scan') ?: 'Student recognized.', success: ! $this->getErrorBag()->has('scan'));
            }
        }
    }

    private function selectedFine(): Fine
    {
        return app(FinePaymentQuery::class)->selectedFine(auth()->user(), $this->studentId, $this->fineId);
    }

    private function validatePayment(): array
    {
        $this->receiptNumber = trim($this->receiptNumber);
        $this->validate([
            'studentId' => 'required|integer',
            'fineId' => 'required|integer',
            'paymentDate' => 'required|date_format:Y-m-d|before_or_equal:'.now('Asia/Manila')->toDateString(),
            'receiptNumber' => 'required|string|max:255',
        ], ['fineId.required' => 'Select a fine to process.']);

        return app(FineService::class)->paymentCalculation($this->selectedFine(), $this->paymentDate);
    }

    public function review(): void
    {
        abort_unless(EmployeeRoleService::canManageFines(), 403);
        try {
            $this->validatePayment();
            $this->reviewing = true;
        } catch (\DomainException $e) {
            $this->addError('paymentDate', $e->getMessage());
        }
    }

    public function confirm(): void
    {
        abort_unless(EmployeeRoleService::canManageFines(), 403);
        abort_unless($this->reviewing, 403);
        $librarian = auth()->user()?->librarian;
        if (! $librarian) {
            $this->addError('payment', 'A librarian profile is required to record a payment.');

            return;
        }
        try {
            $this->validatePayment();
            app(FineService::class)->confirmOverduePayment($this->fineId, $this->studentId, auth()->user(), $this->paymentDate, trim($this->receiptNumber));
            $this->reviewing = false;
            $this->fineId = null;
            $this->receiptNumber = '';
            $this->resetPage('payment_fines');
            $this->success = 'Payment recorded on '.now()->format('M d, Y').'. The fine is paid.';
        } catch (\DomainException $e) {
            $this->reviewing = false;
            $this->addError('payment', $e->getMessage());
        }
    }

    public function render()
    {
        return view('livewire.pages.dashboard.process-fine-payment', app(FinePaymentQuery::class)->data(auth()->user(), $this->studentId, $this->search, $this->paymentDate, $this->fineId));
    }
}
