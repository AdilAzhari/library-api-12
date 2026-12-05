<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\DTO\BorrowBookDTO;
use App\DTO\ReturnBookDTO;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBorrowRequest;
use App\Models\Book;
use App\Models\Borrow;
use App\Models\BookCopy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Models\User;
use App\Services\BorrowingService;
use App\Services\CopyCirculation;
use Carbon\Carbon;
use Inertia\Inertia;
use Illuminate\Validation\ValidationException;

final class AdminBorrowingController extends Controller
{
    public function scan(Request $request): JsonResponse
    {
        $data = $request->validate(['barcode' => ['required', 'string', 'max:64']]);
        $copy = BookCopy::query()->with('book:id,title')->where('barcode', $data['barcode'])->firstOrFail();
        $loan = $copy->borrows()->active()->with('user:id,name')->first();
        $hold = $loan || $copy->condition !== 'circulating'
            ? null
            : $copy->reservations()->active()->with('user:id,name')->first();

        return response()->json([
            'barcode' => $copy->barcode,
            'title' => $copy->book->title,
            'condition' => $copy->condition,
            'action' => $loan ? 'return' : ($hold ? 'pickup' : null),
            'record_id' => ($loan ?? $hold)?->id,
            'member' => ($loan ?? $hold)?->user?->name,
        ]);
    }

    public function index()
    {
        $searchQuery = request()->search;
        $status = request()->status;

        $borrowings = Borrow::query()->with(['book', 'user'])
            ->when($searchQuery, function ($query) use ($searchQuery): void {
                $query->where(function ($q) use ($searchQuery): void {
                    $q->whereHas('book', function ($bookQuery) use ($searchQuery): void {
                        $bookQuery->where('title', 'like', "%{$searchQuery}%")
                            ->orWhere('author', 'like', "%{$searchQuery}%");
                    })
                        ->orWhereHas('user', function ($userQuery) use ($searchQuery): void {
                            $userQuery->where('name', 'like', "%{$searchQuery}%")
                                ->orWhere('email', 'like', "%{$searchQuery}%");
                        });
                });
            })
            ->when($status, function ($query) use ($status): void {
                if ($status === 'returned') {
                    $query->whereNotNull('returned_at');
                } elseif ($status === 'overdue') {
                    $query->whereNull('returned_at')
                        ->where('due_date', '<', now());
                } elseif ($status === 'active') {
                    $query->whereNull('returned_at')
                        ->where('due_date', '>=', now());
                }
            })
            ->latest()
            ->paginate(10)
            ->through(fn ($borrowing) => [
                'id' => $borrowing->id,
                'book' => [
                    'title' => $borrowing->book->title ?? 'No title',
                    'author' => $borrowing->book->author ?? 'No author',
                    'cover_image_url' => $borrowing->book->cover_image_url ?? 'No image',
                ],
                'user' => [
                    'name' => $borrowing->user->name,
                    'email' => $borrowing->user->email,
                ],
                'borrowed_at' => $borrowing->borrowed_at,
                'due_date' => $borrowing->due_date,
                'returned_at' => $borrowing->returned_at,
                'is_overdue' => $borrowing->isOverdue(),
                'status' => $borrowing->returned_at
                    ? 'returned'
                    : ($borrowing->isOverdue() ? 'overdue' : 'active'),
            ]);

        return Inertia::render('Admin/Borrowings/Index', [
            'borrowings' => $borrowings,
            'filters' => request()->all('search', 'status'),
        ]);
    }

    public function store(StoreBorrowRequest $request, CopyCirculation $circulation)
    {
        $data = $request->validated();
        $book = Book::query()->findOrFail($data['book_id']);
        if ($book->copies()->exists()) {
            $circulation->checkout(new BorrowBookDTO(
                (int) $data['book_id'],
                (int) $data['user_id'],
                $data['borrowed_at'] ?? null,
                $data['due_date'] ?? null,
            ), $data['barcode'] ?? null);

            return redirect()->route('admin.borrowings.index')->with('success', 'Book checked out successfully');
        }
        if (isset($data['barcode'])) {
            throw ValidationException::withMessages(['barcode' => 'This title has no registered physical copies.']);
        }

        $borrowing = Borrow::query()->create([
            'book_id' => $request->book_id,
            'user_id' => $request->user_id,
            'borrowed_at' => $request->borrowed_at ?? now(),
            'due_date' => $request->due_date,
        ]);

        // Update book status
        $borrowing->book->update(['status' => 'borrowed']);

        return redirect()->route('admin.borrowings.index')
            ->with('success', 'Book checked out successfully');
    }

    public function create()
    {
        $searchQuery = request()->input('search');

        $availableBooks = $searchQuery
            ? Book::search($searchQuery)->where('available', true)->get()
            : Book::query()->available()->orWhereHas('copies')->get();

        return Inertia::render('Admin/Borrowings/Create', [
            'availableBooks' => $availableBooks,
            'users' => User::query()->all(),
            'filters' => request()->only('search'),
        ]);
    }

    public function markReturned(Borrow $borrowing, BorrowingService $service)
    {
        if ($borrowing->book_copy_id !== null) {
            $service->returnBook(new ReturnBookDTO($borrowing->id, $borrowing->book_id, $borrowing->user_id));

            return back()->with('success', 'Book marked as returned');
        }

        $borrowing->update([
            'returned_at' => now(),
        ]);

        // Update book status
        $borrowing->book->update(['status' => 'available']);

        return back()->with('success', 'Book marked as returned');
    }

    public function renew(Borrow $borrowing)
    {
        $newDueDate = Carbon::parse($borrowing->due_date)->addWeeks(2);

        $borrowing->update([
            'due_date' => $newDueDate,
            'renewal_count' => $borrowing->renewal_count + 1,
        ]);

        return back()->with('success', 'Borrowing renewed successfully');
    }

    public function destroy(Borrow $borrowing)
    {
        if ($borrowing->book_copy_id !== null) {
            throw ValidationException::withMessages(['borrow' => 'Copy-linked loans are retained in circulation history.']);
        }
        if (! $borrowing->returned_at) {
            $borrowing->book->update(['status' => 'available']);
        }

        $borrowing->delete();

        return back()->with('success', 'Borrowing record deleted');
    }

    public function return(Borrow $borrowing)
    {
        $borrowing->update(['returned_at' => now()]);

        return back()->with('success', 'Borrowing marked as returned');
    }

    public function show(Borrow $borrowing)
    {
        return Inertia::render('Admin/Borrowings/Show', [
            'borrow' => [
                'id' => $borrowing->id,
                'book' => [
                    'id' => $borrowing->book->id,
                    'title' => $borrowing->book->title,
                    'author' => $borrowing->book->author,
                    'cover_image_url' => $borrowing->book->cover_image_url,
                ],
                'user' => [
                    'name' => $borrowing->user->name,
                    'email' => $borrowing->user->email,
                ],
                'borrowed_at' => $borrowing->borrowed_at,
                'due_date' => $borrowing->due_date,
                'returned_at' => $borrowing->returned_at,
                'is_overdue' => $borrowing->isOverdue(),
                'status' => $borrowing->returned_at
                    ? 'returned'
                    : ($borrowing->isOverdue() ? 'overdue' : 'active'),
                'late_fee' => $borrowing->late_fee,
                'renewal_count' => $borrowing->renewal_count,
                'notes' => $borrowing->notes,
            ],
            'borrowHistory' => $borrowing->book->borrows()
                ->with('user')
                ->where('id', '!=', $borrowing->id)
                ->latest()
                ->paginate(5),
            'canRenew' => ! $borrowing->returned_at &&
                $borrowing->renewal_count < config('library.max_renewals') &&
                ! $borrowing->isOverdue(),
        ]);
    }
}
