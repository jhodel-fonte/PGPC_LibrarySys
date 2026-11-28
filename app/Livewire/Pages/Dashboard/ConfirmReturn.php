<?php

namespace App\Livewire\Pages\Dashboard;

use Livewire\Component;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use App\Models\Student;
use App\Notifications\Alerts;
use App\Models\BorrowingTransaction;
use App\Models\Book;
use App\Models\BookCondition;
use App\Models\Librarian;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

use App\Services\EmployeeRoleService;

#[Layout('livewire.layouts.admin', ['title' => 'Circulation Desk', 'subpage' => 'Confirm Return', 'activepageRoute' => 'admin.circulation-desk.index'])]
class ConfirmReturn extends Component
{
    public $studentId;
    public $transactionIds = [];
    public $student;

    // Mapped properties for display
    public $transactionsData = [];
    public array $returnConditions = [];
    public array $returnNotes = [];
    public $totalFine = 0.00;
    public $overdueCount = 0;
    public ?string $errorMessage = null;

    public function mount()
    {
        EmployeeRoleService::authorizeReturn('Unauthorized action. You do not have permission to confirm book returns.');

        $this->studentId = session('confirm_return_student_id');
        $this->transactionIds = session('confirm_return_transaction_ids', []);

        $prefix = EmployeeRoleService::getRoutePrefix();

        if (!$this->studentId || empty($this->transactionIds)) {
            return $this->redirect(route($prefix . 'circulation-desk.return'), navigate: true);
        }

        $this->student = Student::with('libraryStatus')->find($this->studentId);
        if (!$this->student) {
            return $this->redirect(route($prefix . 'circulation-desk.return'), navigate: true);
        }

        $transactions = BorrowingTransaction::with([
            'book' => fn ($q) => $q->withTrashed(),
            'book.bookDetail' => fn ($q) => $q->withTrashed(),
            'book.bookDetail.bookData',
            'book.bookDetail.bookData.authors',
            'issuedCondition'
        ])->where('school_id', $this->studentId)->whereNull('return_date')->whereNull('lost_at')->whereIn('id', $this->transactionIds)->get();

        $this->totalFine = 0.00;
        $this->overdueCount = 0;
        $this->transactionsData = [];

        foreach ($transactions as $t) {
            $book = $t->book;
            $detail = $book ? $book->bookDetail : null;
            $data = $detail ? $detail->bookData : null;

            $authorName = 'Unknown Author';
            if ($data && $data->authors->isNotEmpty()) {
                $authorName = $data->authors->map(function($a) {
                    return trim($a->first_name . ' ' . $a->last_name);
                })->implode(', ');
            }

            $overdueDays = $this->getOverdueDays($t->due_date);
            $fineAmount = $t->isInsideLibrary() ? 0 : $this->getFineAmount($t->due_date, $detail);

            if ($t->due_date && $t->due_date->isPast()) {
                $this->overdueCount++;
            }
            if ($fineAmount > 0) {
                $this->totalFine += $fineAmount;
            }

            $this->transactionsData[] = [
                'id' => $t->id,
                'title' => $data ? $data->book_title : 'Unknown Book',
                'author' => $authorName,
                'accession' => $book ? $book->accession_number : 'N/A',
                'issued_condition' => $t->issuedCondition?->status ?? 'Not recorded',
                'cover_image' => $detail ? $detail->cover_image : null,
                'cover_url' => $detail ? $detail->cover_url : null,
                'issued_date' => $t->issued_date?->format('M d, Y') ?? 'N/A',
                'due_date' => $t->due_date?->copy()->setTimezone('Asia/Manila')->format('M d, Y') ?? 'N/A',
                'due_time' => $t->due_date?->copy()->setTimezone('Asia/Manila')->format('h:i A'),
                'overdue_days' => $overdueDays,
                'fine_amount' => $fineAmount,
            ];
        }
    }

    public function getOverdueDays($dueDate)
    {
        return app(\App\Services\FineService::class)->overdueDays($dueDate);
    }

    public function getFineAmount($dueDate, ?\App\Models\BookDetail $detail = null)
    {
        return app(\App\Services\FineService::class)->overdueAmount($dueDate, $detail);
    }

    public function confirmReturn()
    {
        EmployeeRoleService::authorizeReturn('Unauthorized action. You do not have permission to confirm book returns.');
        $this->errorMessage = null;
        $prefix = EmployeeRoleService::getRoutePrefix();
        $returnUrl = route($prefix . 'circulation-desk.return');

        if (empty($this->transactionIds)) {
            return $this->redirect($returnUrl, navigate: true);
        }

        $conditions = BookCondition::whereIn('status', ['New', 'Good', 'Fair', 'Damaged'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->validate([
            'returnConditions' => ['required', 'array'],
            'returnConditions.*' => ['required', 'integer', \Illuminate\Validation\Rule::in($conditions)],
            'returnNotes' => ['array'],
            'returnNotes.*' => ['nullable', 'string', 'max:500'],
        ]);
        foreach ($this->transactionIds as $id) {
            if (! isset($this->returnConditions[$id]) || ! in_array((int) $this->returnConditions[$id], $conditions, true)) {
                $this->addError('returnConditions.'.$id, 'Select a valid return condition.');
                return;
            }
        }
        $damagedId = BookCondition::where('status', 'Damaged')->value('id');
        foreach ($this->transactionIds as $id) {
            if ((int) $this->returnConditions[$id] === (int) $damagedId && blank(trim($this->returnNotes[$id] ?? ''))) {
                $this->addError('returnNotes.'.$id, 'Describe the observed damage.');
                return;
            }
        }

        try {
            app(\App\Services\CirculationService::class)->returnBooks(auth()->user(), (int) $this->studentId, $this->transactionIds, $this->returnConditions, $this->returnNotes);
        } catch (\DomainException $e) {
            $this->errorMessage = $e->getMessage();
            $this->dispatch('return-failed', message: $this->errorMessage);
            return;
        } catch (\Throwable $e) {
            Log::error('Return processing failed', ['exception' => $e]);
            $this->errorMessage = 'The return could not be completed. No changes were saved. Please try again or contact the system administrator.';
            $this->dispatch('return-failed', message: $this->errorMessage);
            return;
        }

        // Clean up temporary session data
        session()->forget(['confirm_return_student_id', 'confirm_return_transaction_ids']);

        // Flash message
        session()->flash('success_message', 'Books returned and transaction confirmed successfully!');

        // Dispatch return-completed event to show the frontend countdown success modal
        $this->dispatch('return-completed', redirectUrl: $returnUrl);
    }

    public function render()
    {
        $prefix = EmployeeRoleService::getRoutePrefix();
        return view('livewire.pages.dashboard.confirm-return', [
            'returnUrl' => route($prefix . 'circulation-desk.return'),
            'conditions' => BookCondition::whereIn('status', ['New', 'Good', 'Fair', 'Damaged'])->orderBy('id')->get(),
        ]);
    }
}
