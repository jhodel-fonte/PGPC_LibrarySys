<?php

namespace Tests\Support;

use App\Models\Account;
use App\Models\Librarian;

/** Authorized actor for legacy tests that deliberately construct a partial schema. */
class StaffActor
{
    public static function make(int $librarianId = 1): Account
    {
        $actor = \Mockery::mock(Account::class)->makePartial();
        $actor->username = 'Fixture administrator';
        $actor->shouldReceive('isDeactivated')->andReturnFalse();
        $actor->shouldReceive('hasRole')->andReturnTrue();
        $librarian = new Librarian;
        $librarian->id = $librarianId;
        $actor->setRelation('librarian', $librarian);

        return $actor;
    }
}
