<?php

namespace App\Console\Commands;

use App\Models\BorrowingTransaction;
use App\Notifications\Alerts;
use App\Services\AuditTrail;
use App\Services\LibrarySettings;
use App\Support\EmailUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SendDueReminders extends Command
{
    protected $signature = 'loans:send-due-reminders';

    protected $description = 'Queue advance reminders for outstanding loans';

    public function handle(): int
    {
        return AuditTrail::asSystem(fn () => $this->performHandle());
    }

    private function performHandle(): int
    {
        if (DB::connection(config('queue.connections.database.connection'))->getName() !== DB::connection()->getName()) {
            throw new \LogicException('Reminder jobs and loan markers must use the same database connection.');
        }
        $days = max(1, (int) LibrarySettings::get('notifications.due_reminder_days'));
        $now = now();

        BorrowingTransaction::query()
            ->whereNull('return_date')->whereNull('lost_at')
            ->where('due_date', '>', $now)
            ->where('due_date', '<=', $now->copy()->addDays($days)->endOfDay())
            ->orderBy('id')
            ->chunkById(100, function ($loans) use ($now, $days) {
                foreach ($loans as $loan) {
                    DB::transaction(function () use ($loan, $now, $days) {
                        $loan = BorrowingTransaction::with(['student.account', 'book.bookDetail.bookData', 'borrowType'])
                            ->lockForUpdate()->find($loan->id);
                        if (! $loan || $loan->return_date || $loan->lost_at || ! $loan->due_date ||
                            $loan->due_date->lte($now) || $loan->due_date->gt($now->copy()->addDays($days)->endOfDay()) ||
                            ($loan->due_reminder_for && $loan->due_reminder_for->equalTo($loan->due_date))) {
                            return;
                        }

                        $insideLibrary = $loan->isInsideLibrary();
                        if ($insideLibrary && $now->copy()->setTimezone('Asia/Manila')->lt(
                            $loan->due_date->copy()->setTimezone('Asia/Manila')->setTime(17, 0)
                        )) {
                            return;
                        }

                        $account = $loan->student?->account;
                        if (! $account) {
                            return;
                        }

                        $title = $loan->book?->bookDetail?->bookData?->book_title ?? 'Borrowed book';
                        $detail = $loan->book?->bookDetail;
                        $accession = $loan->book?->accession_number;
                        $dueDate = $loan->due_date->copy()->setTimezone('Asia/Manila')->format($insideLibrary ? 'M d, Y h:i A' : 'M d, Y');
                        $account->notify((new Alerts(
                            title: 'Book return reminder',
                            message: "Please return your borrowed book by {$dueDate}.",
                            type: 'warning',
                            actionUrl: EmailUrl::route('student.borrow'),
                            actionText: 'View my loans',
                            bookTitle: $title,
                            dueDate: $dueDate,
                            channels: ['database', 'mail'],
                            sendSms: true,
                            smsMessage: "PGPC Library: {$title}".($accession ? " (Accession {$accession})" : '')." is due {$dueDate}. Please return it on time.",
                            details: [
                                'Loan reference' => 'LOAN-'.str_pad((string) $loan->id, 6, '0', STR_PAD_LEFT),
                                'Accession number' => $accession,
                                'Call number' => $detail?->call_number,
                                'ISBN' => $detail?->isbn,
                                'Borrowed on' => $loan->issued_date?->format('M d, Y'),
                                'Loan type' => $loan->borrowType?->name,
                                'Due date' => $dueDate,
                                'Reminder window' => 'Due within '.$days.' days',
                            ],
                        ))->onConnection('database')->beforeCommit());
                        $loan->due_reminder_for = $loan->due_date;
                        $loan->save();
                    });
                }
            });

        return self::SUCCESS;
    }
}
