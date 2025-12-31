<?php

use App\Routers\Router;

// use Controllers
use App\Controllers\AuthController;
use App\Controllers\WeatherController;
use App\Controllers\DestinationController;
use App\Controllers\RoomController;
use App\Controllers\UserController;
use App\Controllers\SliderController;
use App\Controllers\SwaggerController;
use App\Controllers\BookController;
use App\Controllers\AdminAjaxController;
use App\Controllers\AdminViewController;
use App\Controllers\Admin\PostController as AdminPostController;
use App\Controllers\Admin\UserController as AdminUserController;
use App\Controllers\Admin\MediaController as AdminMediaController;
use App\Controllers\Admin\CommentController as AdminCommentController;
use App\Controllers\Admin\SettingController as AdminSettingController;

return static function (Router $router): void {
    // Swagger Documentation (accessible without version prefix)
    $router->get('v1', '/swagger.html', SwaggerController::class, 'index');
    $router->get('v1', '/docs/swagger.yaml', SwaggerController::class, 'yaml');
    
    // Also register without version for direct access
    // Note: This requires modifying Router to support routes without version
    
    // Define routes
    $router->post('v1','/login', AuthController::class, 'login');
    $router->post('v1','/register', AuthController::class, 'register');
    $router->post('v1','/auth/login', AuthController::class, 'login');
    $router->post('v1','/auth/register', AuthController::class, 'register');
    $router->post('v1','/verify', AuthController::class, 'verify');
    $router->get('v1','/test', AuthController::class, 'test');
    $router->post('v1','/auth/eitaa', AuthController::class, 'eitaaLogin');
    $router->post('v1','/auth/refresh', AuthController::class, 'refresh');
    $router->get('v1','/auth/me', AuthController::class, 'me', 'all');
    $router->post('v1','/auth/logout', AuthController::class, 'logout', 'all');
    $router->post('v1','/auth/logout-all', AuthController::class, 'logoutAll', 'all');

    // Books - Public API
    $router->get('v1', '/books/{id}', BookController::class, 'bookDetail');


    // Users
    $router->get('v1', '/users', UserController::class, 'index',  'owners');
    $router->get('v1', '/users/{id}', UserController::class, 'get');
    $router->post('v1', '/users', UserController::class, 'store', inaccess: 'guest');
    $router->put('v1', '/users/{id}', UserController::class, 'update', inaccess: 'guest');
    $router->delete('v1', '/users/{id}', UserController::class, 'destroy', "owners");
    $router->post('v1', '/users/delete/{id}', UserController::class, 'destroy',  "owners");

    // Admin API routes
    $router->prefix('/admin/api', function($router) {
        // Posts routes
        $router->get('v1', '/posts', AdminPostController::class, 'index', 'owners');
        $router->get('v1', '/posts/{id}', AdminPostController::class, 'show', 'owners');
        $router->post('v1', '/posts', AdminPostController::class, 'store', 'owners');
        $router->put('v1', '/posts/{id}', AdminPostController::class, 'update', 'owners');
        $router->delete('v1', '/posts/{id}', AdminPostController::class, 'destroy', 'owners');
        $router->post('v1', '/posts/{id}/publish', AdminPostController::class, 'publish', 'owners');
        $router->post('v1', '/posts/{id}/draft', AdminPostController::class, 'draft', 'owners');
        $router->post('v1', '/posts/{id}/trash', AdminPostController::class, 'trash', 'owners');
        
        // Users routes

        $router->get('v1', '/users', AdminUserController::class, 'index', 'owners');
        $router->get('v1', '/users/{id}', AdminUserController::class, 'show', 'owners');
        $router->post('v1', '/users', AdminUserController::class, 'store', 'owners');
        $router->put('v1', '/users/{id}', AdminUserController::class, 'update', 'owners');
        $router->delete('v1', '/users/{id}', AdminUserController::class, 'destroy', 'owners');
        $router->get('v1', '/users/{id}/books', AdminUserController::class, 'getUserBooks', 'owners');
        $router->post('v1', '/users/{id}/books', AdminUserController::class, 'addUserBooks', 'owners');
        
        // Media routes
        $router->get('v1', '/media', AdminMediaController::class, 'index', 'owners');
        $router->get('v1', '/media/directories', AdminMediaController::class, 'directories', 'owners');
        $router->post('v1', '/media/upload', AdminMediaController::class, 'upload', 'owners');
        $router->delete('v1', '/media/{path}', AdminMediaController::class, 'destroy', 'owners');
        $router->get('v1', '/media/images', AdminMediaController::class, 'images', 'owners');
        $router->get('v1', '/media/files', AdminMediaController::class, 'files', 'owners');
        
        // Comments routes
        $router->get('v1', '/comments', AdminCommentController::class, 'index', 'owners');
        $router->get('v1', '/comments/{id}', AdminCommentController::class, 'show', 'owners');
        $router->put('v1', '/comments/{id}', AdminCommentController::class, 'update', 'owners');
        $router->delete('v1', '/comments/{id}', AdminCommentController::class, 'destroy', 'owners');
        $router->post('v1', '/comments/{id}/reply', AdminCommentController::class, 'reply', 'owners');
        $router->post('v1', '/comments/{id}/approve', AdminCommentController::class, 'approve', 'owners');
        
        // Settings routes
        $router->get('v1', '/settings', AdminSettingController::class, 'index', 'owners');
        $router->get('v1', '/settings/{key}', AdminSettingController::class, 'show', 'owners');
        $router->put('v1', '/settings/{key}', AdminSettingController::class, 'update', 'owners');
        $router->post('v1', '/settings', AdminSettingController::class, 'store', 'owners');
        
        // Legacy AdminAjaxController for backward compatibility
        $router->any('v1', '/{path?}', AdminAjaxController::class, 'index');
    });
    
    // Admin View routes (for HTML pages)
    $router->prefix('/admin', function($router) {
        $router->get('v1', '/{view}/{action?}', AdminViewController::class, 'index');
        $router->get('v1', '/{view?}', AdminViewController::class, 'index'); // برای /admin/book یا /admin
        $router->get('v1', '', AdminViewController::class, 'index'); // برای /admin
    });
};