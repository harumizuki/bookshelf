<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index()->constrained()->restrictOnDelete()->restrictOnUpdate();
            $table->foreignId('book_id')->index()->constrained()->cascadeOnDelete()->restrictOnUpdate();
            $table->unsignedTinyInteger('rating');
            $table->text('comment');
            $table->timestamps();
        });

        // Only clean up after this invocation successfully created reviews.
        // MySQL DDL is not transactional; process interruption can still leave the table.
        try {
            DB::statement('ALTER TABLE reviews ADD CONSTRAINT reviews_rating_check CHECK (rating BETWEEN 1 AND 5)');
        } catch (Throwable $exception) {
            try {
                Schema::dropIfExists('reviews');
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            } finally {
                // Preserve the CHECK failure even if cleanup or reporting also fails.
                throw $exception;
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
