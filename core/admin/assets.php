<?php

use Nyholm\Psr7\Response;
use Psr\Http\Message\ServerRequestInterface;

// Only these packaged assets are public. Never resolve a filesystem path from the request.
foreach ([
    'css/bootstrap.min.css' => 'text/css; charset=utf-8',
    'css/main.css' => 'text/css; charset=utf-8',
    'css/menu.css' => 'text/css; charset=utf-8',
    'css/lists.css' => 'text/css; charset=utf-8',
    'css/inspector.css' => 'text/css; charset=utf-8',
    'icons/content.svg' => 'image/svg+xml',
    'icons/developer.svg' => 'image/svg+xml',
    'icons/logs.svg' => 'image/svg+xml',
    'icons/settings.svg' => 'image/svg+xml',
    'js/jquery.serializeObject.js' => 'text/javascript; charset=utf-8',
    'js/save.js' => 'text/javascript; charset=utf-8',
    'js/uploads.js' => 'text/javascript; charset=utf-8',
    'js/conditions.js' => 'text/javascript; charset=utf-8',
    'js/inspector.js' => 'text/javascript; charset=utf-8',
    'js/lists.js' => 'text/javascript; charset=utf-8',
    'js/menu.js' => 'text/javascript; charset=utf-8',
] as $asset => $type) {
    $app->get('/vendor/elveneek/framework/assets/admin/' . $asset, static function (ServerRequestInterface $request) use ($asset, $type) {
        $body = file_get_contents(ELVENEEKROOT . 'assets/admin/' . $asset);
        $headers = [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-cache',
            'ETag' => 'W/"' . hash('xxh128', $body) . '"',
        ];
        if ($request->getHeaderLine('If-None-Match') === $headers['ETag']) {
            return new Response(304, $headers);
        }
        return new Response(200, $headers, $request->getMethod() === 'HEAD' ? null : $body);
    });
}
unset($asset, $type);
