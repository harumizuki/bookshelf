<?php

namespace Tests\Feature\Api\V1;

use PHPUnit\Framework\Attributes\DataProvider;

class BookShowTest extends BookApiTestCase
{
    public function test_guest_receives_only_public_fields_and_reviews_for_the_requested_book(): void
    {
        $this->book(1, ['description' => '紹介文', 'image_url' => 'https://example.com/book.jpg']);
        $this->book(2);
        $this->db->table('genres')->insert([['id' => 2, 'name' => '随筆'], ['id' => 1, 'name' => '小説']]);
        $this->db->table('book_genre')->insert([['book_id' => 1, 'genre_id' => 2], ['book_id' => 1, 'genre_id' => 1]]);
        foreach ([7 => '山田', 8 => '佐藤'] as $id => $name) {
            $this->db->table('users')->insert([
                'id' => $id, 'name' => $name, 'email' => $id.'@example.com',
                'password' => 'private-password', 'remember_token' => 'private-token',
            ]);
        }
        $recent = '2026-01-02 10:30:00';
        foreach ([
            [1, 1, 7, 1, $recent],
            [2, 1, 7, 5, $recent],
            [3, 1, 8, 5, null],
            [4, 2, 8, 2, $recent],
        ] as [$id, $book, $user, $rating, $posted]) {
            $this->db->table('reviews')->insert([
                'id' => $id, 'book_id' => $book, 'user_id' => $user,
                'rating' => $rating, 'comment' => '感想'.$id, 'created_at' => $posted,
            ]);
        }

        $this->db->enableQueryLog();
        $response = $this->get('/api/v1/books/1')->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertCount(4, $this->db->getQueryLog()); // Book with aggregates, genres, reviews, authors.
        $postedAt = '2026-01-02T10:30:00.000000Z';
        $author = ['id' => 7, 'name' => '山田'];
        $response->assertExactJson([
            'data' => [
                'id' => 1, 'user_id' => 9, 'title' => '本1', 'author' => '著者',
                'isbn' => '0000000000001', 'published_date' => '1905-01-01',
                'description' => '紹介文', 'image_url' => 'https://example.com/book.jpg',
                'created_at' => '2026-01-01T00:00:00.000000Z', 'updated_at' => null,
                'genres' => [['id' => 1, 'name' => '小説'], ['id' => 2, 'name' => '随筆']],
                'reviews_count' => 3, 'reviews_avg_rating' => 3.67,
                'reviews' => [
                    ['id' => 2, 'user' => $author, 'rating' => 5, 'comment' => '感想2', 'created_at' => $postedAt],
                    ['id' => 1, 'user' => $author, 'rating' => 1, 'comment' => '感想1', 'created_at' => $postedAt],
                    ['id' => 3, 'user' => ['id' => 8, 'name' => '佐藤'], 'rating' => 5, 'comment' => '感想3', 'created_at' => null],
                ],
            ],
        ]);
    }

    public function test_unreviewed_book_returns_empty_reviews_and_no_average(): void
    {
        $this->book(1);
        $this->getJson('/api/v1/books/1')->assertOk()
            ->assertJsonPath('data.genres', [])
            ->assertJsonPath('data.reviews', [])
            ->assertJsonPath('data.reviews_count', 0)
            ->assertJsonPath('data.reviews_avg_rating', null);
    }

    public static function missingBooks(): array
    {
        return [['999'], ['1abc']];
    }

    #[DataProvider('missingBooks')]
    public function test_unknown_book_returns_json_with_or_without_accept(string $id): void
    {
        $this->book(1);
        foreach ([[], ['Accept' => 'application/json']] as $headers) {
            $this->get('/api/v1/books/'.$id, $headers)->assertNotFound()
                ->assertHeader('Content-Type', 'application/json')
                ->assertExactJson(['message' => '書籍が見つかりません。']);
        }
    }
}
