<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Arr;

class BookCollection extends ResourceCollection
{
    public $collects = BookResource::class;

    public function paginationInformation(Request $request, array $paginated, array $default): array
    {
        return [
            'links' => $default['links'],
            'meta' => Arr::only($paginated, ['current_page', 'per_page', 'total', 'last_page', 'from', 'to']),
        ];
    }
}
