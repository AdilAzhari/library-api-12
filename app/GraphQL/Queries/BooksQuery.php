<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Book;
use GraphQL\Type\Definition\Type;
use Illuminate\Database\Eloquent\Collection;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Query;

final class BooksQuery extends Query
{
    protected $attributes = [
        'name' => 'books',
    ];

    public function type(): Type
    {
        return Type::listOf(GraphQL::type('Book'));
    }

    public function args(): array
    {
        return [
            'id' => [
                'name' => 'id',
                'type' => Type::int(),
                'description' => 'Optional book ID to filter by',
            ],
            'status' => [
                'name' => 'status',
                'type' => Type::string(),
                'description' => 'Filter by status (available/reserved/borrowed)',
            ],
        ];
    }

    public function resolve(mixed $root, array $args): Collection
    {
        return Book::query()
            ->when(isset($args['id']), fn ($query) => $query->whereKey($args['id']))
            ->when(isset($args['status']), fn ($query) => $query->where('status', $args['status']))
            ->orderBy('id')
            ->get();
    }
}
