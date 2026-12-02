<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Genre;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookApiTest extends TestCase
{
    use RefreshDatabase;

    // API書籍一覧の検索・絞り込み
    public function test_can_search_and_filter_books_with_parameters(): void
    {
        $genre = Genre::factory()->create();
        
        $matchBook = Book::factory()->create(['title' => 'Laravel入門', 'author' => '山田']);
        $matchBook->genres()->attach($genre);

        $otherBook = Book::factory()->create(['title' => '住みにごり', 'author' => 'たかたけし']);

        $response = $this->getJson('/api/v1/books?keyword=Laravel&genre_id=' . $genre->id);

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonFragment(['title' => 'Laravel入門'])
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id', 'title', 'author', 'average_rating', 'reviews_count', 'genres'
                    ]
                ]
            ]);
    }

    // API一覧のページネーション
    public function test_pagination_structure_is_returned_correctly(): void
    {
        Book::factory()->count(25)->create();

        $response = $this->getJson('/api/v1/books?page=2&per_page=10');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data',
                'links' => ['first', 'last', 'prev', 'next'],
                'meta' => ['current_page', 'from', 'last_page', 'per_page', 'to', 'total']
            ])
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.per_page', 10);
    }

    // 存在しない書籍IDでの取得時に404が返る
    public function test_returns_404_when_book_id_does_not_exist(): void
    {
        $response = $this->getJson('/api/v1/books/99999');

        $response->assertStatus(404);
    }

    // 未認証ユーザーは書き込み系APIで401が返る
    public function test_unauthenticated_user_cannot_create_update_delete_books(): void
    {
        $owner = User::factory()->create();
        $genre = Genre::factory()->create();
        $book = Book::factory()->create(['user_id' => $owner->id]);

        $this->postJson('/api/v1/books', [
            'title' => 'テスト書籍',
            'author' => 'テスト著者',
            'genre_ids' => [$genre->id],
        ])->assertStatus(401);

        $this->putJson("/api/v1/books/{$book->id}", [
            'title' => '更新書籍',
            'author' => '更新著者',
            'genre_ids' => [$genre->id],
        ])->assertStatus(401);

        $this->deleteJson("/api/v1/books/{$book->id}")->assertStatus(401);
    }

    // 他人の書籍は更新・削除できず403が返る
    public function test_other_users_cannot_update_or_delete_books(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $genre = Genre::factory()->create();
        $book = Book::factory()->create([
            'user_id' => $owner->id,
            'title' => '元のタイトル',
            ]);

        Sanctum::actingAs($otherUser);

        $this->putJson("/api/v1/books/{$book->id}", [
            'title' => '更新書籍',
            'author' => '更新著者',
            'genre_ids' => [$genre->id],
        ])->assertStatus(403);

        $this->deleteJson("/api/v1/books/{$book->id}")->assertStatus(403);

        $this->assertDatabaseHas('books', [
            'id' => $book->id,
            'title' => '元のタイトル',
            ]);
    }

    // 認証済み書籍を登録でき201と作成者user_idが保存される
    public function test_authenticated_user_can_create_book_and_user_id_is_saved(): void
    {
        $user = User::factory()->create();
        $genre = Genre::factory()->create();

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/books', [
            'title' => '新規書籍',
            'author' => '著者名',
            'isbn' => '1234567890111',
            'genre_ids' => [$genre->id],
        ]);

        $response->assertStatus(201)
            ->assertJsonFragment(['title' => '新規書籍']);

        $this->assertDatabaseHas('books', [
            'title' => '新規書籍',
            'user_id' => $user->id,
        ]);
    }


    // バリデーションエラー時に422が返る（登録時）
    public function test_returns_422_on_book_creation_validation_error(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/books', [
            'title' => '',
            'author' => '著者名',
            'isbn' => 'invalid-isbn',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['title', 'isbn', 'genre_ids']);
    }

    // バリデーションエラー時に422が返る（更新時）
    public function test_returns_422_on_book_update_validation_error(): void
    {
        $user = User::factory()->create();
        $book = Book::factory()->create(['user_id' => $user->id]);

        Sanctum::actingAs($user);

        $response = $this->putJson("/api/v1/books/{$book->id}", [
            'title' => '',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['title']);
    }

    // 書籍削除時に関連データも削除されること
    public function test_cascade_deletion_deletes_related_data_when_book_is_deleted(): void
    {
        $user = User::factory()->create();
        $book = Book::factory()->create(['user_id' => $user->id]);
        $genre = Genre::factory()->create();

        $book->genres()->attach($genre);
        $review = Review::factory()->create(['book_id' => $book->id, 'user_id' => $user->id]);
        $book->favorites()->create(['user_id' => $user->id]);

        Sanctum::actingAs($user);

        $response = $this->deleteJson("/api/v1/books/{$book->id}");

        $response->assertStatus(204);

        $this->assertDatabaseMissing('books', ['id' => $book->id]);
        $this->assertDatabaseMissing('reviews', ['id' => $review->id]);
        $this->assertDatabaseMissing('favorites', ['book_id' => $book->id]);
        // ジャンル本体ではない、中間テーブルの紐づきが消えている
        $this->assertDatabaseMissing('book_genre', ['book_id' => $book->id, 'genre_id' => $genre->id]);
        // ジャンル自体は削除されない
        $this->assertDatabaseHas('genres', ['id' => $genre->id]);
    }
}  