<?php

declare(strict_types=1);

namespace Elveneek;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ServerRequestInterface;
use View;

final class AdminPages
{
    private static function start(ServerRequestInterface $request): ?Response
    {
        if (!d()->adminAuth || d()->adminAuth->isGuest()) {
            return new Response(303, ['Location' => '/admin/login?next=' . rawurlencode($request->getRequestTarget())]);
        }
        d()->adminRequest = $request;
        return null;
    }

    public static function index(string $name, ServerRequestInterface $request): Response|string
    {
        if ($redirect = self::start($request)) {
            return $redirect;
        }
        try {
            $list = AdminLists::build($name, ListQuery::params($request), $request);
            $adminNavigation = AdminNavigation::forRequest($request);
            $title = $list->definition->title ?? $adminNavigation->current['title'] ?? $name;
            $dir = dirname(__DIR__, 2) . '/core/admin/templates/';
            return View::render($dir . 'list.html', compact('list', 'title', 'request', 'adminNavigation'),
                defaultLayout: $dir . 'main.html');
        } catch (ListNotFound) {
            return new Response(404, [], 'Not Found');
        } catch (InvalidListQuery) {
            return new Response(400, [], 'Некорректные параметры списка.');
        }
    }

    public static function edit(string $tablename, string $id, ServerRequestInterface $request): Response|string
    {
        if ($redirect = self::start($request)) {
            return $redirect;
        }
        if (!AdminAccess::allows($tablename) || ($id !== 'add' && !preg_match('/^[1-9]\d*$/D', $id))) {
            return new Response(404, [], 'Not Found');
        }

        $dir = dirname(__DIR__, 2) . '/core/admin/templates/';
        $template = "/fields/$tablename/edit.html";
        $params = ListQuery::params($request);
        $from = $params['fromList'] ?? $tablename;
        unset($params['fromList'], $params['lists']);
        $from = is_string($from) && AdminAccess::validName($from) ? $from : $tablename;
        $schema = [];
        $columns = [];
        $auto = !View::hasTemplate($template);
        if ($auto || $id !== 'add' || $params) {
            $schema = ActiveRecord::schemaColumns($tablename);
            if (!$schema && ($auto || $id !== 'add')) {
                return new Response(404, [], 'Not Found');
            }
        }
        try {
            $filters = (new ListQuery(AdminLists::definition($from), $params, $schema, $request))->filters;
        } catch (InvalidListQuery) {
            return new Response(400, [], 'Некорректные параметры списка.');
        }
        if ($auto) {
            $fields = d()->adminFields[$tablename] ?? true;
            if (!$fields) {
                return new Response(404, [], 'Not Found');
            }
            $columns = $fields === true ? $schema : array_intersect_key($schema, array_flip($fields));
            $writable = AdminAccess::writable($tablename);
            if (is_array($writable)) {
                $columns = array_intersect_key($columns, array_flip($writable));
            }
            $template = $dir . 'auto.html';
        }

        if ($id === 'add') {
            $id = 'new_' . bin2hex(random_bytes(12));
            // Search terms and custom filter values are context, never automatic field values.
            $record = array_filter($filters, static fn ($field) => isset($schema[$field])
                && str_ends_with($field, '_id'), ARRAY_FILTER_USE_KEY);
        } else {
            $record = ActiveRecord::fromTable($tablename)->find($id)->first();
            if (!$record) {
                return new Response(404, [], 'Not Found');
            }
        }
        $backUrl = "/admin/$from/list" . ListQuery::encode($params);
        d()->this = $record;
        $form = Form::record($tablename, $id, $record);
        try {
            return View::render($template, compact('form', 'record', 'request', 'columns', 'tablename', 'id',
                'filters', 'backUrl'), defaultLayout: $dir . 'edit.html');
        } catch (InvalidListQuery) {
            return new Response(400, [], 'Некорректные параметры списка.');
        } catch (ListNotFound) {
            return new Response(404, [], 'Not Found');
        }
    }
}
