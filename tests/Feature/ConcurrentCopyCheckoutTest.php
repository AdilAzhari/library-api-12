<?php

declare(strict_types=1);

use App\Enum\UserRoles;
use App\Models\Book;
use App\Models\Borrow;
use App\Models\User;
use App\Services\CopyCirculation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

it('allows only one process to check out the last copy', function (): void {
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'library-race-'.bin2hex(random_bytes(8));
    mkdir($directory);
    $database = $directory.DIRECTORY_SEPARATOR.'race.sqlite';
    touch($database);
    $original = DB::getDefaultConnection();
    config(['database.connections.copy_race' => array_replace(config('database.connections.sqlite'), [
        'database' => $database, 'url' => null,
    ])]);
    $workers = [];

    try {
        DB::setDefaultConnection('copy_race');
        expect(Artisan::call('migrate', ['--database' => 'copy_race', '--force' => true]))->toBe(0);
        $book = Book::factory()->available()->create();
        $copy = app(CopyCirculation::class)->addCopy($book, ['barcode' => 'RACE-001']);
        $members = User::factory()->count(2)->create(['role' => UserRoles::USER]);
        $workerCode = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => $argv[1],
            'database.connections.sqlite.url' => null,
            'queue.default' => 'sync', 'mail.default' => 'array',
        ]);
        touch($argv[1].'.ready-'.$argv[3]);
        $deadline = microtime(true) + 15;
        while (! is_file($argv[1].'.start')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Checkout start signal timed out.');
            }
            usleep(10000);
        }

        try {
            $app->make(App\Services\CopyCirculation::class)->checkout(
                new App\DTO\BorrowBookDTO((int) $argv[2], (int) $argv[3]), 'RACE-001',
            );
            echo 'checked-out';
        } catch (Illuminate\Validation\ValidationException $error) {
            if (! isset($error->errors()['barcode'])) {
                throw $error;
            }
            echo 'copy-unavailable';
        }
        PHP;

        foreach ($members as $member) {
            $worker = new Process([PHP_BINARY, '-d', 'xdebug.mode=off', '-r', $workerCode, $database, (string) $book->id, (string) $member->id], base_path());
            $worker->setTimeout(30);
            $worker->start();
            $workers[$member->id] = $worker;
        }

        $deadline = microtime(true) + 15;
        foreach ($workers as $memberId => $worker) {
            while (! is_file($database.'.ready-'.$memberId)) {
                if (! $worker->isRunning() || microtime(true) > $deadline) {
                    throw new RuntimeException('Checkout worker did not start: '.$worker->getErrorOutput().$worker->getOutput());
                }
                usleep(10000);
            }
        }
        touch($database.'.start');

        $results = [];
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->getExitCode())->toBe(0, $worker->getErrorOutput().$worker->getOutput());
            $results[] = trim($worker->getOutput());
        }
        sort($results);
        expect($results)->toBe(['checked-out', 'copy-unavailable']);
        expect(Borrow::query()->active()->where('book_copy_id', $copy->id)->count())->toBe(1);
    } finally {
        foreach ($workers as $worker) {
            $worker->stop();
        }
        DB::purge('copy_race');
        DB::setDefaultConnection($original);
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
});
