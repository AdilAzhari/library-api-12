<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Book;
use GraphQL\Type\Definition\Type;
use GraphQL\Error\UserError;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Mutation;

final class CreateBookMutation extends Mutation
{
    protected $attributes = [
        'name' => 'createBook',
        'description' => 'Creates a new book',
    ];

    public function type(): Type
    {
        return GraphQL::type('Book'); // Returns the BookType
    }

    public function args(): array
    {
        return [
            'title' => [
                'type' => Type::nonNull(Type::string()),
                'description' => 'Title of the book',
            ],
            'author' => [
                'type' => Type::nonNull(Type::string()),
                'description' => 'Author of the book',
            ],
            'publication_year' => [
                'type' => Type::nonNull(Type::int()),
                'description' => 'Year of publication',
            ],
            'genre_id' => [
                'type' => Type::nonNull(Type::id()),
                'description' => 'ID of an existing library genre',
            ],
        ];
    }

    public function resolve($root, $args)
    {
        if (! request()->isMethod('POST')) {
            throw new UserError('Use POST to create a book.');
        }

        Gate::forUser(Auth::guard('sanctum')->user())->authorize('create', Book::class);

        $book = Validator::make($args, [
            'title' => ['required', 'string', 'max:255'],
            'author' => ['required', 'string', 'max:255'],
            'publication_year' => ['required', 'integer', 'min:1900', 'max:'.now()->year],
            'genre_id' => ['required', 'integer', 'exists:genres,id'],
        ])->validate();

        return Book::query()->create($book);
    }
}
