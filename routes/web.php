<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

/**
 * معالج مسار التخزين المباشر لحل مشكلة الاستضافات المشتركة (Shared Hosting Fallback Route)
 * يعمل تلقائياً عند غياب الـ Symlink في بيئات الاستضافة المشتركة (cPanel / Plesk)
 * مع حماية أمنية مشددة تمنع Path Traversal وتوفر كاشينج سريع و CORS كامل
 */
Route::match(['get', 'options'], '/storage/{path}', function (string $path) {
    $corsHeaders = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Authorization, X-Requested-With',
    ];

    if (request()->isMethod('OPTIONS')) {
        return response('', 204)->withHeaders($corsHeaders);
    }

    $basePath = realpath(storage_path('app/public'));
    $targetPath = realpath(storage_path('app/public/' . $path));

    // حماية ضد تجاوز المسارات: التأكد من أن الملف يقع فعلياً داخل storage/app/public
    if (!$targetPath || !$basePath || !str_starts_with($targetPath, $basePath) || !is_file($targetPath)) {
        abort(404, 'المستند المطلوب غير موجود');
    }

    $mimeType = mime_content_type($targetPath) ?: 'application/octet-stream';

    return response()->file($targetPath, array_merge($corsHeaders, [
        'Content-Type' => $mimeType,
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]));
})->where('path', '.*');
