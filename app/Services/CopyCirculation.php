<?php

declare(strict_types=1);

namespace App\Services;

use App\DTO\BorrowBookDTO;
use App\DTO\ReserveBookDTO;
use App\Enum\BookStatus;
use App\Events\BookBorrowed;
use App\Events\ReservationCreated;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\Borrow;
use App\Models\Reservation;
use App\Models\User;
use App\Notifications\ReservationReadyNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CopyCirculation
{
    public function addCopy(Book $book, array $attributes): BookCopy
    {
        return DB::transaction(function () use ($book, $attributes): BookCopy {
            $book = Book::query()->lockForUpdate()->findOrFail($book->id);
            if ($book->borrows()->active()->whereNull('book_copy_id')->exists()) {
                throw ValidationException::withMessages(['barcode' => 'Return the existing loan before registering physical copies.']);
            }

            $copy = $book->copies()->create($attributes);
            $this->refreshHolds($book);

            return $copy;
        });
    }

    public function updateCondition(BookCopy $copy, string $condition): void
    {
        DB::transaction(function () use ($copy, $condition): void {
            $book = Book::query()->lockForUpdate()->findOrFail($copy->book_id);
            $copy = $book->copies()->findOrFail($copy->id);
            $copy->condition = $condition;
            $copy->save();

            if ($condition !== 'circulating') {
                $copy->reservations()->active()->update(['book_copy_id' => null]);
            }

            $this->refreshHolds($book);
        });
    }

    public function reserve(Book $book, ReserveBookDTO $dto): Reservation
    {
        return DB::transaction(function () use ($book, $dto): Reservation {
            $book = Book::query()->lockForUpdate()->findOrFail($book->id);
            if ($book->borrows()->active()->where('user_id', $dto->userId)->exists()) {
                throw ValidationException::withMessages(['book_id' => 'You already have a copy of this title on loan.']);
            }

            $reservation = $book->reservations()->active()->where('user_id', $dto->userId)->first();
            if (! $reservation) {
                $reservation = $book->reservations()->create([
                    'user_id' => $dto->userId,
                    'reserved_at' => now(),
                    'expires_at' => $dto->expiresAt,
                ]);
                event(new ReservationCreated($reservation));
            }

            $this->refreshHolds($book);

            return $reservation->refresh();
        });
    }

    public function checkout(BorrowBookDTO $dto, ?string $barcode = null, ?int $reservationId = null): Borrow
    {
        return DB::transaction(function () use ($dto, $barcode, $reservationId): Borrow {
            $book = Book::query()->lockForUpdate()->findOrFail($dto->bookId);
            $user = User::query()->lockForUpdate()->findOrFail($dto->userId);
            if ($user->activeBorrows()->count() >= (int) config('library.settings.max_loans_per_user', 5)
                || $book->borrows()->active()->where('user_id', $user->id)->exists()) {
                throw ValidationException::withMessages(['book_id' => 'This member has reached a borrowing limit.']);
            }

            $this->refreshHolds($book);
            $hold = $book->reservations()->active()->where('user_id', $user->id)
                ->whereNotNull('book_copy_id')->first();
            if ($reservationId !== null && $hold?->id !== $reservationId) {
                throw ValidationException::withMessages(['book_id' => 'This reservation is not ready for pickup.']);
            }

            $copies = $book->copies()->circulating()->whereDoesntHave('borrows', fn ($query) => $query->active());
            if ($hold) {
                $copies->whereKey($hold->book_copy_id);
            } else {
                $copies->whereDoesntHave('reservations', fn ($query) => $query->active());
            }
            $copy = $copies->when($barcode !== null, fn ($query) => $query->where('barcode', $barcode))
                ->orderBy('id')->first();
            if (! $copy) {
                throw ValidationException::withMessages(['barcode' => 'No eligible copy is available for this checkout.']);
            }

            $borrow = $book->borrows()->create([
                'book_copy_id' => $copy->id,
                'user_id' => $user->id,
                'borrowed_at' => $dto->borrowedAt,
                'due_date' => $dto->dueDate,
                'renewal_count' => 0,
            ]);
            $hold?->update(['fulfilled_by_borrow_id' => $borrow->id, 'fulfilled_at' => now()]);
            $this->refreshHolds($book);
            event(new BookBorrowed($borrow));

            return $borrow->load('book', 'user');
        }, attempts: 5);
    }

    // The caller holds the title row lock while changing loan or reservation state.
    public function refreshHolds(Book $book): void
    {
        $book->reservations()->expired()->whereNotNull('book_copy_id')->update(['book_copy_id' => null]);

        $copies = $book->copies()->circulating()->whereDoesntHave('borrows', fn ($query) => $query->active())
            ->whereDoesntHave('reservations', fn ($query) => $query->active())->orderBy('id')->get();
        $waiting = $book->reservations()->active()->whereNull('book_copy_id')
            ->whereNotIn('user_id', $book->borrows()->active()->select('user_id'))
            ->orderBy('reserved_at')->orderBy('id')->limit($copies->count())->get();

        foreach ($waiting as $index => $reservation) {
            $reservation->update([
                'book_copy_id' => $copies[$index]->id,
                'expires_at' => now()->addDays((int) config('library.settings.reservation_hold_days', 7)),
            ]);
            User::query()->find($reservation->user_id)?->notify(new ReservationReadyNotification($reservation));
        }

        $book->update(['status' => match (true) {
            $copies->count() > $waiting->count() => BookStatus::AVAILABLE,
            $book->reservations()->active()->whereNotNull('book_copy_id')->exists() => BookStatus::RESERVED,
            default => BookStatus::BORROWED,
        }]);
    }
}
