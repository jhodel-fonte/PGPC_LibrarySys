<?php

namespace App\Livewire\Pages\Student;

use App\Queries\StudentDashboardQuery;
use App\Services\QrCodeServices;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('livewire.layouts.admin', ['title' => 'Dashboard'])]
class Dashboard extends Component
{
    public function render()
    {
        $user = Auth::user();

        $student = $user?->student;
        $studentId = $student?->id;
        $studentIdValue = $student?->school_id_number ?: ($student?->id ? (string) $student->id : null);

        $qrCodeSvg = null;
        if ($studentIdValue) {
            try {
                $qrCodeSvg = QrCodeServices::svg($studentIdValue);
            } catch (\Throwable $e) {
                $qrCodeSvg = null;
            }
        }

        extract(app(StudentDashboardQuery::class)->forActor($user));

        return view('livewire.pages.student.dashboard', [
            'user' => $user,
            'student' => $student,
            'studentIdValue' => $studentIdValue,
            'qrCodeSvg' => $qrCodeSvg,
            'activeLoans' => $activeLoans,
            'activeCount' => $activeCount,
            'overdueCount' => $overdueCount,
            'totalBorrowed' => $totalBorrowed,
            'unpaidFines' => $unpaidFines,
            'activeReservationsCount' => $activeReservationsCount,
            'recentTransactions' => $recentTransactions,
        ]);
    }
}
