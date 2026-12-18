<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\BookData;
use App\Models\Language;
use App\Services\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class ActionAuditBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A new in-memory database without RefreshDatabase's enclosing transaction.
        $this->artisan('migrate:fresh', ['--seed' => true])->assertExitCode(0);
    }

    public function test_failure_is_logged_once_after_rollback_and_denial_survives_audit_outage(): void
    {
        $actor = Account::whereHas('librarian')->firstOrFail();
        $baseline = DB::table('audit_logs')->count();
        try {
            AuditTrail::forActor($actor, fn () => AuditTrail::transaction('Rollback fixture', function () {
                BookData::create(['book_title' => 'Rolled back audit fixture', 'language_id' => Language::firstOrFail()->id]);
                throw new \DomainException('A private database detail must never be logged.');
            }), 'catalog.rollback_fixture');
            $this->fail('Expected the operation to fail.');
        } catch (\DomainException $exception) {
            $this->assertDatabaseMissing('book_datas', ['book_title' => 'Rolled back audit fixture']);
        }
        $this->assertSame($baseline + 1, DB::table('audit_logs')->count());
        $entry = DB::table('audit_logs')->where('action', 'catalog.rollback_fixture')->first();
        $this->assertSame('failed', $entry->outcome);
        $this->assertSame((int) $actor->id, (int) $entry->actor_id);
        $this->assertStringNotContainsString('private database', $entry->context);

        Schema::rename('audit_logs', 'unavailable_audit_logs');
        Log::spy();
        try {
            AuditTrail::forActor($actor, fn () => abort(403), 'catalog.denied_fixture');
            $this->fail('A logging outage must not allow the operation.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
            Log::shouldHaveReceived('warning')->once()->with('Action audit unavailable.', \Mockery::on(fn ($context) => $context['outcome'] === 'denied'));
        } finally {
            Schema::rename('unavailable_audit_logs', 'audit_logs');
        }
    }
}
