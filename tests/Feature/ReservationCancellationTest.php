<?php

declare(strict_types=1);

use App\Models\Book;
use App\Models\Reservation;
use App\Models\User;

it('only allows the reservation owner to cancel it', function (): void {
    $owner = User::factory()->create();
    $book = Book::factory()->available()->create();
    $reservation = Reservation::factory()->create([
        'book_id' => $book->id,
        'user_id' => $owner->id,
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs(User::factory()->create())
        ->delete(route('reservations.cancel', $reservation))
        ->assertForbidden();
    expect($reservation->fresh()->canceled_at)->toBeNull();

    $this->actingAs($owner)
        ->delete(route('reservations.cancel', $reservation))
        ->assertRedirect(route('reservations.index'))
        ->assertSessionHasNoErrors();
    expect($reservation->fresh()->canceled_at)->not->toBeNull();
});
