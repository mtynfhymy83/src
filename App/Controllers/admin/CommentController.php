<?php

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Traits\PaginationTrait;
use App\Traits\CacheInvalidationTrait;

class CommentController extends Controller
{
    use PaginationTrait;
    use CacheInvalidationTrait;

    /**
     * List comments with pagination
     * GET /v1/admin/api/comments
     */
    public function index($request = null): array
    {
        $pagination = $this->getPaginationParams($request, 20);
        
        // Get filter parameters
        $postId = is_object($request) ? ($request->post_id ?? null) : ($request['post_id'] ?? null);
        $status = is_object($request) ? ($request->status ?? null) : ($request['status'] ?? null);
        $search = is_object($request) ? ($request->search ?? null) : ($request['search'] ?? null);
        $orderBy = is_object($request) ? ($request->order_by ?? 'created_at') : ($request['order_by'] ?? 'created_at');
        $orderDir = is_object($request) ? ($request->order_dir ?? 'DESC') : ($request['order_dir'] ?? 'DESC');

        // Build query with joins
        $query = $this->queryBuilder->table('comments')
            ->select('comments.*, users.username as user_name, users.avatar as user_avatar, posts.title as post_title')
            ->join('users', 'comments.user_id', '=', 'users.id', 'LEFT', false)
            ->join('posts', 'comments.post_id', '=', 'posts.id', 'LEFT', false);

        // Apply filters
        if ($postId) {
            $query->where('comments.post_id', '=', $postId);
        }
        if ($status !== null) {
            $query->where('comments.status', '=', $status);
        }
        if ($search) {
            $query->where('comments.content', 'LIKE', "%{$search}%");
        }

        // Order by
        $query->orderBy("comments.{$orderBy}", $orderDir);

        // Get total count (use fresh QueryBuilder instance)
        $countQuery = new \App\Database\QueryBuilder();
        $countQuery->table('comments')->select('COUNT(*) as total');
        if ($postId) {
            $countQuery->where('post_id', '=', $postId);
        }
        if ($status !== null) {
            $countQuery->where('status', '=', $status);
        }
        if ($search) {
            $countQuery->where('content', 'LIKE', "%{$search}%");
        }
        
        $totalResult = $countQuery->cache(180)->get()->execute();
        $total = isset($totalResult->total) ? (int)$totalResult->total : 0;

        // Apply pagination
        $query->limit($pagination['limit']);
        if ($pagination['offset'] > 0) {
            $query->offset($pagination['offset']);
        }

        // Cache for 3 minutes
        $comments = $query->cache(180)->getAll()->execute();

        // Build response with pagination metadata
        $response = [
            'data' => $comments ?: [],
            'meta' => $this->buildPaginationMeta($total, $pagination['page'], $pagination['per_page'])
        ];

        return $this->sendResponse($response, "لیست نظرات با موفقیت دریافت شد");
    }

    /**
     * Get comment details
     * GET /v1/admin/api/comments/{id}
     */
    public function show($id, $request = null): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه نظر نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        $comment = $this->queryBuilder->table('comments')
            ->select('comments.*, users.username as user_name, users.avatar as user_avatar, posts.title as post_title')
            ->join('users', 'comments.user_id', '=', 'users.id', 'LEFT', false)
            ->join('posts', 'comments.post_id', '=', 'posts.id', 'LEFT', false)
            ->where('comments.id', '=', $id)
            ->cache(600) // 10 minutes cache
            ->get()
            ->execute();

        if (!$comment) {
            return $this->sendResponse(null, "نظر یافت نشد", true, 404);
        }

        // Get replies if any
        $replies = $this->queryBuilder->table('comments')
            ->select('comments.*, users.username as user_name, users.avatar as user_avatar')
            ->join('users', 'comments.user_id', '=', 'users.id', 'LEFT', false)
            ->where('comments.parent_id', '=', $id)
            ->orderBy('comments.created_at', 'ASC')
            ->cache(600)
            ->getAll()
            ->execute();

        $comment->replies = $replies ?: [];

        return $this->sendResponse($comment, "نظر با موفقیت دریافت شد");
    }

    /**
     * Update comment
     * PUT /v1/admin/api/comments/{id}
     */
    public function update($id, $request): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه نظر نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        
        if (is_array($request)) {
            $request = (object)$request;
        }

        // Check if comment exists
        $comment = $this->queryBuilder->table('comments')
            ->where('id', '=', $id)
            ->get()
            ->execute();

        if (!$comment) {
            return $this->sendResponse(null, "نظر یافت نشد", true, 404);
        }

        $updateData = [];
        
        if (isset($request->content)) {
            $updateData['content'] = $request->content;
        }
        if (isset($request->status)) {
            $updateData['status'] = $request->status;
        }
        
        $updateData['updated_at'] = date('Y-m-d H:i:s');

        $success = $this->queryBuilder->table('comments')
            ->where('id', '=', $id)
            ->update($updateData)
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در به‌روزرسانی نظر", true, 500);
        }

        // Get updated comment
        $updatedComment = $this->queryBuilder->table('comments')
            ->select('comments.*, users.username as user_name, posts.title as post_title')
            ->join('users', 'comments.user_id', '=', 'users.id', 'LEFT', false)
            ->join('posts', 'comments.post_id', '=', 'posts.id', 'LEFT', false)
            ->where('comments.id', '=', $id)
            ->get()
            ->execute();

        // Invalidate cache
        $this->invalidateTableCache('comments', $id);
        $this->clearAdminCache();

        return $this->sendResponse($updatedComment, "نظر با موفقیت به‌روزرسانی شد");
    }

    /**
     * Delete comment
     * DELETE /v1/admin/api/comments/{id}
     */
    public function destroy($id): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه نظر نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        
        // Check if comment exists
        $comment = $this->queryBuilder->table('comments')
            ->where('id', '=', $id)
            ->get()
            ->execute();

        if (!$comment) {
            return $this->sendResponse(null, "نظر یافت نشد", true, 404);
        }

        // Soft delete
        $success = $this->queryBuilder->table('comments')
            ->where('id', '=', $id)
            ->update(['deleted_at' => date('Y-m-d H:i:s')])
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در حذف نظر", true, 500);
        }

        // Invalidate cache
        $this->invalidateTableCache('comments', $id);
        $this->clearAdminCache();

        return $this->sendResponse(null, "نظر با موفقیت حذف شد");
    }

    /**
     * Reply to comment
     * POST /v1/admin/api/comments/{id}/reply
     */
    public function reply($id, $request): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه نظر نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        
        if (is_array($request)) {
            $request = (object)$request;
        }

        $this->validate([
            'content||required|string|min:3',
        ], $request);

        // Check if parent comment exists
        $parentComment = $this->queryBuilder->table('comments')
            ->where('id', '=', $id)
            ->get()
            ->execute();

        if (!$parentComment) {
            return $this->sendResponse(null, "نظر والد یافت نشد", true, 404);
        }

        // Get current user
        $userToken = getPostDataInput();
        $userId = $userToken->user_detail->id ?? null;

        if (!$userId) {
            return $this->sendResponse(null, "کاربر یافت نشد", true, 401);
        }

        $replyData = [
            'post_id' => $parentComment->post_id,
            'user_id' => $userId,
            'parent_id' => $id,
            'content' => $request->content,
            'status' => $request->status ?? 'approved',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s')
        ];

        $success = $this->queryBuilder->table('comments')->insert($replyData)->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در ایجاد پاسخ", true, 500);
        }

        // Get the created reply
        $reply = $this->queryBuilder->table('comments')
            ->select('comments.*, users.username as user_name, users.avatar as user_avatar')
            ->join('users', 'comments.user_id', '=', 'users.id', 'LEFT', false)
            ->where('comments.parent_id', '=', $id)
            ->orderBy('comments.id', 'DESC')
            ->get()
            ->execute();

        // Invalidate cache
        $this->invalidateTableCache('comments', $id);
        $this->clearAdminCache();

        return $this->sendResponse($reply, "پاسخ با موفقیت ایجاد شد");
    }

    /**
     * Approve comment
     * POST /v1/admin/api/comments/{id}/approve
     */
    public function approve($id): array
    {
        // Validate that ID is numeric
        if (!is_numeric($id)) {
            return $this->sendResponse(null, "شناسه نظر نامعتبر است", true, 400);
        }
        
        $id = (int)$id;
        $success = $this->queryBuilder->table('comments')
            ->where('id', '=', $id)
            ->update([
                'status' => 'approved',
                'updated_at' => date('Y-m-d H:i:s')
            ])
            ->execute();

        if (!$success) {
            return $this->sendResponse(null, "خطا در تایید نظر", true, 500);
        }

        $this->invalidateTableCache('comments', $id);
        $this->clearAdminCache();

        return $this->sendResponse(null, "نظر با موفقیت تایید شد");
    }
}

