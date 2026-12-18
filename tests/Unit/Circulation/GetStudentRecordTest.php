<?php

namespace Tests\Unit\Circulation;

use App\Models\Account;
use App\Models\LibraryStatus;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GetStudentRecordTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_retrieve_student_record_by_school_id_number(): void
    {
        LibraryStatus::firstOrCreate(['id' => 1], ['status' => 'Active']);

        $student = Student::create([
            'account_id' => Account::factory()->create()->id,
            'school_id_number' => '2026-9999',
            'first_name' => 'Jane',
            'last_name' => 'Smith',
            'library_status_id' => 1,
            'program' => 'BSIS',
            'year_level' => '3',
        ]);

        $retrieved = Student::where('school_id_number', '2026-9999')->first();

        $this->assertNotNull($retrieved);
        $this->assertEquals('Jane', $retrieved->first_name);
        $this->assertEquals('Smith', $retrieved->last_name);
    }
}
