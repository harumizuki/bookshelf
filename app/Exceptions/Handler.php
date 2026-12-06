<?php

namespace App\Exceptions;

use App\Models\Book;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    public function render($request, Throwable $e)
    {
        if ($request->routeIs('api.v1.books.update') && $e instanceof ModelNotFoundException && $e->getModel() === Book::class) {
            return response()->json(['message' => '書籍が見つかりません。'], 404);
        }

        $response = parent::render($request, $e);
        if ($request->routeIs('api.v1.books.store', 'api.v1.books.update', 'api.v1.books.destroy') && $response->getStatusCode() === 500) {
            return response()->json(['message' => '処理に失敗しました。'], 500);
        }

        return $response;
    }

    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });
    }
}
