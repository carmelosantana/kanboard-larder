<?php
namespace Kanboard\Plugin\Larder\Test;

require_once __DIR__.'/McpTestCase.php';

use DateTimeImmutable;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Larder\Model\McpTools;

final class McpToolsTest extends McpTestCase
{
    private const TABLES = ['larder_books', 'tasks', 'subtasks'];
    private const WEEK = '2026-12-28';
    private const SOUP = ['title' => 'Soup', 'ingredients' => "2 onion\n\n1.5 kg potato", 'steps' => 'Simmer'];
    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Home']);
        $this->signInAs('member', $this->project, Role::PROJECT_MEMBER);
    }

    private function ask(string $handler, array $args = []): array
    {
        return $this->call($handler, $args + ['project_id' => $this->project]);
    }

    /** A write with the current revision. */
    private function write(string $handler, array $args = []): array
    {
        return $this->ask($handler, $args + ['revision' => $this->week()['revision']]);
    }

    private function week(array $args = []): array
    {
        return $this->ask('readWeek', $args + ['week' => self::WEEK]);
    }

    private function recipe(array $values = []): string
    {
        return $this->write('saveRecipe', $values + self::SOUP)['item']['id'];
    }

    /** Soup for dinner on the Thursday, as a shopping list. */
    private function plan(): string
    {
        $recipe = $this->recipe();
        $this->write('planMeal', ['date' => '2026-12-31', 'meal' => 'dinner', 'recipe' => $recipe]);
        $this->write('buildShoppingList', ['week' => self::WEEK]);
        return $recipe;
    }

    /** Catches: a new recipe that cannot be named, or an edit that drops what was left out. */
    public function testSavedRecipeComesBackAndMerges(): void
    {
        $other = $this->recipe(['title' => 'Salad']);
        $saved = $this->write('saveRecipe', self::SOUP);
        $id = $saved['item']['id'];
        self::assertNotSame($other, $id);
        self::assertSame(['item' => ['id' => $id] + self::SOUP, 'revision' => 2], $saved);

        $changed = $this->write('saveRecipe', ['recipe' => $id, 'title' => 'Stew']);
        self::assertSame(['item' => ['id' => $id, 'title' => 'Stew'] + self::SOUP, 'revision' => 3], $changed);
        self::assertSame($changed, $this->ask('getRecipe', ['recipe' => $id]));

        $list = $this->ask('listRecipes');
        self::assertSame([['id' => $other, 'title' => 'Salad', 'ingredient_lines' => 2], ['id' => $id, 'title' => 'Stew', 'ingredient_lines' => 2]], $list['items']);
        self::assertSame([$id], array_column($this->ask('listRecipes', ['query' => 'sTe'])['items'], 'id'));
    }

    /** Catches: a validation message lost on the way, and a refused write that still spends the revision. */
    public function testBadRecipesAreRefusedWithTheReason(): void
    {
        self::assertInvalid(fn () => $this->write('saveRecipe', ['title' => 'Soup']), 'Enter a title, ingredients and steps');
        self::assertInvalid(fn () => $this->write('saveRecipe', ['ingredients' => 'some salt'] + self::SOUP), 'Ingredient line 1 needs a quantity');
        self::assertInvalid(fn () => $this->write('saveRecipe', ['title' => str_repeat('x', 101)] + self::SOUP), 'size limits');
        self::assertSame(0, $this->week()['revision']);
    }

    /** Catches: a write that ignores the revision. */
    public function testStaleRevisionsAreRefused(): void
    {
        $recipe = $this->recipe();
        $before = $this->rows(...self::TABLES);
        foreach ([0, 2] as $revision) {
            foreach (['saveRecipe' => self::SOUP, 'buildShoppingList' => ['week' => self::WEEK],
                'planMeal' => ['date' => self::WEEK, 'meal' => 'lunch', 'recipe' => $recipe]] as $handler => $args) {
                self::assertInvalid(fn () => $this->ask($handler, $args + ['revision' => $revision]), 'Someone updated Larder');
            }
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a date put in the wrong week or slot, and impossible dates that PHP would roll over. */
    public function testDatesMapToTheirWeekAndMeal(): void
    {
        $recipe = $this->recipe();
        $plan = fn (string $date, string $meal, string $id) => $this->write('planMeal', ['date' => $date, 'meal' => $meal, 'recipe' => $id]);
        $meal = ['date' => '2027-01-03', 'meal' => 'breakfast', 'recipe' => $recipe, 'title' => 'Soup'];
        self::assertSame(['item' => $meal, 'week' => self::WEEK, 'revision' => 2], $plan('2027-01-03', 'breakfast', $recipe));
        $plan('2026-12-28', 'dinner', $recipe);
        $plan('2027-01-04', 'lunch', $recipe);
        self::assertSame([['date' => '2026-12-28', 'meal' => 'dinner', 'recipe' => $recipe, 'title' => 'Soup'], $meal], $this->week()['slots']);
        self::assertSame(['2027-01-04'], array_column($this->week(['week' => '2027-01-04'])['slots'], 'date'));

        self::assertSame(['recipe' => null, 'title' => null], array_slice($plan('2027-01-03', 'breakfast', '')['item'], 2));
        self::assertCount(1, $this->week()['slots']);
        foreach (['2026-02-31', '2026-13-01', '31.12.2026', '', 'tomorrow'] as $bad) {
            self::assertInvalid(fn () => $plan($bad, 'dinner', $recipe), 'date:');
        }
        self::assertInvalid(fn () => $this->week(['week' => '2026-12-29']), 'Choose the Monday');
    }

    /** Catches: the server's week. At 02:30 UTC on a Monday it is still Sunday in New York. */
    public function testDefaultWeekFollowsTheCallersTimezone(): void
    {
        $tools = new McpTools($this->container);
        $now = new DateTimeImmutable('2026-03-09T02:30:00Z');
        self::assertSame('2026-03-09', $tools->monday($now));
        $this->signIn('member', 'America/New_York');
        self::assertSame('2026-03-02', $tools->monday($now));
        self::assertSame($tools->monday(), $this->ask('readWeek')['week']);
        self::assertSame('America/New_York', date_default_timezone_get());
    }

    /** Catches: a rebuild that drops a person's own edits, or hides that a rebuild is due. */
    public function testShoppingListKeepsTouchedLines(): void
    {
        $recipe = $this->plan();
        $week = $this->week();
        self::assertSame([true, false, false], [$week['task_id'] > 0, $week['closed'], $week['needs_rebuild']]);
        self::assertSame(['2 onion', '1.5 kg potato'], array_column($week['items'], 'title'));
        self::assertSame(['todo', 'todo'], array_column($week['items'], 'status'));

        $this->container['subtaskModel']->update(['id' => $week['items'][0]['id'], 'title' => '3 red onion']);
        $done = $this->ask('checkItem', ['week' => self::WEEK, 'item_id' => $week['items'][1]['id'], 'done' => true]);
        self::assertSame(['1.5 kg potato', 'done'], [$done['item']['title'], $done['item']['status']]);

        $this->write('saveRecipe', ['recipe' => $recipe, 'ingredients' => "4 onion\n1 carrot"]);
        self::assertTrue($this->week()['needs_rebuild']);
        $built = $this->write('buildShoppingList', ['week' => self::WEEK]);
        self::assertSame(['week' => self::WEEK, 'task_id' => $week['task_id'], 'closed' => false, 'needs_rebuild' => false, 'lines' => 3], $built['item']);
        self::assertSame($this->week()['revision'], $built['revision']);
        self::assertSame([['3 red onion', 'todo'], ['1.5 kg potato', 'done'], ['1 carrot', 'todo']],
            array_map(fn ($row) => [$row['title'], $row['status']], $this->week()['items']));
        self::assertSame(1, $this->container['db']->table('tasks')->count());
    }

    /** Catches: changes to a closed list, undo that does nothing, and another project's line. */
    public function testCheckItem(): void
    {
        $this->plan();
        $item = $this->week()['items'][0]['id'];
        $check = fn (int $id, bool $done) => $this->ask('checkItem', ['week' => self::WEEK, 'item_id' => $id, 'done' => $done]);
        $check($item, true);
        self::assertSame('todo', $check($item, false)['item']['status']);

        $task = $this->week()['task_id'];
        $home = $this->project;
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Cabin']);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->users['member'], Role::PROJECT_MEMBER);
        $this->container['memoryCache']->flush();
        $this->plan();
        foreach ([$item, 99999] as $id) {
            self::assertInvalid(fn () => $check($id, true), 'Item unavailable');
        }
        $this->project = $home;
        $this->container['taskStatusModel']->close($task);
        self::assertTrue($this->week()['closed']);
        self::assertInvalid(fn () => $check($item, false), 'Reopen the shopping task');
        // Kanboard finishes every subtask of a task that closes.
        self::assertSame('done', $this->week()['items'][0]['status']);
    }

    /** Catches: a dropped or weakened project check on any action, for every role below the required one. */
    public function testRolesOnEveryAction(): void
    {
        $recipe = $this->plan();
        $item = $this->week()['items'][0]['id'];
        $reads = ['readWeek' => [], 'listRecipes' => [], 'getRecipe' => ['recipe' => $recipe]];
        $writes = ['saveRecipe' => self::SOUP, 'planMeal' => ['date' => self::WEEK, 'meal' => 'lunch', 'recipe' => $recipe],
            'buildShoppingList' => [], 'checkItem' => ['item_id' => $item, 'done' => true]];
        $this->container['projectRoleModel']->create($this->project, 'helper');
        $all = ['week' => self::WEEK];

        foreach (['manager' => Role::PROJECT_MANAGER, 'member' => Role::PROJECT_MEMBER] as $name => $role) {
            $this->signInAs($name, $this->project, $role);
            self::assertTrue($this->week()['can_write']);
            foreach ($reads as $handler => $args) {
                self::assertNotEmpty($this->ask($handler, $args + $all), "$name $handler");
            }
            foreach ($writes as $handler => $args) {
                self::assertNotEmpty($this->write($handler, $args + $all)['item'], "$name $handler");
            }
        }
        $before = $this->rows(...self::TABLES);
        foreach (['viewer' => Role::PROJECT_VIEWER, 'helper' => 'helper'] as $name => $role) {
            $this->signInAs($name, $this->project, $role);
            self::assertFalse($this->week()['can_write']);
            foreach ($reads as $handler => $args) {
                self::assertNotEmpty($this->ask($handler, $args + $all), "$name $handler");
            }
            foreach ($writes as $handler => $args) {
                self::assertDenied(fn () => $this->write($handler, $args + $all), "$name $handler");
            }
        }
        $refuseAll = function (string $why) use ($reads, $writes, $all): void {
            foreach ($reads + $writes as $handler => $args) {
                self::assertDenied(fn () => $this->ask($handler, $args + $all + ['revision' => 0]), "$why $handler");
            }
        };
        foreach (['stranger', 'admin'] as $name) {
            $this->signIn($name);
            $refuseAll($name);
        }
        $this->signIn('manager');
        $home = $this->project;
        $this->project = 99999;
        $refuseAll('missing project');
        $this->project = $home;
        $this->container['projectModel']->disable($home);
        $refuseAll('disabled project');
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a recipe id read as a number, and an unknown one that gets a different answer. */
    public function testRecipeIds(): void
    {
        $id = $this->recipe();
        $digits = '1234567890123456';
        $this->container['db']->table('larder_books')->eq('project_id', $this->project)
            ->update(['payload' => json_encode(['recipes' => [$digits => self::SOUP], 'weeks' => []])]);
        self::assertSame($digits, $this->ask('listRecipes')['items'][0]['id']);
        self::assertSame($digits, $this->ask('getRecipe', ['recipe' => $digits])['item']['id']);
        self::assertSame($digits, $this->write('planMeal', ['date' => self::WEEK, 'meal' => 'lunch', 'recipe' => $digits])['item']['recipe']);
        self::assertSame($digits, $this->write('saveRecipe', ['recipe' => $digits, 'steps' => 'Roast'])['item']['id']);
        self::assertDenied(fn () => $this->ask('getRecipe', ['recipe' => $id]));
        self::assertDenied(fn () => $this->write('saveRecipe', ['recipe' => $id] + self::SOUP));
        self::assertDenied(fn () => $this->write('planMeal', ['date' => self::WEEK, 'meal' => 'lunch', 'recipe' => $id]));
    }

    public function testListsArePagedBoundedAndWriteNothing(): void
    {
        $lines = implode("\n", array_map(fn ($n) => "$n item$n", range(1, 51)));
        $this->recipe(['ingredients' => $lines]);
        foreach (range(2, 51) as $n) {
            $this->recipe(['title' => "Soup $n"]);
        }
        $id = $this->ask('listRecipes')['items'][0]['id'];
        $this->write('planMeal', ['date' => self::WEEK, 'meal' => 'dinner', 'recipe' => $id]);
        $this->write('buildShoppingList', ['week' => self::WEEK]);
        $line = $this->week()['items'][0]['id'];
        $this->container['subtaskModel']->update(['id' => $line, 'title' => str_repeat('é', 301)]);

        $before = $this->rows(...self::TABLES);
        self::assertPagesOf51(fn (array $args) => $this->ask('listRecipes', $args));
        self::assertPagesOf51(fn (array $args) => $this->week($args));
        $item = $this->week()['items'][0];
        self::assertSame([300, true], [mb_strlen($item['title']), $item['truncated']]);
        $this->ask('getRecipe', ['recipe' => $id]);
        self::assertSame($before, $this->rows(...self::TABLES));
    }
}
