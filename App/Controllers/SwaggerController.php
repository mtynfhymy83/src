<?php

namespace App\Controllers;

use App\Controllers\Controller;

class SwaggerController extends Controller
{
    public function index($request = null)
    {
        $filePath = __DIR__ . '/../../swagger.html';
        if (file_exists($filePath)) {
            // For Swoole, we need to return the content as a special response
            // The Router will handle it
            return [
                'swagger_file' => true,
                'content' => file_get_contents($filePath),
                'content_type' => 'text/html; charset=utf-8'
            ];
        }
        
        return $this->sendResponse(null, "Swagger file not found", true, 404);
    }
    
    public function yaml($request = null)
    {
        $filePath = __DIR__ . '/../../docs/swagger.yaml';
        if (file_exists($filePath)) {
            return [
                'swagger_file' => true,
                'content' => file_get_contents($filePath),
                'content_type' => 'text/yaml; charset=utf-8'
            ];
        }
        
        return $this->sendResponse(null, "Swagger YAML file not found", true, 404);
    }
}

