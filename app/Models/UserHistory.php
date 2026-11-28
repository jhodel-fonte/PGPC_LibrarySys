<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserHistory extends Model
{
    use HasFactory;

    public const RATING_NO_INTERACTION = 0;
    public const RATING_VIEW = 1;
    public const RATING_BORROWED = 2;

    public static function recordBorrowing(int $userId, string $isbn): void
    {
        $isbn = strtoupper(str_replace(['-', ' '], '', trim($isbn)));
        // Legacy catalog metadata must not prevent a valid physical checkout.
        if (! preg_match('/^(?:[0-9]{13}|[0-9]{9}[0-9X])$/', $isbn)) return;
        static::upsertHighestRating($userId, $isbn, self::RATING_BORROWED);
    }

    protected $table = 'user_histories';

    protected $fillable = [
        'user_id',
        'encrypter_id',
        'isbn',
        'rating',
        'is_seeded',
    ];

    protected $casts = [
        'rating' => 'integer',
        'user_id' => 'integer',
        'is_seeded' => 'boolean',
    ];

    /**
     * Relationship to the user Account.
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'user_id');
    }

    /**
     * Upsert a user-book interaction preserving the highest rating.
     * (e.g., if a book was already borrowed [rating 2], a later view [rating 1] won't downgrade it).
     */
    public static function upsertHighestRating(int $userId, string $isbn, int $newRating, ?string $encrypterId = null): self
    {
        $isbn = strtoupper(str_replace(['-', ' '], '', trim($isbn)));
        if ($isbn === '' || strlen($isbn) > 32 || ! in_array($newRating, [0, 1, 2], true)) throw new \InvalidArgumentException('Invalid book interaction.');
        $token = $encrypterId ?? Account::whereKey($userId)->value('ml_user_token');
        $now = now();
        static::query()->upsert([[
            'user_id' => $userId, 'isbn' => $isbn, 'encrypter_id' => $token,
            'rating' => $newRating, 'is_seeded' => false,
            'last_viewed_at' => $newRating === self::RATING_VIEW ? $now : null,
            'created_at' => $now, 'updated_at' => $now,
        ]], ['user_id', 'isbn'], [
            'rating' => \Illuminate\Support\Facades\DB::raw('CASE WHEN user_histories.is_seeded = true OR user_histories.rating < excluded.rating THEN excluded.rating ELSE user_histories.rating END'),
            'is_seeded' => false,
            'encrypter_id' => \Illuminate\Support\Facades\DB::raw("COALESCE(NULLIF(user_histories.encrypter_id, ''), excluded.encrypter_id)"),
            'last_viewed_at' => \Illuminate\Support\Facades\DB::raw('COALESCE(excluded.last_viewed_at, user_histories.last_viewed_at)'),
            'updated_at' => $now,
        ]);
        return static::where('user_id', $userId)->where('isbn', $isbn)->firstOrFail();
    }
}
