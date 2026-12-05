<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\DTO\BorrowBookDTO;
use App\DTO\ReserveBookDTO;
use App\Enum\UserRoles;
use App\Models\Book;
use App\Models\BookCopy;
use App\Models\User;
use App\Services\CopyCirculation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CopyCirculationDemoSeeder extends Seeder
{
    public function run(CopyCirculation $circulation): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('The circulation demo can only be seeded locally.');
        }

        DB::transaction(function () use ($circulation): void {
            if (BookCopy::query()->where('barcode', 'DEMO-001')->exists()) {
                return;
            }

            $members = collect(['Staff', 'First Borrower', 'Second Borrower', 'First in Queue', 'Second in Queue'])
                ->map(fn (string $name, int $index) => User::factory()->create([
                    'name' => 'Demo '.$name,
                    'email' => "library-demo-{$index}@example.test",
                    'role' => $index === 0 ? UserRoles::ADMIN : UserRoles::USER,
                ]));
            $book = Book::factory()->available()->create(['title' => 'The Library Circulation Demo']);

            foreach (['DEMO-001', 'DEMO-002'] as $index => $barcode) {
                $circulation->addCopy($book, ['barcode' => $barcode, 'shelf_location' => 'DEMO']);
                $circulation->checkout(new BorrowBookDTO($book->id, $members[$index + 1]->id), $barcode);
            }

            foreach ([3, 4] as $index) {
                $circulation->reserve($book, new ReserveBookDTO($book->id, $members[$index]->id));
            }
        });
    }
}
