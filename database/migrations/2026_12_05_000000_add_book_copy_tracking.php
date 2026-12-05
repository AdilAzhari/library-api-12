<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_copies', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('book_id')->constrained()->restrictOnDelete();
            $table->string('barcode', 64)->unique();
            $table->string('shelf_location', 100)->nullable();
            $table->timestamps();
        });

        foreach (['borrows', 'reservations'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('book_copy_id')->nullable()->constrained()->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['reservations', 'borrows'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('book_copy_id');
            });
        }

        Schema::dropIfExists('book_copies');
    }
};
