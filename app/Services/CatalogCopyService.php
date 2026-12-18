<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Book;
use App\Models\BookCondition;
use App\Models\BookDetail;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CatalogCopyService
{
    public function save(Account $actor, ?int $copyId, int $detailId, array $input): Book
    {
        try {
            return $this->performSave($actor, $copyId, $detailId, $input);
        } catch (QueryException $exception) {
            DatabaseConflicts::rethrow($exception, ['accession_number' => 'accessionNumber', 'books_code' => 'uniqueCode', 'books.code' => 'uniqueCode']);
        }
    }

    private function performSave(Account $actor, ?int $copyId, int $detailId, array $input): Book
    {
        return AuditTrail::forActor($actor, function () use ($actor, $copyId, $detailId, $input) {
            abort_unless(! $actor->isDeactivated() && $actor->can($copyId ? 'update' : 'create', Book::class), 403);
            $data = Validator::make($input, [
                'accessionNumber' => ['required', 'string', 'max:255', Rule::unique('books', 'accession_number')->ignore($copyId)],
                'uniqueCode' => ['nullable', 'string', 'max:255', Rule::unique('books', 'code')->ignore($copyId)],
                'location' => 'nullable|string|max:255', 'conditionId' => 'required|integer|exists:book_conditions,id',
                'status' => 'required|in:available,borrowed,reserved,damaged,lost,maintenance',
            ])->validate();

            return AuditTrail::transaction('Catalog copy saved', function () use ($copyId, $detailId, $data) {
                if ($copyId) {
                    abort_unless((int) Book::whereKey($copyId)->value('book_detail_id') === $detailId, 422);
                }
                BookDetail::whereKey($detailId)->lockForUpdate()->firstOrFail();
                $copy = $copyId ? Book::whereKey($copyId)->lockForUpdate()->firstOrFail() : new Book(['book_detail_id' => $detailId, 'date_acquired' => now()]);
                abort_unless((int) $copy->book_detail_id === $detailId, 422);
                $copy->validateCopyState((int) $data['conditionId'], $data['status']);
                $copy->fill(['accession_number' => trim($data['accessionNumber']), 'code' => trim($data['uniqueCode'] ?? '') ?: null,
                    'location' => trim($data['location'] ?? '') ?: null, 'book_condition_id' => $data['conditionId'], 'status' => $data['status']]);
                $copy->save();

                return $copy;
            });
        }, 'catalog.copy.save');
    }

    public function relocate(Account $actor, array $ids, string $location): int
    {
        return AuditTrail::forActor($actor, function () use ($actor, $ids, $location) {
            abort_unless(! $actor->isDeactivated() && $actor->can('update', Book::class), 403);
            Validator::make(compact('ids', 'location'), ['ids' => 'required|array|max:100', 'ids.*' => 'integer|distinct|min:1', 'location' => 'nullable|string|max:255'])->validate();

            return AuditTrail::transaction('Catalog copies relocated', function () use ($ids, $location) {
                $copies = $this->lock($ids);
                foreach ($copies as $copy) {
                    $copy->update(['location' => trim($location) ?: null]);
                }

                return $copies->count();
            });
        }, 'catalog.copy.relocate');
    }

    public function changeCondition(Account $actor, array $ids, int $conditionId): int
    {
        return AuditTrail::forActor($actor, function () use ($actor, $ids, $conditionId) {
            abort_unless(! $actor->isDeactivated() && $actor->can('update', Book::class), 403);
            Validator::make(compact('ids', 'conditionId'), ['ids' => 'required|array|max:100', 'ids.*' => 'integer|distinct|min:1', 'conditionId' => 'required|integer|exists:book_conditions,id'])->validate();

            return AuditTrail::transaction('Catalog copy condition changed', function () use ($ids, $conditionId) {
                $copies = $this->lock($ids);
                $condition = BookCondition::findOrFail($conditionId);
                foreach ($copies as $copy) {
                    $status = match (strtolower($condition->status)) {
                        'damaged' => 'damaged', 'lost' => 'lost', default => $copy->status
                    };
                    $copy->validateCopyState($conditionId, $status);
                    $copy->update(['book_condition_id' => $conditionId, 'status' => $status]);
                }

                return $copies->count();
            });
        }, 'catalog.copy.condition');
    }

    /** Call within the owning write transaction: titles always precede copies. */
    public function lock(array $ids, bool $withTrashed = false): Collection
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Copy locks require a transaction.');
        }
        $query = Book::query()->when($withTrashed, fn ($q) => $q->withTrashed())->whereIn('id', $ids);
        $detailIds = (clone $query)->pluck('book_detail_id')->unique();
        BookDetail::withTrashed()->whereIn('id', $detailIds)->orderBy('id')->lockForUpdate()->get();
        $copies = $query->orderBy('id')->lockForUpdate()->get();
        foreach ($copies as $copy) {
            if (! $detailIds->contains($copy->book_detail_id)) {
                throw new \DomainException('The catalog record changed. Please reload.');
            }
        }

        return $copies;
    }

    public function restore(?Account $actor, array $ids): Collection
    {
        return AuditTrail::forActor($actor, fn () => $this->performRestore($actor, $ids), 'CatalogCopyService.restore');
    }

    private function performRestore(?Account $actor, array $ids): Collection
    {
        abort_unless($actor && ! $actor->isDeactivated() && ($actor->can('update', Book::class) || $actor->can('create', Book::class)), 403);
        Validator::make(compact('ids'), ['ids' => 'array|max:100', 'ids.*' => 'integer|distinct|min:1'])->validate();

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
