<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('レビューの編集') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-2xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6 text-gray-900">
                    <div class="mb-4">
                        <p class="text-gray-600">書籍: <span class="font-semibold">{{ $review->book->title }}</span></p>
                    </div>

                    @php
                        $hasOldInput = session()->hasOldInput();
                        $oldRating = old('rating', $hasOldInput ? '' : $review->rating);
                        $selectedRating = is_int($oldRating) || is_string($oldRating) ? (string) $oldRating : '';
                        $displayRating = in_array($selectedRating, ['1', '2', '3', '4', '5'], true) ? (int) $selectedRating : 0;
                        $canUpdate = Route::has('reviews.update');
                        $oldComment = old('comment', $hasOldInput ? '' : $review->comment);
                        $commentInput = is_string($oldComment) ? $oldComment : '';
                    @endphp
                    @if ($canUpdate)
                    <form action="{{ route('reviews.update', $review) }}" method="POST" novalidate>
                    @else
                        <div>
                    @endif
                        @csrf
                        @method('PUT')

                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-2">評価 <span class="text-red-500">*</span></label>
                            <div class="flex gap-2" x-data="{ rating: {{ $displayRating }} }">
                                @for($i = 1; $i <= 5; $i++)
                                    <label class="cursor-pointer">
                                        <input type="radio" name="rating" value="{{ $i }}" class="sr-only peer" x-model.number="rating" aria-label="{{ $i }}点" {{ $selectedRating === (string) $i ? 'checked' : '' }} required>
                                        <span class="text-2xl {{ $displayRating >= $i ? 'text-yellow-400' : 'text-gray-300' }} peer-focus-visible:ring-2 peer-focus-visible:ring-blue-500"
                                            :class="{ 'text-yellow-400': rating >= {{ $i }}, 'text-gray-300': rating < {{ $i }} }">★</span>
                                    </label>
                                @endfor
                            </div>
                            @error('rating')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="mb-4">
                            <label for="comment" class="block text-sm font-medium text-gray-700 mb-2">コメント <span class="text-red-500">*</span></label>
                            <textarea name="comment" id="comment" rows="4" class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">{{ $commentInput }}</textarea>
                            @error('comment')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="flex items-center justify-end">
                            <a href="{{ route('books.show', $review->book) }}" class="text-gray-600 hover:text-gray-900 mr-4">キャンセル</a>
                            <button type="submit" @disabled(! $canUpdate)
                                class="{{ $canUpdate ? 'bg-blue-500 hover:bg-blue-700' : 'bg-gray-400 cursor-not-allowed' }} text-white font-bold py-2 px-4 rounded">
                                更新する
                            </button>
                        </div>
                    @if ($canUpdate)
                    </form>
                    @else
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
