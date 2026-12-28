<?php

use Elveneek\ActiveRecord;
use Elveneek\AdminInspector;
use Elveneek\AdminLists;
use Elveneek\AdminMenu;
use Elveneek\AdminPages;
use Elveneek\AdminSave;
use Elveneek\Centrifugo;
use Elveneek\Controls;
use Elveneek\DB;
use Elveneek\Inspector;
use Elveneek\InvalidListQuery;
use Elveneek\ListNotFound;
use Elveneek\ListPage;
use Elveneek\ListQuery;
use Elveneek\SessionsMiddleware;
use Nyholm\Psr7\ServerRequest;
use Symfony\Component\Process\Process;

if (!extension_loaded('pdo_sqlite')) {
    it('runs the list integration tests with the SQLite driver', function () {
        $root = dirname(__DIR__, 2);
        $php = [PHP_BINARY, '-d', 'extension=pdo_sqlite'];
        if ((new Process([...$php, '-r', 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'], $root))->run() !== 0) {
            $this->markTestSkipped('Install pdo_sqlite to run the database suite.');
        }
        $suite = new Process([...$php, 'vendor/bin/pest', __FILE__, '--colors=never'], $root);
        $suite->mustRun();
        expect($suite->getOutput())->toContain('passed');
    });
    return;
}

require_once dirname(__DIR__, 2) . '/core/core.php';
require_once ELVENEEKROOT . 'core/view/View.php';
require_once ELVENEEKROOT . 'core/view/boostrap.php';
require_once ELVENEEKROOT . 'core/admin/AdminAuth.php';
require_once ELVENEEKROOT . 'core/admin/Admin_session.php';
require_once ELVENEEKROOT . 'core/helpers/helpers.php';

beforeEach(function () {
    $this->db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $this->db->exec("
        CREATE TABLE admin_sessions (id INTEGER PRIMARY KEY, sid TEXT, is_active INTEGER, login TEXT);
        INSERT INTO admin_sessions VALUES (1, 'fixture-session', 1, 'editor');
        CREATE TABLE cards (id INTEGER PRIMARY KEY, title TEXT, sort INTEGER, parent_id INTEGER, city_id INTEGER, active INTEGER);
        INSERT INTO cards VALUES
            (1, 'Bee', 80, NULL, 1, 1), (2, '<Ant>', 30, NULL, 2, 1),
            (3, 'Cat', 30, 1, 1, 0), (4, 'Deer', 40, 1, 2, 1),
            (5, 'Bee', 10, 0, 1, 1), (6, 'Bee', 90, 1, 2, 1);
        CREATE TABLE notes (id INTEGER PRIMARY KEY, content TEXT);
        INSERT INTO notes VALUES (5, 'A'), (2, 'B');
    ");
    DB::setConnection($this->db);
    ActiveRecord::flushIdentityCache();
    ActiveRecord::flushSchemaCache();
    AdminLists::clear();
    AdminMenu::clear();
    Controls::clear();
    require ELVENEEKROOT . 'core/admin/controls/register.php';
    View::setTemplateRoot(dirname(__DIR__) . '/fixtures/lists');
    View::addTemplates(glob(ELVENEEKROOT . 'core/admin/templates/*.html'));
    $this->admin = new class extends ElveneekCore {
        public function __construct()
        {
            self::$instance = $this;
            $this->dynamicRoutes = ['GET' => [], 'POST' => []];
            $this->currentIncludedFilename = ELVENEEKROOT . 'core/admin/routes.php';
            // Do not pre-load routes.php before a separate application's require_once at boot.
            $this->get('/admin/:name/list', AdminPages::index(...));
            $this->get('/admin/:tablename/edit/:id', AdminPages::edit(...));
            $this->post('/admin/save', AdminSave::handle(...));
            $this->post('/admin/delete', AdminSave::delete(...));
            $this->get('/admin/logs/live', AdminInspector::page(...));
            $this->post('/admin/logs/token', AdminInspector::token(...));
            $this->post('/admin/logs/probe', AdminInspector::probe(...));
            $this->prepareAndCompileRoutes();
            $this->adminAuth = new AdminAuth();
            $this->middlewaresCollection = [new SessionsMiddleware($this), $this];
        }
    };
    $this->request = function (string $uri, ?array $payload = null, bool $guest = false) {
        $request = new ServerRequest($payload === null ? 'GET' : 'POST', $uri,
            ['Content-Type' => 'application/json'], json_encode($payload));
        return $this->admin->dispachAll($guest ? $request : $request->withCookieParams(['ELVSID' => 'fixture-session']));
    };
});

afterEach(function () {
    AdminLists::clear();
    AdminMenu::clear();
    Controls::clear();
    ElveneekCore::$instance = false;
    View::$compiledTemplatesRegistry = View::$registeredTempates = View::$compileTemplates = View::$routesPaths = [];
    View::setTemplateRoot('');
});

function listRowIds($listing): array
{
    return array_map(static fn ($row) => (int) $row->id, $listing->rows);
}

it('uses title and sort or falls back to id with no declaration and no model', function () {
    $list = AdminLists::build('cards');
    expect(listRowIds($list))->toBe([5, 2, 3, 4, 1, 6])
        ->and(array_column($list->columns, 'field'))->toBe(['title'])
        ->and($list->canReorder)->toBeTrue()
        ->and($list->total)->toBe(6)->and($list->perPage)->toBe(50)
        ->and($list->render())->toContain('&lt;Ant&gt;', '/admin/cards/edit/2', 'Изменить порядок');
    $notes = AdminLists::build('notes');
    expect(listRowIds($notes))->toBe([2, 5])
        ->and($notes->columns[0]['field'])->toBe('id')
        ->and($notes->canReorder)->toBeFalse()
        ->and(fn () => AdminLists::build('missing'))->toThrow(ListNotFound::class);
});

it('applies automatic foreign keys and distinguishes null, zero, a parent and no filter', function () {
    foreach ([
        [['parent_id' => null], [2, 1]],
        [['parent_id' => 'null'], [2, 1]],
        [['parent_id' => '0'], [5]],
        [['parent_id' => 1], [3, 4, 6]],
        [['parent_id' => 1, 'city_id' => 2], [4, 6]],
        [['parent_id' => 99], []],
        [[], [5, 2, 3, 4, 1, 6]],
    ] as [$conditions, $expected]) {
        $list = AdminLists::build('cards', $conditions);
        expect(listRowIds($list))->toBe($expected)->and($list->total)->toBe(count($expected));
    }
    expect(AdminLists::build('cards', ['parent_id' => null])->editUrl('add'))->toBe('/admin/cards/edit/add?parent_id=null');
});

it('combines a fresh lazy source with declared filters without leaking request state or source ordering', function () {
    $calls = 0;
    $base = ActiveRecord::fromTable('cards')->where('active', 1)->orderBy('id', 'desc');
    AdminLists::declare('published')->setTable('cards')->setSource(function (ListQuery $query) use ($base, &$calls) {
        ++$calls;
        return $base;
    })->filter('q', fn ($query, $value) => $query->whereLike('title', "%$value%"));
    AdminLists::declare('published')->column('title', 'Name')->setPerPage(1);
    expect($calls)->toBe(0);
    $one = AdminLists::build('published', ['q' => 'Bee', 'sort' => 'title', 'page' => '2']);
    $two = AdminLists::build('published', ['parent_id' => 1]);
    expect(listRowIds($one))->toBe([5])->and($one->total)->toBe(3)
        ->and(listRowIds($two))->toBe([4])->and($two->total)->toBe(2)
        ->and($two->filters)->toBe(['parent_id' => 1])
        ->and($calls)->toBe(2)->and($base->count())->toBe(5)
        ->and($one->editUrl(5))->toContain('/admin/cards/edit/5?', 'fromList=published');
});

it('sorts the full filtered result before slicing, uses stable ties and maps UI columns to allowed fields', function () {
    AdminLists::declare('cards')->setOrder('title', 'desc')->setPerPage(2)
        ->column('title', 'Name')->column('parent.title', 'Parent', sort: 'parent_id')->column('active', 'Active', sort: false);
    $list = AdminLists::build('cards');
    expect(listRowIds($list))->toBe([4, 3])->and($list->pages)->toBe(3)
        ->and(listRowIds(AdminLists::build('cards', ['page' => 2])))->toBe([1, 5])
        ->and(listRowIds(AdminLists::build('cards', ['page' => 3])))->toBe([6, 2])
        ->and(listRowIds(AdminLists::build('cards', ['page' => 4])))->toBe([])
        ->and(listRowIds(AdminLists::build('cards', ['sort' => 'parent_id', 'direction' => 'DESC'])))->toBe([3, 4])
        ->and($list->canReorder)->toBeFalse();
    $page = AdminLists::build('cards', ['parent_id' => 1, 'sort' => 'title', 'direction' => 'asc', 'page' => 2]);
    expect(listRowIds($page))->toBe([4])->and($page->total)->toBe(3)->and($page->pages)->toBe(2)
        ->and($page->query->url(sort: 'title'))->toBe('?sort=title&direction=desc&parent_id=1')
        ->and($page->query->url(page: 1))->toBe('?sort=title&direction=asc&parent_id=1');
});

it('rejects invalid filters, pages and unauthorized order expressions', function (array $input) {
    AdminLists::declare('cards')->column('active', 'Active', sort: false)->filter('q');
    expect(fn () => AdminLists::build('cards', $input))->toThrow(InvalidListQuery::class);
})->with([
    [['parent_id' => '']], [['parent_id' => 'new_untrusted']], [['parent_id' => ['1']]],
    [['missing_id' => 2]], [['q' => ['bad']]], [['sort' => 'active']], [['sort' => 'title desc']],
    [['sort' => 'secret']], [['sort' => ['1']]], [['direction' => 'sideways']],
    [['page' => '0']], [['page' => -1]], [['page' => '2e3']], [['page' => [1]]],
]);

it('keeps embedded navigation separate and binds the parent even when the url requests another ID', function () {
    AdminLists::declare('cards')->setPerPage(1)->column('title', 'Name', editor: 'cell_small');
    $uri = '/admin/notes/edit/1?page=8&parent_id=0&lists[left][page]=2&lists[left][parent_id]=0&lists[right][page]=1';
    $request = new ServerRequest('GET', $uri);
    $left = AdminLists::build('cards', ['parent_id' => 1], $request, 'left', true);
    $right = AdminLists::build('cards', ['parent_id' => null], $request, 'right');
    expect(listRowIds($left))->toBe([4])->and(listRowIds($right))->toBe([2])
        ->and($left->render())->toContain('name="data[cards][4][title]"')->not->toContain('<form')
        ->and(urldecode($left->query->url(page: 3)))->toContain('lists[left][page]=3', 'lists[right][page]=1', 'parent_id=0')
        ->and(AdminLists::render('cards', ['parent_id' => 'new_parent']))->toContain('Нет записей');
});

it('supports reusable templates, hooks and multiple renderers without changing a previous build', function () {
    $def = AdminLists::declare('cards')->setTemplate('../fixtures/lists/cards.html')
        ->before(fn () => 'start:')->before(fn () => 'next:')->after(fn () => ':end')
        ->column('title', 'Title')->action('Related', '/admin/notes/list?card_id={id}');
    $list = AdminLists::build('cards', ['parent_id' => null]);
    $def->setTemplate(fn ($list) => '<main>' . $list->table() . '</main>')->hideDelete();
    $other = AdminLists::build('cards', ['parent_id' => null]);
    expect($list->render())->toContain('start:next:<section', '<article>&lt;Ant&gt;', ':end')
        ->and($other->render())->toContain('<main>', '<table>', '/admin/notes/list?card_id=2')
        ->not->toContain('data-delete=', '<article>');
});

it('renders a prepared external page once without reapplying sorting or pagination', function () {
    $request = new ServerRequest('GET', '/admin/search/list');
    AdminLists::declare('search')->column('title', 'Match')->filter('q')->setPerPage(2)
        ->setSource(function (ListQuery $q) use ($request) {
            expect($q->filters)->toBe(['q' => 'test'])->and($q->request)->toBe($request)
                ->and($q->sort)->toBe('title')->and($q->page)->toBe(3)->and($q->perPage)->toBe(2);
            return new ListPage((static function () { yield ['title' => 'Z']; yield ['title' => 'A']; })(), 52);
        });
    $list = AdminLists::build('search', ['q' => 'test', 'sort' => 'title', 'page' => 3], $request);
    expect(array_column($list->rows, 'title'))->toBe(['Z', 'A'])
        ->and($list->pages)->toBe(26)->and($list->render())->not->toContain('data-delete=', '/edit/');
});

it('validates sort names before invoking a custom source and checks the actual table of a query', function () {
    AdminLists::declare('search')->column('title', 'Name')->column('hidden', 'Hidden', sort: false)
        ->setSource(fn () => throw new LogicException('Untrusted sort reached the external source'));
    foreach (['secret', 'hidden'] as $sort) {
        expect(fn () => AdminLists::build('search', ['sort' => $sort]))->toThrow(InvalidListQuery::class);
    }
    AdminLists::declare('published')->setSource(fn () => ActiveRecord::fromTable('cards')->where('active', 1));
    expect(AdminLists::build('published')->editUrl(2))->toBe('/admin/cards/edit/2?fromList=published');
    $this->admin->adminTables = ['cards' => false];
    expect(fn () => AdminLists::build('published'))->toThrow(ListNotFound::class);
});

it('exchanges the original sort values only within the selected parent and rejects stale order', function () {
    $send = $this->request;
    $order = ['name' => 'cards', 'params' => ['parent_id' => 1], 'before' => [3, 4, 6], 'after' => ['6', '4', '3']];
    expect($send('/admin/save', compact('order'), true)->getStatusCode())->toBe(403);
    $response = $send('/admin/save', compact('order'));
    expect($response->getStatusCode())->toBe(200)
        ->and(json_decode((string) $response->getBody(), true)['ranks'])->toBe([6 => 30, 4 => 40, 3 => 90])
        ->and($send('/admin/save', compact('order'))->getStatusCode())->toBe(409)
        ->and(listRowIds(AdminLists::build('cards', ['parent_id' => 1])))->toBe([6, 4, 3])
        ->and($this->db->query('SELECT sort FROM cards ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe([80, 30, 90, 40, 10, 30]);
});

it('does not renumber tied rows when submitting the unchanged order', function () {
    $ids = [5, 2, 3, 4, 1, 6];
    $order = ['name' => 'cards', 'params' => [], 'before' => $ids, 'after' => $ids];
    expect(($this->request)('/admin/save', compact('order'))->getStatusCode())->toBe(200)
        ->and($this->db->query('SELECT sort FROM cards ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe([80, 30, 30, 40, 10, 90]);
});

it('round trips the filter, order and page from a named list through edit and add', function () {
    AdminLists::declare('published')->setTable('cards')->setPerPage(1)
        ->filter('title', fn ($query, $title) => $query->whereLike('title', "%$title%"));
    $params = 'title=e&city_id=2&sort=title&direction=desc&page=2';
    $url = '/admin/published/list?' . $params;
    $send = $this->request;
    $html = (string) $send($url)->getBody();
    $context = '?' . $params . '&fromList=published';
    expect($html)->toContain('Bee', h('/admin/cards/edit/6' . $context), h('/admin/cards/edit/add' . $context))
        ->not->toContain('Deer')
        ->and((string) $send('/admin/cards/edit/6' . $context)->getBody())->toContain(h($url), '[title]" value="Bee"')
        ->and((string) $send('/admin/cards/edit/add' . $context)->getBody())->toContain(h($url), '[city_id]" value="2"', '[title]" value=""')
        ->and((string) $send('/admin/cards/edit/add?parent_id=null')->getBody())->toContain('[parent_id]" value=""')
        ->and($send('/admin/cards/edit/add?parent_id[]=3')->getStatusCode())->toBe(400);
});

it('keeps pages stable across duplicate ranks and null ranks on either side of a page', function (string $direction) {
    $this->db->exec('UPDATE cards SET sort = NULL WHERE id = 5');
    AdminLists::declare('cards')->setOrder('sort', $direction)->setPerPage(2);
    $pages = static fn () => array_merge(...array_map(
        static fn ($page) => listRowIds(AdminLists::build('cards', compact('page'))), [1, 2, 3]
    ));
    $expected = $pages();
    $before = array_slice($expected, 2, 2);
    $after = array_reverse($before);
    array_splice($expected, 2, 2, $after);
    $order = ['name' => 'cards', 'params' => ['page' => 2], 'before' => $before, 'after' => $after];
    expect(($this->request)('/admin/save', compact('order'))->getStatusCode())->toBe(200)
        ->and($pages())->toBe($expected);
})->with(['asc', 'desc']);

it('rejects duplicate, substituted and off-page rows, other sorts and disabled ordering', function () {
    AdminLists::declare('cards')->setPerPage(2);
    $order = ['name' => 'cards', 'params' => [], 'before' => [5, 2], 'after' => [2, 5]];
    foreach ([
        ['after' => [5, 5]], ['after' => [3, 2]], ['after' => [5]], ['params' => ['page' => 2]],
        ['params' => ['sort' => 'title'], 'before' => [2, 1], 'after' => [1, 2]],
    ] as $override) {
        expect(($this->request)('/admin/save', ['order' => $override + $order])->getStatusCode())->toBe(409);
    }
    AdminLists::declare('cards')->reorderBy(null);
    expect(($this->request)('/admin/save', compact('order'))->getStatusCode())->toBe(409)
        ->and(listRowIds(AdminLists::build('cards')))->toBe([5, 2]);
});

it('rolls back both sides if a database trigger rejects the second write', function () {
    $this->db->exec("CREATE TRIGGER stop_order AFTER UPDATE OF sort ON cards WHEN NEW.id = 3
        BEGIN SELECT RAISE(ABORT, 'failing second change'); END");
    $order = ['name' => 'cards', 'params' => ['parent_id' => 1], 'before' => [3, 4, 6], 'after' => [6, 4, 3]];
    $request = new ServerRequest('POST', '/admin/save');
    expect(fn () => \Elveneek\ListOrder::save($order, $request))->toThrow(\Elveneek\Exception\QueryException::class)
        ->and($this->db->inTransaction())->toBeFalse()
        ->and($this->db->query('SELECT sort FROM cards ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe([80, 30, 30, 40, 10, 90]);
});

it('protects guest routes, lists and edits unregistered tables, filters add defaults and checks table restrictions', function () {
    $send = $this->request;
    expect($send('/admin/cards/list', guest: true)->getStatusCode())->toBe(303)
        ->and($send('/admin/cards/edit/1', guest: true)->getStatusCode())->toBe(303)
        ->and($send('/admin/missing/list')->getStatusCode())->toBe(404)
        ->and($send('/admin/cards/list?sort=bad')->getStatusCode())->toBe(400);
    $list = $send('/admin/cards/list?parent_id=1&city_id=2');
    expect($list->getStatusCode())->toBe(200)
        ->and((string) $list->getBody())->toContain('Deer', 'Bee', '/admin/cards/edit/add?parent_id=1&amp;city_id=2')->not->toContain('Cat');
    expect((string) $send('/admin/cards/edit/add?parent_id=1')->getBody())->toContain('[parent_id]" value="1"', '/admin/cards/list?parent_id=1')
        ->and((string) $send('/admin/cards/edit/5?parent_id=1')->getBody())->toContain('[parent_id]" value="0"');
    $this->admin->adminTables = ['*' => false, 'notes' => true];
    expect($send('/admin/cards/list')->getStatusCode())->toBe(404)
        ->and($send('/admin/cards/edit/1')->getStatusCode())->toBe(404)
        ->and($send('/admin/notes/list')->getStatusCode())->toBe(200)
        ->and($send('/admin/save', ['data' => ['cards' => [1 => ['title' => 'New']]]])->getStatusCode())->toBe(422)
        ->and($send('/admin/delete', ['table' => 'cards', 'id' => 1])->getStatusCode())->toBe(403);
});

it('deletes only the requested row and never follows parent IDs or registered save relations', function () {
    $this->db->exec("CREATE TABLE photos (id INTEGER PRIMARY KEY, product_id INTEGER, image TEXT);
        INSERT INTO photos VALUES (1, 1, '/storage/a.jpg'), (2, 1, '/storage/b.jpg'), (3, 5, '/storage/c.jpg');");
    $this->admin->adminRelations['photos.product_id'] = 'cards';
    $photos = fn () => $this->db->query('SELECT * FROM photos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $children = fn () => $this->db->query('SELECT * FROM cards WHERE parent_id = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $before = [$photos(), $children()];
    $send = $this->request;
    $delete = ['table' => 'cards', 'id' => 1, 'cascade' => true];

    expect($send('/admin/delete', $delete)->getStatusCode())->toBe(200)
        ->and($send('/admin/delete', $delete)->getStatusCode())->toBe(404)
        ->and($this->db->query('SELECT id FROM cards ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))->toBe([2, 3, 4, 5, 6])
        ->and([$photos(), $children()])->toBe($before)
        ->and(AdminLists::build('photos', ['product_id' => 1])->total)->toBe(2);
});

it('respects explicit database restrictions without deleting dependent rows to force a delete', function () {
    $this->db->exec('PRAGMA foreign_keys = ON;
        CREATE TABLE references_to_cards (id INTEGER PRIMARY KEY, card_id INTEGER REFERENCES cards(id) ON DELETE RESTRICT);
        INSERT INTO references_to_cards VALUES (1, 2);');
    $response = ($this->request)('/admin/delete', ['table' => 'cards', 'id' => 2]);
    expect($response->getStatusCode())->toBe(409)
        ->and($this->db->query('SELECT id FROM cards WHERE id = 2')->fetchColumn())->toBe(2)
        ->and($this->db->query('SELECT card_id FROM references_to_cards')->fetchColumn())->toBe(2)
        ->and($this->db->query('PRAGMA foreign_keys')->fetchColumn())->toBe(1);
});

it('allows authenticated CRUD without field lists while preserving explicit restrictions and schema checks', function () {
    $send = $this->request;
    $payload = ['data' => ['notes' => ['new_note' => ['content' => 'OK']]]];
    expect($send('/admin/save', $payload, true)->getStatusCode())->toBe(403);
    $saved = $send('/admin/save', $payload);
    expect($saved->getStatusCode())->toBe(200);
    $id = json_decode((string) $saved->getBody(), true)['ids']['new_note'];
    $delete = ['table' => 'notes', 'id' => $id];
    expect($send('/admin/save', ['data' => ['notes' => [$id => ['content' => 'Update']]]])->getStatusCode())->toBe(200)
        ->and($send('/admin/save', ['data' => ['notes' => [$id => ['missing' => 1]]]])->getStatusCode())->toBe(422)
        ->and($send('/admin/delete', $delete, true)->getStatusCode())->toBe(403);
    $this->admin->adminWriteFields = ['notes' => ['content']];
    expect($send('/admin/delete', $delete)->getStatusCode())->toBe(403);
    $this->admin->adminWriteFields = [];
    expect($send('/admin/delete', $delete)->getStatusCode())->toBe(200)
        ->and($send('/admin/notes/edit/' . $id)->getStatusCode())->toBe(404);
});

it('normalizes empty numbers, links and dates before validation without converting text or zero', function () {
    $this->db->exec('CREATE TABLE offers (id INTEGER PRIMARY KEY, title TEXT, price DECIMAL(12,2), sale_date DATE, category_id INTEGER, required INT NOT NULL)');
    $this->db->exec("INSERT INTO offers VALUES (1, 'Name', 12, '2026-01-02', 3, 10)");
    $seen = [];
    $this->admin->validateAdminRecord = static function ($table, $key, $fields) use (&$seen) {
        $seen = $fields;
        return [];
    };
    $send = $this->request;
    $record = ['title' => '', 'price' => '', 'sale_date' => '', 'category_id' => '', 'required' => '0'];
    $saved = $send('/admin/save', ['data' => ['offers' => [1 => $record]]]);
    expect($saved->getStatusCode())->toBe(200)
        ->and($seen)->toBe(['title' => '', 'price' => null, 'sale_date' => null, 'category_id' => null, 'required' => '0'])
        ->and($this->db->query('SELECT * FROM offers')->fetch(PDO::FETCH_ASSOC))
        ->toBe(['id' => 1, 'title' => '', 'price' => null, 'sale_date' => null, 'category_id' => null, 'required' => 0]);
    $bad = $send('/admin/save', ['data' => ['offers' => [1 => ['required' => '', 'title' => 'not saved']]]]);
    expect($bad->getStatusCode())->toBe(422)
        ->and(json_decode((string) $bad->getBody(), true)['errors']['offers'][1])->toHaveKey('required')
        ->and($this->db->query('SELECT title FROM offers')->fetchColumn())->toBe('');
});

it('releases the session cursor so another worker can revoke access between token requests', function () {
    $file = tempnam(sys_get_temp_dir(), 'sessions');
    try {
        DB::setConnection(new PDO('sqlite:' . $file));
        $other = new PDO('sqlite:' . $file, options: [PDO::ATTR_TIMEOUT => 0]);
        $other->exec('CREATE TABLE admin_sessions (id INTEGER PRIMARY KEY, sid TEXT, is_active INTEGER, login TEXT)');
        $other->prepare("INSERT INTO admin_sessions VALUES (1, 'active', 1, ?)")
            ->execute([($_ENV['DEVELOPER_LOGIN'] ?? '') ?: 'developer']);
        $request = (new ServerRequest('GET', '/admin/logs/live?window=1'))->withCookieParams(['ELVSID' => 'active']);
        expect($this->admin->dispachAll($request)->getStatusCode())->toBe(200);
        $other->exec('UPDATE admin_sessions SET is_active = 0');
        expect($this->admin->dispachAll($request)->getStatusCode())->toBe(303);
    } finally {
        DB::setConnection($this->db);
        unset($other);
        gc_collect_cycles();
        unlink($file);
    }
});

it('keeps session IDs and developer privileges out of regular admin CRUD', function () {
    $send = $this->request;
    expect((string) $send('/admin/cards/list')->getBody())->not->toContain('panel-logs', '/admin/logs/')
        ->and($send('/admin/admin_sessions/list')->getStatusCode())->toBe(404)
        ->and($send('/admin/ADMIN_SESSIONS/edit/1')->getStatusCode())->toBe(404)
        ->and($send('/admin/save', ['data' => ['admin_sessions' => [1 => ['login' => 'developer']]]])->getStatusCode())->toBe(422)
        ->and($send('/admin/delete', ['table' => 'admin_sessions', 'id' => 1])->getStatusCode())->toBe(403)
        ->and($this->db->query('SELECT login FROM admin_sessions')->fetchColumn())->toBe('editor');
});

it('checks the configured developer session on the page, popup, token renewal and test dump', function () {
    $login = $_ENV['DEVELOPER_LOGIN'] ?? null;
    $file = tempnam(sys_get_temp_dir(), 'inspector');
    $events = [];
    try {
        $_ENV['DEVELOPER_LOGIN'] = 'fixture-dev';
        $this->db->exec("INSERT INTO admin_sessions VALUES
            (2, 'active-dev', 1, 'fixture-dev'), (3, 'inactive', 0, 'fixture-dev'), (4, 'default-name', 1, 'developer')");
        $send = function (string $sid, string $endpoint, bool $header = true) {
            $request = new ServerRequest(str_starts_with($endpoint, 'live') ? 'GET' : 'POST',
                '/admin/logs/' . $endpoint, $header ? ['X-Elveneek-Inspector' => '1'] : []);
            return $this->admin->dispachAll($request->withCookieParams($sid ? ['ELVSID' => $sid] : []));
        };
        expect($send('active-dev', 'token')->getStatusCode())->toBe(503);
        $secret = bin2hex(random_bytes(32));
        $key = bin2hex(random_bytes(32));
        file_put_contents($file, json_encode([
            'client' => ['token' => ['hmac_secret_key' => $secret]], 'http_api' => ['key' => $key],
            'http_server' => ['port' => '8181', 'internal_port' => '8182'],
        ]));
        $this->admin->inspector = Centrifugo::fromFile($file);
        Inspector::install(static function ($event) use (&$events) { $events[] = $event; });

        $page = $send('active-dev', 'live');
        $popup = $send('active-dev', 'live?window=1');
        expect($page->getStatusCode())->toBe(200)
            ->and((string) $page->getBody())->toContain('data-inspector', 'panel-logs', 'data-popout')
            ->and($page->getHeaderLine('Cache-Control'))->toContain('no-store')
            ->and((string) $popup->getBody())->toContain('data-inspector')->not->toContain('panel-logs', 'data-popout');
        foreach (['' => 303, 'inactive' => 303, 'fixture-session' => 403, 'default-name' => 403] as $sid => $status) {
            foreach (['live', 'live?window=1'] as $path) {
                $response = $send($sid, $path);
                expect($response->getStatusCode())->toBe($status)
                    ->and((string) $response->getBody())->not->toContain('data-inspector');
            }
            foreach (['token', 'probe'] as $path) {
                expect($send($sid, $path)->getStatusCode())->toBe(403);
            }
        }
        expect($send('active-dev', 'token', false)->getStatusCode())->toBe(403)
            ->and($send('active-dev', 'probe', false)->getStatusCode())->toBe(403)
            ->and($events)->toBe([]);
        $token = $send('active-dev', 'token');
        $json = (string) $token->getBody();
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        [$header, $payload, $signature] = explode('.', $data['token']);
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
        expect($token->getHeaderLine('Cache-Control'))->toContain('no-store')
            ->and($json . json_encode($claims))->not->toContain('active-dev', $key, $secret)
            ->and($data['port'])->toBe(8181)
            ->and($claims['channels'])->toBe(['elveneek-inspector'])
            ->and($claims['exp'])->toBeGreaterThan(time())->toBeLessThanOrEqual(time() + 60)
            ->and(base64_decode(strtr($signature, '-_', '+/')))->toBe(hash_hmac('sha256', "$header.$payload", $secret, true));

        $probe = $send('active-dev', 'probe');
        expect($probe->getStatusCode())->toBe(204)->and((string) $probe->getBody())->toBe('')
            ->and(array_column($events, 'type'))->toBe(['dump']);
        $this->db->exec("UPDATE admin_sessions SET is_active = 0 WHERE sid = 'active-dev'");
        expect($send('active-dev', 'token')->getStatusCode())->toBe(403)
            ->and($send('active-dev', 'probe')->getStatusCode())->toBe(403)
            ->and($events)->toHaveCount(1);
    } finally {
        Inspector::uninstall();
        if ($login === null) unset($_ENV['DEVELOPER_LOGIN']);
        else $_ENV['DEVELOPER_LOGIN'] = $login;
        unlink($file);
    }
});
