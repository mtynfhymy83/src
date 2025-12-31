<?php

use App\Middlewares\AuthMiddleware;
use App\Routers\Router;
use Swoole\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/App/Helpers/Http_status_code.php';

// ایجاد Swoole HTTP Server
$server = new Server("0.0.0.0", 9501);

// تنظیمات بهینه Swoole
$server->set([
    'worker_num' => swoole_cpu_num() * 2,      // تعداد worker ها
    'max_request' => 10000,                     // restart بعد از 10k request
    'max_conn' => 10000,                        // حداکثر اتصالات همزمان
    'dispatch_mode' => 2,                       // Round-robin dispatch
    'open_tcp_nodelay' => true,                 // کاهش latency
    'daemonize' => false,                       // در production => true
    'log_file' => __DIR__ . '/storage/logs/swoole.log',
    'log_level' => SWOOLE_LOG_INFO,
    'enable_coroutine' => true,                 // فعال‌سازی coroutines
    'hook_flags' => SWOOLE_HOOK_ALL,            // Hook all blocking functions
]);

// رویداد شروع Worker
$server->on('WorkerStart', function (Server $server, int $workerId) {
    echo "Worker #{$workerId} started\n";
    

});


$server->on('Request', function (Request $request, Response $response) {
    try {
        // Set $_COOKIE from Swoole request cookies (for compatibility with PHP code)
        $_COOKIE = [];
        if (isset($request->cookie) && is_array($request->cookie)) {
            $_COOKIE = $request->cookie;
        }
        
        // Set $_GET from Swoole request query parameters (for compatibility with PHP code)
        $_GET = [];
        if (isset($request->get) && is_array($request->get)) {
            $_GET = $request->get;
        }
        
        $uri = $request->server['request_uri'];
        $uri = explode('?', $uri)[0]; // Remove query string
        
        // Handle static files (Swagger UI) - check URI directly BEFORE router
        $pathInfo = pathinfo($uri);
        $fileName = $pathInfo['basename'] ?? '';
        
        // Handle swagger.html - check exact match or ends with swagger.html
        if ($fileName === 'swagger.html' || substr($uri, -13) === 'swagger.html') {
            $filePath = __DIR__ . '/swagger.html';
            if (file_exists($filePath)) {
                $response->header('Content-Type', 'text/html; charset=utf-8');
                $response->end(file_get_contents($filePath));
                return;
            }
        }
        
        // Handle swagger.yaml file - check exact match or ends with swagger.yaml
        if ($fileName === 'swagger.yaml' || substr($uri, -17) === 'swagger.yaml' || strpos($uri, '/docs/swagger.yaml') !== false) {
            $filePath = __DIR__ . '/docs/swagger.yaml';
            if (file_exists($filePath)) {
                $response->header('Content-Type', 'text/yaml; charset=utf-8');
                $response->header('Access-Control-Allow-Origin', '*');
                $response->end(file_get_contents($filePath));
                return;
            }
        }
        
        // Handle static files (CSS, JS, images, fonts, etc.)
        $staticExtensions = ['css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'eot', 'otf'];
        $fileExtension = strtolower($pathInfo['extension'] ?? '');
        
        if (in_array($fileExtension, $staticExtensions)) {
            // Remove project folder prefix if exists (e.g., /Madras_Api/style/... -> /style/...)
            $staticPath = preg_replace('#^/[^/]+/#', '/', $uri);
            $staticPath = ltrim($staticPath, '/');
            
            // Remove /v1 prefix if exists
            $staticPath = preg_replace('#^v1/#', '', $staticPath);
            
            // Try multiple possible locations
            $possiblePaths = [
                __DIR__ . '/' . $staticPath, // Direct path
                __DIR__ . '/admin_panel_export/' . $staticPath, // From admin_panel_export
                __DIR__ . '/App/views/admin/style/' . str_replace('style/', '', $staticPath), // From App/views/admin/style
                __DIR__ . '/App/views/admin/js/' . str_replace('js/', '', $staticPath), // From App/views/admin/js
                __DIR__ . '/App/views/admin/' . $staticPath, // From App/views/admin (for style and js)
            ];
            
            // If path starts with style/ or js/, try App/views/admin/ directly
            if (strpos($staticPath, 'style/') === 0) {
                $possiblePaths[] = __DIR__ . '/App/views/admin/' . $staticPath;
            }
            if (strpos($staticPath, 'js/') === 0) {
                $possiblePaths[] = __DIR__ . '/App/views/admin/' . $staticPath;
            }
            
            // Special handling for fonts: if path contains _master/fonts/, try multiple locations
            if (strpos($staticPath, '_master/fonts/') !== false) {
                // Extract font filename from path like "style/_master/fonts/BYekan.woff"
                $fontFileName = basename($staticPath);
                $possiblePaths[] = __DIR__ . '/App/views/admin/style/_master/fonts/' . $fontFileName;
                $possiblePaths[] = __DIR__ . '/admin_panel_export/style/_master/fonts/' . $fontFileName;
            }
            
            // Content type mapping
            $contentTypes = [
                'css' => 'text/css; charset=utf-8',
                'js' => 'application/javascript; charset=utf-8',
                'png' => 'image/png',
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'gif' => 'image/gif',
                'svg' => 'image/svg+xml',
                'ico' => 'image/x-icon',
                'woff' => 'font/woff',
                'woff2' => 'font/woff2',
                'ttf' => 'font/ttf',
                'eot' => 'application/vnd.ms-fontobject',
                'otf' => 'font/otf',
            ];
            
            foreach ($possiblePaths as $filePath) {
                if (file_exists($filePath) && is_file($filePath)) {
                    $contentType = $contentTypes[$fileExtension] ?? 'application/octet-stream';
                    
                    $response->header('Content-Type', $contentType);
                    $response->header('Cache-Control', 'public, max-age=3600');
                    $response->end(file_get_contents($filePath));
                    return;
                }
            }
        }
        
        // Normalize URI - remove any project path prefix (for router)
        $normalizedUri = preg_replace('#^/[^/]+/#', '/', $uri);
        
        // CORS headers - Always set for all requests
        $response->header('Access-Control-Allow-Origin', '*');
        $response->header('Access-Control-Allow-Methods', 'GET, POST, PUT, DELETE, PATCH, OPTIONS');
        $response->header('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-Requested-With');
        $response->header('Access-Control-Allow-Credentials', 'true');

        // Handle preflight requests
        if ($request->server['request_method'] === 'OPTIONS') {
            $response->status(204);
            $response->end();
            return;
        }

        // Store Swoole request in global for use in controllers
        global $swooleRequest;
        $swooleRequest = $request;
        
        // ایجاد Router instance
        $router = new Router();
        
        // بارگذاری routes
        $routes = require __DIR__ . '/App/Routers/routes.php';
        if (is_callable($routes)) {
            $routes($router);
        }

        // استخراج اطلاعات request
        $method = $request->server['request_method'];
        
        // پردازش API version و path (use normalized URI)
        $version = extractApiVersion($normalizedUri);
        $path = extractPath($normalizedUri);
        
        // Debug logging
        error_log("[Router Debug] Original URI: " . $uri);
        error_log("[Router Debug] Normalized URI: " . $normalizedUri);
        error_log("[Router Debug] Extracted Version: " . $version);
        error_log("[Router Debug] Extracted Path: " . $path);

        // اجرای middleware (فقط برای route های protected)
        // اما برای admin views و admin API login، middleware در خود controller اجرا می‌شود
        $isAdminPath = (strpos($path, '/admin/') === 0);
        if (needsAuth($path) && !$isAdminPath) {
            $authMiddleware = new AuthMiddleware();
            $token = extractToken($request);
            
            if (!$authMiddleware->handle($token)) {
                $response->status(401);
                $response->header('Content-Type', 'application/json; charset=utf-8');
                $response->end(json_encode([
                    'success' => false,
                    'data' => null,
                    'message' => 'Unauthorized',
                    'error' => true,
                    'status' => 401
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                return;
            }
        }

        // Dispatch به router
        $result = $router->resolve($version, $method, $path, $request);
        
        // Handle Swagger file responses - check both direct and wrapped responses
        if (is_array($result)) {
            $swaggerData = null;
            
            // Check if result itself is a swagger file response
            if (isset($result['swagger_file']) && $result['swagger_file'] === true) {
                $swaggerData = $result;
                error_log("[Swagger] Found swagger_file in result directly");
            }
            // Check if result contains a swagger file in data
            elseif (isset($result['data']) && is_array($result['data'])) {
                if (isset($result['data']['swagger_file']) && $result['data']['swagger_file'] === true) {
                    $swaggerData = $result['data'];
                    error_log("[Swagger] Found swagger_file in result['data']");
                }
            }
            
            if ($swaggerData !== null) {
                error_log("[Swagger] Serving swagger file, content_type: " . ($swaggerData['content_type'] ?? 'not set'));
                $response->header('Content-Type', $swaggerData['content_type'] ?? 'text/html; charset=utf-8');
                if (isset($swaggerData['content_type']) && strpos($swaggerData['content_type'], 'yaml') !== false) {
                    $response->header('Access-Control-Allow-Origin', '*');
                }
                
                // Set Cookie if provided
                if (isset($swaggerData['set_cookie']) && is_array($swaggerData['set_cookie'])) {
                    $cookie = $swaggerData['set_cookie'];
                    $cookieString = sprintf(
                        '%s=%s; Expires=%s; Path=%s; %s%s%s',
                        urlencode($cookie['name'] ?? 'admin_token'),
                        urlencode($cookie['value'] ?? ''),
                        gmdate('D, d M Y H:i:s \G\M\T', $cookie['expires'] ?? time() + 3600),
                        $cookie['path'] ?? '/',
                        ($cookie['httponly'] ?? true) ? 'HttpOnly; ' : '',
                        ($cookie['secure'] ?? false) ? 'Secure; ' : '',
                        isset($cookie['samesite']) ? 'SameSite=' . $cookie['samesite'] . '; ' : ''
                    );
                    $response->header('Set-Cookie', $cookieString);
                    error_log("[Cookie] Setting cookie: " . $cookie['name'] . " = " . substr($cookie['value'] ?? '', 0, 20) . "...");
                    error_log("[Cookie] Full cookie string: " . substr($cookieString, 0, 100) . "...");
                }
                
                // If content is already a JSON string and content_type is application/json, send it directly
                $content = $swaggerData['content'] ?? '';
                if (isset($swaggerData['content_type']) && strpos($swaggerData['content_type'], 'application/json') !== false && is_string($content)) {
                    // Content is already JSON string, send directly
                    $response->status(200);
                    $response->end($content);
                } else {
                    $response->status(200);
                    $response->end($content);
                }
                return;
            } else {
                error_log("[Swagger] No swagger data found. Result keys: " . implode(', ', array_keys($result)));
            }
        }
        
        // ارسال پاسخ - همه response ها به JSON تبدیل می‌شوند
        $statusCode = 200;
        $jsonResponse = null;
        
        if (is_array($result)) {
            // اگر response یک array است (که معمولاً از sendResponse می‌آید)
            $statusCode = $result['status'] ?? 200;
            $jsonResponse = $result;
        } elseif (is_object($result)) {
            // اگر response یک object است، به array تبدیل می‌کنیم
            $jsonResponse = [
                'success' => true,
                'data' => $result,
                'message' => '',
                'error' => false,
                'status' => 200
            ];
        } elseif (is_string($result)) {
            // اگر response یک string است، آن را در data قرار می‌دهیم
            $jsonResponse = [
                'success' => true,
                'data' => $result,
                'message' => '',
                'error' => false,
                'status' => 200
            ];
        } elseif (is_null($result)) {
            // اگر response null است
            $jsonResponse = [
                'success' => true,
                'data' => null,
                'message' => '',
                'error' => false,
                'status' => 200
            ];
        } else {
            // برای هر نوع دیگر (boolean, integer, etc.)
            $jsonResponse = [
                'success' => true,
                'data' => $result,
                'message' => '',
                'error' => false,
                'status' => 200
            ];
        }
        
        // ارسال JSON response
        $response->status($statusCode);
        $response->header('Content-Type', 'application/json; charset=utf-8');
        $response->end(json_encode($jsonResponse, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    } catch (\Throwable $e) {
        // مدیریت خطاها - همه خطاها به JSON تبدیل می‌شوند
        $response->status(500);
        $response->header('Content-Type', 'application/json; charset=utf-8');
        $response->end(json_encode([
            'success' => false,
            'data' => null,
            'message' => 'Internal Server Error: ' . $e->getMessage(),
            'error' => true,
            'status' => 500,
            'trace' => $e->getTraceAsString()
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
});

// شروع server
echo "Swoole HTTP Server started at http://0.0.0.0:9501\n";
$server->start();

// Helper functions
function extractApiVersion(string $uri): string {
    // Check for /api/v1 pattern
    if (preg_match('/^\/api\/(v\d+)/', $uri, $matches)) {
        return $matches[1];
    }
    // Check for /v1 pattern (direct or after project name)
    if (preg_match('/\/v(\d+)/', $uri, $matches)) {
        return 'v' . $matches[1];
    }
    return 'v1'; // Default version
}

function extractPath(string $uri): string {
    // حذف query string
    $uri = explode('?', $uri)[0];
    
    // حذف API version از path (هم /api/v1 و هم /v1 و هم /Madras_Api/v1)
    // اول /api/v1 را حذف کن
    $path = preg_replace('/^\/api\/v\d+\//', '/', $uri);
    if ($path === $uri) {
        // اگر تغییر نکرد، /Madras_Api/v1/ را حذف کن
        $path = preg_replace('/^\/[^\/]+\/v\d+\//', '/', $uri);
    }
    if ($path === $uri) {
        // اگر هنوز تغییر نکرد، /v1/ را حذف کن
        $path = preg_replace('/^\/v\d+\//', '/', $uri);
    }
    if ($path === $uri) {
        // اگر هنوز تغییر نکرد، /v1 را از انتها حذف کن (بدون slash)
        $path = preg_replace('/^\/v\d+$/', '/', $uri);
    }
    
    return $path ?: '/';
}

function extractToken(Request $request): ?string {
    // از header
    if (isset($request->header['authorization'])) {
        $auth = $request->header['authorization'];
        if (preg_match('/Bearer\s+(.*)$/i', $auth, $matches)) {
            return $matches[1];
        }
    }
    
    // از Cookie (برای صفحات HTML)
    if (isset($request->cookie['admin_token'])) {
        return $request->cookie['admin_token'];
    }
    
    // از query parameter
    if (isset($request->get['token'])) {
        return $request->get['token'];
    }
    
    return null;
}

function needsAuth(string $path): bool {
    // مسیرهای عمومی که نیاز به احراز هویت ندارند
    $publicPaths = [
        '/auth/login',
        '/auth/register',
        '/auth/eitaa',
        '/auth/refresh',
        '/login',
        '/register',
        '/verify',
        '/test',
        '/health',
        '/ping',
        '/admin/api/login',  // Admin login endpoint
        '/admin/login',      // Admin login page
    ];
    
    foreach ($publicPaths as $publicPath) {
        if (substr($path, 0, strlen($publicPath)) === $publicPath) {
            return false;
        }
    }
    
    return true;
}