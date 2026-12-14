<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexBookRequest;
use App\Http\Requests\Api\V1\StoreBookRequest;
use App\Http\Requests\Api\V1\UpdateBookRequest;
use App\Http\Resources\Api\V1\BookCollection;
use App\Http\Resources\Api\V1\BookDetailResource;
use App\Http\Resources\Api\V1\BookResource;
use App\Models\Book;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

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

    public function store(StoreBookRequest $request): JsonResponse
    {
        $created = $this->saveBook(new Book, $request);

        return (new BookResource($created))->response()->setStatusCode(201)
            ->header('Location', route('api.v1.books.show', $created));
    }

    public function update(UpdateBookRequest $request, Book $book): BookResource
    {
        return new BookResource($this->saveBook($book, $request));
    }

    private function saveBook(Book $book, StoreBookRequest $request): Book
    {
        try {
            return $book->getConnection()->transaction(function () use ($book, $request): Book {
                $genreIds = $request->lockValidatedGenres($book->getConnection());
                if ($book->exists) {
                    // Serialize replacements and fill from the latest committed row.
                    $book = Book::lockForUpdate()->findOrFail($book->getKey());
                }
                $book->fill($request->safe()->only([
                    'user_id', 'title', 'author', 'isbn', 'published_date', 'description', 'image_url',
                ]));
                if (! $book->save()) {
                    throw new RuntimeException('Failed to save book.');
                }
                if ($book->wasRecentlyCreated) {
                    $book->genres()->attach($genreIds);
                } else {
                    // Compare accepted integer strings (including "+1") with stored IDs consistently.
                    $book->genres()->sync(array_map('intval', $genreIds));
                }

                return Book::with(['genres' => fn ($genres) => $genres->orderBy('genres.id')])
                    ->withAvg('reviews', 'rating')->withCount('reviews')->findOrFail($book->getKey());
            });
        } catch (UniqueConstraintViolationException $e) {
            // Match the driver diagnostic, which does not include Laravel's SQL/bindings.
            $diagnostic = $e->errorInfo[2] ?? '';
            $isbnConflict = $diagnostic === 'UNIQUE constraint failed: books.isbn'
                || (($e->errorInfo[1] ?? null) === 1062 && preg_match("/for key '(?:books\.)?books_isbn_unique'$/i", $diagnostic));
            if (! $isbnConflict) {
                throw $e;
            }

            throw new HttpResponseException(response()->json([
                'message' => '入力内容に誤りがあります。',
                'errors' => ['isbn' => [$request->messages()['isbn.unique']]],
            ], 422));
        }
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

    public function destroy(string $book): Response|JsonResponse
    {
        $id = ltrim($book, '0');
        if (ctype_digit($book) && strlen($id) <= 20) {
            // BIGINT UNSIGNED fits in 20 decimal digits. Cast the parameter (not the indexed
            // column) so MySQL compares exactly even beyond PHP's signed integer range.
            $deleted = Book::whereRaw('id = CAST(? AS DECIMAL(20, 0))', [$id === '' ? '0' : $id])->delete();
            if ($deleted === 1) {
                return response()->noContent();
            }
        }

        return response()->json(['message' => '書籍が見つかりません。'], 404);
    }
}
