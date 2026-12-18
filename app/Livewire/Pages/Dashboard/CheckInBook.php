<?php

namespace App\Livewire\Pages\Dashboard;

use App\Models\Book;
use App\Models\Student;
use App\Queries\CirculationLookupQuery;
use App\Services\EmployeeRoleService;
use App\Services\FineService;
use App\Services\LostBookService;
use App\Services\ReservationWaitlistService;
use Carbon\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Component;

#[Layout('livewire.layouts.admin', ['title' => 'Circulation Desk', 'subpage' => 'Return Items', 'activepageRoute' => 'admin.circulation-desk.index'])]
class CheckInBook extends Component
{
    public $scannedMember = null;

    public $borrowedBooks = [];

    public $returnedBooks = [];

    public $lastReturnedBook = null;

    public $errorMessage = '';

    public array $lostNotes = [];

    public array $resolutionNotes = [];

    public array $recoveredConditions = [];

    public ?int $lostModalLoanId = null;

    public string $lostModalMode = '';

    public string $lostModalError = '';

    public $showConfirmChangeMember = false;

    public $pendingStudentId = null;

    public $pendingStudentName = '';

    public $stats = [
        'total' => 0,
        'returned' => 0,
        'remaining' => 0,
        'overdue' => 0,
        'total_fine' => 0.00,
        'return_date' => '',
    ];

    public function mount()
    {
        EmployeeRoleService::authorizeReturn('Unauthorized action. You do not have permission to process item returns.');

        $this->updateStats();

        $loanId = request()->query('loan');
        if ($loanId !== null) {
            $loan = is_scalar($loanId) && ctype_digit((string) $loanId)
                ? $this->readQuery()->activeLoan((int) $loanId)
                : null;
            if ($loan?->student && $loan->student->account) {
                $this->loadMember($loan->student);
                if ($loan->lost_at) {
                    $this->openLostCase($loan->id);
                }
            } else {
                $this->errorMessage = 'This active loan or its student could not be found. Search for the member to continue.';
            }
        }
    }

    public function getQrConfig()
    {
        return config('settings', []);
    }

    protected function normalizeCode($code): string
    {
        if (! is_string($code) && ! is_numeric($code)) {
            return '';
        }

        $code = (string) $code;
        // Strip scanner non-printable characters, carriage returns, newlines, tabs
        $code = trim(preg_replace('/[\r\n\t\x00-\x1F\x7F]+/u', '', $code));

        if ($code === '') {
            return '';
        }

        // Handle JSON payloads (e.g. from QR codes: {"id":"...", ...} or {"school_id_number":"..."})
        if ((str_starts_with($code, '{') && str_ends_with($code, '}')) || (str_starts_with($code, '[') && str_ends_with($code, ']'))) {
            $decoded = json_decode($code, true);
            if (is_array($decoded)) {
                $candidate = $decoded['school_id_number']
                    ?? $decoded['student_id']
                    ?? $decoded['accession_number']
                    ?? $decoded['code']
                    ?? $decoded['isbn']
                    ?? $decoded['value']
                    ?? $decoded['id']
                    ?? null;
                if ($candidate && (is_string($candidate) || is_numeric($candidate))) {
                    $code = trim((string) $candidate);
                }
            }
        }

        // Handle URLs (e.g. OPAC book details: http://.../opac/book/detail/9780132350884 or .../student/2023-0001)
        if (filter_var($code, FILTER_VALIDATE_URL) || preg_match('#^https?://#i', $code)) {
            $path = parse_url($code, PHP_URL_PATH);
            if ($path) {
                $segments = array_values(array_filter(explode('/', trim($path, '/'))));
                if (! empty($segments)) {
                    $code = end($segments);
                }
            }
        }

        // Strip surrounding quotes or delimiters
        $code = trim($code, "\"'` \t\n\r");

        return $code;
    }

    protected function findStudent(string $code): ?Student
    {
        return $this->readQuery()->student($code);
    }

    protected function findBook(string $code, array $preferredBookIds = []): ?Book
    {
        return $this->readQuery()->returnCopy($code, $preferredBookIds);
    }

    #[On('search-code')]
    public function handleSearchCode($code)
    {
        $this->errorMessage = ''; // Clear previous error

        $code = $this->normalizeCode($code);
        if (empty($code)) {
            return;
        }

        // 1. Check if the code matches a member ID (Student table)
        $student = $this->findStudent($code);

        if ($student) {
            if ($this->scannedMember && ! empty($this->returnedBooks) && $this->scannedMember['id'] !== $student->id) {
                $this->pendingStudentId = $student->id;
                $this->pendingStudentName = trim($student->first_name.' '.($student->middle_name ? $student->middle_name.' ' : '').$student->last_name);
                $this->showConfirmChangeMember = true;
                $this->dispatch('clear-search-input');

                return;
            }
            $this->loadMember($student);
            $this->dispatch('clear-search-input');

            return;
        }

        // 2. Check if the code matches a book accession number, code, or ISBN
        $borrowedIds = array_filter(array_column($this->borrowedBooks, 'book_id'));
        $book = $this->findBook($code, $borrowedIds);

        if ($book) {
            $normalized = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $code));
            $copyCodes = array_filter([$book->accession_number, $book->code]);
            if ($book->status === 'lost' && collect($copyCodes)->contains(fn ($value) => strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $value)) === $normalized)) {
                $loan = $this->readQuery()->lostLoanForCopy($book->id);
                if (! $loan || ! $loan->student) {
                    $this->errorMessage = 'No recoverable lost-book case was found for this copy.';
                } elseif ($this->scannedMember && $this->scannedMember['id'] !== $loan->school_id) {
                    $this->errorMessage = 'This lost copy belongs to another student. Change student before recording recovery.';
                } else {
                    if (! $this->scannedMember) {
                        $this->loadMember($loan->student);
                    }
                    $this->openLostCase($loan->id, true);
                }
                $this->dispatch('clear-search-input');

                return;
            }
            $this->processBookReturn($book);
            $this->dispatch('clear-search-input');

            return;
        }

        // 3. Fallback: If it matches a member ID format but wasn't found in DB,
        // we still display their information on the side card as "Unregistered Member"
        $isMemberFormat = false;
        $config = $this->getQrConfig();
        if (! empty($config['accepted_formats'])) {
            $memberConf = $config['accepted_formats']['member'] ?? [];
            if (! empty($memberConf['patterns'])) {
                foreach ($memberConf['patterns'] as $pattern) {
                    if (@preg_match('/'.str_replace('/', '\/', $pattern).'/i', $code)) {
                        $isMemberFormat = true;
                        break;
                    }
                }
            }
        } else {
            $isMemberFormat = preg_match('/^(?:LIB-|SA-|20\d{2}-)/i', $code);
        }

        if ($isMemberFormat) {
            if ($this->scannedMember && ! empty($this->returnedBooks)) {
                $this->pendingStudentId = 'unregistered';
                $this->pendingStudentName = "Unregistered Member ($code)";
                $this->showConfirmChangeMember = true;
                $this->dispatch('clear-search-input');

                return;
            }
            $this->scannedMember = [
                'id' => null,
                'name' => 'Unregistered Member',
                'school_id' => $code,
                'course' => 'Not Registered',
                'status' => 'Inactive',
            ];
            $this->borrowedBooks = [];
            $this->updateStats();
            $this->errorMessage = 'This member ID is not registered in the database.';
            $this->dispatch('clear-search-input');

            return;
        }

        // Set standard error message for unrecognized inputs
        $this->errorMessage = 'No student profile or borrowed book found matching code: "'.$code.'"';
        $this->dispatch('clear-search-input');
    }

    public function loadMember($student)
    {
        $this->errorMessage = '';
        $this->scannedMember = [
            'id' => $student->id,
            'name' => trim($student->first_name.' '.($student->middle_name ? $student->middle_name.' ' : '').$student->last_name),
            'school_id' => $student->school_id_number,
            'course' => trim(($student->program ?? '').' - '.($student->year_level ?? '')),
            'status' => $student->libraryStatus ? $student->libraryStatus->status : 'Active',
            'reservations_blocked' => (bool) $student->account?->reservations_blocked,
        ];

        // Fetch their currently borrowed books (not yet returned)
        $transactions = $this->readQuery()->activeLoans($student->id);

        $this->borrowedBooks = $transactions->map(function ($t) {
            $book = $t->book;
            $detail = $book ? $book->bookDetail : null;
            $data = $detail ? $detail->bookData : null;
            $authorName = 'Unknown Author';
            if ($data && $data->authors->isNotEmpty()) {
                $authorName = $data->authors->map(function ($a) {
                    return trim($a->first_name.' '.$a->last_name);
                })->implode(', ');
            }

            $categoryName = 'General';
            if ($data && $data->categories && $data->categories->isNotEmpty()) {
                $categoryName = $data->categories->first()->name;
            }

            $isPendingReturn = $book ? in_array($book->id, $this->returnedBooks) : false;

            // Check if overdue
            $isOverdue = false;
            $overdueDays = 0;
            if ($t->due_date && Carbon::now()->isAfter($t->due_date)) {
                $isOverdue = true;
                $overdueDays = app(FineService::class)->overdueDays($t->due_date);
            }

            return [
                'transaction_id' => $t->id,
                'book_id' => $book ? $book->id : null,
                'book' => $data ? $data->book_title : 'Unknown Book',
                'item_type' => $detail?->catalog_kind ?: 'book',
                'author' => $authorName,
                'category' => $categoryName,
                'isbn' => $detail ? ($detail->isbn ?: 'N/A') : 'N/A',
                'cover_url' => $detail ? $detail->cover_url : null,
                'accession' => $book ? $book->accession_number : 'N/A',
                'call_number' => $detail ? $detail->call_number : 'N/A',
                'code' => $data ? ($data->subtitle ?: 'BOOK') : 'BOOK',
                'borrowed_on' => $t->issued_date?->format('M d, Y') ?? 'N/A',
                'due_date' => $t->due_date?->format('M d, Y') ?? 'N/A',
                'status' => $isPendingReturn ? 'Returned' : ($isOverdue ? 'Overdue' : 'Borrowed'),
                'is_overdue' => $isOverdue,
                'overdue_days' => $overdueDays,
            ];
        })->toArray();

        $this->updateStats();
    }

    #[On('return-book')]
    public function returnBookByAccession($accession)
    {
        $this->errorMessage = '';
        $accession = $this->normalizeCode($accession ?? '');
        if (empty($accession) || $accession === 'N/A') {
            return;
        }

        $borrowedIds = array_filter(array_column($this->borrowedBooks, 'book_id'));
        $book = $this->findBook($accession, $borrowedIds);

        if ($book) {
            $this->processBookReturn($book);
        } else {
            $this->errorMessage = 'Item with code/accession "'.$accession.'" could not be found.';
        }
    }

    #[On('select-table-book')]
    public function selectTableBook($accession)
    {
        $this->errorMessage = '';
        $accession = trim($accession ?? '');
        if (empty($accession) || $accession === 'N/A') {
            return;
        }

        $item = collect($this->borrowedBooks)->firstWhere('accession', $accession);
        if ($item) {
            $isPendingReturn = ! empty($item['book_id']) ? in_array($item['book_id'], $this->returnedBooks) : false;

            $this->lastReturnedBook = [
                'book_id' => $item['book_id'],
                'title' => $item['book'],
                'author' => $item['author'],
                'category' => $item['category'] ?? 'General',
                'isbn' => $item['isbn'] ?? 'N/A',
                'cover_url' => $item['cover_url'] ?? null,
                'accession' => $item['accession'],
                'call_number' => $item['call_number'] ?? 'N/A',
                'code' => $item['code'] ?? 'BOOK',
                'borrowed_on' => $item['borrowed_on'],
                'due_date' => $item['due_date'],
                'is_returned' => $isPendingReturn,
            ];
        }
    }

    public function processBookReturn($book)
    {
        $this->errorMessage = '';

        // Check if book is already in the pending returned books list
        if (in_array($book->id, $this->returnedBooks)) {
            $this->errorMessage = 'Item "'.$book->accession_number.'" is already scanned for return.';

            return;
        }

        // Find active borrow transaction for this book copy (globally, so return works regardless of who is loaded)
        $transaction = $this->readQuery()->activeLoanForCopy($book->id);

        if (! $transaction) {
            $this->errorMessage = 'Item "'.$book->accession_number.'" is not currently marked as borrowed.';

            return;
        }

        // Auto load/switch member to the student who borrowed this book
        if (! $this->scannedMember) {
            if ($transaction->student) {
                $this->returnedBooks = []; // Reset queue for new student session
                $this->loadMember($transaction->student);
            }
        } elseif ($this->scannedMember['id'] !== $transaction->school_id) {
            $this->errorMessage = 'This item was borrowed by another student.';

            return;
        }

        // Add to returned books in temporary queue
        $this->returnedBooks[] = $book->id;

        // Get details of the returned book
        $detail = $book->bookDetail;
        $data = $detail ? $detail->bookData : null;
        $authorName = 'Unknown Author';
        if ($data && $data->authors->isNotEmpty()) {
            $authorName = $data->authors->map(function ($a) {
                return trim($a->first_name.' '.$a->last_name);
            })->implode(', ');
        }

        $categoryName = 'General';
        if ($data && $data->categories && $data->categories->isNotEmpty()) {
            $categoryName = $data->categories->first()->name;
        }

        $this->lastReturnedBook = [
            'book_id' => $book->id,
            'title' => $data ? $data->book_title : 'Unknown Book',
            'author' => $authorName,
            'category' => $categoryName,
            'isbn' => $detail ? ($detail->isbn ?: 'N/A') : 'N/A',
            'cover_url' => $detail ? $detail->cover_url : null,
            'accession' => $book->accession_number,
            'call_number' => $detail ? $detail->call_number : 'N/A',
            'code' => $data ? ($data->subtitle ?: 'BOOK') : 'BOOK',
            'borrowed_on' => $transaction->issued_date?->format('M d, Y') ?? 'N/A',
            'due_date' => $transaction->due_date?->format('M d, Y') ?? 'N/A',
            'is_returned' => true,
        ];

        // Re-load the member to update their borrowed books list
        $studentModel = $this->readQuery()->studentById($this->scannedMember['id']);
        if ($studentModel) {
            $this->loadMember($studentModel);
        }

        $this->dispatch('clear-search-input');
    }

    #[On('undo-return')]
    public function undoReturn($accession = null, $accessionNumber = null)
    {
        $this->errorMessage = '';
        $targetAccession = $this->normalizeCode($accession ?? $accessionNumber ?? '');
        if (empty($targetAccession)) {
            return;
        }

        $book = $this->findBook($targetAccession);
        if ($book) {
            // Update lastReturnedBook state if it matches
            if ($this->lastReturnedBook && ($this->lastReturnedBook['book_id'] === $book->id || ($this->lastReturnedBook['accession'] ?? '') === $book->accession_number)) {
                $this->lastReturnedBook['is_returned'] = false;
            }

            // Remove from temporary list
            $this->returnedBooks = array_values(array_diff($this->returnedBooks, [$book->id]));

            // Re-load member
            if ($this->scannedMember && ! empty($this->scannedMember['id'])) {
                $studentModel = $this->readQuery()->studentById($this->scannedMember['id']);
                if ($studentModel) {
                    $this->loadMember($studentModel);
                }
            }
        }
    }

    public function reviewReturn()
    {
        EmployeeRoleService::authorizeReturn('Unauthorized action. You do not have permission to process item returns.');
        if (! $this->scannedMember || empty($this->returnedBooks)) {
            return;
        }

        // Get the transaction IDs corresponding to the book IDs in our returnedBooks queue
        $transactionIds = $this->readQuery()->returnTransactionIds($this->returnedBooks, $this->scannedMember['id']);

        if (count($transactionIds) !== count(array_unique($this->returnedBooks))) {
            $this->errorMessage = 'Some selected items are no longer borrowed by this student. Refresh the student record and scan them again.';

            return;
        }

        // Save session data
        session([
            'confirm_return_student_id' => $this->scannedMember['id'],
            'confirm_return_transaction_ids' => $transactionIds,
        ]);

        // Redirect to confirm return page
        $prefix = EmployeeRoleService::getRoutePrefix();

        return $this->redirect(route($prefix.'circulation-desk.return.confirm'), navigate: true);
    }

    public function clearMember()
    {
        $this->errorMessage = '';
        $this->scannedMember = null;
        $this->borrowedBooks = [];
        $this->returnedBooks = [];
        $this->lastReturnedBook = null;
        $this->updateStats();
    }

    public function updateStats()
    {
        if (! $this->scannedMember) {
            $this->stats = [
                'total' => 0,
                'returned' => 0,
                'remaining' => 0,
                'overdue' => 0,
                'total_fine' => 0.00,
                'return_date' => Carbon::now()->format('M d, Y'),
            ];

            return;
        }

        $studentId = $this->scannedMember['id'] ?? null;

        $totalBorrowed = 0;
        $overdueCount = 0;
        $totalFine = 0.00;

        if ($studentId) {
            // Count active borrowed books in database (which includes the ones in returnedBooks queue)
            $totalBorrowed = $this->readQuery()->activeLoanCount($studentId);

            // Get overdue transactions in database
            $overdueTransactions = $this->readQuery()->overdueLoans($studentId);

            // Count only those that are not yet scanned in returnedBooks queue
            foreach ($overdueTransactions as $ot) {
                if (! in_array($ot->book_id, $this->returnedBooks)) {
                    $overdueCount++;
                } else {
                    // For the books that ARE scanned, calculate their fine
                    $due = Carbon::parse($ot->due_date);
                    if ($due->isPast() && ! $ot->isInsideLibrary()) {
                        $totalFine += app(FineService::class)->overdueAmount($due, $ot->book?->bookDetail);
                    }
                }
            }
        }

        $returnedCount = count($this->returnedBooks);

        $this->stats = [
            'total' => $totalBorrowed,
            'returned' => $returnedCount,
            'remaining' => max(0, $totalBorrowed - $returnedCount),
            'overdue' => $overdueCount,
            'total_fine' => $totalFine,
            'return_date' => Carbon::now()->format('M d, Y'),
        ];
    }

    // public function showAlert()
    // {
    //     $this->dispatch('open-modal',
    //         title: 'Delete Borrow Transaction',
    //         message: 'This action is permanent and cannot be undone.',
    //         type: 'warning',
    //         options: [
    //             'confirmButtonText' => 'Delete Now',
    //             'cancelButtonText' => 'Cancel',
    //             'confirmEvent' => 'delete-transaction-id',
    //             'confirmParams' => ['id' => 1]
    //         ]
    //     );
    // }

    public function confirmChangeMember()
    {
        $this->showConfirmChangeMember = false;
        $this->returnedBooks = []; // Reset queue for new student session
        $this->lastReturnedBook = null;

        if ($this->pendingStudentId === 'unregistered') {
            $code = str_replace('Unregistered Member (', '', $this->pendingStudentName);
            $code = rtrim($code, ')');

            $this->scannedMember = [
                'id' => null,
                'name' => 'Unregistered Member',
                'school_id' => $code,
                'course' => 'Not Registered',
                'status' => 'Inactive',
            ];
            $this->borrowedBooks = [];
            $this->updateStats();
            $this->errorMessage = 'This member ID is not registered in the database.';
        } else {
            $student = $this->readQuery()->studentById($this->pendingStudentId);
            if ($student) {
                $this->loadMember($student);
            }
        }

        $this->pendingStudentId = null;
        $this->pendingStudentName = '';
    }

    public function cancelChangeMember()
    {
        $this->showConfirmChangeMember = false;
        $this->pendingStudentId = null;
        $this->pendingStudentName = '';
        $this->errorMessage = 'Change student operation was cancelled. Scanned returns preserved.';
    }

    #[On('report-lost')]
    public function openLostReport(int $loanId): void
    {
        EmployeeRoleService::authorizeReturn();
        $this->readQuery()->loan($loanId, (int) ($this->scannedMember['id'] ?? 0), true, false);
        $this->lostModalLoanId = $loanId;
        $this->lostModalMode = 'report';
        $this->lostModalError = '';
    }

    public function openLostCase(int $loanId, bool $found = false): void
    {
        EmployeeRoleService::authorizeReturn();
        $loan = $this->readQuery()->loan($loanId, (int) ($this->scannedMember['id'] ?? 0), true, true);
        $this->lostModalLoanId = $loanId;
        $this->lostModalMode = $found || $loan->lost_resolved_at ? 'found' : 'resolve';
        unset($this->recoveredConditions[$loanId]);
        $this->lostModalError = '';
    }

    public function closeLostModal(): void
    {
        $this->lostModalLoanId = null;
        $this->lostModalMode = '';
        $this->lostModalError = '';
    }

    public function reportLost(int $loanId): void
    {
        EmployeeRoleService::authorizeReturn();
        try {
            $student = $this->readQuery()->studentById($this->scannedMember['id'] ?? null) ?? throw new \DomainException('Student not found.');
            $librarian = auth()->user()?->librarian ?? throw new \DomainException('A librarian profile is required.');
            $bookId = $this->readQuery()->loan($loanId, (int) $student->id, true)->book_id;
            if (in_array($bookId, $this->returnedBooks)) {
                throw new \DomainException('Remove this copy from the return queue before reporting it lost.');
            }
            $outcomes = app(LostBookService::class)->report($student->id, $loanId, auth()->user(), $this->lostNotes[$loanId] ?? '');
            $this->closeLostModal();
            $this->loadMember($student);
            $this->errorMessage = 'The book was reported lost. Borrowing is blocked until the case is resolved.'
                .(in_array('reassigned', $outcomes, true) ? ' Affected reservation(s) were reassigned.' : '')
                .(in_array('waitlisted', $outcomes, true) ? ' Affected reservation(s) were moved to the waitlist.' : '')
                .(in_array('followup', $outcomes, true) ? ' Staff follow-up is required for a reservation with no linked student account.' : '');
        } catch (\Throwable $e) {
            report($e);
            $this->errorMessage = $e instanceof \DomainException ? $e->getMessage() : 'The lost report could not be saved. Please review the loan and try again.';
            $this->lostModalError = $this->errorMessage;
        }
    }

    public function resolveLost(int $loanId): void
    {
        EmployeeRoleService::authorizeReturn();
        try {
            $student = $this->readQuery()->studentById($this->scannedMember['id'] ?? null) ?? throw new \DomainException('Student not found.');
            $librarian = auth()->user()?->librarian ?? throw new \DomainException('A librarian profile is required.');
            $condition = $this->recoveredConditions[$loanId] ?? '';
            if ($this->lostModalMode === 'found' && $condition === '') {
                throw new \DomainException('Select the recovered book condition.');
            }
            app(LostBookService::class)->resolve($student->id, $loanId, auth()->user(), $this->resolutionNotes[$loanId] ?? '', $condition === '' ? null : (int) $condition);
            $this->closeLostModal();
            $this->loadMember($student);
            $this->errorMessage = 'The lost-book case was updated.';
        } catch (\Throwable $e) {
            report($e);
            $this->errorMessage = $e instanceof \DomainException ? $e->getMessage() : 'The case could not be updated. Please review it and try again.';
            $this->lostModalError = $this->errorMessage;
        }
    }

    public function reopenWaitlist(int $loanId): void
    {
        EmployeeRoleService::authorizeReturn();
        try {
            $loan = $this->readQuery()->loan($loanId, (int) ($this->scannedMember['id'] ?? 0), true, true);
            app(ReservationWaitlistService::class)->reopen(auth()->user(), $loan->book->book_detail_id);
            $this->errorMessage = 'The waitlist was reopened.';
        } catch (\Throwable $e) {
            report($e);
            $this->errorMessage = $e instanceof \DomainException ? $e->getMessage() : 'The waitlist could not be reopened.';
        }
    }

    public function render()
    {
        $lostLoans = empty($this->scannedMember['id']) ? collect() : $this->readQuery()->lostLoans($this->scannedMember['id']);
        $modalLoan = $this->lostModalLoanId ? $this->readQuery()->loan($this->lostModalLoanId, (int) ($this->scannedMember['id'] ?? 0)) : null;

        return view('livewire.pages.dashboard.check-in-book', [
            'lostLoans' => $lostLoans,
            'modalLoan' => $modalLoan,
            'modalReservationCount' => $this->lostModalMode === 'report' && $modalLoan?->book ? $this->readQuery()->copyReservationCount($modalLoan->book->id) : 0,
            'recoveryConditions' => $this->readQuery()->recoveryConditions(),
        ]);
    }

    private function readQuery(): CirculationLookupQuery
    {
        return new CirculationLookupQuery(auth()->user());
    }
}
