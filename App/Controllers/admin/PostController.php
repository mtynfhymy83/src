<?php

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Traits\PaginationTrait;
use App\Traits\CacheInvalidationTrait;
use App\Database\Cache;

class PostController extends Controller
{
    use PaginationTrait;
    use CacheInvalidationTrait;

    /**
     * List posts with pagination, filtering, and sorting
     * GET /v1/admin/api/posts
     */
    public function index($request = null): array
    {
        $pagination = $this->getPaginationParams($request, 20);
        
        // Get filter parameters
        $type = is_object($request) ? ($request->type ?? null) : ($request['type'] ?? null);
        $status = is_object($request) ? ($request->status ?? 'primary') : ($request['status'] ?? 'primary');
        $category = is_object($request) ? ($request->category ?? null) : ($request['category'] ?? null);
        $search = is_object($request) ? ($request->search ?? null) : ($request['search'] ?? null);
        $orderBy = is_object($request) ? ($request->order_by ?? 'updated_at') : ($request['order_by'] ?? 'updated_at');
        $orderDir = is_object($request) ? ($request->order_dir ?? 'DESC') : ($request['order_dir'] ?? 'DESC');

        // Build query - use books table (no soft delete column)
        $query = $this->queryBuilder->table('books')
            ->select('books.*')
            ->withoutSoftDelete();

        // Apply filters based on status
        switch ($status) {
            case 'draft':
                $query->where('books.draft', '=', 'books.id');
                break;
            case 'published':
                $query->where('books.published', '=', 1);
                $query->where('books.draft', 'IS', null);
                break;
            case 'trash':
            case 'recyclebin':
                $query->where('books.published', '=', 0);
                $query->where('books.draft', 'IS', null);
                break;
            case 'test':
                $query->where('books.published', '=', 2);
                break;
            case 'primary':
            default:
                // Show all non-draft books
                $query->where('books.draft', 'IS', null);
                break;
        }

        // Type filter - books don't have type column, so skip this
        // if ($type) {
        //     $query->where('books.type', '=', $type);
        // }

        // Category filter
        if ($category) {
            $query->where('books.category', '=', $category);
        }

        // Search filter
        if ($search) {
            $query->where('books.title', 'LIKE', "%{$search}%");
        }

        // Order by - map date_modified to updated_at for books table
        $orderColumn = $orderBy === 'date_modified' ? 'updated_at' : ($orderBy === 'date' ? 'created_at' : $orderBy);
        $query->orderBy("books.{$orderColumn}", $orderDir);

        // Get total count for pagination (before applying limit/offset)
        // Use fresh QueryBuilder instance to avoid state conflicts
        $countQuery = new \App\Database\QueryBuilder();
        $countQuery->table('books')
            ->select('COUNT(*) as total')
            ->withoutSoftDelete();
        
        // Apply same filters
        switch ($status) {
            case 'draft':
                $countQuery->where('books.draft', '=', 'books.id');
                break;
            case 'published':
                $countQuery->where('books.published', '=', 1);
                $countQuery->where('books.draft', 'IS', null);
                break;
            case 'trash':
            case 'recyclebin':
                $countQuery->where('books.published', '=', 0);
                $countQuery->where('books.draft', 'IS', null);
                break;
            case 'test':
                $countQuery->where('books.published', '=', 2);
                break;
            case 'primary':
            default:
                $countQuery->where('books.draft', 'IS', null);
                break;
        }
        
        // Type filter skipped for books
        // if ($type) {
        //     $countQuery->where('books.type', '=', $type);
        // }
        if ($category) {
            $countQuery->where('books.category', '=', $category);
        }
        if ($search) {
            $countQuery->where('books.title', 'LIKE', "%{$search}%");
        }
        
        $totalResult = $countQuery->cache(300)->get()->execute();
        $total = isset($totalResult->total) ? (int)$totalResult->total : 0;

        // Apply pagination
        $query->limit($pagination['limit']);
        if ($pagination['offset'] > 0) {
            $query->offset($pagination['offset']);
        }

        // Cache for 5-10 minutes
        $posts = $query->cache(300)->getAll()->execute();

        // Build response with pagination metadata
        $response = [
            'data' => $posts ?: [],
            'meta' => $this->buildPaginationMeta($total, $pagination['page'], $pagination['per_page'])
        ];

        return $this->sendResponse($response, "لیست کتاب‌ها با موفقیت دریافت شد");
    }

    /**
     * Get single post with metadata
     * GET /v1/admin/api/posts/{id}
     */
    public function show($id, $request = null): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه پست نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        // Get book
        $book = $this->queryBuilder->table('books')
            ->select('books.*, categories.name as category_name')
            ->join('categories', 'books.category', '=', 'categories.id', 'LEFT', false)
            ->where('books.id', '=', $id)
            ->withoutSoftDelete()
            ->cache(1800) // 30 minutes cache
            ->get()
            ->execute();

        if (!$book) {
            return $this->sendResponse(null, "کتاب یافت نشد", true, 404);
        }

        return $this->sendResponse($book, "کتاب با موفقیت دریافت شد");
    }

    /**
     * Create new post
     * POST /v1/admin/api/posts
     */
    public function store($request): array
    {
        if (is_array($request)) {
            $request = (object)$request;
        }

        // All posts are books - only title is required
        $this->validate([
            'title||required|string|min:1|max:500',
            'excerpt||string',
            'publisher||integer',
            'thumb||string',
            'price||numeric',
            'discount_price||numeric',
            'categories||array',
            'authors||array',
        ], $request);

        // Get current user from token
        $userToken = getPostDataInput();
        $authorId = $userToken->user_detail->id ?? null;

        if (!$authorId) {
            return $this->sendResponse(null, "کاربر یافت نشد", true, 401);
        }

        // Book creation: use books table with only specific fields allowed
        $createdAt = date('Y-m-d H:i:s');
        $bookData = [
            'title' => $request->title ?? '',
            'excerpt' => $request->excerpt ?? null,
            'publisher_id' => isset($request->publisher) ? (int)$request->publisher : null,
            'thumb' => $request->thumb ?? null,
            'price' => isset($request->price) ? (float)$request->price : 0,
            'discount_price' => isset($request->discount_price) ? (float)$request->discount_price : null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ];

        // Only add published if it was provided
        if (isset($request->published)) {
            $bookData['published'] = (int)$request->published;
        }

        $success = $this->queryBuilder->table('books')->insert($bookData)->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در ایجاد کتاب", true, 500);
        }

        // Get the created book by matching title and created_at timestamp
        $newBook = $this->queryBuilder->table('books')
            ->where('title', '=', $request->title ?? '')
            ->where('created_at', '=', $createdAt)
            ->withoutSoftDelete()
            ->orderBy('id', 'DESC')
            ->get()
            ->execute();

        if (!$newBook) {
            return $this->sendResponse(null, "خطا در دریافت کتاب ایجاد شده", true, 500);
        }

        $bookId = $newBook->id;

        // Handle categories from pivot table (if provided)
        if (isset($request->categories) && is_array($request->categories)) {
            $this->syncBookCategories($bookId, $request->categories);
        }

        // Handle authors from pivot table (if provided)
        if (isset($request->authors) && is_array($request->authors)) {
            $this->syncBookAuthors($bookId, $request->authors);
        }

        // Invalidate cache
        $this->invalidateTableCache('books');
        $this->invalidateTableCache('book_category');
        $this->invalidateTableCache('book_author');
        $this->clearAdminCache();

        return $this->sendResponse($newBook, "کتاب با موفقیت ایجاد شد");
    }

    /**
     * Update post
     * PUT /v1/admin/api/posts/{id}
     */
    public function update($id, $request): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه پست نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        
        if (is_array($request)) {
            $request = (object)$request;
        }

        // Check if book exists
        $book = $this->queryBuilder->table('books')
            ->where('id', '=', $id)
            ->withoutSoftDelete()
            ->get()
            ->execute();

        if (!$book) {
            return $this->sendResponse(null, "کتاب یافت نشد", true, 404);
        }

        $updateData = [];
        
        if (isset($request->title)) {
            $updateData['title'] = $request->title;
        }
        if (isset($request->excerpt)) {
            $updateData['excerpt'] = $request->excerpt;
        }
        if (isset($request->publisher)) {
            $updateData['publisher_id'] = (int)$request->publisher;
        }
        // Categories and authors are handled via pivot tables, not direct columns
        if (isset($request->tags)) {
            $updateData['tags'] = $request->tags;
        }
        if (isset($request->thumb)) {
            $updateData['thumb'] = $request->thumb;
        }
        if (isset($request->price)) {
            $updateData['price'] = (float)$request->price;
        }
        if (isset($request->discount_price)) {
            $updateData['discount_price'] = (float)$request->discount_price;
        }
        
        $updateData['updated_at'] = date('Y-m-d H:i:s');

        $success = $this->queryBuilder->table('books')
            ->where('id', '=', $id)
            ->update($updateData)
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در به‌روزرسانی کتاب", true, 500);
        }

        // Handle categories from pivot table (if provided)
        if (isset($request->categories) && is_array($request->categories)) {
            $this->syncBookCategories($id, $request->categories);
        }

        // Handle authors from pivot table (if provided)
        if (isset($request->authors) && is_array($request->authors)) {
            $this->syncBookAuthors($id, $request->authors);
        }

        // Get updated book
        $updatedBook = $this->queryBuilder->table('books')
            ->where('id', '=', $id)
            ->withoutSoftDelete()
            ->get()
            ->execute();

        // Invalidate cache
        $this->invalidateTableCache('books', $id);
        $this->invalidateTableCache('book_category');
        $this->invalidateTableCache('book_author');
        $this->clearAdminCache();

        return $this->sendResponse($updatedBook, "کتاب با موفقیت به‌روزرسانی شد");
    }

    /**
     * Delete post (soft delete)
     * DELETE /v1/admin/api/posts/{id}
     */
    public function destroy($id): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه پست نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        
        // Check if book exists
        $book = $this->queryBuilder->table('books')
            ->where('id', '=', $id)
            ->withoutSoftDelete()
            ->get()
            ->execute();

        if (!$book) {
            return $this->sendResponse(null, "کتاب یافت نشد", true, 404);
        }

        // Hard delete (books table might not have deleted_at)
        $success = $this->queryBuilder->table('books')
            ->where('id', '=', $id)
            ->delete()
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در حذف کتاب", true, 500);
        }

        // Invalidate cache
        $this->invalidateTableCache('books', $id);
        $this->clearAdminCache();

        return $this->sendResponse(null, "کتاب با موفقیت حذف شد");
    }

    /**
     * Publish post
     * POST /v1/admin/api/posts/{id}/publish
     */
    public function publish($id): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه پست نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        $success = $this->queryBuilder->table('books')
            ->where('id', '=', $id)
            ->update([
                'published' => 1,
                'draft' => null,
                'updated_at' => date('Y-m-d H:i:s')
            ])
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در انتشار کتاب", true, 500);
        }

        $this->invalidateTableCache('books', $id);
        $this->clearAdminCache();

        return $this->sendResponse(null, "کتاب با موفقیت منتشر شد");
    }

    /**
     * Move post to draft
     * POST /v1/admin/api/posts/{id}/draft
     */
    public function draft($id): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه پست نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        $success = $this->queryBuilder->table('books')
            ->where('id', '=', $id)
            ->update([
                'published' => 0,
                'draft' => $id,
                'updated_at' => date('Y-m-d H:i:s')
            ])
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در ذخیره پیش‌نویس", true, 500);
        }

        $this->invalidateTableCache('books', $id);
        $this->clearAdminCache();

        return $this->sendResponse(null, "کتاب به پیش‌نویس منتقل شد");
    }

    /**
     * Move post to trash
     * POST /v1/admin/api/posts/{id}/trash
     */
    public function trash($id): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه پست نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        $success = $this->queryBuilder->table('books')
            ->where('id', '=', $id)
            ->update([
                'published' => 0,
                'draft' => null,
                'updated_at' => date('Y-m-d H:i:s')
            ])
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در انتقال به سطل زباله", true, 500);
        }

        $this->invalidateTableCache('books', $id);
        $this->clearAdminCache();

        return $this->sendResponse(null, "کتاب به سطل زباله منتقل شد");
    }

    /**
     * Sync book categories from pivot table
     * @param int $bookId
     * @param array $categoryIds Array of category IDs
     */
    private function syncBookCategories(int $bookId, array $categoryIds): void
    {
        try {
            $connection = \App\Database\Connection::getInstance();
            $pdo = $connection->getPdo();

            // Remove existing categories for this book
            $deleteStmt = $pdo->prepare("DELETE FROM book_category WHERE book_id = :book_id");
            $deleteStmt->execute(['book_id' => $bookId]);

            // Insert new categories
            if (!empty($categoryIds)) {
                $insertStmt = $pdo->prepare("
                    INSERT INTO book_category (book_id, category_id, created_at, updated_at)
                    VALUES (:book_id, :category_id, NOW(), NOW())
                    ON CONFLICT DO NOTHING
                ");
                
                foreach ($categoryIds as $categoryId) {
                    if (is_numeric($categoryId)) {
                        $insertStmt->execute([
                            'book_id' => $bookId,
                            'category_id' => (int)$categoryId
                        ]);
                    }
                }
            }
        } catch (\Exception $e) {
            error_log("Failed to sync book categories for book {$bookId}: " . $e->getMessage());
        }
    }

    /**
     * Sync book authors from pivot table
     * @param int $bookId
     * @param array $authors Array of author data: [['id' => 1, 'order' => 1], ...] or [1, 2, 3] for simple IDs
     */
    private function syncBookAuthors(int $bookId, array $authors): void
    {
        try {
            $connection = \App\Database\Connection::getInstance();
            $pdo = $connection->getPdo();

            // Remove existing authors for this book
            $deleteStmt = $pdo->prepare("DELETE FROM book_author WHERE book_id = :book_id");
            $deleteStmt->execute(['book_id' => $bookId]);

            // Insert new authors
            if (!empty($authors)) {
                $insertStmt = $pdo->prepare("
                    INSERT INTO book_author (book_id, author_id, \"order\", created_at, updated_at)
                    VALUES (:book_id, :author_id, :order, NOW(), NOW())
                    ON CONFLICT DO NOTHING
                ");
                
                $order = 1;
                foreach ($authors as $author) {
                    $authorId = null;
                    $authorOrder = $order;

                    // Handle both formats: [1, 2, 3] or [['id' => 1, 'order' => 1], ...]
                    if (is_numeric($author)) {
                        $authorId = (int)$author;
                    } elseif (is_array($author) && isset($author['id'])) {
                        $authorId = (int)$author['id'];
                        if (isset($author['order'])) {
                            $authorOrder = (int)$author['order'];
                        }
                    }

                    if ($authorId) {
                        $insertStmt->execute([
                            'book_id' => $bookId,
                            'author_id' => $authorId,
                            'order' => $authorOrder
                        ]);
                        $order++;
                    }
                }
            }
        } catch (\Exception $e) {
            error_log("Failed to sync book authors for book {$bookId}: " . $e->getMessage());
        }
    }
}

