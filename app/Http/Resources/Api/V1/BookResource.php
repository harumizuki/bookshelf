<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BookResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'user_id' => (int) $this->user_id,
            'title' => $this->title,
            'author' => $this->author,
            'isbn' => (string) $this->isbn,
            'published_date' => $this->published_date->toDateString(),
            'description' => $this->description,
            'image_url' => $this->image_url,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'genres' => $this->genres->map(fn ($genre) => ['id' => (int) $genre->id, 'name' => $genre->name]),
            'reviews_count' => (int) $this->reviews_count,
            'reviews_avg_rating' => $this->reviews_avg_rating === null ? null : round((float) $this->reviews_avg_rating, 1),
        ];
    }
}
