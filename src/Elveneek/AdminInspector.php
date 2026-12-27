<?php

declare(strict_types=1);

namespace Elveneek;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ServerRequestInterface;
use View;

final class AdminInspector
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'no-referrer',
    ];

    public static function page(ServerRequestInterface $request): Response
    {
        if (!d()->adminAuth?->isDeveloper()) {
            if (d()->adminAuth?->isGuest()) {
                return new Response(303, self::HEADERS + ['Location' => '/admin/login?next=' . rawurlencode($request->getRequestTarget())]);
            }
            return new Response(403, self::HEADERS, 'Доступно только разработчику.');
        }
        $dir = dirname(__DIR__, 2) . '/core/admin/templates/';
        $window = (ListQuery::params($request)['window'] ?? '') === '1';
        $html = View::render($dir . 'inspector.html', compact('window', 'request'),
            defaultLayout: $dir . ($window ? 'inspector-window.html' : 'main.html'));
        return new Response(200, self::HEADERS + ['Content-Type' => 'text/html; charset=utf-8'], $html);
    }

    private static function authorize(ServerRequestInterface $request): ?Response
    {
        $headers = self::HEADERS + ['Content-Type' => 'application/json'];
        if (!d()->adminAuth?->isDeveloper() || $request->getHeaderLine('X-Elveneek-Inspector') !== '1') {
            return new Response(403, $headers, '{}');
        }
        if (!d()->inspector) {
            return new Response(503, $headers, '{}');
        }
        return null;
    }

    public static function token(ServerRequestInterface $request): Response
    {
        if ($error = self::authorize($request)) {
            return $error;
        }
        $connection = d()->inspector->connect(d()->session->id());
        return new Response(200, self::HEADERS + ['Content-Type' => 'application/json'], json_encode($connection, JSON_THROW_ON_ERROR));
    }

    public static function probe(ServerRequestInterface $request): Response
    {
        if ($error = self::authorize($request)) {
            return $error;
        }
        dump(inspector: ['message' => 'Проверка эфира', 'PHP' => PHP_VERSION, 'worker' => getmypid()]);
        return new Response(204, self::HEADERS);
    }
}
