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


it('reassigns a damaged hold and supports barcode pickup and return', function (): void {
    Notification::fake();
    $circulation = app(CopyCirculation::class);
    $book = Book::factory()->available()->create();
    $first = $circulation->addCopy($book, ['barcode' => 'DAMAGED-01']);
    $second = $circulation->addCopy($book, ['barcode' => 'DAMAGED-02']);
    $member = User::factory()->create(['role' => UserRoles::USER]);
    $hold = $circulation->reserve($book, new ReserveBookDTO($book->id, $member->id));
    expect($hold->book_copy_id)->toBe($first->id);

    $this->actingAs(User::factory()->create(['role' => UserRoles::ADMIN]));
    $this->patch(route('admin.books.copies.condition', [$book, $first]), ['condition' => 'damaged'])
        ->assertSessionHasNoErrors();
    expect($hold->fresh()->book_copy_id)->toBe($second->id);

    $this->getJson(route('admin.borrowings.scan', ['barcode' => $second->barcode]))
        ->assertOk()->assertJsonPath('action', 'pickup')->assertJsonPath('record_id', $hold->id);
    $this->post(route('admin.reservations.fulfill', $hold), ['barcode' => $first->barcode])
        ->assertSessionHasErrors('barcode');
    $this->post(route('admin.reservations.fulfill', $hold), ['barcode' => $second->barcode])
        ->assertSessionHasNoErrors();

    $loanId = $hold->fresh()->fulfilled_by_borrow_id;
    $this->getJson(route('admin.borrowings.scan', ['barcode' => $second->barcode]))
        ->assertOk()->assertJsonPath('action', 'return')->assertJsonPath('record_id', $loanId);
    $this->put(route('admin.borrowings.return', $loanId))->assertSessionHasNoErrors();

    $this->patch(route('admin.books.copies.condition', [$book, $second]), ['condition' => 'withdrawn'])
        ->assertSessionHasNoErrors();
    expect(Book::query()->available()->whereKey($book->id)->exists())->toBeFalse();
    expect(fn () => $circulation->checkout(new BorrowBookDTO($book->id, $member->id)))
        ->toThrow(ValidationException::class);
});

it('shows the member their place in line and keeps canceled history', function (): void {
    $this->seed(\Database\Seeders\CopyCirculationDemoSeeder::class);
    $this->seed(\Database\Seeders\CopyCirculationDemoSeeder::class);
    $member = User::query()->where('email', 'library-demo-4@example.test')->firstOrFail();

    $this->actingAs($member)->get(route('reservations.index'))->assertInertia(fn ($page) => $page
        ->component('Reservation/Index')
        ->has('reservations.data', 1)
        ->where('reservations.data.0.queue_position', 2));
    $this->delete(route('reservations.cancel', $member->reservations()->firstOrFail()))
        ->assertRedirect(route('reservations.index'));
    $this->get(route('reservations.index', ['status' => 'canceled']))->assertInertia(fn ($page) => $page
        ->has('reservations.data', 1)->where('reservations.data.0.is_canceled', true));
});
