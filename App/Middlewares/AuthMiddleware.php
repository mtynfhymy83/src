<?php
namespace App\Middlewares;

use App\Auth\JWTAuth;
use App\Traits\ResponseTrait;

class AuthMiddleware {
    use JWTAuth;
    use ResponseTrait;

    public function handle($request) {
        // اگر ورودی null باشد، یعنی درخواست عمومی است و نیازی به بررسی نیست
        if ($request === null) {
            return true;
        }

        // Check if $request is already a token string (from server.php extractToken)
        if (is_string($request)) {
            $token = $request;
        } 
        // Check if it's a Swoole Request object
        elseif (is_object($request) && (property_exists($request, 'header') || isset($request->header))) {
            $token = $this->getTokenFromRequest($request);
        } 
        // Fallback to checking as object with properties
        else {
            $token = $this->getTokenFromRequest($request);
        }
        
        if (!$token) {
            return false; // Return false to indicate authentication failure
        }

        // Verify the JWT token
        if (!$this->verifyToken($token)) {
            return false; // Return false to indicate authentication failure
        }

        return true;
    }

    private function isPublicPath($path) {
        $publicPaths = [
            'v1/login',
            'v1/register',
            'v1/verify',
            'v1/test',
            'v1/rooms',
            'v1/auth/login',
            'v1/auth/register',
            'v1/auth/eitaa',
            'v1/auth/refresh'
        ];

        // Check if the requested path is public
        return in_array($path, $publicPaths);
    }

    private function getTokenFromRequest($request) {
        // If it's already a string, return it
        if (is_string($request)) {
            return $request;
        }
        
        // If it's a Swoole Request object
        if (is_object($request) && (property_exists($request, 'header') || isset($request->header))) {
            $headers = $request->header ?? [];
            $authHeader = $headers['authorization'] ?? $headers['Authorization'] ?? null;
            
            if ($authHeader) {
                if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
                    return $matches[1];
                }
            }
            
            return $headers['token'] ?? $headers['Token'] ?? null;
        }
        
        // Fallback to old method
        return $request->headers ?? $request->query ?? $request->body ?? null;
    }
}
