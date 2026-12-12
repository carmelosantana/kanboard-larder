<?php
namespace Kanboard\Plugin\Larder\Test;

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Larder\Model\Procedure;
use Kanboard\Plugin\Larder\Model\Larder;
use Kanboard\Plugin\Larder\Plugin;
use KanboardTests\units\Base;

class LarderTest extends Base
{
    private int $project;
    private Larder $book;
    private const WEEK = '2026-12-07';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__."/../Schema/".ucfirst(DB_DRIVER).".php";
        \Kanboard\Plugin\Larder\Schema\version_1($this->container['db']->getConnection());
        $this->container['api'] = new class extends Server {
            public bool $global = false;
            public function getUsername(): string { return $this->global ? 'jsonrpc' : 'listener'; }
        };
        (new Plugin($this->container))->initialize();
        $this->book = $this->container['larder'];
        $this->project = $this->container['projectModel']->create(['name' => 'Studio']);
        $this->login('editor', Role::PROJECT_MEMBER);
    }

    private function login(string $name, string $role = ''): void
    {
        $users = $this->container['userModel'];
        $id = $users->create(['username' => $name, 'role' => Role::APP_USER]);
        if ($role !== '') {
            $this->container['projectUserRoleModel']->addUser($this->project, $id, $role);
        }
        $this->container['userSession']->initialize($users->getById($id));
    }

    private function save(string $op, array $values = []): array
    {
        $revision = $this->book->view($this->project, self::WEEK)['revision'];
        $this->book->change($this->project, self::WEEK, $revision, ['op' => $op] + $values);
        return $this->book->view($this->project, self::WEEK);
    }

    private function seed(): array
    {
        $data = $this->save('recipe', ['title' => 'Soup', 'ingredients' => "0.1 kg Onion\n0.2 KG onion\n2 onion\n1 carrot", 'steps' => 'Simmer']);
        $id = array_key_first($data['recipes']);
        foreach (['0-dinner', '1-lunch'] as $slot) {
            $this->save('plan', ['recipe' => $id, 'slot' => $slot]);
        }
        return $this->save('generate');
    }

    public function testRegenerateAndPreserveShoppingWork(): void
    {
        $data = $this->seed();
        self::assertSame(['0.6 kg Onion', '4 onion', '2 carrot'], array_column($data['items'], 'title'));
        self::assertSame($data['items'], $this->save('generate')['items']);
        $items = $data['items'];
        $this->save('check', ['item' => $items[0]['id'], 'done' => '1']);
        $sub = $this->container['subtaskModel'];
        $sub->update(['id' => $items[1]['id'], 'title' => '5 onion']);
        $sub->create(['task_id' => $data['task'], 'title' => 'Bring bags']);
        $this->save('plan', ['slot' => '0-dinner', 'recipe' => '']);
        $new = $this->save('generate');
        self::assertSame($data['task'], $new['task']);
        self::assertSame(['0.6 kg Onion', '5 onion', '1 carrot', 'Bring bags'], array_column($new['items'], 'title'));
        self::assertSame(2, $new['items'][0]['status']);
        self::assertSame('0.3 kg Onion', $new['items'][0]['planned']);
        $this->save('plan', ['slot' => '1-lunch', 'recipe' => '']);
        self::assertSame(['0.6 kg Onion', '5 onion', 'Bring bags'], array_column($this->save('generate')['items'], 'title'));
    }

    public function testRecoveryAfterNativeEditsAndDeletion(): void
    {
        $data = $this->seed();
        $items = $data['items'];
        $subtasks = $this->container['subtaskModel'];
        $subtasks->update(['id' => $items[0]['id'], 'status' => 1]);
        $subtasks->remove($items[1]['id']);
        $this->save('plan', ['recipe' => '', 'slot' => '1-lunch']);
        $new = $this->save('generate');
        self::assertSame($data['task'], $new['task']);
        self::assertSame(['0.6 kg Onion', '1 carrot', '2 onion'], array_column($new['items'], 'title'));
        self::assertSame(1, $new['items'][0]['status']);
        self::assertNotSame($items[1]['id'], $new['items'][2]['id']);
        self::assertFalse($new['refresh']);
    }

    public function testEventsSeeCommittedListAndNativeDeletes(): void
    {
        $seen = [];
        foreach (['task.create','subtask.create','subtask.update','subtask.delete'] as $name) {
            $this->dispatcher->addListener($name, function ($event) use (&$seen, $name) {
                self::assertFalse($this->container['db']->getConnection()->inTransaction());
                $view = $this->book->view($this->project, self::WEEK);
                self::assertSame($view['task'], (int) $event['task']['id']);
                $seen[] = $name;
            });
        }
        $data = $this->seed();
        $this->save('check', ['item' => $data['items'][0]['id'], 'done' => '1']);
        $this->save('plan', ['slot' => '0-dinner']);
        $this->save('generate');
        $this->save('plan', ['slot' => '1-lunch']);
        $this->save('generate');
        self::assertSame(['task.create' => 1, 'subtask.create' => 3, 'subtask.update' => 3, 'subtask.delete' => 2],
            array_count_values($seen));
    }

    public function testConcurrentShoppingIsIdempotentAndDoesNotInvalidatePlan(): void
    {
        $data = $this->seed();
        $tap = function (int $index) use ($data) {
            $this->book->change($this->project, self::WEEK, $data['revision'],
                ['op' => 'check', 'item' => $data['items'][$index]['id'], 'done' => '1']);
        };
        $tap(0);
        $this->login('shopper', Role::PROJECT_MEMBER);
        $tap(1);
        $tap(0);
        $new = $this->book->view($this->project, self::WEEK);
        self::assertSame($data['revision'], $new['revision']);
        self::assertSame([2,2,0], array_column($new['items'], 'status'));
    }

    public function testAssignedRowsRemainForReview(): void
    {
        $data = $this->seed();
        $this->container['subtaskModel']->update(['id' => $data['items'][0]['id'], 'user_id' => $this->container['userSession']->getId()]);
        $this->save('plan', ['slot' => '0-dinner']);
        $this->save('plan', ['slot' => '1-lunch']);
        $view = $this->save('generate');
        self::assertCount(1, $view['items']);
        self::assertSame('review', $view['items'][0]['action']);
        self::assertFalse($view['refresh']);
    }

    public function testViewersCannotWrite(): void
    {
        $this->login('viewer', Role::PROJECT_VIEWER);
        $this->expectException(\DomainException::class);
        $this->save('recipe', ['title' => 'Tea', 'ingredients' => '1 cup water', 'steps' => 'Heat']);
    }

    public function testAppEntryAndVersion(): void
    {
        $apps = $this->container['hook']->getListeners('kit:apps')[0]();
        self::assertSame(['larder.meals'], array_column($apps, 'id'));
        self::assertSame(['LarderController', 'index', 'plugin' => 'Larder'], $apps[0]['route']);
        $manifest = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        self::assertSame($manifest['version'], (new Plugin($this->container))->getPluginVersion());
        self::assertSame([], $manifest['requires']);
    }

    public function testStaleRevisionRejected(): void
    {
        $this->seed();
        $this->expectException(\DomainException::class);
        $this->book->change($this->project, self::WEEK, 0, ['op' => 'generate']);
    }

    public function testInvalidQuantityRejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->save('recipe', ['title' => 'Soup', 'ingredients' => '0 carrots', 'steps' => 'Cook']);
    }

    public function testInvalidWeekRejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->book->view($this->project, '2026-02-30');
    }

    public function testMovedTaskIsDetached(): void
    {
        $data = $this->seed();
        $other = $this->container['projectModel']->create(['name' => 'Other']);
        $this->container['db']->table('tasks')->eq('id', $data['task'])->update(['project_id' => $other]);
        self::assertEmpty($this->book->view($this->project, self::WEEK)['items']);
        self::assertNotSame($data['task'], $this->save('generate')['task']);
    }

    public function testClosedTaskStaysClosed(): void
    {
        $data = $this->seed();
        $this->container['db']->table('tasks')->eq('id', $data['task'])->update(['is_active' => 0]);
        self::assertTrue($this->book->view($this->project, self::WEEK)['closed']);
        $this->expectException(\DomainException::class);
        $this->save('generate');
    }

    public function testScopedApi(): void
    {
        $this->seed();
        $api = new Procedure($this->container);
        $this->login('reader', Role::PROJECT_VIEWER);
        self::assertFalse($this->book->allowed($this->project, true));
        $response = $api->getMealPlan($this->project, self::WEEK);
        self::assertSame(['week','recipes','slots','task','closed','items','refresh'], array_keys($response));
        $this->login('other');
        $this->expectException(AccessDeniedException::class);
        $api->getMealPlan($this->project, self::WEEK);
    }

    public function testNoGlobalApi(): void
    {
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        (new Procedure($this->container))->getMealPlan($this->project, self::WEEK);
    }
}
