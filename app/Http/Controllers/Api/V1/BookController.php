<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\GoogleBooksService;
use Illuminate\Http\JsonResponse;
use App\Http\Requests\Api\V1\StoreBookRequest;
use App\Http\Requests\Api\V1\UpdateBookRequest;
use App\Http\Requests\Api\V1\SearchBookRequest;
use App\Http\Resources\Api\V1\BookResource;
use App\Models\Book;
use Illuminate\Http\Request;

class BookController extends Controller
{
    public function __construct(
        private readonly GoogleBooksService $googleBooksService
    ) {}
    // 書籍一覧の取得
    public function index(SearchBookRequest $request)
    {
        $query = Book::with(['genres', 'user'])
            ->withCount('reviews')
            ->withAvg('reviews', 'rating');

        // キーワード検索（タイトルまたは著者名）
        if ($request->filled('keyword')) {
            $keyword = $request->keyword;
            $query->where(function ($q) use ($keyword) {
                $q->where('title', 'like', "%{$keyword}%")
                  ->orWhere('author', 'like', "%{$keyword}%");
            });
        }

        // ジャンルIDによる絞り込み
        if ($request->filled('genre_id')) {
            $query->whereHas('genres', function ($q) use ($request) {
                $q->where('genres.id', $request->genre_id);
            });
        }

        //　並び替え
        $sort = $request->input('sort', 'latest'); // デフォルトは最新順

        match ($sort) {
            'oldest' => $query
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc'),
            'title' => $query
                ->orderBy('title', 'asc')
                ->orderBy('id', 'asc'),
            'rating' => $query
                ->orderByRaw('reviews_avg_rating IS NULL ASC')
                ->orderByDesc('reviews_avg_rating')
                ->orderByDesc('id'),
            default => $query
                ->orderBy('created_at', 'desc')
                ->orderByDesc('id'),
        };

        // 1ページあたりの件数
        $perPage = (int) $request->input('per_page', 20);

        $books = $query->paginate($perPage);

        return BookResource::collection($books);
    }

    // 書籍詳細の取得
    public function show(Book $book)
    {
        $book->load(['genres', 'user', 'reviews.user'])
            ->loadCount('reviews')
            ->loadAvg('reviews', 'rating');

        return new BookResource($book);
    }

    // 新規書籍の登録
    public function store(StoreBookRequest $request)
    {
        $this->authorize('create', Book::class);

        $validated = $request->validated();
        
        $validated['user_id'] = $request->user()->id; // 認証ユーザーのIDを設定

        $genreIds = $validated['genre_ids'] ?? [];
        unset($validated['genre_ids']);

        $book = Book::create($validated);

        // 中間テーブルへの紐付け
        if (!empty($genreIds)) {
            $book->genres()->attach($genreIds);
        }

        $book->load(['genres', 'user']);

        return (new BookResource($book))
            ->response()
            ->setStatusCode(201);
    }

    // 書籍情報の更新
    public function update(UpdateBookRequest $request, Book $book)
    {
        $this->authorize('update', $book);

        $validated = $request->validated();
        $genreIds = $validated['genre_ids'] ?? [];
        unset($validated['genre_ids']);

        $book->update($validated);

        if (!empty($genreIds)) {
            $book->genres()->sync($genreIds);
        }

        $book->load(['genres', 'user'])
            ->loadCount('reviews')
            ->loadAvg('reviews', 'rating');

        return new BookResource($book);
    }

    // 書籍の削除
    public function destroy(Request $request, Book $book)
    {
        $this->authorize('delete', $book);

        $book->delete();

        return response()->noContent();
    }

    // ISBNによる書籍検索
    public function searchByIsbn(string $isbn): JsonResponse
    {
        $normalizedIsbn = preg_replace('/[^0-9]/', '', $isbn);

        if (preg_match('/^\d{13}$/', $normalizedIsbn) !== 1) {
            return response()->json([
                'message' => 'ISBNは13桁の数字で入力してください。'], 422);
        }

        $bookData = $this->googleBooksService->findByIsbn($normalizedIsbn);

        if ($bookData === null) {
            return response()->json([
                'message' => '指定された書籍は見つかりませんでした。'], 404);
        }

        return response()->json($bookData);
    }
}