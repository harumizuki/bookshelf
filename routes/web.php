<?php

use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\BookController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\GenreController;
use App\Http\Controllers\RankingController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\ReviewLikeController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

Route::middleware('guest:web')->group(function () {
    Route::view('/login', 'auth.login')->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store']);
    Route::view('/register', 'auth.register')->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store']);
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth:web')
    ->name('logout');

Route::middleware('auth:web')->group(function () {
    Route::get('/genres', [GenreController::class, 'index'])->name('genres.index');
    Route::get('/genres/create', [GenreController::class, 'create'])->name('genres.create');
    Route::post('/genres', [GenreController::class, 'store'])->name('genres.store');
    Route::get('/genres/{genre}', [GenreController::class, 'show'])->name('genres.show');
    Route::get('/genres/{genre}/edit', [GenreController::class, 'edit'])->name('genres.edit');
    Route::put('/genres/{genre}', [GenreController::class, 'update'])->name('genres.update');
    Route::delete('/genres/{genre}', [GenreController::class, 'destroy'])->name('genres.destroy');
});

Route::get('/books', [BookController::class, 'index'])->name('books.index');
Route::post('/books', [BookController::class, 'store'])->middleware('auth:web')->name('books.store');
Route::get('/books/create', [BookController::class, 'create'])->middleware('auth:web')->name('books.create');
Route::get('/books/{book}', [BookController::class, 'show'])->name('books.show');
Route::get('/books/{book}/edit', [BookController::class, 'edit'])->middleware('auth:web')->name('books.edit');
Route::put('/books/{book}', [BookController::class, 'update'])->middleware('auth:web')->name('books.update');
Route::delete('/books/{book}', [BookController::class, 'destroy'])->middleware('auth:web')->name('books.destroy');

Route::post('/books/{book}/reviews', [ReviewController::class, 'store'])->middleware('auth:web')->name('reviews.store');

Route::get('/reviews/{review}/edit', [ReviewController::class, 'edit'])->middleware('auth:web')->name('reviews.edit');
Route::put('/reviews/{review}', [ReviewController::class, 'update'])->middleware('auth:web')->name('reviews.update');
Route::delete('/reviews/{review}', [ReviewController::class, 'destroy'])->middleware('auth:web')->name('reviews.destroy');

Route::post('/books/{book}/favorites', [FavoriteController::class, 'toggle'])->middleware('auth:web')->name('favorites.toggle');
Route::get('/favorites', [FavoriteController::class, 'index'])->middleware('auth:web')->name('favorites.index');

Route::post('/reviews/{review}/like', [ReviewLikeController::class, 'toggle'])->middleware('auth:web')->name('reviews.like');

Route::get('/ranking', [RankingController::class, 'index'])->name('ranking.index');
