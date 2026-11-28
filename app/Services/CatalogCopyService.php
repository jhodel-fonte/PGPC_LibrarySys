<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookDetail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class CatalogCopyService
{
    /** Call within the owning write transaction: titles always precede copies. */
    public function lock(array $ids, bool $withTrashed = false): Collection
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('Copy locks require a transaction.');
        $query = Book::query()->when($withTrashed, fn ($q) => $q->withTrashed())->whereIn('id', $ids);
        $detailIds = (clone $query)->pluck('book_detail_id')->unique();
        BookDetail::withTrashed()->whereIn('id', $detailIds)->orderBy('id')->lockForUpdate()->get();
        $copies = $query->orderBy('id')->lockForUpdate()->get();
        foreach ($copies as $copy) {
            if (! $detailIds->contains($copy->book_detail_id)) throw new \DomainException('The catalog record changed. Please reload.');
        }
        return $copies;
    }

    public function restore(?Account $actor, array $ids): Collection
    {
        abort_unless($actor && ! $actor->isDeactivated() && ($actor->can('update', Book::class) || $actor->can('create', Book::class)), 403);
        return AuditTrail::transaction('Catalog copies restored', function () use ($ids) {
            $copies = $this->lock($ids, true)->filter->trashed();
            foreach ($copies as $copy) {
                BookDetail::onlyTrashed()->find($copy->book_detail_id)?->restore();
                $copy->restore();
            }
            return $copies;
        });
    }
}
