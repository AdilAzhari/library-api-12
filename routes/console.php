<?php

declare(strict_types=1);

use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Models\Book;
use App\Services\CopyCirculation;
use Illuminate\Support\Facades\DB;

Artisan::command('inspire', function (): void {
    /** @var ClosureCommand $this */
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function (): void {
    Book::query()->whereHas('copies')
        ->where(function ($query): void {
            $query->whereHas('reservations', fn ($query) => $query->active()->whereNull('book_copy_id'))
                ->orWhereHas('reservations', fn ($query) => $query->expired()->whereNotNull('book_copy_id'));
        })
        ->select('id')->chunkById(100, function ($books): void {
            foreach ($books as $book) {
                DB::transaction(function () use ($book): void {
                    $locked = Book::query()->lockForUpdate()->find($book->id);
                    if ($locked) {
                        app(CopyCirculation::class)->refreshHolds($locked);
                    }
                });
            }
        });
})->name('library:refresh-copy-holds')->everyFiveMinutes()->withoutOverlapping();
