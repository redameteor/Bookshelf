<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Models\Genre;
use App\Models\Review;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $userReviews = Review::query()->where('user_id', $userId);

        // 基本サマリー
        $totalReviews = (clone $userReviews)->count();
        $booksRead = (clone $userReviews)->distinct('book_id')->count('book_id');
        $averageRating = (float) ((clone $userReviews)->avg('rating') ?? 0);

        // 評価分布
        $rawCounts = (clone $userReviews)
            ->selectRaw('rating, COUNT(*) as count')
            ->groupBy('rating')
            ->pluck('count', 'rating');

        $ratingDistribution = collect(range(1, 5))
        ->map(fn(int $rating): int => (int) ($rawCounts[$rating] ?? 0));

        // 高評価書籍 TOP5(★4以上)
        $topRatedBooks = Book::query()
            ->select('books.id', 'books.title', 'books.author')
            ->selectRaw('AVG(reviews.rating) as average_rating')
            ->join('reviews', 'books.id', '=', 'reviews.book_id')
            ->where('reviews.user_id', $userId)
            ->groupBy('books.id', 'books.title', 'books.author')
            ->havingRaw('AVG(reviews.rating) >= ?', [4])
            ->orderByDesc('average_rating')
            ->take(5)
            ->get()
            ->map(fn(Book $book): array => [
                'id' => $book->id,
                'title' => $book->title,
                'author' => $book->author,
                'rating' => (int) round((float)$book->average_rating),
            ])
            ->all();

            // ジャンル別評価傾向 TOP5
            $genreRatings = Genre::query()
                ->select('genres.name', 'genres.id')
                ->selectRaw('AVG(reviews.rating) as average_rating')
                ->selectRaw('COUNT(reviews.id) as review_count')
                ->join('book_genre', 'genres.id', '=', 'book_genre.genre_id')
                ->join('books', 'book_genre.book_id', '=', 'books.id')
                ->join('reviews', 'books.id', '=', 'reviews.book_id')
                ->where('reviews.user_id', $userId)
                ->groupBy('genres.name', 'genres.id')
                ->orderByDesc('average_rating')
                ->orderByDesc('review_count')
                ->orderBy('genres.id')
                ->take(5)
                ->get()
                ->map(fn(Genre $genre): array => [
                    'id' => $genre->id,
                    'name' => $genre->name,
                    'count' => (int) $genre->review_count,
                    'average_rating' => (float)$genre->average_rating,
                ])
                ->all();

            return view('reports.index', [
                'stats' => [
                    'summary' => [
                        'total_reviews' => $totalReviews,
                        'books_read' => $booksRead,
                        'average_rating' => $averageRating,
                    ],
                    'rating_distribution' => $ratingDistribution,
                    'top_rated_books' => $topRatedBooks,
                    'genre_ratings' => $genreRatings
                ],
            ]);
    }
}
