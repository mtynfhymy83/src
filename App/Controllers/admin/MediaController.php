<?php

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Traits\PaginationTrait;
use App\Traits\CacheInvalidationTrait;

class MediaController extends Controller
{
    use PaginationTrait;
    use CacheInvalidationTrait;

    /**
     * List media files with pagination
     * GET /v1/admin/api/media
     */
    public function index($request = null): array
    {
        $pagination = $this->getPaginationParams($request, 15);
        
        // Get filter parameters
        $type = is_object($request) ? ($request->type ?? 'images') : ($request['type'] ?? 'images');
        $dir = is_object($request) ? ($request->dir ?? null) : ($request['dir'] ?? null);
        $search = is_object($request) ? ($request->search ?? null) : ($request['search'] ?? null);

        // Get current user for directory access
        $userToken = getPostDataInput();
        $username = $userToken->user_detail->username ?? 'admin';
        
        // Determine upload directory
        $userDir = $dir ?: $username;
        $uploadPath = "uploads/{$userDir}/";

        // For now, return a placeholder response
        // In production, you would scan the directory or S3 bucket
        $files = [];
        
        // This is a simplified version - in production you'd implement
        // actual file scanning from filesystem or S3
        
        $response = [
            'data' => $files,
            'meta' => [
                'pagination' => [
                    'total' => count($files),
                    'per_page' => $pagination['per_page'],
                    'current_page' => $pagination['page'],
                    'last_page' => 1,
                    'from' => 0,
                    'to' => count($files)
                ],
                'directory' => $uploadPath,
                'type' => $type
            ]
        ];

        return $this->sendResponse($response, "لیست فایل‌ها با موفقیت دریافت شد");
    }

    /**
     * List directories
     * GET /v1/admin/api/media/directories
     */
    public function directories($request = null): array
    {
        // Get current user
        $userToken = getPostDataInput();
        $isAdmin = isset($userToken->user_detail->role) && 
                   ($userToken->user_detail->role === 'admin' || $userToken->user_detail->role === 'support');

        $directories = [];
        $baseUploads = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT'] ?? ''), '/') . '/uploads/';

        if ($isAdmin && is_dir($baseUploads)) {
            // Admin can see all directories
            $dirs = @scandir($baseUploads);
            if ($dirs) {
                foreach ($dirs as $dir) {
                    if ($dir !== '.' && $dir !== '..' && is_dir($baseUploads . $dir)) {
                        $directories[] = $dir;
                    }
                }
            }
        } else {
            // Regular user sees only their directory
            $username = $userToken->user_detail->username ?? 'user';
            if (is_dir($baseUploads . $username)) {
                $directories[] = $username;
            }
        }

        // Cache for 2 minutes
        return $this->sendResponse([
            'data' => $directories,
            'permission' => $isAdmin,
            'user' => $userToken->user_detail->username ?? 'user'
        ], "لیست پوشه‌ها با موفقیت دریافت شد");
    }

    /**
     * Upload file
     * POST /v1/admin/api/media/upload
     */
    public function upload($request): array
    {
        if (is_array($request)) {
            $request = (object)$request;
        }

        // Get current user
        $userToken = getPostDataInput();
        $username = $userToken->user_detail->username ?? 'admin';
        $dir = $request->dir ?? $username;

        // Handle file upload
        // This is a simplified version - in production you'd handle actual file uploads
        // and potentially S3 uploads
        
        if (isset($request->file) || isset($request->base64)) {
            // Handle base64 upload
            if (isset($request->base64)) {
                $uploadedFile = uploadBase64($request->base64, "uploads/{$dir}");
                
                return $this->sendResponse([
                    'file' => $uploadedFile,
                    'url' => $uploadedFile
                ], "فایل با موفقیت آپلود شد");
            }
        }

        return $this->sendResponse(null, "فایلی ارسال نشده است", true, 400);
    }

    /**
     * Delete file
     * DELETE /v1/admin/api/media/{path}
     */
    public function destroy($path, $request = null): array
    {
        // Decode path
        $filePath = urldecode($path);
        
        // Security check - ensure path is within uploads directory
        $baseUploads = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT'] ?? ''), '/') . '/uploads/';
        
        // Normalize paths
        $filePath = str_replace('\\', '/', $filePath);
        $fullPath = $baseUploads . ltrim($filePath, '/');
        
        // Ensure we're only deleting files within uploads
        if (strpos(realpath($fullPath), realpath($baseUploads)) !== 0) {
            return $this->sendResponse(null, "مسیر فایل نامعتبر است", true, 403);
        }

        if (file_exists($fullPath) && is_file($fullPath)) {
            $success = @unlink($fullPath);
            
            if ($success) {
                // Invalidate cache
                $this->clearAdminCache();
                return $this->sendResponse(null, "فایل با موفقیت حذف شد");
            } else {
                return $this->sendResponse(null, "خطا در حذف فایل", true, 500);
            }
        }

        return $this->sendResponse(null, "فایل یافت نشد", true, 404);
    }

    /**
     * List images only
     * GET /v1/admin/api/media/images
     */
    public function images($request = null): array
    {
        if (is_array($request)) {
            $request = (object)$request;
        }
        
        // Set type to images
        if (is_object($request)) {
            $request->type = 'images';
        } else {
            $request['type'] = 'images';
        }
        
        return $this->index($request);
    }

    /**
     * List files only
     * GET /v1/admin/api/media/files
     */
    public function files($request = null): array
    {
        if (is_array($request)) {
            $request = (object)$request;
        }
        
        // Set type to files
        if (is_object($request)) {
            $request->type = 'files';
        } else {
            $request['type'] = 'files';
        }
        
        return $this->index($request);
    }
}

