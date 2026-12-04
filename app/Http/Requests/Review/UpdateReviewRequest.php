<?php

namespace App\Http\Requests\Review;

use App\Models\Review;
use LogicException;

class UpdateReviewRequest extends StoreReviewRequest
{
    private function routeReview(): Review
    {
        $review = $this->route('review');
        if (! $review instanceof Review || $review->getKey() === null) {
            throw new LogicException('UpdateReviewRequest requires a route-bound Review with a primary key.');
        }

        return $review;
    }

    public function authorize(): bool
    {
        // Reject non-owners before validation; the Controller also calls the Policy.
        return $this->user('web')?->can('update', $this->routeReview()) ?? false;
    }

    protected function getRedirectUrl(): string
    {
        return $this->redirector->getUrlGenerator()->route('reviews.edit', $this->routeReview());
    }
}
