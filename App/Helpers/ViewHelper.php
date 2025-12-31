<?php

namespace App\Helpers;

class ViewHelper
{
    /**
     * Generate base URL
     */
    public static function baseUrl($path = '')
    {
        global $base_url;
        $base = $base_url ?? '/v1';
        return $base . ($path ? '/' . ltrim($path, '/') : '');
    }
    
    /**
     * Generate site URL
     */
    public static function siteUrl($path = '')
    {
        global $site_url;
        $site = $site_url ?? '/v1';
        return $site . ($path ? '/' . ltrim($path, '/') : '');
    }
    
    /**
     * Generate thumbnail URL
     */
    public static function thumb($image, $size = 150)
    {
        // Simple thumb function - you may need to adjust based on your image handling
        return $image;
    }
}

// Define global functions for backward compatibility
if (!function_exists('base_url')) {
    function base_url($path = '') {
        return \App\Helpers\ViewHelper::baseUrl($path);
    }
}

if (!function_exists('site_url')) {
    function site_url($path = '') {
        return \App\Helpers\ViewHelper::siteUrl($path);
    }
}

if (!function_exists('thumb')) {
    function thumb($image, $size = 150) {
        return \App\Helpers\ViewHelper::thumb($image, $size);
    }
}
