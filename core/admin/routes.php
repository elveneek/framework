<?php

use Elveneek\AdminPages;
use Elveneek\AdminInspector;
use Elveneek\AdminSave;
use Elveneek\AdminUpload;
use Elveneek\ListQuery;
use Nyholm\Psr7\Response;

$app->get('/admin', static function ($request) {
    if (d()->adminAuth->isGuest()) {
        return new Response(303, ['Location' => '/admin/login']);
    }
    return View::render(__DIR__ . '/templates/home.html', compact('request'), defaultLayout: __DIR__ . '/templates/main.html');
});

$app->get('/admin/login', static function ($request) {
    $next = ListQuery::params($request)['next'] ?? '';
    return View::partial(__DIR__ . '/login.html', ['next' => is_string($next) ? $next : '']);
});

$app->get('/admin/logout', static function () {
    d()->adminAuth->logout();
    return new Response(303, ['Location' => '/admin/login']);
});

$app->post('/admin/login', static function ($request) {
    $data = $request->getParsedBody();
    $login = $data['login'] ?? '';
    $password = $data['password'] ?? '';
    $next = $data['next'] ?? '';
    if (!is_string($next) || !preg_match('~^/admin/(?:logs/live|\w+/(?:list|edit(?:/\w+)?))(?:\?[^\x00-\x20\\\\]*)?$~D', $next)) {
        $next = '/admin';
    }
    if (!is_string($login) || !is_string($password) || !d()->adminAuth->checkUserPassword($login, $password)) {
        d()->loginNotOk = true;
        d()->loginUsed = is_string($login) ? $login : '';
        return View::partial(__DIR__ . '/login.html', compact('next'));
    }
    d()->adminAuth->login($login, $request);
    return new Response(303, ['Location' => $next]);
});

$app->get('/admin/logs/live', AdminInspector::page(...));
$app->post('/admin/logs/token', AdminInspector::token(...));
$app->post('/admin/logs/probe', AdminInspector::probe(...));
$app->get('/admin/:name/list', AdminPages::index(...));
$app->get('/admin/:tablename/edit/:id', AdminPages::edit(...));
$app->get('/admin/:tablename/edit', static fn ($tablename, $request) => AdminPages::edit($tablename, 'add', $request));
$app->post('/admin/save', AdminSave::handle(...));
$app->post('/admin/upload/image', AdminUpload::image(...));
$app->post('/admin/upload/file', AdminUpload::file(...));
$app->post('/admin/delete', AdminSave::delete(...));

