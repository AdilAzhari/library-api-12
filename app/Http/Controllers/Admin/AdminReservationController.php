<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enum\BookStatus;
use App\Http\Controllers\Controller;
use App\Models\Borrow;
use App\Models\Reservation;
use App\Services\ReservationService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class AdminReservationController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/Reservations/Index', [
            'reservations' => Reservation::query()->with(['book', 'user'])
                ->when(request('search'), function ($query, $search): void {
                    $query->whereHas('book', function ($q) use ($search): void {
                        $q->where('title', 'like', "%$search%");
                    })->orWhereHas('user', function ($q) use ($search): void {
                        $q->where('name', 'like', "%$search%");
                    });
                })
                ->when(request('status'), function ($query, $status): void {
                    if ($status === 'active') {
                        $query->active();
                    } elseif ($status === 'expired') {
                        $query->expired();
                    } elseif ($status === 'fulfilled') {
                        $query->fulfilled();
                    } elseif ($status === 'canceled') {
                        $query->whereNotNull('canceled_at');
                    }
                })
                ->latest()
                ->paginate(10)
                ->through(fn ($reservation) => [
                    'id' => $reservation->id,
                    'book' => [
                        'title' => $reservation->book->title ?? 'No title',
                        'author' => $reservation->book->author ?? 'No author',
                        'cover_image_url' => $reservation->book->cover_image_url ?? 'No image',
                    ],
                    'user' => [
                        'name' => $reservation->user->name,
                        'email' => $reservation->user->email,
                    ],
                    'reserved_at' => $reservation->reserved_at,
                    'expires_at' => $reservation->expires_at,
                    'fulfilled_by_borrow_id' => $reservation->fulfilled_by_borrow_id,
                    'canceled_at' => $reservation->canceled_at,
                    'is_fulfilled' => $reservation->isFulfilled(),
                    'is_canceled' => $reservation->isCanceled(),
                    'is_expired' => $reservation->isExpired(),
                    'is_active' => ! $reservation->isFulfilled() &&
                        ! $reservation->isCanceled() &&
                        $reservation->expires_at > now(),
                ]),
            'filters' => request()->only(['search', 'status']),
        ]);
    }

    public function fulfill(Reservation $reservation, ReservationService $service, \Illuminate\Http\Request $request): RedirectResponse
    {
        if ($reservation->book()->whereHas('copies')->exists()) {
            $data = $request->validate(['barcode' => ['nullable', 'string', 'max:64']]);
            $service->confirmPickup($reservation, $data['barcode'] ?? null);

            return back()->with('success', 'Reservation fulfilled successfully');
        }

        $borrowing = Borrow::query()->create([
            'book_id' => $reservation->book_id,
            'user_id' => $reservation->user_id,
            'borrowed_at' => now(),
            'due_date' => request('due_date', Carbon::now()->addWeeks(2)),
        ]);

        $reservation->update([
            'fulfilled_by_borrow_id' => $borrowing->id,
            'fulfilled_at' => now(),
        ]);

        // Update book status
        $reservation->book->update(['status' => BookStatus::BORROWED->value]);

        return back()->with('success', 'Reservation fulfilled successfully');
    }

    public function cancel(Reservation $reservation, ReservationService $service): RedirectResponse
    {
        if ($reservation->book()->whereHas('copies')->exists()) {
            $service->cancelReservation($reservation->id, $reservation->user_id);

            return back()->with('success', 'Reservation canceled successfully');
        }

        $reservation->update([
            'canceled_at' => now(),
        ]);

        // Update book status if it was reserved
        if ($reservation->book->status === 'reserved') {
            $reservation->book->update(['status' => 'available']);
        }

        return back()->with('success', 'Reservation canceled successfully');
    }
}
