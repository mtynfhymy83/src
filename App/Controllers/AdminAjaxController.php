<?php

namespace App\Controllers;

use App\Controllers\Controller;
use App\Services\AuthService;
use App\Requests\Auth\LoginRequest;

class AdminAjaxController extends Controller
{
    private AuthService $authService;

    public function __construct()
    {
        parent::__construct();
        $this->authService = new AuthService();
    }

    /**
     * Handle all admin API requests
     * 
     * @param string|null $path The path after /admin/api/
     * @param mixed $requestData Request data (GET, POST, etc.)
     * @return array
     */
    public function index(?string $path = null, $requestData = null): array
    {
        // Parse path to get action
        // Path might be like: "login", "userinfo", "posts", etc.
        $action = $path;
        
        // Remove leading/trailing slashes
        if ($action) {
            $action = trim($action, '/');
        }
        
        // Extract first part of path as action
        if ($action && strpos($action, '/') !== false) {
            $parts = explode('/', $action);
            $action = $parts[0];
        }
        
        // Handle different endpoints
        switch ($action) {
            case 'login':
                return $this->login($requestData);
            case 'userinfo':
                return $this->userinfo($requestData);
            case 'logout':
                return $this->logout();
            default:
                // Default response
                return $this->sendResponse([
                    'path' => $path,
                    'action' => $action,
                    'message' => 'Admin API endpoint',
                    'data' => $requestData
                ], 'Success', false, HTTP_OK);
        }
    }

    /**
     * Admin login endpoint
     * POST /v1/admin/api/login
     */
    public function login($requestData = null): array
    {
        try {
            // Get POST data from requestData (passed by Router)
            $postData = [];
            
            if (is_array($requestData)) {
                $postData = $requestData;
            } elseif (is_object($requestData)) {
                $postData = (array)$requestData;
            } else {
                // Fallback: try to get from raw input
                $rawInput = file_get_contents('php://input');
                if ($rawInput) {
                    $postData = json_decode($rawInput, true);
                    if (!$postData) {
                        parse_str($rawInput, $postData);
                    }
                }
                
                // Last fallback: $_POST
                if (empty($postData)) {
                    $postData = $_POST ?? [];
                }
            }
            
            // Debug: log received data
            error_log("[AdminAjaxController] Login request data: " . json_encode($postData));
            
            // Validate input
            $username = trim($postData['username'] ?? '');
            $password = $postData['password'] ?? '';
            
            error_log("[AdminAjaxController] Username: '{$username}', Password length: " . strlen($password));
            
            if (empty($username) || empty($password)) {
                return [
                    'swagger_file' => true,
                    'content_type' => 'application/json; charset=utf-8',
                    'content' => json_encode([
                        'done' => 0,
                        'msg' => 'نام کاربری یا گذرواژه خالی است'
                    ])
                ];
            }
            
            // Create LoginRequest using fromObject
            $requestObj = (object)[
                'username' => $username,
                'password' => $password,
                'device_name' => $_SERVER['HTTP_USER_AGENT'] ?? 'Admin Panel',
                'device_type' => 'web',
                'platform' => 'admin'
            ];
            
            $loginRequest = LoginRequest::fromObject($requestObj);
            
            // Try to login
            $result = $this->authService->loginWithCredentials($loginRequest);
            // AuthTokenResource returns 'access_token' not 'accessToken'
            $token = $result['access_token'] ?? $result['accessToken'] ?? null;
            
            // Set JWT token in HttpOnly Cookie for HTML pages
            // Cookie will be set by server.php using the 'set_cookie' key in response
            $cookieExpires = time() + ($result['expiresInSeconds'] ?? 3600);
            
            // Return success response in old format with cookie info
            return [
                'swagger_file' => true,
                'content_type' => 'application/json; charset=utf-8',
                'set_cookie' => [
                    'name' => 'admin_token',
                    'value' => $token,
                    'expires' => $cookieExpires,
                    'path' => '/',
                    'domain' => null,
                    'secure' => false, // Set to true in production with HTTPS
                    'httponly' => true,
                    'samesite' => 'Lax'
                ],
                'content' => json_encode([
                    'done' => 1,
                    'msg' => 'ورود موفق',
                    'token' => $token
                ])
            ];
            
        } catch (\Exception $e) {
            return [
                'swagger_file' => true,
                'content_type' => 'application/json; charset=utf-8',
                'content' => json_encode([
                    'done' => 0,
                    'msg' => $e->getMessage() ?: 'نام کاربری یا گذرواژه اشتباه است'
                ])
            ];
        }
    }

    /**
     * Get user info
     * GET /v1/admin/api/userinfo
     */
    public function userinfo($requestData = null): array
    {
        try {
            $data = getPostDataInput();
            $userDetail = $data->user_detail ?? null;
            
            if (!$userDetail) {
                return $this->sendResponse([
                    'data' => null,
                    'can' => []
                ], 'User not authenticated', true, 401);
            }
            
            // Get user permissions based on level
            $level = $userDetail->level ?? 1;
            $can = [];
            
            if ($level == 2) {
                // Admin permissions
                $can = [
                    'manage_users',
                    'manage_posts',
                    'manage_categories',
                    'manage_settings',
                    // Add more permissions as needed
                ];
            }
            
            return [
                'swagger_file' => true,
                'content_type' => 'application/json; charset=utf-8',
                'content' => json_encode([
                    'data' => $userDetail,
                    'can' => $can
                ])
            ];
            
        } catch (\Exception $e) {
            return $this->sendResponse([
                'data' => null,
                'can' => []
            ], $e->getMessage(), true, 500);
        }
    }

    /**
     * Admin logout endpoint
     * POST /v1/admin/api/logout
     */
    public function logout(): array
    {
        // Clear cookie by setting it with expired time
        return [
            'swagger_file' => true,
            'content_type' => 'application/json; charset=utf-8',
            'set_cookie' => [
                'name' => 'admin_token',
                'value' => '',
                'expires' => time() - 3600, // Expired time
                'path' => '/',
                'domain' => null,
                'secure' => false,
                'httponly' => true,
                'samesite' => 'Lax'
            ],
            'content' => json_encode([
                'done' => 1,
                'msg' => 'خروج با موفقیت انجام شد'
            ])
        ];
    }
}



