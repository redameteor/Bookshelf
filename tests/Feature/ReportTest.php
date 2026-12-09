<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Genre;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;

class ReportTest extends TestCase
{
    /**
     * A basic feature test example.
     */
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get('/reports');

        $response->assertRedirect('/login');
    }

    public function test_authenticated_user_sees_all_four_report(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $genreHigh = Genre::factory()->create(['name' => '技術書']);
        $genreMid = Genre::factory()->create(['name' => '小説']);

        $book1 = Book::factory()->create([
            'user_id' => $user->id,
            'title' => 'Book 1',
            'author' => 'Author 1'
            ]);
            $book1->genres()->attach($genreHigh->id);

        $book2 = Book::factory()->create([
            'user_id' => $user->id,
            'title' => 'Book 2',
            'author' => 'Author 2'
        ]);
        $book2->genres()->attach($genreMid->id);

        $book3 = Book::factory()->create([
            'user_id' => $user->id,
            'title' => 'Book 3',
            'author' => 'Author 3'
        ]);
        $book3->genres()->attach($genreMid->id);

        // 対象ユーザーのレビュー
        Review::factory()->create([
            'user_id' => $user->id,
            'book_id' => $book1->id,
            'rating' => 5,
            'comment' => '最高の本!'
        ]);
        Review::factory()->create([
            'user_id' => $user->id,
            'book_id' => $book2->id,
            'rating' => 4,
            'comment' => 'とても参考になった。'
        ]);
        Review::factory()->create([
            'user_id' => $user->id,
            'book_id' => $book3->id,
            'rating' => 3,
            'comment' => 'まあまあかな。'
        ]);

        // 他のユーザーのレビューは含まれない
        Review::factory()->create([
            'user_id' => $otherUser->id,
            'book_id' => $book1->id,
            'rating' => 5,
        ]);

        $response = $this->actingAs($user)->get('/reports');

        $response->assertOk()
            ->assertViewIs('reports.index')
            ->assertViewHas('stats', function (array $stats) use ($book1, $book2, $book3, $genreHigh, $genreMid): bool {
                // 基本サマリー
                $this->assertSame(3, $stats['summary']['total_reviews']);
                $this->assertSame(3, $stats['summary']['books_read']);
                $this->assertEqualsWithDelta(4.0, $stats['summary']['average_rating'], 0.01);

                // 評価分布
                $distribution = collect($stats['rating_distribution'])->values()->all();
                $this->assertSame([0, 0, 1, 1, 1], $distribution);

                // 高評価書籍 TOP5(★4以上)
                $topBookIds = array_column($stats['top_rated_books'], 'id');
                $this->assertSame([$book1->id, $book2->id], $topBookIds);
                $this->assertNotContains($book3->id, $topBookIds);

                // ジャンル別評価傾向 TOP5
                $topGenreIds = array_column($stats['genre_ratings'], 'id');
                $this->assertSame([$genreHigh->id, $genreMid->id], $topGenreIds);
                    
                return true;
            })
            ->assertSee('総レビュー数')
            ->assertSee('読了冊数')
            ->assertSee('平均評価')
            ->assertSee('評価分布')
            ->assertSee('高評価書籍 TOP5')
            ->assertSee('ジャンル別評価傾向 TOP5');
    }
}
