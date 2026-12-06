<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexBookRequest;
use App\Http\Resources\Api\V1\BookCollection;
use App\Http\Resources\Api\V1\BookDetailResource;
use App\Models\Book;
use Illuminate\Http\JsonResponse;

class BookController extends Controller
{
    public function index(IndexBookRequest $request): BookCollection
    {
        $filters = $request->validated();
        $query = Book::with(['genres' => fn ($genres) => $genres->orderBy('genres.id')])
            ->withAvg('reviews', 'rating')->withCount('reviews');

        if (isset($filters['keyword'])) {
            // Use an explicit escape character so %, _ and ! match literally.
            $pattern = '%'.strtr($filters['keyword'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function ($books) use ($pattern) {
                $books->whereRaw("books.title LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("books.author LIKE ? ESCAPE '!'", [$pattern]);
            });
        }
        if (isset($filters['genre_id'])) {
            $query->whereHas('genres', fn ($genres) => $genres->whereKey($filters['genre_id']));
        }

        $books = $query->orderByDesc('books.created_at')->orderByDesc('books.id')
            ->paginate((int) ($filters['per_page'] ?? 20), ['*'], 'page', (int) ($filters['page'] ?? 1));
        $books->appends($request->safe()->only(['keyword', 'genre_id', 'per_page']));

        return new BookCollection($books);
    }

    public function show(string $book): BookDetailResource|JsonResponse
    {
        $query = Book::with([
            'genres' => fn ($genres) => $genres->orderBy('genres.id'),
            'reviews' => fn ($reviews) => $reviews->orderByDesc('created_at')->orderByDesc('id'),
            'reviews.user:id,name',
        ])->withAvg('reviews', 'rating')->withCount('reviews');
        $detail = ctype_digit($book) ? $query->find($book) : null;

        if ($detail === null) {
            return response()->json(['message' => '書籍が見つかりません。'], 404);
        }

        return new BookDetailResource($detail);
    }
}
