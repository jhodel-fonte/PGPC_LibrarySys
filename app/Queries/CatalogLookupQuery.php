<?php

namespace App\Queries;

use App\Models\Account;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCondition;
use App\Models\BookData;
use App\Models\BookDetail;
use App\Models\BorrowingTransaction;
use App\Models\Category;
use App\Models\Language;
use App\Models\Publisher;

class CatalogLookupQuery
{
    public function categoryByCode(?Account $actor, string $code): ?Category
    {
        $this->authorize($actor);

        return Category::where('code', $code)->first();
    }

    public function categories(?Account $actor)
    {
        $this->authorize($actor);

        return Category::orderBy('code')->orderBy('name')->limit(500)->get();
    }

    public function languages(?Account $actor)
    {
        $this->authorize($actor);

        return Language::orderBy('lang')->limit(500)->get();
    }

    public function publishers(?Account $actor)
    {
        $this->authorize($actor);

        return Publisher::orderBy('name')->limit(500)->get();
    }

    private function authorize(?Account $actor): void
    {
        abort_unless($actor && ! $actor->isDeactivated() && ($actor->can('viewAny', Book::class) || $actor->can('create', Book::class) || $actor->can('update', Book::class)), 403);
    }

    public function options(?Account $actor, string $kind = 'book'): array
    {
        $this->authorize($actor);

        return [
            'authors' => Author::orderBy('first_name')->limit(500)->get(),
            'categories' => Category::orderBy('name')->limit(500)->get(),
            'languages' => Language::orderBy('lang')->limit(500)->get(),
            'conditions' => BookCondition::orderBy('id')->get(),
            'locations' => Book::whereNotNull('location')->where('location', '!=', '')->distinct()->orderBy('location')->limit(500)->pluck('location')->all(),
            'periodicalTitles' => in_array($kind, ['magazine', 'journal'], true)
                ? BookData::whereHas('bookDetails', fn ($q) => $q->where('catalog_kind', $kind))->orderBy('book_title')->limit(200)->get(['id', 'book_title']) : collect(),
        ];
    }

    public function periodical(?Account $actor, int $id, string $kind): ?BookDetail
    {
        $this->authorize($actor);

        return BookDetail::where('book_data_id', $id)->where('catalog_kind', $kind)->with(['bookData', 'publisher'])->first();
    }

    public function detail(?Account $actor, int $id): ?BookDetail
    {
        $this->authorize($actor);

        return BookDetail::with(['bookData.authors', 'bookData.categories', 'bookData.language', 'publisher', 'periodicalIssue', 'books.languages', 'books.condition'])->find($id);
    }

    public function copy(?Account $actor, int $id, bool $forRestore = false): ?Book
    {
        $this->authorize($actor);
        if ($forRestore) {
            abort_unless($actor->can('update', Book::class) || $actor->can('create', Book::class), 403);
        }

        return Book::query()->when($forRestore || $actor->isAdmin(), fn ($q) => $q->withTrashed())
            ->with(['condition', 'languages', 'bookDetail.bookData.authors', 'bookDetail.bookData.categories', 'bookDetail.bookData.language', 'bookDetail.publisher', 'bookDetail.periodicalIssue', 'bookDetail.books.languages', 'bookDetail.books.condition'])->find($id);
    }

    public function copies(?Account $actor, array $ids)
    {
        $this->authorize($actor);
        abort_if(count($ids) > 100, 422);

        return Book::with('bookDetail')->whereIn('id', $ids)->get();
    }

    public function defaultCondition(?Account $actor): ?BookCondition
    {
        $this->authorize($actor);

        return BookCondition::whereRaw('LOWER(status) = ?', ['good'])->first() ?? BookCondition::orderBy('id')->first();
    }

    public function authorNamed(?Account $actor, string $name): ?Author
    {
        $this->authorize($actor);

        return Author::whereRaw("LOWER(first_name || ' ' || last_name) = ?", [mb_strtolower($name)])
            ->orWhereRaw("LOWER(last_name || ' ' || first_name) = ?", [mb_strtolower($name)])
            ->orWhereLike('first_name', '%'.$name.'%')->orWhereLike('last_name', '%'.$name.'%')->first();
    }

    public function publisherNamed(?Account $actor, string $name): ?Publisher
    {
        $this->authorize($actor);

        return Publisher::whereLike('name', $name)->first();
    }

    public function category(?Account $actor, int $id): ?Category
    {
        $this->authorize($actor);

        return Category::find($id);
    }

    public function detectCategoryFromClassification(?Account $actor, ?string $input): ?int
    {
        $this->authorize($actor);
        if (empty($input)) {
            return null;
        }

        $clean = strtoupper(trim((string) $input));

        // 1. Library of Congress (LC) letter prefixes: e.g. "QA76.73", "PZ7.D153", "PR 6054", "QA", "PZ", "TK"
        if (preg_match('/^([A-Z]{1,3})/', $clean, $matches)) {
            $code = $matches[1];
            $cat = Category::where('code', $code)->first();
            if ($cat) {
                return $cat->id;
            }

            // Fallback: If 2 or 3 letters (e.g. PZ -> P, QA -> Q), try 1st letter broad category
            if (strlen($code) > 1) {
                $broadCat = Category::where('code', substr($code, 0, 1))->first();
                if ($broadCat) {
                    return $broadCat->id;
                }
            }
        }

        // 2. Dewey Decimal Classification (DDC) numbers: e.g. "823/.914", "823.914", "005.1", "510", "658"
        if (preg_match('/\b(\d{3})(?:[\.\/]\d+)?\b/', $clean, $dMatches)) {
            $dewey = (int) $dMatches[1];
            $targetCode = match (true) {
                $dewey >= 0 && $dewey < 100 => 'QA',    // Computer Science & Information -> QA
                $dewey >= 100 && $dewey < 200 => 'BF',  // Philosophy & Psychology -> BF
                $dewey >= 200 && $dewey < 300 => 'BL',  // Religion -> BL
                $dewey >= 300 && $dewey < 400 => 'H',   // Social Sciences -> H
                $dewey >= 400 && $dewey < 500 => 'P',   // Language -> P
                $dewey >= 500 && $dewey < 600 => 'Q',   // Science -> Q
                $dewey >= 600 && $dewey < 700 => 'T',   // Technology -> T
                $dewey >= 700 && $dewey < 800 => 'N',   // Arts -> N
                $dewey >= 820 && $dewey < 830 => 'PR',  // English Literature -> PR
                $dewey >= 810 && $dewey < 820 => 'PS',  // American Literature -> PS
                $dewey >= 800 && $dewey < 900 => 'PZ',  // Literature / Fiction & Juvenile -> PZ
                $dewey >= 900 && $dewey <= 999 => 'D',  // History & Geography -> D
                default => null,
            };

            if ($targetCode) {
                $cat = Category::where('code', $targetCode)->first();
                if ($cat) {
                    return $cat->id;
                }
            }
        }

        // 3. Keyword matching against standard catalog category names
        $words = array_filter(preg_split('/[^A-Za-z0-9]+/', $clean), fn ($w) => strlen($w) >= 4);
        foreach ($words as $word) {
            $cat = Category::whereNotNull('code')
                ->where('name', 'ilike', "%{$word}%")
                ->first();
            if ($cat) {
                return $cat->id;
            }
        }

        return null;
    }

    public function staffDetail(?Account $actor, ?int $id): ?BookDetail
    {
        $this->authorize($actor);
        $bookDetail = $id
            ? BookDetail::with([
                'bookData.authors',
                'bookData.categories',
                'bookData.language',
                'publisher',
                'bookType',
                'periodicalIssue',
                'books' => fn ($q) => $q->whereNull('deleted_at')->with('condition')
                    ->when($actor?->can('viewAny', Book::class), fn ($query) => $query->addSelect([
                        'last_return_condition_note' => BorrowingTransaction::select('return_condition_note')
                            ->whereColumn('book_id', 'books.id')->whereNotNull('return_date')
                            ->orderByDesc('return_date')->orderByDesc('id')->limit(1),
                    ])),
            ])->find($id)
            : null;

        return $bookDetail;
    }
}
