<?php

namespace Tests\Feature\Api\V1;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class BookApiErrorTest extends BookApiTestCase
{
    private const BOOKS = '/api/v1/books';

    public function test_rate_limit_uses_existing_threshold_and_preserves_retry_headers(): void
    {
        $this->freezeTime();
        for ($i = 0; $i < 60; $i++) {
            $this->get(self::BOOKS)->assertOk();
        }

        foreach ([[], ['Accept' => 'application/json']] as $headers) {
            $this->get(self::BOOKS, $headers)->assertStatus(429)->assertHeader('Content-Type', 'application/json')
                ->assertHeader('Retry-After', '60')->assertHeader('X-RateLimit-Reset', (string) now()->addMinute()->timestamp)
                ->assertHeader('X-RateLimit-Limit', '60')->assertHeader('X-RateLimit-Remaining', '0')
                ->assertExactJson(['message' => 'リクエストが多すぎます。しばらく時間をおいて再度お試しください。']);
        }
        $this->travel(61)->seconds();
        $this->get(self::BOOKS)->assertOk();
    }

    public static function endpoints(): array
    {
        return [
            ['GET', self::BOOKS], ['GET', self::BOOKS.'/41'], ['POST', self::BOOKS],
            ['PUT', self::BOOKS.'/41'], ['DELETE', self::BOOKS.'/41'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_database_exception_is_reported_and_only_generic_json_is_returned(string $method, string $uri): void
    {
        // All five routes will hit a real query error on this test's isolated connection.
        $this->db->statement('ALTER TABLE books RENAME TO unavailable_books');
        $reports = 0;
        $this->app->make(ExceptionHandler::class)->reportable(function (QueryException $e) use (&$reports): void {
            $reports++;
        });

        foreach ([true, false] as $debug) {
            config(['app.debug' => $debug]);
            foreach ([[], ['HTTP_ACCEPT' => 'application/json']] as $headers) {
                $this->call($method, $uri, [], [], [], ['CONTENT_TYPE' => 'application/json'] + $headers, '{"isbn":"0000000000041"}')
                    ->assertStatus(500)->assertHeader('Content-Type', 'application/json')
                    ->assertExactJson(['message' => '処理に失敗しました。']);
            }
        }
        $this->assertSame(4, $reports);
    }

    public function test_other_http_exceptions_keep_their_status_and_headers(): void
    {
        $this->db->beforeExecuting(fn () => throw new ServiceUnavailableHttpException(15, 'Maintenance'));
        $this->getJson(self::BOOKS)->assertStatus(503)->assertHeader('Retry-After', '15')
            ->assertJsonPath('message', 'Maintenance');
    }

    public function test_web_errors_still_follow_the_requested_response_format(): void
    {
        config(['app.debug' => false]);
        $this->db->statement('ALTER TABLE books RENAME TO unavailable_books');
        $this->get('/books')->assertStatus(500)->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        $this->getJson('/books')->assertStatus(500)->assertJsonPath('message', 'Server Error');

        $this->db->beforeExecuting(fn () => throw new ThrottleRequestsException('Too Many Attempts.'));
        $this->get('/books')->assertStatus(429)->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        $this->getJson('/books')->assertStatus(429)->assertJsonPath('message', 'Too Many Attempts.');
    }
}
