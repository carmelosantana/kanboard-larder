<?php
namespace Kanboard\Plugin\Larder\Model;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/** The handlers behind mcp-tools.json. Every call checks the caller's role in the project, as the Larder page does. */
final class McpTools extends McpBase
{
    private const STATUS = ['todo', 'started', 'done'];

    public function handlers(): array
    {
        return [
            'readWeek' => $this->readWeek(...),
            'listRecipes' => $this->listRecipes(...),
            'getRecipe' => $this->getRecipe(...),
            'saveRecipe' => $this->saveRecipe(...),
            'planMeal' => $this->planMeal(...),
            'buildShoppingList' => $this->buildShoppingList(...),
            'checkItem' => $this->checkItem(...),
        ];
    }

    /** The Monday of the week that $day falls in for the caller. */
    public function monday(?DateTimeImmutable $day = null): string
    {
        return ($day ?? new DateTimeImmutable())->setTimezone(new DateTimeZone($this->timezoneModel->getCurrentTimezone()))
            ->modify('monday this week')->format('Y-m-d');
    }

    private function readWeek(array $args): array
    {
        $project = $this->project($args);
        $view = $this->view($project, $args['week'] ?? $this->monday());
        $slots = [];
        foreach (array_keys($view['slots']) as $slot) {
            $slots[] = $this->meal($view, $slot);
        }
        return ['week' => $view['week'], 'revision' => $view['revision'], 'can_write' => $this->larder->allowed($project, true),
            'slots' => $slots] + $this->shopping($view) + $this->page($view['items'], $args, self::line(...));
    }

    private function listRecipes(array $args): array
    {
        $view = $this->view($this->project($args), $this->monday());
        $query = trim($args['query'] ?? '');
        $rows = [];
        foreach ($view['recipes'] as $id => $recipe) {
            if ($query === '' || mb_stripos($recipe['title'], $query) !== false) {
                $rows[] = ['id' => (string) $id, 'title' => $recipe['title'],
                    'ingredient_lines' => count(preg_grep('/\S/', explode("\n", $recipe['ingredients'])))];
            }
        }
        return ['revision' => $view['revision']] + $this->page($rows, $args);
    }

    private function getRecipe(array $args): array
    {
        return $this->recipe($this->project($args), $args['recipe']);
    }

    private function saveRecipe(array $args): array
    {
        $project = $this->project($args, true);
        if (($args['recipe'] ?? '') !== '') {
            $args += $this->recipe($project, $args['recipe'])['item'];
        }
        return $this->recipe($project, $this->change($project, $this->monday(), ['op' => 'recipe'] + $args));
    }

    private function planMeal(array $args): array
    {
        $project = $this->project($args, true);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $args['date']);
        if (!$day || $day->format('Y-m-d') !== $args['date']) {
            $this->check(['date' => 'Use a real day as YYYY-MM-DD.']);
        }
        if ($args['recipe'] !== '') {
            $this->recipe($project, $args['recipe']);
        }
        $week = $this->monday($day);
        $slot = ($day->format('N') - 1).'-'.$args['meal'];
        $this->change($project, $week, ['op' => 'plan', 'slot' => $slot] + $args);
        $view = $this->view($project, $week);
        return ['item' => $this->meal($view, $slot), 'week' => $week, 'revision' => $view['revision']];
    }

    private function buildShoppingList(array $args): array
    {
        $project = $this->project($args, true);
        $week = $args['week'] ?? $this->monday();
        $this->change($project, $week, ['op' => 'generate'] + $args);
        $view = $this->view($project, $week);
        return ['item' => ['week' => $week] + $this->shopping($view) + ['lines' => count($view['items'])], 'revision' => $view['revision']];
    }

    private function checkItem(array $args): array
    {
        $project = $this->project($args, true);
        $week = $args['week'] ?? $this->monday();
        $this->change($project, $week, ['op' => 'check', 'item' => $args['item_id'], 'done' => $args['done'] ? '1' : '0']);
        $items = array_column($this->view($project, $week)['items'], null, 'id');
        return ['item' => self::line($items[$args['item_id']] ?? $this->deny())];
    }

    /** The project's id, once the caller may read it, or change it when $write is set. */
    private function project(array $args, bool $write = false): int
    {
        $this->caller();
        return $this->larder->allowed($args['project_id'], $write) ? $args['project_id'] : $this->deny();
    }

    private function view(int $project, string $week): array
    {
        return $this->explained(fn () => $this->larder->view($project, $week));
    }

    private function change(int $project, string $week, array $input): string
    {
        return $this->explained(fn () => $this->larder->change($project, $week, $input['revision'] ?? 0, $input));
    }

    /** Larder's own DomainException messages are written for people, so the caller gets them. */
    private function explained(callable $work): mixed
    {
        try {
            return $work();
        } catch (DomainException $error) {
            $this->refuse($error->getMessage());
        }
    }

    private function recipe(int $project, string $id): array
    {
        $view = $this->view($project, $this->monday());
        return ['item' => ['id' => $id] + ($view['recipes'][$id] ?? $this->deny()), 'revision' => $view['revision']];
    }

    private function meal(array $view, string $slot): array
    {
        [$day, $meal] = explode('-', $slot);
        $recipe = $view['slots'][$slot] ?? null;
        return ['date' => (new DateTimeImmutable($view['week']))->modify("+$day days")->format('Y-m-d'), 'meal' => $meal,
            'recipe' => $recipe === null ? null : (string) $recipe, 'title' => $recipe === null ? null : $view['recipes'][$recipe]['title']];
    }

    private function shopping(array $view): array
    {
        return ['task_id' => $view['task'] ?: null, 'closed' => (bool) $view['closed'], 'needs_rebuild' => $view['refresh']];
    }

    private static function line(array $item): array
    {
        return self::clip(['status' => self::STATUS[$item['status']] ?? 'todo'] + $item);
    }
}
