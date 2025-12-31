<?php

namespace App\Routers;

use App\Traits\ResponseTrait;
use App\Middlewares\CheckAccessMiddleware;
use App\Exceptions\ValidationException;
use App\Exceptions\AccessDeniedException;
use Swoole\Http\Request;

class Router {
    use ResponseTrait;
    
    private array $routes = [];
    private ?CheckAccessMiddleware $accessMiddleware = null;
    private ?string $currentPrefix = null;

    public function __construct() {
        $this->accessMiddleware = new CheckAccessMiddleware();
    }

    /**
     * ثبت route با متد GET
     */
    public function get(string $version, string $path, string $controller, string $method, $access = false, $inaccess = false): void {
        $this->registerRoute($version, 'GET', $path, $controller, $method, $access, $inaccess);
    }

    /**
     * ثبت route با متد POST
     */
    public function post(string $version, string $path, string $controller, string $method, $access = false, $inaccess = false): void {
        $this->registerRoute($version, 'POST', $path, $controller, $method, $access, $inaccess);
    }

    /**
     * ثبت route با متد PUT
     */
    public function put(string $version, string $path, string $controller, string $method, $access = false, $inaccess = false): void {
        $this->registerRoute($version, 'PUT', $path, $controller, $method, $access, $inaccess);
    }

    /**
     * ثبت route با متد DELETE
     */
    public function delete(string $version, string $path, string $controller, string $method, $access = false, $inaccess = false): void {
        $this->registerRoute($version, 'DELETE', $path, $controller, $method, $access, $inaccess);
    }

    /**
     * ثبت route برای تمام متدهای HTTP (GET, POST, PUT, DELETE)
     */
    public function any(string $version, string $path, string $controller, string $method, $access = false, $inaccess = false): void {
        $methods = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS'];
        foreach ($methods as $httpMethod) {
            $this->registerRoute($version, $httpMethod, $path, $controller, $method, $access, $inaccess);
        }
    }

    /**
     * ایجاد route group با prefix
     */
    public function prefix(string $prefix, callable $callback): void {
        $originalPrefix = $this->currentPrefix ?? '';
        $this->currentPrefix = $originalPrefix . $prefix;
        
        $callback($this);
        
        $this->currentPrefix = $originalPrefix;
    }

    /**
     * ایجاد route group
     */
    public function group(callable $callback): void {
        $callback($this);
    }

    /**
     * ثبت route در آرایه routes
     */
    private function registerRoute(string $version, string $httpMethod, string $path, string $controller, string $method, $access, $inaccess): void {
        // اضافه کردن prefix اگر وجود داشته باشد
        $fullPath = '/' . $version;
        if (!empty($this->currentPrefix)) {
            $fullPath .= $this->currentPrefix;
        }
        $fullPath .= $path;
        
        $this->routes[$version][$httpMethod][$fullPath] = [
            'controller' => $controller,
            'method' => $method,
            'access' => $access,
            'inaccess' => $inaccess,
            'isWildcard' => $this->isWildcardPattern($fullPath),
        ];
    }

    /**
     * پیدا کردن و اجرای route مناسب
     * 
     * @param string $version API version (مثلاً v1)
     * @param string $requestMethod HTTP method (GET, POST, PUT, DELETE)
     * @param string $path مسیر درخواست
     * @param Request|null $request Swoole Request object
     * @return array پاسخ برای ارسال به کلاینت
     */
    public function resolve(string $version, string $requestMethod, string $path, ?Request $request = null): array {
        $fullPath = '/' . $version . '/' . ltrim($path, '/');
        error_log("[Router] Resolving: version={$version}, method={$requestMethod}, path={$path}, fullPath={$fullPath}");

        // بررسی وجود routes برای این version و method
        if (!isset($this->routes[$version][$requestMethod])) {
            error_log("[Router] No routes registered for version {$version} and method {$requestMethod}");
            return $this->sendResponse(null, "Not Found", true, HTTP_NotFOUND);
        }

        // پیدا کردن route مناسب
        $matchedRoute = null;
        $matches = [];
        $wildcardRoutes = [];

        // First pass: collect exact matches and variable patterns, collect wildcards for later
        foreach ($this->routes[$version][$requestMethod] as $routePath => $route) {
            // ذخیره wildcard routes برای بررسی بعدی
            if (isset($route['isWildcard']) && $route['isWildcard']) {
                $wildcardRoutes[$routePath] = $route;
                continue;
            }
            
            // بررسی exact match اول
            if ($routePath === $fullPath) {
                $matchedRoute = $route;
                break;
            }
            
            // بررسی variable patterns
            if ($this->isVariablePattern($routePath)) {
                $pattern = $this->getPatternFromRoute($routePath);
                if (preg_match($pattern, $fullPath, $routeMatches)) {
                    $matchedRoute = $route;
                    $matches = $routeMatches;
                    break;
                }
            }
        }

        // اگر route پیدا نشد، wildcard routes را بررسی کن
        if (!$matchedRoute && !empty($wildcardRoutes)) {
            foreach ($wildcardRoutes as $routePath => $route) {
                $pattern = $this->getWildcardPatternFromRoute($routePath);
                if (preg_match($pattern, $fullPath, $routeMatches)) {
                $matchedRoute = $route;
                    $matches = $routeMatches;
                break;
                }
            }
        }

        // اگر route پیدا نشد
        if (!$matchedRoute) {
            error_log("[Router] Route not found for {$requestMethod} {$fullPath}");
            return $this->sendResponse(null, "Not Found", true, HTTP_NotFOUND);
        }

        // بررسی دسترسی (Access Control)
        $accessCheckResult = $this->checkRouteAccess($matchedRoute, $request);
        if ($accessCheckResult !== true) {
            return $accessCheckResult; // برگرداندن خطای دسترسی
        }

        // استخراج request data
        $requestData = $this->extractRequestData($request, $requestMethod);

        // اجرای controller
        return $this->executeController(
            $matchedRoute,
            $requestMethod,
            $requestData,
            $matches
        );
    }

    /**
     * بررسی دسترسی کاربر به route
     */
    private function checkRouteAccess(array $route, ?Request $request): bool|array {
        $access = $route['access'];
        $inaccess = $route['inaccess'];

        // تبدیل access به آرایه
        $accessRoles = $this->normalizeRoles($access);
        $inaccessRoles = $this->normalizeRoles($inaccess);

        try {
            // بررسی access
            if ($access !== false) {
                if ($access === "owners") {
                    $this->accessMiddleware->checkAccess(["support", "admin"], $request);
                } elseif ($access === "all") {
                    $this->accessMiddleware->checkAccess(["support", "admin", "guest"], $request);
                } else {
                    $this->accessMiddleware->checkAccess($accessRoles, $request);
                }
            }
            // بررسی inaccess (نقش‌هایی که نباید دسترسی داشته باشند)
            elseif ($inaccessRoles !== false) {
                $this->accessMiddleware->checkAccess($inaccessRoles, $request, false);
            }

            return true;
        } catch (AccessDeniedException $e) {
            return $this->sendResponse(null, $e->getMessage(), true, $e->getStatusCode());
        } catch (\Exception $e) {
            return $this->sendResponse(null, $e->getMessage(), true, HTTP_FORBIDDEN);
        }
    }

    /**
     * تبدیل access/inaccess به آرایه استاندارد
     */
    private function normalizeRoles($roles): array|bool {
        if ($roles === false || $roles === null) {
            return false;
        }

        if (is_array($roles)) {
            return $roles;
        }

        return [$roles];
    }

    /**
     * استخراج داده‌های request بر اساس HTTP method
     */
    private function extractRequestData(?Request $request, string $method): mixed {
        if (!$request) {
            return null;
        }

        switch ($method) {
            case 'GET':
                return $request->get ?? [];

            case 'POST':
                // بررسی Content-Type
                $contentType = $request->header['content-type'] ?? '';
                
                if (stripos($contentType, 'application/json') !== false) {
                    $rawContent = $request->rawContent();
                    return json_decode($rawContent, true) ?? [];
                }
                
                return $request->post ?? [];

            case 'PUT':
                $rawContent = $request->rawContent();
                $data = json_decode($rawContent, true);
                return $data ?? [];

            case 'DELETE':
                return $request->get ?? [];

            default:
                return null;
        }
    }

    /**
     * اجرای controller و method مورد نظر
     */
    private function executeController(array $route, string $requestMethod, mixed $requestData, array $matches): array {
        $controllerClass = $route['controller'];
        $methodName = $route['method'];

        // Check if controller class exists
        if (!class_exists($controllerClass)) {
            error_log("[Router] Controller class not found: {$controllerClass}");
            return $this->sendResponse(null, "Controller not found", true, HTTP_NotFOUND);
        }

        $controllerInstance = new $controllerClass();

        // Check if method exists
        if (!method_exists($controllerInstance, $methodName)) {
            error_log("[Router] Method {$methodName} not found in {$controllerClass}");
            return $this->sendResponse(null, "Method not found", true, HTTP_NotFOUND);
        }

        try {
            // Execute the controller method
            $result = $this->callControllerMethod(
                $controllerInstance,
                $methodName,
                $requestMethod,
                $requestData,
                $matches
            );

            // Handle Swagger file responses FIRST - before any wrapping
            if (is_array($result)) {
                // Check if result itself is a swagger file response
                if (isset($result['swagger_file']) && $result['swagger_file'] === true) {
                    return $result; // Return special swagger file response directly
                }
            }
            
            // If controller returned a response array, return it directly
            if (is_array($result) && (isset($result['data']) || array_key_exists('success', $result))) {
                // Check if wrapped response contains swagger file
                if (isset($result['data']) && is_array($result['data']) && 
                    isset($result['data']['swagger_file']) && $result['data']['swagger_file'] === true) {
                    return $result['data']; // Return the swagger file data directly
                }
                return $result;
            }

            // If we got a non-array response, wrap it in a standard response
            if ($result !== null) {
                return $this->sendResponse($result, "Success", false, HTTP_OK);
            }

            // If we get here, the method returned null
            error_log("[Router] Controller method {$controllerClass}@{$methodName} returned null");
            return $this->sendResponse(null, "No content", false, HTTP_OK);

        } catch (ValidationException $e) {
            // Handle validation errors specifically
            $errors = $e->getErrors();
            $message = !empty($errors) ? (is_array($errors) ? $errors : [$errors]) : $e->getMessage();
            return $this->sendResponse(
                null,
                $message,
                true,
                $e->getStatusCode()
            );
        } catch (\Throwable $e) {
            error_log("[Router] Error in {$controllerClass}@{$methodName}: " . $e->getMessage());
            error_log($e->getTraceAsString());
            return $this->sendResponse(
                null,
                "Internal Server Error: " . $e->getMessage(),
                true,
                HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * فراخوانی method در controller با پارامترهای صحیح
     */
    private function callControllerMethod(object $controller, string $method, string $requestMethod, mixed $requestData, array $matches): mixed {
        $hasId = isset($matches['id']);
        $hasPath = isset($matches['path']);
        $hasView = isset($matches['view']);

        // استراتژی فراخوانی بر اساس HTTP method و وجود ID یا Path یا View
        if ($hasPath) {
            $path = $matches['path'];
            // برای wildcard routes، path را به عنوان پارامتر اول ارسال می‌کنیم
            return $controller->$method($path, $requestData);
        } elseif ($hasView) {
            $view = $matches['view'];
            $action = $matches['action'] ?? null;
            // برای variable routes با {view?} یا {view}/{action?}، view و action را ارسال می‌کنیم
            if ($action !== null) {
                return $controller->$method($view, $requestData, $action);
            }
            return $controller->$method($view, $requestData);
        } elseif ($hasId) {
            $id = $matches['id'];
            
            switch ($requestMethod) {
                case 'GET':
                    return $controller->$method($id, $requestData);
                
                case 'PUT':
                    return $controller->$method($id, $requestData);
                
                case 'DELETE':
                    return $controller->$method($id);
                
                case 'POST':
                    return $controller->$method($id);
                
                default:
                    return $controller->$method($id, $requestData);
            }
        } else {
            // بدون ID
            if (in_array($requestMethod, ['POST', 'PUT', 'GET'])) {
                return $controller->$method($requestData);
            }
            
            return $controller->$method($requestData);
        }
    }

    /**
     * بررسی اینکه آیا route شامل متغیر است
     */
    private function isVariablePattern(string $path): bool {
        return strpos($path, '{') !== false && strpos($path, '}') !== false;
    }

    /**
     * تبدیل route pattern به regex
     */
    private function getPatternFromRoute(string $routePath): string {
        // Handle optional parameters like {view?} or {action?}
        $pattern = preg_replace('/\{([^\/\?]+)\?\}/', '(?<$1>[^\/]*)?', $routePath);
        // Handle required parameters like {id} - restrict to numeric for {id} parameter
        $pattern = preg_replace('/\{id\}/', '(?<id>\d+)', $pattern);
        // Handle other required parameters like {view} or {action}
        $pattern = preg_replace('/\{([^\/]+)\}/', '(?<$1>[^\/]+)', $pattern);
        return '#^' . $pattern . '$#';
    }

    /**
     * بررسی اینکه آیا route شامل wildcard است
     */
    private function isWildcardPattern(string $path): bool {
        // بررسی وجود {path?} که wildcard pattern است
        return preg_match('/\{path\?\}/', $path) === 1;
    }

    /**
     * تبدیل wildcard route pattern به regex
     */
    private function getWildcardPatternFromRoute(string $routePath): string {
        // تبدیل {path?} به pattern که هر چیزی را match کند (شامل empty string)
        // Replace {path?} with optional path capture group that matches anything
        $pattern = preg_replace('/\{path\?\}/', '(?<path>.*)', $routePath);
        return '#^' . $pattern . '$#';
    }

    /**
     * دریافت لیست تمام routes ثبت شده
     */
    public function getRoutes(): array {
        return $this->routes;
    }

    /**
     * بررسی وجود route
     */
    public function routeExists(string $version, string $method, string $path): bool {
        $fullPath = '/' . $version . '/' . ltrim($path, '/');
        return isset($this->routes[$version][$method][$fullPath]);
    }
}