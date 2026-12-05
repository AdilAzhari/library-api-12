<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class BookCopy extends Model
{
    public const CONDITIONS = ['circulating', 'damaged', 'lost', 'withdrawn'];

    public function scopeCirculating($query)
    {
        return $query->where('condition', 'circulating');
    }

    protected $fillable = ['barcode', 'shelf_location'];

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function borrows(): HasMany
    {
        return $this->hasMany(Borrow::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }
}
