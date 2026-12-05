<?php

declare(strict_types=1);

use App\DTO\BorrowBookDTO;
use App\DTO\ReserveBookDTO;
use App\Enum\BookStatus;
use App\Enum\UserRoles;
use App\Models\Book;
use App\Models\Borrow;
use App\Models\User;
use App\Notifications\ReservationReadyNotification;
use App\Services\CopyCirculation;
use App\Services\ReservationService;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Notification;

it('circulates two copies and gives a returned barcode to the first waiting member', function (): void {
    Notification::fake();
    $book = Book::factory()->available()->create();
    $admin = User::factory()->create(['role' => UserRoles::ADMIN]);
    [$first, $second, $waiting, $next] = User::factory()->count(4)->create();
    $this->actingAs($admin);

    foreach (['COPY-001', 'COPY-002'] as $barcode) {
        $this->post(route('admin.books.copies.store', $book), [
            'barcode' => $barcode, 'shelf_location' => 'A12',
        ])->assertSessionHasNoErrors();
    }
    $copies = $book->copies()->pluck('id', 'barcode');

    foreach ([[$first, 'COPY-001'], [$second, 'COPY-002']] as [$borrower, $barcode]) {
        $this->post(route('admin.borrowings.store'), [
            'book_id' => $book->id, 'user_id' => $borrower->id, 'barcode' => $barcode,
        ])->assertRedirect(route('admin.borrowings.index'))->assertSessionHasNoErrors();
    }
    expect($book->fresh()->status)->toBe(BookStatus::BORROWED);
    expect($book->borrows()->active()->count())->toBe(2);

    $reservations = app(ReservationService::class);
    $firstHold = $reservations->createReservation(new ReserveBookDTO($book->id, $waiting->id));
    $secondHold = $reservations->createReservation(new ReserveBookDTO($book->id, $next->id));
    expect($firstHold->book_copy_id)->toBeNull();

    $return = Borrow::query()->where('book_copy_id', $copies['COPY-001'])->firstOrFail();
    $this->put(route('admin.borrowings.return', $return))->assertSessionHasNoErrors();
    expect($return->fresh()->returned_at)->not->toBeNull();
    expect($firstHold->fresh()->book_copy_id)->toBe($copies['COPY-001']);
    expect($secondHold->fresh()->book_copy_id)->toBeNull();
    expect($book->fresh()->status)->toBe(BookStatus::RESERVED);
    Notification::assertSentTo($waiting, ReservationReadyNotification::class);
    Notification::assertNotSentTo($next, ReservationReadyNotification::class);

    $this->post(route('admin.borrowings.store'), [
        'book_id' => $book->id, 'user_id' => $next->id, 'barcode' => 'COPY-001',
    ])->assertSessionHasErrors('barcode');
    $this->post(route('admin.reservations.fulfill', $firstHold))->assertSessionHasNoErrors();

    $loan = Borrow::query()->findOrFail($firstHold->fresh()->fulfilled_by_borrow_id);
    expect($loan->book_copy_id)->toBe($copies['COPY-001']);
    expect($loan->user_id)->toBe($waiting->id);
    expect($book->borrows()->active()->count())->toBe(2);
});

it('gives an expired hold to the next member and rejects the previous holder', function (): void {
    $book = Book::factory()->available()->create();
    [$first, $second] = User::factory()->count(2)->create();
    $circulation = app(CopyCirculation::class);
    $copy = $circulation->addCopy($book, ['barcode' => 'COPY-003']);
    $firstHold = $circulation->reserve($book, new ReserveBookDTO($book->id, $first->id));
    $secondHold = $circulation->reserve($book, new ReserveBookDTO($book->id, $second->id));
    $firstHold->update(['expires_at' => now()->subMinute()]);

    expect(fn () => $circulation->checkout(new BorrowBookDTO($book->id, $first->id)))
        ->toThrow(ValidationException::class);
    $loan = $circulation->checkout(new BorrowBookDTO($book->id, $second->id), reservationId: $secondHold->id);

    expect($loan->book_copy_id)->toBe($copy->id);
    expect($firstHold->fresh()->fulfilled_by_borrow_id)->toBeNull();
    expect($secondHold->fresh()->fulfilled_by_borrow_id)->toBe($loan->id);
});
