<?php

declare(strict_types=1);

use App\Enum\UserRoles;
use App\Models\Book;
use App\Models\Genre;
use App\Models\User;
use App\Services\BookService;
use Laravel\Sanctum\Sanctum;

it('lets guests browse the public catalog pages', function (string $path): void {
    $this->withoutVite();
    $this->get($path)->assertOk();
})->with(['/books', '/new-releases', '/recommendations']);

it('lets guests open a book from the public catalog', function (): void {
    $this->withoutVite();
    $book = Book::factory()->available()->create();

    $this->get(route('books.show', $book))->assertOk();
});

it('searches the catalog with the database when Typesense is disabled', function (): void {
    config(['scout.driver' => 'database']);
    $match = Book::factory()->available()->create(['title' => 'The Clockmaker']);
    Book::factory()->available()->create([
        'title' => 'An Unrelated Book', 'author' => 'Another Author',
    ]);

    $books = app(BookService::class)->getAllBooks(['search' => 'Clockmaker'], 12);

    expect($books->pluck('id')->all())->toBe([$match->id]);
});

it('denies catalog writes by ordinary members', function (): void {
    Sanctum::actingAs(User::factory()->create(['role' => UserRoles::MEMBER]));
    $book = Book::factory()->available()->create();

    $this->postJson('/api/public/v1/books', [])->assertForbidden();
    $this->patchJson("/api/public/v1/books/{$book->id}", [])->assertForbidden();
    $this->deleteJson("/api/public/v1/books/{$book->id}")->assertForbidden();
    $this->assertModelExists($book);
});

it('limits GraphQL book creation to authorized staff', function (): void {
    $genre = Genre::factory()->create();
    $title = 'Library GraphQL Fixture';
    $query = 'mutation ($title: String!, $genre: ID!) {
        createBook(title: $title, author: "Demo Author", publication_year: 2024, genre_id: $genre) { title }
    }';
    $payload = ['query' => $query, 'variables' => ['title' => $title, 'genre' => (string) $genre->id]];

    $this->postJson('/graphql', $payload)->assertJsonStructure(['errors']);
    $this->assertDatabaseMissing('books', ['title' => $title]);

    $this->actingAs(User::factory()->create(['role' => UserRoles::LIBRARIAN]))
        ->postJson('/graphql', $payload)
        ->assertJsonPath('data.createBook.title', $title);
    $this->assertDatabaseHas('books', ['title' => $title, 'genre_id' => $genre->id]);
});

it('returns GraphQL books with no filters and combines optional filters', function (): void {
    $available = Book::factory()->available()->create();
    $borrowed = Book::factory()->borrowed()->create();
    $query = 'query ($id: Int, $status: String) {
        books(id: $id, status: $status) { id status }
    }';

    foreach ([
        [[], [$available->id, $borrowed->id]],
        [['id' => $available->id], [$available->id]],
        [['status' => 'borrowed'], [$borrowed->id]],
        [['id' => $borrowed->id, 'status' => 'borrowed'], [$borrowed->id]],
        [['id' => $available->id, 'status' => 'borrowed'], []],
    ] as [$variables, $expectedIds]) {
        $payload = ['query' => $query];
        if ($variables !== []) {
            $payload['variables'] = $variables;
        }

        $response = $this->postJson('/graphql', $payload)->assertOk();
        $errors = $response->json('errors') ?? [];
        expect($errors)->toBe([], $errors[0]['extensions']['debugMessage'] ?? $errors[0]['message'] ?? '');
        $books = $response->json('data.books');
        expect(array_column($books, 'id'))->toBe($expectedIds);
        foreach ($books as $book) {
            expect($book['status'])->toBe($book['id'] === $available->id ? 'available' : 'borrowed');
        }
    }
});

it('authenticates GraphQL writes with Sanctum and requires POST', function (): void {
    $genre = Genre::factory()->create();
    $query = 'mutation {
        createBook(title: "GraphQL token fixture", author: "Demo Author", publication_year: 2024, genre_id: '.$genre->id.') { title }
    }';

    $member = User::factory()->create(['role' => UserRoles::USER]);
    $this->postJson('/graphql', ['query' => $query], [
        'Authorization' => 'Bearer '.$member->createToken('graphql')->plainTextToken,
    ])->assertJsonStructure(['errors']);
    $this->assertDatabaseMissing('books', ['title' => 'GraphQL token fixture']);

    app('auth')->forgetGuards();
    $staff = User::factory()->create(['role' => UserRoles::LIBRARIAN]);
    $headers = ['Authorization' => 'Bearer '.$staff->createToken('graphql')->plainTextToken];
    $this->getJson('/graphql?'.http_build_query(['query' => $query]), $headers)
        ->assertJsonPath('errors.0.message', 'Use POST to create a book.');
    $this->assertDatabaseMissing('books', ['title' => 'GraphQL token fixture']);

    $this->postJson('/graphql', ['query' => $query], $headers)
        ->assertJsonPath('data.createBook.title', 'GraphQL token fixture');
});
