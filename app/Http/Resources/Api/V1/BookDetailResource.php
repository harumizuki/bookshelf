<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Review;
use Illuminate\Http\Request;

class BookDetailResource extends BookResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'reviews' => $this->reviews->map(fn (Review $review) => [
                'id' => (int) $review->id,
                'user' => ['id' => (int) $review->user->id, 'name' => $review->user->name],
                'rating' => $review->rating,
                'comment' => $review->comment,
                'created_at' => $review->created_at?->toISOString(),
            ]),
        ];
    }
}
