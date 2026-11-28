<?php

namespace Tests\Feature\Circulation;

use App\Jobs\SendSmsJob;
use App\Models\Account;
use App\Notifications\Alerts;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DueReminderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('accounts', function (Blueprint $table) {
            $table->id(); $table->string('email')->nullable(); $table->unsignedBigInteger('role_id')->nullable(); $table->softDeletes();
        });
        Schema::create('roles', function (Blueprint $table) { $table->id(); });
        Schema::create('students', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('account_id')->nullable(); $table->string('contact_num')->nullable(); $table->softDeletes();
        });
        Schema::create('book_datas', function (Blueprint $table) { $table->id(); $table->string('book_title'); $table->softDeletes(); });
        Schema::create('book_details', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('book_data_id'); $table->softDeletes();
        });
        Schema::create('books', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('book_detail_id'); $table->softDeletes();
        });
        Schema::create('borrow_types', function (Blueprint $table) { $table->id(); $table->string('name'); });
        Schema::create('borrowing_transactions', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('book_id'); $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('borrow_type_id')->nullable();
            $table->dateTime('due_date'); $table->dateTime('return_date')->nullable(); $table->dateTime('lost_at')->nullable();
            $table->dateTime('due_reminder_for')->nullable(); $table->timestamps();
        });
        DB::table('accounts')->insert(['id' => 1, 'email' => 'student@example.com']);
        DB::table('students')->insert(['id' => 1, 'account_id' => 1, 'contact_num' => '09171234567']);
        DB::table('book_datas')->insert(['id' => 1, 'book_title' => 'Test Book']);
        DB::table('book_details')->insert(['id' => 1, 'book_data_id' => 1]);
        DB::table('books')->insert(['id' => 1, 'book_detail_id' => 1]);
        $this->travelTo(now()->startOfDay()->setHour(9));
    }

    public function test_reminders_respect_window_returns_and_due_date_changes(): void
    {
        Notification::fake();
        config(['settings.notifications.due_reminder_days' => 2]);
        foreach ([1 => 2, 2 => 3, 3 => -1, 4 => 1] as $id => $days) {
            DB::table('borrowing_transactions')->insert([
                'id' => $id, 'book_id' => 1, 'school_id' => 1,
                'due_date' => now()->addDays($days), 'return_date' => $id === 4 ? now() : null,
            ]);
        }

        $this->artisan('loans:send-due-reminders')->assertSuccessful();
        $this->artisan('loans:send-due-reminders')->assertSuccessful();
        $account = Account::findOrFail(1);
        Notification::assertSentToTimes($account, Alerts::class, 1);
        Notification::assertSentTo($account, Alerts::class, fn (Alerts $alert) =>
            $alert->bookTitle === 'Test Book' && $alert->sendSms && $alert->via($account) === ['database', 'mail', \App\Notifications\Channels\SmsChannel::class]
        );

        DB::table('borrowing_transactions')->where('id', 1)->update(['due_date' => now()->addDay()]);
        $this->artisan('loans:send-due-reminders')->assertSuccessful();
        Notification::assertSentToTimes($account, Alerts::class, 2);
    }

    public function test_serializing_an_alert_has_no_sms_side_effects_and_channel_sends_its_content(): void
    {
        Queue::fake();
        $alert = new Alerts(title: 'Book return reminder', message: 'Please return your book by Nov 01, 2026.', bookTitle: 'Test Book', sendSms: true);
        $account = Account::findOrFail(1);
        $this->assertSame('Test Book', $alert->toDatabase($account)['book_title']);
        $alert->toArray($account);
        Queue::assertNothingPushed();
        $sms = \Mockery::mock(\App\Services\SmsService::class);
        $sms->shouldReceive('send')->once()->withArgs(fn ($phone, $message) =>
            $phone === '09171234567' && str_contains($message, 'Test Book') && str_contains($message, 'Nov 01, 2026'))
            ->andReturn(['success' => true]);
        $this->app->instance(\App\Services\SmsService::class, $sms);
        (new \App\Notifications\Channels\SmsChannel())->send($account, $alert);
    }

    public function test_inside_library_reminder_is_sent_once_at_five_pm_manila(): void
    {
        Notification::fake();
        DB::table('borrow_types')->insert(['id' => 2, 'name' => 'Room Use Only']);
        $this->travelTo(\Carbon\Carbon::parse('2026-10-30 16:59', 'Asia/Manila'));
        DB::table('borrowing_transactions')->insert([
            'id' => 10, 'book_id' => 1, 'school_id' => 1, 'borrow_type_id' => 2,
            'due_date' => now()->setTimezone('Asia/Manila')->setTime(19, 0)->setTimezone(config('app.timezone')),
        ]);
        $this->artisan('loans:send-due-reminders')->assertSuccessful();
        Notification::assertNothingSent();
        $this->travelTo(\Carbon\Carbon::parse('2026-10-30 17:00', 'Asia/Manila'));
        $this->artisan('loans:send-due-reminders')->assertSuccessful();
        $this->artisan('loans:send-due-reminders')->assertSuccessful();
        Notification::assertSentToTimes(Account::findOrFail(1), Alerts::class, 1);
    }
}
