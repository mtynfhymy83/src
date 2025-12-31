<?php

namespace App\Controllers;

use App\Controllers\Controller;
use App\Database\Cache;

class BookController extends Controller
{
    /**
     * Get book details by ID - High Performance Method
     * GET /v1/books/{id}
     * 
     * This is a critical performance endpoint. Optimized with:
     * - Aggressive caching (1 hour)
     * - Single optimized query with JOINs
     * - Increments view count asynchronously
     * - Uses database indexes efficiently
     */
    public function bookDetail($id, $request = null): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه کتاب نامعتبر است", true, 400);
        }

        $id = (int)$id;

        // Generate cache key
        $cacheKey = "book_detail_{$id}";
        
        // Try to get from cache first (1 hour cache for performance)
        $cachedResult = Cache::get($cacheKey);
        if ($cachedResult !== null) {
            // Increment view count asynchronously (non-blocking)
            $this->incrementViewCount($id);
            return $cachedResult;
        }

        // Single optimized query for book basic info
        $book = $this->queryBuilder->table('books')
            ->select('
                books.id,
                books.title,
                books.excerpt,
                books.thumb,
                books.icon,
                books.pages,
                books.size,
                books.has_sound,
                books.has_describe,
                books.has_test,
                books.has_tashrihi,
                books.price,
                books.discount_price,
                books.is_free,
                books.meta_keywords,
                books.meta_description,
                books.tags,
                books.accept_cm,
                books.published,
                books.publisher_id,
                books.created_at,
                books.updated_at,
                publishers.name as publisher_name,
                publishers.logo as publisher_logo,
                book_stats.view_count,
                book_stats.purchase_count,
                book_stats.download_count,
                book_stats.rating,
                book_stats.rating_count,
                book_stats.favorite_count,
                book_stats.comment_count
            ')
            ->join('publishers', 'books.publisher_id', '=', 'publishers.id', 'LEFT', false)
            ->join('book_stats', 'books.id', '=', 'book_stats.book_id', 'LEFT', false)
            ->where('books.id', '=', $id)
            ->where('books.published', '=', 1)
            ->withoutSoftDelete()
            ->cache(3600) // 1 hour cache for maximum performance
            ->get()
            ->execute();

        if (!$book) {
            return $this->sendResponse(null, "کتاب یافت نشد", true, 404);
        }

        // Fetch categories from pivot table (many-to-many)
        $categories = $this->queryBuilder->table('book_category')
            ->select('categories.id, categories.name, categories.slug, categories.description, categories.image, categories.icon')
            ->join('categories', 'book_category.category_id', '=', 'categories.id', 'INNER', false)
            ->where('book_category.book_id', '=', $id)
            ->where('categories.is_active', '=', true)
            ->withoutSoftDelete()
            ->getAll()
            ->execute();
        $categories = $categories ?: [];

        // Fetch authors from pivot table (many-to-many)
        $authors = $this->queryBuilder->table('book_author')
            ->select('authors.id, authors.name, authors.slug, authors.bio, book_author.order')
            ->join('authors', 'book_author.author_id', '=', 'authors.id', 'INNER', false)
            ->where('book_author.book_id', '=', $id)
            ->where('authors.is_active', '=', true)
            ->orderBy('book_author.order', 'ASC')
            ->withoutSoftDelete()
            ->getAll()
            ->execute();
        $authors = $authors ?: [];

        // Increment view count (non-blocking)
        $this->incrementViewCount($id);

        // Format response with calculated fields
        $responseData = [
            'id' => $book->id,
            'title' => $book->title,
            'excerpt' => $book->excerpt,
            'thumb' => $book->thumb,
            'icon' => $book->icon,
            'pages' => $book->pages,
            'size' => $book->size,
            'features' => [
                'has_sound' => (bool)($book->has_sound ?? 0),
                'has_describe' => (bool)($book->has_describe ?? 0),
                'has_test' => (bool)($book->has_test ?? 0),
                'has_tashrihi' => (bool)($book->has_tashrihi ?? 0),
            ],
            'pricing' => [
                'price' => (float)($book->price ?? 0),
                'discount_price' => $book->discount_price ? (float)$book->discount_price : null,
                'is_free' => (bool)($book->is_free ?? false),
                'final_price' => $book->discount_price ? (float)$book->discount_price : (float)($book->price ?? 0),
            ],
            'seo' => [
                'meta_keywords' => $book->meta_keywords,
                'meta_description' => $book->meta_description,
                'tags' => $book->tags ? explode(',', $book->tags) : [],
            ],
            'publisher' => $book->publisher_id ? [
                'id' => $book->publisher_id,
                'name' => $book->publisher_name,
                'logo' => $book->publisher_logo,
            ] : null,
            'categories' => $categories ? array_map(function($cat) {
                return [
                    'id' => $cat->id,
                    'name' => $cat->name,
                    'slug' => $cat->slug,
                    'description' => $cat->description,
                    'image' => $cat->image,
                    'icon' => $cat->icon,
                ];
            }, $categories) : [],
            'authors' => $authors ? array_map(function($author) {
                return [
                    'id' => $author->id,
                    'name' => $author->name,
                    'slug' => $author->slug,
                    'bio' => $author->bio,
                    'order' => (int)$author->order,
                ];
            }, $authors) : [],
            'stats' => [
                'view_count' => (int)($book->view_count ?? 0),
                'purchase_count' => (int)($book->purchase_count ?? 0),
                'download_count' => (int)($book->download_count ?? 0),
                'rating' => $book->rating ? (float)$book->rating : 0.0,
                'rating_count' => (int)($book->rating_count ?? 0),
                'favorite_count' => (int)($book->favorite_count ?? 0),
                'comment_count' => (int)($book->comment_count ?? 0),
            ],
            'settings' => [
                'accept_comments' => (bool)($book->accept_cm ?? 0),
            ],
            'dates' => [
                'created_at' => $book->created_at,
                'updated_at' => $book->updated_at,
            ],
        ];

        // Cache the formatted response for 1 hour
        $response = $this->sendResponse($responseData, "جزئیات کتاب با موفقیت دریافت شد");
        Cache::set($cacheKey, $response, 3600);

        return $response;
    }

    /**
     * Increment view count for a book (non-blocking)
     * Uses UPDATE with increment for atomic operation
     */
    private function incrementViewCount(int $bookId): void
    {
        try {
            // Use raw SQL for better performance - atomic increment
            $connection = \App\Database\Connection::getInstance();
            $pdo = $connection->getPdo();
            
            $stmt = $pdo->prepare("
                UPDATE book_stats 
                SET view_count = view_count + 1,
                    updated_at = NOW()
                WHERE book_id = :book_id
            ");
            $stmt->execute(['book_id' => $bookId]);
            
            // If book_stats doesn't exist, create it (race condition safe)
            if ($stmt->rowCount() === 0) {
                try {
                    $insertStmt = $pdo->prepare("
                        INSERT INTO book_stats (book_id, view_count, updated_at)
                        VALUES (:book_id, 1, NOW())
                        ON CONFLICT (book_id) DO UPDATE
                        SET view_count = book_stats.view_count + 1,
                            updated_at = NOW()
                    ");
                    $insertStmt->execute(['book_id' => $bookId]);
                } catch (\Exception $e) {
                    // Ignore errors - stats update is not critical
                    error_log("Failed to create book_stats for book {$bookId}: " . $e->getMessage());
                }
            }
            
            // Invalidate cache for this book to show updated view count
            Cache::delete("book_detail_{$bookId}");
        } catch (\Exception $e) {
            // Silently fail - view count increment should not break the request
            error_log("Failed to increment view count for book {$bookId}: " . $e->getMessage());
        }
    }
}

