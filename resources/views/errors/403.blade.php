@extends('errors::minimal')

@section('title', 'アクセス拒否')
@section('code', '403')

@php
    $message = 'この操作を行う権限がありません。';
    $userId = auth('web')->getUser()?->getAuthIdentifier();
    $previous = $exception->getPrevious();
    $denial = $previous instanceof \Illuminate\Auth\Access\AuthorizationException
        ? $previous->response() : null;
    $policyDenied = $denial?->denied() && $denial->message() === null;

    if ($userId !== null && request()->routeIs('reviews.like') && $policyDenied) {
        $review = request()->route('review');
        if ($review instanceof \App\Models\Review && $review->user_id !== null
            && (string) $review->user_id === (string) $userId) {
            $message = '自分のレビューにはいいねできません。';
        }
    }

    if ($userId !== null && request()->routeIs('genres.destroy')
        && request()->route('genre') instanceof \App\Models\Genre) {
        // GenrePolicy denies linked genres. A link created after its check triggers abort(403).
        $conflict = $exception::class === \Symfony\Component\HttpKernel\Exception\HttpException::class
            && $previous === null && $exception->getMessage() === '';
        if ($policyDenied || $conflict) {
            $message = '書籍が登録されているジャンルは削除できません。';
        }
    }
@endphp

@section('message', $message)
