<?php

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Traits\PaginationTrait;
use App\Traits\CacheInvalidationTrait;

class UserController extends Controller
{
    use PaginationTrait;
    use CacheInvalidationTrait;

    /**
     * List users with pagination
     * GET /v1/admin/api/users
     */
    public function index($request = null): array
    {
        $pagination = $this->getPaginationParams($request, 20);
        
        // Get filter parameters
        $search = is_object($request) ? ($request->search ?? null) : ($request['search'] ?? null);
        $level = is_object($request) ? ($request->level ?? null) : ($request['level'] ?? null);
        $status = is_object($request) ? ($request->status ?? null) : ($request['status'] ?? null);
        $orderBy = is_object($request) ? ($request->order_by ?? 'id') : ($request['order_by'] ?? 'id');
        $orderDir = is_object($request) ? ($request->order_dir ?? 'DESC') : ($request['order_dir'] ?? 'DESC');

        // Build query
        $query = $this->queryBuilder->table('users')
            ->select('users.id, users.username, users.displayname, users.tel, users.level, users.avatar, users.created_at, users.updated_at');

        // Apply filters
        if ($search) {
            $query->where('users.username', 'LIKE', "%{$search}%");
        }
        if ($level) {
            $query->where('users.level', '=', $level);
        }
        if ($status) {
            $query->where('users.status', '=', $status);
        }

        // Order by
        $query->orderBy("users.{$orderBy}", $orderDir);

        // Get total count (use fresh QueryBuilder instance)
        $countQuery = new \App\Database\QueryBuilder();
        $countQuery->table('users')->select('COUNT(*) as total');
        if ($search) {
            $countQuery->where('users.username', 'LIKE', "%{$search}%");
        }
        if ($level) {
            $countQuery->where('users.level', '=', $level);
        }
        if ($status) {
            $countQuery->where('users.status', '=', $status);
        }
        
        $totalResult = $countQuery->cache(300)->get()->execute();
        $total = isset($totalResult->total) ? (int)$totalResult->total : 0;

        // Apply pagination
        $query->limit($pagination['limit']);
        if ($pagination['offset'] > 0) {
            $query->offset($pagination['offset']);
        }

        // Cache for 5 minutes
        $users = $query->cache(300)->getAll()->execute();

        // Build response with pagination metadata
        $response = [
            'data' => $users ?: [],
            'meta' => $this->buildPaginationMeta($total, $pagination['page'], $pagination['per_page'])
        ];

        return $this->sendResponse($response, "لیست کاربران با موفقیت دریافت شد");
    }

    /**
     * Get user details
     * GET /v1/admin/api/users/{id}
     */
    public function show($id, $request = null): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه کاربر نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        $user = $this->queryBuilder->table('users')
            ->where('users.id', '=', $id)
            ->cache(600) // 10 minutes cache
            ->get()
            ->execute();

        if (!$user) {
            return $this->sendResponse(null, "کاربر یافت نشد", true, 404);
        }

        // Remove sensitive data
        if (isset($user->password)) {
            unset($user->password);
        }

        return $this->sendResponse($user, "کاربر با موفقیت دریافت شد");
    }

    /**
     * Create user
     * POST /v1/admin/api/users
     */
    public function store($request): array
    {
        if (is_array($request)) {
            $request = (object)$request;
        }

        $this->validate([
            'username||required|min:3|max:25|string',
            'password||required|string|min:6|max:120',
            'tel||required|length:11|string',
            'displayname||min:2|max:40|string',
            'level||string',
        ], $request);

        // Check unique username and tel
        $this->checkUnique(table: 'users', array: [
            ['username', $request->username],
            ['tel', $request->tel]
        ]);

        $passwordHash = sha1($request->password);
        $level = $request->level ?? '1';

        $userData = [
            'username' => trim($request->username),
            'displayname' => isset($request->displayname) && !empty(trim($request->displayname)) 
                ? trim($request->displayname) 
                : null,
            'tel' => trim($request->tel),
            'avatar' => $request->avatar ?? null,
            'password' => $passwordHash,
            'level' => $level,
            'status' => $request->status ?? 'accept',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s')
        ];

        $success = $this->queryBuilder->table('users')->insert($userData)->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در ایجاد کاربر", true, 500);
        }

        // Get the created user
        $newUser = $this->queryBuilder->table('users')
            ->where('username', '=', trim($request->username))
            ->get()
            ->execute();

        // Remove sensitive data
        if (isset($newUser->password)) {
            unset($newUser->password);
        }

        // Invalidate cache
        $this->invalidateTableCache('users');
        $this->clearAdminCache();

        return $this->sendResponse($newUser, "کاربر با موفقیت ایجاد شد");
    }

    /**
     * Update user
     * PUT /v1/admin/api/users/{id}
     */
    public function update($id, $request): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه کاربر نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        
        if (is_array($request)) {
            $request = (object)$request;
        }

        // Check if user exists
        $user = $this->queryBuilder->table('users')
            ->where('id', '=', $id)
            ->get()
            ->execute();

        if (!$user) {
            return $this->sendResponse(null, "کاربر یافت نشد", true, 404);
        }

        $updateData = [];
        
        if (isset($request->username)) {
            // Check unique if username changed
            if ($request->username !== $user->username) {
                $this->checkUnique(table: 'users', array: [['username', $request->username]]);
            }
            $updateData['username'] = trim($request->username);
        }
        if (isset($request->displayname)) {
            $updateData['displayname'] = trim($request->displayname);
        }
        if (isset($request->tel)) {
            // Check unique if tel changed
            if ($request->tel !== $user->tel) {
                $this->checkUnique(table: 'users', array: [['tel', $request->tel]]);
            }
            $updateData['tel'] = trim($request->tel);
        }
        if (isset($request->password)) {
            $updateData['password'] = sha1($request->password);
        }
        if (isset($request->level)) {
            $updateData['level'] = $request->level;
        }
        if (isset($request->status)) {
            $updateData['status'] = $request->status;
        }
        if (isset($request->avatar)) {
            $updateData['avatar'] = $request->avatar;
        }
        
        $updateData['updated_at'] = date('Y-m-d H:i:s');

        $success = $this->queryBuilder->table('users')
            ->where('id', '=', $id)
            ->update($updateData)
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در به‌روزرسانی کاربر", true, 500);
        }

        // Get updated user
        $updatedUser = $this->queryBuilder->table('users')
            ->where('id', '=', $id)
            ->get()
            ->execute();

        // Remove sensitive data
        if (isset($updatedUser->password)) {
            unset($updatedUser->password);
        }

        // Invalidate cache
        $this->invalidateTableCache('users', $id);
        $this->clearAdminCache();

        return $this->sendResponse($updatedUser, "کاربر با موفقیت به‌روزرسانی شد");
    }

    /**
     * Delete user
     * DELETE /v1/admin/api/users/{id}
     */
    public function destroy($id): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه کاربر نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        
        // Check if user exists
        $user = $this->queryBuilder->table('users')
            ->where('id', '=', $id)
            ->get()
            ->execute();

        if (!$user) {
            return $this->sendResponse(null, "کاربر یافت نشد", true, 404);
        }

        // Soft delete
        $success = $this->queryBuilder->table('users')
            ->where('id', '=', $id)
            ->update(['deleted_at' => date('Y-m-d H:i:s')])
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در حذف کاربر", true, 500);
        }

        // Invalidate cache
        $this->invalidateTableCache('users', $id);
        $this->clearAdminCache();

        return $this->sendResponse(null, "کاربر با موفقیت حذف شد");
    }

    /**
     * Get user's books
     * GET /v1/admin/api/users/{id}/books
     */
    public function getUserBooks($id, $request = null): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه کاربر نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        
        $pagination = $this->getPaginationParams($request, 20);

        // Check if user exists
        $user = $this->queryBuilder->table('users')
            ->where('id', '=', $id)
            ->get()
            ->execute();

        if (!$user) {
            return $this->sendResponse(null, "کاربر یافت نشد", true, 404);
        }

        // Get user books
        $query = $this->queryBuilder->table('user_books')
            ->select('user_books.*, posts.title as book_title, posts.thumb as book_thumb')
            ->join('posts', 'user_books.book_id', '=', 'posts.id', 'LEFT', false)
            ->where('user_books.user_id', '=', $id)
            ->orderBy('user_books.created_at', 'DESC');

        // Get total count
        $countQuery = $this->queryBuilder->table('user_books')
            ->select('COUNT(*) as total')
            ->where('user_id', '=', $id);
        
        $totalResult = $countQuery->cache(300)->get()->execute();
        $total = isset($totalResult->total) ? (int)$totalResult->total : 0;

        // Apply pagination
        $query->limit($pagination['limit']);
        if ($pagination['offset'] > 0) {
            $query->offset($pagination['offset']);
        }

        $books = $query->cache(300)->getAll()->execute();

        $response = [
            'data' => $books ?: [],
            'meta' => $this->buildPaginationMeta($total, $pagination['page'], $pagination['per_page'])
        ];

        return $this->sendResponse($response, "کتاب‌های کاربر با موفقیت دریافت شد");
    }

    /**
     * Add books to user
     * POST /v1/admin/api/users/{id}/books
     */
    public function addUserBooks($id, $request): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه کاربر نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        
        if (is_array($request)) {
            $request = (object)$request;
        }

        $this->validate([
            'book_ids||required|array',
        ], $request);

        // Check if user exists
        $user = $this->queryBuilder->table('users')
            ->where('id', '=', $id)
            ->get()
            ->execute();

        if (!$user) {
            return $this->sendResponse(null, "کاربر یافت نشد", true, 404);
        }

        $bookIds = is_array($request->book_ids) ? $request->book_ids : [$request->book_ids];
        $added = [];

        foreach ($bookIds as $bookId) {
            // Check if already exists
            $exists = $this->queryBuilder->table('user_books')
                ->where('user_id', '=', $id)
                ->where('book_id', '=', $bookId)
                ->get()
                ->execute();

            if (!$exists) {
                $success = $this->queryBuilder->table('user_books')->insert([
                    'user_id' => $id,
                    'book_id' => $bookId,
                    'created_at' => date('Y-m-d H:i:s')
                ])->execute();

                if ($success) {
                    $added[] = $bookId;
                }
            }
        }

        // Invalidate cache
        $this->clearAdminCache();

        return $this->sendResponse([
            'added' => $added,
            'count' => count($added)
        ], count($added) > 0 ? "کتاب‌ها با موفقیت اضافه شدند" : "هیچ کتاب جدیدی اضافه نشد");
    }
}

