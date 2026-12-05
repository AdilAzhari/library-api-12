<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Reservation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class ReservationReadyNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Reservation $reservation)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        $reservation = $this->reservation->fresh();

        return $reservation !== null && $reservation->book_copy_id !== null && $reservation->isActive();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your library reservation is ready')
            ->line('A copy of '.$this->reservation->book()->value('title').' is ready for pickup.')
            ->line('Please pick it up by '.$this->reservation->expires_at->toDayDateTimeString().'.')
            ->action('View your reservations', route('reservations.index'));
    }
}
