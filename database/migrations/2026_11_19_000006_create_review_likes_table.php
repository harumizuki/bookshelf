<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete()->restrictOnUpdate();
            $table->foreignId('review_id')->index()->constrained()->cascadeOnDelete()->restrictOnUpdate();
            $table->unique(['user_id', 'review_id']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_likes');
    }
};
