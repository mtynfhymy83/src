<?php

namespace App\Controllers;

use App\Controllers\Controller;
use App\Database\Cache;
use App\Database\Connection;

class AdminViewController extends Controller
{
    /**
     * Render admin views
     * 
     * @param mixed $viewOrData The view name (e.g., 'login', 'home', 'users') or request data
     * @param mixed $requestData Request data (if view was passed as first param)
     * @return array
     */
    public function index($viewOrData = null, $requestData = null, $action = null): array
    {
        // اگر پارامتر اول array است، یعنی requestData است و view از URL استخراج می‌شود
        $view = null;
        if (is_string($viewOrData)) {
            $view = $viewOrData;
            // اگر action به عنوان پارامتر سوم پاس شده
            if ($action === null && is_string($requestData) && !is_array($requestData)) {
                $action = $requestData;
                $requestData = null;
            }
        } elseif (is_array($viewOrData)) {
            $requestData = $viewOrData;
            // استخراج view و action از URL
            [$view, $action] = $this->extractViewAndActionFromUrl();
        }
        
        // اگر view مشخص نشده، صفحه login را نمایش بده
        if (empty($view)) {
            $view = 'login';
        }
        
        // Check authentication for non-login pages
        if ($view !== 'login') {
            error_log("[AdminViewController] Checking auth for view: " . $view);
            $authMiddleware = new \App\Middlewares\AdminAuthMiddleware();
            // Get Swoole request from global if available
            global $swooleRequest;
            $authResult = $authMiddleware->handle($swooleRequest ?? null);
            
            error_log("[AdminViewController] Auth result: " . ($authResult === false ? "false" : "success"));
            
            if ($authResult === false) {
                // Not authenticated, redirect to login
                error_log("[AdminViewController] Not authenticated, redirecting to login");
                $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host = $_SERVER['HTTP_HOST'] ?? 'localhost:9501';
                $baseUrl = $protocol . '://' . $host . '/v1';
                
                return [
                    'swagger_file' => true,
                    'content_type' => 'text/html; charset=utf-8',
                    'redirect' => $baseUrl . '/admin/login',
                    'content' => '<script>window.location.href = "' . $baseUrl . '/admin/login";</script>'
                ];
            }
        }
        
        // Handle special cases: book/primary -> posts table
        if ($view === 'book' && ($action === 'primary' || $action === null)) {
            $view = 'posts';
            $action = $action ?? 'primary';
        }
        
        // آماده کردن data برای view
        $data = $this->prepareViewData($view, $requestData, $action);
        
        // Render view
        $content = $this->renderView($view, $data, $action);
        
        // Return HTML response
        return [
            'swagger_file' => true,
            'content_type' => 'text/html; charset=utf-8',
            'content' => $content
        ];
    }
    
    private function prepareViewData($view, $requestData, $action = null) {
        // محاسبه base_url و site_url
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost:9501';
        $baseUrl = $protocol . '://' . $host . '/v1';
        $siteUrl = $baseUrl;
        
        // Get user data from token (from Cookie or Header)
        $userData = null;
        $userCan = [];
        try {
            // Try to get token from Cookie first (for HTML pages)
            $token = null;
            if (isset($_COOKIE['admin_token'])) {
                $token = $_COOKIE['admin_token'];
            } elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
                // Try from Authorization header
                $auth = $_SERVER['HTTP_AUTHORIZATION'];
                if (preg_match('/Bearer\s+(.*)$/i', $auth, $matches)) {
                    $token = $matches[1];
                }
            }
            
            // Verify and decode token
            if ($token) {
                $secretKey = $_ENV['JWT_SECRET'] ?? $_ENV['SECRET_KEY'] ?? null;
                $algo = $_ENV['JWT_ALGO'] ?? 'HS256';
                
                if ($secretKey) {
                    try {
                        $decoded = \Firebase\JWT\JWT::decode($token, new \Firebase\JWT\Key($secretKey, $algo));
                        if ($decoded) {
                            $userData = $decoded;
                            // Load permissions based on level (with cache)
                            $level = $userData->level ?? $userData->role ?? 1;
                            $userCan = $this->loadUserPermissions($level);
                        }
                    } catch (\Exception $e) {
                        error_log("[AdminViewController] Token decode error: " . $e->getMessage());
                        // Token invalid or expired
                        $userData = null;
                    }
                }
            }
            
            // Fallback: try getPostDataInput (for API calls)
            if (!$userData) {
                $tokenData = getPostDataInput();
                if ($tokenData && isset($tokenData->user_detail)) {
                    $userData = $tokenData->user_detail;
                    // Load permissions based on level (with cache)
                    $level = $userData->level ?? 1;
                    $userCan = $this->loadUserPermissions($level);
                }
            }
        } catch (\Exception $e) {
            error_log("[AdminViewController] Error getting user data: " . $e->getMessage());
        }
        
        $data = [
            'title' => 'پنل مدیریت',
            '_title' => ' | ' . ucfirst($view),
            'favicon' => 'style/_master/favicon.ico',
            'cap_protect' => false, // اگر captcha دارید true کنید
            'base_url' => $baseUrl,
            'site_url' => $siteUrl,
            'errors' => [],
            'old_input' => [],
            'user' => $userData,
            'user_can' => $userCan,
        ];
        
        // اضافه کردن data های خاص برای هر view
        switch($view) {
            case 'login':
                // داده‌های خاص برای صفحه لاگین
                break;
            case 'home':
                // تعریف POST_TYPES
                $data['POST_TYPES'] = [
                    'book' => [
                        'g_name' => 'کتاب‌ها',
                        'icon' => 'book',
                        'support' => ['category', 'gallery'],
                    ]
                ];
                
                // تعریف home_data
                $data['home_data'] = [];
                
                // Count books - use fresh QueryBuilder instance
                try {
                    $countQuery = new \App\Database\QueryBuilder();
                    $countResult = $countQuery->table('books')
                        ->select('COUNT(*) as total')
                        ->where('published', '=', 1)
                        ->withoutSoftDelete()
                        ->get()
                        ->execute();
                    $booksCount = isset($countResult->total) ? (int)$countResult->total : 0;
                    $data['home_data']['books'] = [
                        'icon' => 'book',
                        'name' => 'کتاب‌ها',
                        'link' => $siteUrl . '/admin/book/primary',
                        'count' => $booksCount
                    ];
                } catch (\Exception $e) {
                    error_log("[AdminViewController] Error counting books: " . $e->getMessage());
                    $data['home_data']['books'] = [
                        'icon' => 'book',
                        'name' => 'کتاب‌ها',
                        'link' => $siteUrl . '/admin/book/primary',
                        'count' => 0
                    ];
                }
                break;
            case 'posts':
                // Prepare data for posts table view
                $data['type'] = 'book'; // Default type
                $data['action'] = $action ?? 'primary';
                $data['_tabs'] = [
                    'primary' => ['name' => 'کتاب‌ها', 'count' => 0],
                    'draft' => ['name' => 'پیش نویس', 'count' => 0],
                    'trash' => ['name' => 'سطل زباله', 'count' => 0],
                ];
                
                // Initialize query and searchHtml
                $data['query'] = ''; // WHERE clause will be added here
                $data['searchHtml'] = ''; // Search form HTML
                $data['options'] = []; // Options for table actions
                $data['tableName'] = 'books_table';
                // Check if user can edit
                $data['user_can_edit'] = in_array('edit_book', $data['user_can'] ?? []);
                // Set readown flag (for book content editing)
                $data['readown'] = in_array('edit_book', $data['user_can'] ?? []);
                
                // Build WHERE clause based on action
                switch ($action) {
                    case 'primary':
                        $data['query'] = " WHERE p.published = 1 AND p.draft IS NULL";
                        break;
                    case 'draft':
                        $data['query'] = " WHERE p.draft IS NOT NULL";
                        break;
                    case 'trash':
                    case 'recyclebin':
                        $data['query'] = " WHERE p.published = 0 AND p.draft IS NULL";
                        break;
                    default:
                        $data['query'] = " WHERE p.draft IS NULL";
                }
                
                // Note: books table doesn't have deleted_at (no soft delete)
                
                // Count books for each tab
                try {
                    // Primary count
                    $countQuery = new \App\Database\QueryBuilder();
                    $countResult = $countQuery->table('books')
                        ->select('COUNT(*) as total')
                        ->where('published', '=', 1)
                        ->where('draft', 'IS', null)
                        ->withoutSoftDelete()
                        ->get()
                        ->execute();
                    $data['_tabs']['primary']['count'] = isset($countResult->total) ? (int)$countResult->total : 0;
                    
                    // Draft count
                    $countQuery = new \App\Database\QueryBuilder();
                    $countResult = $countQuery->table('books')
                        ->select('COUNT(*) as total')
                        ->where('draft', 'IS NOT', null)
                        ->withoutSoftDelete()
                        ->get()
                        ->execute();
                    $data['_tabs']['draft']['count'] = isset($countResult->total) ? (int)$countResult->total : 0;
                    
                    // Trash count
                    $countQuery = new \App\Database\QueryBuilder();
                    $countResult = $countQuery->table('books')
                        ->select('COUNT(*) as total')
                        ->where('published', '=', 0)
                        ->where('draft', 'IS', null)
                        ->withoutSoftDelete()
                        ->get()
                        ->execute();
                    $data['_tabs']['trash']['count'] = isset($countResult->total) ? (int)$countResult->total : 0;
                } catch (\Exception $e) {
                    error_log("[AdminViewController] Error counting books for tabs: " . $e->getMessage());
                }
                break;
        }
        
        return $data;
    }
    
    private function renderView($view, $data, $action = null) {
        // Handle special views based on action
        $viewPath = null;
        
        // If view is 'posts' and action is 'primary' or specific, use posts/v_table.php
        if ($view === 'posts' && ($action === 'primary' || $action === 'draft' || $action === 'trash')) {
            $viewPath = __DIR__ . '/../views/admin/posts/v_table.php';
        } else {
            // Default: try v_{view}.php
            $viewPath = __DIR__ . '/../views/admin/v_' . $view . '.php';
        }
        
        // بررسی وجود فایل view
        if (!file_exists($viewPath)) {
            $viewPath = __DIR__ . '/../views/errors/404.php';
        }
        
        // Extract data to variables for view
        extract($data);
        
        // Make user_can available as global for helper function
        global $user_can, $base_url, $site_url;
        $user_can = $data['user_can'] ?? [];
        $base_url = $data['base_url'] ?? '/v1';
        $site_url = $data['site_url'] ?? '/v1';
        
        // Define helper functions in global scope BEFORE extract
        if (!function_exists('base_url')) {
            eval('
            function base_url($path = \'\') {
                global $base_url;
                $base = $base_url ?? \'/v1\';
                return $base . ($path ? \'/\' . ltrim($path, \'/\') : \'\');
            }');
        }
        
        if (!function_exists('site_url')) {
            eval('
            function site_url($path = \'\') {
                global $site_url;
                $site = $site_url ?? \'/v1\';
                return $site . ($path ? \'/\' . ltrim($path, \'/\') : \'\');
            }');
        }
        
        if (!function_exists('thumb')) {
            eval('
            function thumb($image, $size = 150) {
                return $image;
            }');
        }
        
        // Make action and type available for views
        if (!isset($action)) {
            $action = null;
        }
        if (!isset($type)) {
            $type = 'book';
        }
        
        // Start output buffering
        ob_start();
        
        try {
            // Load header
            if ($view !== 'login') {
                include __DIR__ . '/../views/admin/v_header.php';
                include __DIR__ . '/../views/admin/v_sidebar.php';
            } else {
                include __DIR__ . '/../views/admin/v_header.php';
            }
            
            // Load main view
            include $viewPath;
            
            // Load footer
            if ($view !== 'login') {
                include __DIR__ . '/../views/admin/v_footer.php';
            }
        } catch (\Throwable $e) {
            // Log error and return error message
            error_log("[AdminViewController] Error rendering view {$view}: " . $e->getMessage());
            error_log("[AdminViewController] Stack trace: " . $e->getTraceAsString());
            ob_clean();
            return '<div style="padding:20px;color:red;"><h2>خطا در نمایش صفحه</h2><p>' . htmlspecialchars($e->getMessage()) . '</p></div>';
        }
        
        return ob_get_clean();
    }
    
    /**
     * استخراج نام view و action از URL
     */
    private function extractViewAndActionFromUrl(): array
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        $uri = explode('?', $uri)[0]; // Remove query string
        $uri = trim($uri, '/');
        
        // استخراج بخش admin از URL
        // مثال: /v1/admin/login -> login, null
        // مثال: /v1/admin/book/primary -> book, primary
        // مثال: /v1/admin -> null, null (default to login)
        $parts = explode('/', $uri);
        
        // پیدا کردن index 'admin' در URL
        $adminIndex = array_search('admin', $parts);
        if ($adminIndex !== false) {
            $view = isset($parts[$adminIndex + 1]) ? trim($parts[$adminIndex + 1]) : null;
            $action = isset($parts[$adminIndex + 2]) ? trim($parts[$adminIndex + 2]) : null;
            
            // اگر view خالی یا فقط whitespace است، null برگردان
            return [
                !empty($view) ? $view : null,
                !empty($action) ? $action : null
            ];
        }
        
        return [null, null];
    }
    
    /**
     * Load user permissions from cache or database
     * 
     * @param mixed $level User level (2 = admin, 1 = user, or custom level ID)
     * @return array List of permission keys (without leading underscore)
     */
    private function loadUserPermissions($level): array
    {
        // Normalize level value
        $levelId = null;
        if ($level == 2 || $level == '2' || $level == 'admin') {
            $levelId = 'admin';
        } elseif ($level && $level != 1 && $level != '1' && $level != 'user') {
            $levelId = (string)$level;
        } else {
            // Level 1 or user: no permissions
            return [];
        }
        
        // Admin: return all permissions (hardcoded for performance)
        if ($levelId === 'admin') {
            return $this->getAllAdminPermissions();
        }
        
        // Check cache first
        $cacheKey = "user_permissions_level_{$levelId}";
        $permissions = Cache::get($cacheKey);
        
        if ($permissions !== null && is_array($permissions)) {
            return $permissions;
        }
        
        // If not in cache, load from database
        $permissions = $this->loadPermissionsFromDatabase($levelId);
        
        // Store in cache for 10 minutes (600 seconds)
        Cache::set($cacheKey, $permissions, 600);
        
        return $permissions;
    }
    
    /**
     * Get all admin permissions (hardcoded for performance)
     * 
     * @return array
     */
    private function getAllAdminPermissions(): array
    {
        return [
            // Site info
            'read_site_info', 'site_local_info', 'site_visits', 'site_users_info', 
            'site_tools_info', 'site_missions_info',
            
            // Books/Posts
            'read_book', 'readown_book', 'creat_book', 'submit_book', 
            'suspend_book', 'edit_book', 'delete_book', 'category_book',
            
            // Comments
            'submit_comment', 'reply_comment', 'delete_comment',
            
            // Messages
            'read_msg', 'reply_msg', 'delete_msg',
            
            // Groups
            'read_group', 'edit_group', 'delete_group',
            
            // Tools
            'read_tools', 'submit_tools', 'edit_tools', 'delete_tools',
            
            // Missions
            'read_missions', 'submit_missions', 'delete_missions',
            
            // Files
            'access_admin_file', 'upload_file', 'delete_file',
            
            // Users
            'manage_users', 'edit_user_levels', 'creat_user', 'edit_user', 
            'edit_user_role', 'delete_user',
            
            // Financial
            'manage_salereport', 'manage_gozaresh',
            
            // Discount
            'manage_discount',
            
            // Settings
            'change_settings',
            
            // Supplier
            'is_supplier',
            
            // Other common permissions
            'manage_posts', 'manage_categories', 'manage_settings',
        ];
    }
    
    /**
     * Load permissions from database for a specific level
     * 
     * @param string $levelId Level ID
     * @return array List of permission keys (without leading underscore)
     */
    private function loadPermissionsFromDatabase(string $levelId): array
    {
        try {
            $pdo = Connection::getInstance()->getPdo();
            
            $query = "SELECT level_key, level_value 
                      FROM user_level 
                      WHERE level_id = :level_id AND level_value = '1'";
            
            $stmt = $pdo->prepare($query);
            $stmt->execute(['level_id' => $levelId]);
            $permissions = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            
            $userCan = [];
            foreach ($permissions as $perm) {
                $key = $perm['level_key'] ?? '';
                // Remove leading underscore if present
                $key = ltrim($key, '_');
                if ($key) {
                    $userCan[] = $key;
                }
            }
            
            return $userCan;
        } catch (\Exception $e) {
            error_log("[AdminViewController] Error loading permissions from database: " . $e->getMessage());
            return [];
        }
    }
}

