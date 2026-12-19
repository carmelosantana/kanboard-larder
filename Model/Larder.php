<?php
namespace Kanboard\Plugin\Larder\Model;

use DomainException;
use Kanboard\Model\SubtaskModel;
use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

final class Larder extends Base
{
    public function allowed(int $project, bool $write = false): bool
    {
        $user = (int) $this->userSession->getId();
        if ($user < 1 || !$this->userModel->isActive($user) || empty($this->projectModel->getById($project)['is_active'])) {
            return false;
        }
        $role = $this->projectUserRoleModel->getUserRole($project, $user);
        return $write ? in_array($role, [Role::PROJECT_MANAGER, Role::PROJECT_MEMBER], true) : !empty($role);
    }

    private function read(int $project, string $week): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $week);
        if (!$date || $date->format('Y-m-d-N') !== $week.'-1') {
            throw new DomainException('Choose the Monday of a valid week.');
        }
        $row = $this->db->table('larder_books')->eq('project_id', $project)->findOne();
        $book = $row ? json_decode($row['payload'], true, 64, JSON_THROW_ON_ERROR) : ['recipes' => [], 'weeks' => []];
        $book['weeks'][$week] ??= ['slots' => [], 'task' => 0, 'links' => []];
        return [(int) ($row['revision'] ?? 0), $book];
    }

    private function totals(array $recipes, array $slots): array
    {
        $amounts = $labels = [];
        foreach ($slots as $id) {
            foreach (explode("\n", $recipes[$id]['ingredients']) as $index => $line) {
                $number = $index + 1;
                $line = trim(preg_replace('/\s+/u', ' ', $line));
                if ($line === '') {
                    continue;
                }
                if (!preg_match('/^(\d{1,6})(?:\.(\d{1,3}))? (.+)$/uD', $line, $match) || mb_strlen($line) > 160) {
                    throw new DomainException("Ingredient line $number needs a quantity and ingredient, like 1.5 kg potatoes. Limit each line to 160 characters.");
                }
                $amount = 1000 * (int) $match[1] + (int) str_pad($match[2], 3, '0');
                if (!$amount) {
                    throw new DomainException("Ingredient line $number needs a quantity greater than zero.");
                }
                // Keep the complete unit and ingredient together. No unit conversion or singularization.
                $key = 'food:'.mb_strtolower($match[3]);
                $labels[$key] ??= $match[3];
                $amounts[$key] = ($amounts[$key] ?? 0) + $amount;
            }
        }
        foreach ($amounts as $key => $amount) {
            $labels[$key] = rtrim(rtrim(number_format($amount / 1000, 3, '.', ''), '0'), '.').' '.$labels[$key];
        }
        return $labels;
    }

    private function shopping(int $project, int $task, bool $lock = false): array
    {
        if (!$task) {
            return [null, []];
        }
        $suffix = $lock && DB_DRIVER !== 'sqlite' ? ' FOR UPDATE' : '';
        $parent = $this->db->execute('SELECT id, is_active FROM tasks WHERE id = ? AND project_id = ?'.$suffix,
            [$task, $project])->fetch(\PDO::FETCH_ASSOC);
        if (!$parent) {
            return [null, []];
        }
        $rows = $this->db->execute('SELECT * FROM subtasks WHERE task_id = ? ORDER BY position, id'.$suffix,
            [$task])->fetchAll(\PDO::FETCH_ASSOC);
        return [$parent, array_column($rows, null, 'id')];
    }

    public function view(int $project, string $week): array
    {
        if (!$this->allowed($project)) {
            throw new DomainException('Project unavailable.');
        }
        [$revision, $book] = $this->read($project, $week);
        $recipes = $book['recipes'];
        $plan = $book['weeks'][$week];
        $slots = $plan['slots'];
        $desired = $this->totals($recipes, $slots);
        [$parent, $rows] = $this->shopping($project, $plan['task']);
        $task = (int) ($parent['id'] ?? 0);
        $closed = $task && !$parent['is_active'];
        $items = $targets = $actions = [];
        $refresh = false;
        foreach ($plan['links'] as $key => $link) {
            if (isset($rows[$link['id']])) {
                $targets[$link['id']] = $desired[$key] ?? '';
                $id = $link['id'];
                $actions[$id] = $this->action($rows[$id], $link, $targets[$id]);
                $refresh = $refresh || $actions[$id] === 'refresh';
                unset($desired[$key]);
            }
        }
        $refresh = $refresh || !empty($desired);
        foreach ($rows as $id => $row) {
            $items[] = ['id' => (int) $id, 'title' => $row['title'], 'status' => (int) $row['status'],
                'planned' => $targets[$id] ?? null, 'action' => $actions[$id] ?? null];
        }
        return compact('week','recipes','slots','task','closed','items','refresh','revision');
    }

    /** Returns the id of a saved recipe, and '' for any other change. */
    public function change(int $project, string $week, int $revision, array $input): string
    {
        if (!$this->allowed($project, true)) {
            throw new DomainException('This project is read only.');
        }
        $events = new ShoppingEvents($this->container);
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $check = ($input['op'] ?? '') === 'check';
            if ($check) {
                // Serialize with regeneration without incrementing the book revision.
                if (DB_DRIVER === 'sqlite') {
                    $this->db->execute('UPDATE larder_books SET revision = revision WHERE project_id = ?', [$project]);
                } else {
                    $this->db->execute('SELECT revision FROM larder_books WHERE project_id = ? FOR UPDATE', [$project])->fetch();
                }
            }
            [$current, $book] = $this->read($project, $week);
            if (!$check) {
                if ($revision !== $current) {
                    throw new DomainException('Someone updated Larder. Review the latest version and try again.');
                }
                if ($revision === 0) {
                    $this->db->execute('INSERT INTO larder_books (project_id, revision, payload) VALUES (?, 1, ?)', [$project, '{}']);
                } elseif ($this->db->execute('UPDATE larder_books SET revision = revision + 1 WHERE project_id = ? AND revision = ?',
                    [$project, $revision])->rowCount() !== 1) {
                    throw new DomainException('The plan changed. Reload and try again.');
                }
            }
            $saved = $this->apply($book, $project, $week, $input, $events);
            if (!$check) {
                $this->db->execute('UPDATE larder_books SET payload = ? WHERE project_id = ?', [json_encode($book, JSON_THROW_ON_ERROR), $project]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $events->deliver();
        return $saved;
    }

    private function apply(array &$book, int $project, string $week, array $input, ShoppingEvents $events): string
    {
        $plan = &$book['weeks'][$week];
        $recipes = &$book['recipes'];
        $id = $input['recipe'] ?? '';
        if ($id !== '' && !isset($recipes[$id])) {
            throw new DomainException('Choose a recipe from this project.');
        }
        switch ($input['op'] ?? '') {
            case 'recipe':
                $title = trim($input['title'] ?? '');
                $ingredients = trim(str_replace("\r", '', $input['ingredients'] ?? ''));
                $steps = trim(str_replace("\r", '', $input['steps'] ?? ''));
                if ($title === '' || mb_strlen($title) > 100 || !$ingredients || !$steps
                    || strlen($ingredients) > 4000 || strlen($steps) > 12000) {
                    throw new DomainException('Enter a title, ingredients and steps within the size limits.');
                }
                $id = $id ?: bin2hex(random_bytes(8));
                $recipes[$id] = compact('title','ingredients','steps');
                $this->totals($recipes, [$id]);
                return $id;
            case 'plan':
                $slot = $input['slot'] ?? '';
                if (!preg_match('/^[0-6]-(breakfast|lunch|dinner)$/D', $slot)) {
                    throw new DomainException('Choose a meal in this week.');
                }
                if ($id === '') {
                    unset($plan['slots'][$slot]);
                } else {
                    $plan['slots'][$slot] = $id;
                    ksort($plan['slots']);
                }
                return '';
            case 'generate':
            case 'check':
                [$parent, $rows] = $this->shopping($project, $plan['task'], true);
                if ($parent && !$parent['is_active']) {
                    throw new DomainException('Reopen the shopping task in Kanboard first.');
                }
                if ($input['op'] === 'check') {
                    $item = $rows[$input['item'] ?? 0] ?? null;
                    if (!$item || !in_array($input['done'] ?? '', ['0','1'], true)) {
                        throw new DomainException('Item unavailable. Reload the list.');
                    }
                    $status = $input['done'] === '1' ? 2 : 0;
                    if ((int) $item['status'] === $status) {
                        return '';
                    }
                    if ((int) $item['status'] === 1) {
                        $this->subtaskTimeTrackingModel->toggleTimer($item['id'], $item['user_id'], $status);
                    }
                    $this->must($events->subtasks()->update(['id' => $item['id'], 'status' => $status]));
                    return '';
                }
                $desired = $this->totals($recipes, $plan['slots']);
                if (!$parent) {
                    if (!$desired) {
                        throw new DomainException('Plan a meal before creating a shopping list.');
                    }
                    $plan['links'] = [];
                    $plan['task'] = $events->tasks()->create(['project_id' => $project, 'title' => 'Groceries · '.$week]);
                    $this->must($plan['task']);
                }
                $this->reconcile($plan, $desired, $rows, $events->subtasks());
                return '';
            default:
                throw new DomainException('Unknown change.');
        }
    }

    private function action(array $row, array $link, string $target): ?string
    {
        if ($row['title'] === $target && $target !== '') {
            return null;
        }
        $protected = $row['status'] || $row['title'] !== $link['title']
            || ($target === '' && ($row['user_id'] || $row['time_spent'] || $row['time_estimated']));
        return $protected ? 'review' : 'refresh';
    }

    private function reconcile(array &$plan, array $desired, array $rows, SubtaskModel $subtasks): void
    {
        foreach ($plan['links'] as $key => $link) {
            $id = $link['id'];
            if (!isset($rows[$id])) {
                unset($plan['links'][$key]);
                continue;
            }
            $row = $rows[$id];
            $target = $desired[$key] ?? '';
            unset($desired[$key]);
            if ($this->action($row, $link, $target) !== 'refresh') {
                continue;
            }
            if ($target === '') {
                $this->must($subtasks->remove($id));
                unset($plan['links'][$key]);
            } else {
                $this->must($subtasks->update(['id' => $id, 'title' => $target]));
                $plan['links'][$key]['title'] = $target;
            }
        }
        foreach ($desired as $key => $title) {
            $id = $subtasks->create(['task_id' => $plan['task'], 'title' => $title]);
            $this->must($id);
            $plan['links'][$key] = ['id' => $id, 'title' => $title];
        }
    }

    private function must(mixed $result): void
    {
        if (!$result) {
            throw new DomainException('Could not save this shopping list. Please try again.');
        }
    }
}
