<?php
$e = fn ($text) => $this->text->e((string) $text);
$link = fn ($page, $extra = []) => $this->url->href('LarderController', 'index', $extra + ['panel' => $page] + $params);
?>
<main class="larder">
    <div class="lr-line lr-between">
        <h1><i class="fa fa-cutlery" aria-hidden="true"></i> Larder</h1>
        <?php if (count($projects) > 1): ?>
            <details class="lr-project">
                <summary><?= $e($projects[$current]) ?> ▾</summary>
                <div><?php foreach ($projects as $id => $name): ?>
                    <a href="<?= $link('plan', ['project_id' => $id]) ?>"><?= $e($name) ?></a>
                <?php endforeach ?></div>
            </details>
        <?php elseif ($current): ?><strong><?= $e($projects[$current]) ?></strong><?php endif ?>
    </div>
    <?php if (!$current): ?><p><?= t('Join a project to plan meals together.') ?></p>
    <?php else:
        $day = new DateTimeImmutable($week);
        $edit = $recipes[$recipe] ?? [];
        $active = in_array($panel, ['edit','cook']) ? 'recipes' : $panel;
        $fields = fn ($op) => $this->form->csrf().'<input type="hidden" name="revision" value="'.$revision.'"><input type="hidden" name="op" value="'.$op.'">';
        $done = count(array_filter($items, fn ($item) => $item['status'] === 2));
    ?>
    <nav aria-label="<?= t('Larder') ?>">
        <?php foreach (['plan' => t('Week'), 'recipes' => t('Recipes'), 'shop' => t('Shop')] as $key => $label): ?>
        <a data-panel="<?= $key ?>" href="<?= $link($key) ?>" <?= $active === $key ? 'aria-current="page"' : '' ?>><?= $label ?><?= $key === 'shop' && $items ? ' · '.$done.'/'.count($items) : '' ?></a>
        <?php endforeach ?>
    </nav>
    <?php if ($error): ?><p role="alert"><?= $e($error) ?></p><?php endif ?>
    <?php if (!$write): ?><p><?= t('Read only') ?></p><?php endif ?>
    <?php if ($panel === 'plan' || $panel === 'shop'): ?>
        <div class="lr-week">
            <a aria-label="<?= t('Previous week') ?>" href="<?= $link($panel, ['week' => $day->modify('-7 days')->format('Y-m-d')]) ?>">‹</a>
            <strong><?= $day->format('M j').' – '.$day->modify('+6 days')->format('M j, Y') ?></strong>
            <a aria-label="<?= t('Next week') ?>" href="<?= $link($panel, ['week' => $day->modify('+7 days')->format('Y-m-d')]) ?>">›</a>
            <?php if ($today !== $week): ?><a href="<?= $link($panel, ['week' => $today]) ?>"><?= t('This week') ?></a><?php endif ?>
        </div>
    <?php endif ?>
    <?php if ($panel === 'plan'): ?>
        <?php if (!$recipes): ?>
            <section class="lr-card">
                <h2><?= t('What are we cooking?') ?></h2>
                <p><?= t('Save a recipe, add it to the week and turn its ingredients into a shopping list.') ?></p>
                <?php if ($write): ?><a class="lr-primary" data-new href="<?= $link('edit', ['from' => $panel]) ?>"><?= t('Add first recipe') ?></a><?php endif ?>
            </section>
        <?php else: ?>
            <div class="lr-line lr-between">
                <h2><?= t('%d meals planned', count($slots)) ?></h2>
                <?php if ($write): ?><a data-new href="<?= $link('edit', ['from' => $panel]) ?>">+ <?= t('New recipe') ?></a><?php endif ?>
            </div>
            <div class="lr-card lr-days">
            <?php for ($i = 0; $i < 7; $i++):
                $date = $day->modify("+$i days");
                $meals = ['breakfast' => t('Breakfast'), 'lunch' => t('Lunch'), 'dinner' => t('Dinner')];
                $empty = array_filter(['dinner', 'breakfast', 'lunch'], fn ($meal) => !isset($slots["$i-$meal"]));
                $selected = reset($empty) ?: 'dinner';
            ?>
                <div data-day="<?= $i ?>" <?= $date->format('Y-m-d') === date('Y-m-d') ? 'aria-current="date"' : '' ?>>
                    <time datetime="<?= $date->format('Y-m-d') ?>"><?= $date->format('D j') ?></time>
                    <div>
                    <?php foreach ($meals as $meal => $label):
                        $slot = "$i-$meal";
                        if (!isset($slots[$slot])) continue;
                        $rid = $slots[$slot]; ?>
                        <a data-cook href="<?= $link('cook', ['recipe' => $rid]) ?>"><small><?= $label ?></small><?= $e($recipes[$rid]['title']) ?></a>
                    <?php endforeach ?>
                    <?php if ($write): ?>
                        <details name="lr-picker">
                            <summary><?= $empty ? t('Choose meal') . ' +' : t('Change meal') ?></summary>
                            <form method="post" action="<?= $link('plan') ?>">
                                <?= $fields('plan') ?>
                                <select name="slot" aria-label="<?= t('Meal') ?>">
                                <?php foreach ($meals as $meal => $label):
                                    $existing = $slots["$i-$meal"] ?? null; ?>
                                    <option value="<?= "$i-$meal" ?>" <?= $meal === $selected ? 'selected' : '' ?>><?= $label ?><?= $existing ? ' · '.t('Replace %s', $e($recipes[$existing]['title'])) : '' ?></option>
                                <?php endforeach ?>
                                </select>
                                <?php foreach ($recipes as $rid => $dish): ?>
                                    <button name="recipe" value="<?= $e($rid) ?>"><?= $e($dish['title']) ?></button>
                                <?php endforeach ?>
                                <button name="recipe" value=""><?= t('Clear selected meal') ?></button>
                            </form>
                        </details>
                    <?php endif ?>
                    </div>
                </div>
            <?php endfor ?>
            </div>
        <?php endif ?>
    <?php elseif ($panel === 'recipes'): ?>
        <div class="lr-line lr-between"><h2><?= t('Recipe book') ?></h2>
            <?php if ($write): ?><a data-new class="lr-primary" href="<?= $link('edit', ['from' => $panel]) ?>">+ <?= t('New recipe') ?></a><?php endif ?>
        </div>
        <?php if (!$recipes): ?><p><?= t('No recipes yet.') ?></p><?php endif ?>
        <div class="lr-book">
        <?php foreach ($recipes as $rid => $dish): ?>
            <section class="lr-card">
                <a data-cook href="<?= $link('cook', ['recipe' => $rid]) ?>"><?= $e($dish['title']) ?></a>
                <p><?= $e(implode(' · ', array_slice(explode("\n", $dish['ingredients']), 0, 3))) ?></p>
                <?php if ($write): ?><a href="<?= $link('edit', ['recipe' => $rid]) ?>"><?= t('Edit') ?></a><?php endif ?>
            </section>
        <?php endforeach ?>
        </div>
    <?php elseif ($panel === 'edit' && $write):
        $draft = $input + $edit + ['title' => '', 'ingredients' => '', 'steps' => ''];
    ?>
        <h2><?= $recipe ? t('Edit recipe') : t('New recipe') ?></h2>
        <form class="lr-card lr-edit" method="post" action="<?= $link('edit', ['recipe' => $recipe, 'from' => $origin]) ?>">
            <?= $fields('recipe') ?>
            <input type="hidden" name="recipe" value="<?= $e($recipe) ?>">
            <label><?= t('Recipe name') ?><input name="title" maxlength="100" value="<?= $e($draft['title']) ?>" required></label>
            <label><?= t('Ingredients') ?><small><?= t('One per line. Start with a number, then an optional unit and the ingredient.') ?></small>
                <textarea name="ingredients" rows="5" maxlength="4000" placeholder="2 onions&#10;1.5 kg potatoes" required><?= $e($draft['ingredients']) ?></textarea>
            </label>
            <label><?= t('Cooking steps') ?><small><?= t('Start each step on a new line.') ?></small>
                <textarea name="steps" rows="5" maxlength="12000" required><?= $e($draft['steps']) ?></textarea>
            </label>
            <div class="lr-line"><button class="lr-primary" data-save><?= t('Save recipe') ?></button><a href="<?= $link($origin, $back) ?>"><?= t('Cancel') ?></a></div>
        </form>
    <?php elseif ($panel === 'cook' && $edit): ?>
        <div class="lr-line lr-between">
            <h2><?= $e($edit['title']) ?></h2>
            <?php if ($write): ?><a href="<?= $link('edit', ['recipe' => $recipe, 'from' => 'cook']) ?>"><?= t('Edit') ?></a><?php endif ?>
        </div>
        <div class="lr-cook">
        <?php foreach (['ingredients' => t('Ingredients'), 'steps' => t('Method')] as $key => $label): ?>
            <section class="lr-card">
                <h3><?= $label ?></h3>
                <?php $n = 0; foreach (explode("\n", $edit[$key]) as $line):
                    if (trim($line) === '') continue; ?>
                    <label><input type="checkbox" data-step><span><?= $key === 'steps' ? ++$n.'. ' : '' ?><?= $e($line) ?></span></label>
                <?php endforeach ?>
            </section>
        <?php endforeach ?>
        </div>
    <?php elseif ($panel === 'shop'): ?>
        <div class="lr-line lr-between">
            <h2><?= t('Shopping list') ?></h2>
            <?php if ($write && !$closed && ($task || $slots)): ?>
            <form method="post" action="<?= $link('shop') ?>"><?= $fields('generate') ?>
                <button class="lr-primary" data-generate><?= $task ? t('Refresh list') : t('Create list') ?></button>
            </form>
            <?php endif ?>
        </div>
        <?php if ($closed): ?><p data-closed><?= t('This task is closed. Reopen it in Kanboard to resume shopping.') ?></p>
        <?php elseif ($refresh && $task): ?><p data-refresh><?= t('The plan changed. Refresh the list to update quantities.') ?></p>
        <?php elseif (!$task): ?><p><?= $slots ? t('Combine ingredients from %d planned meals into one Kanboard task.', count($slots)) : t('Plan a meal to get started.') ?></p><?php endif ?>
        <?php if ($task): ?>
            <div class="lr-line lr-between"><span role="status"><?= t('%d of %d picked up', $done, count($items)) ?></span>
                <?= $this->url->link(t('Task #%d', $task), 'TaskViewController', 'show', ['task_id' => $task, 'project_id' => $current]) ?>
            </div>
            <progress value="<?= $done ?>" max="<?= max(1, count($items)) ?>"></progress>
            <div class="lr-card lr-shop">
            <?php foreach ($items as $item): $picked = $item['status'] === 2; ?>
                <form method="post" action="<?= $link('shop') ?>">
                    <?= $fields('check') ?>
                    <input type="hidden" name="item" value="<?= $item['id'] ?>">
                    <input type="hidden" name="done" value="<?= $picked ? 0 : 1 ?>">
                    <button type="submit" data-item="<?= $item['id'] ?>" aria-pressed="<?= $picked ? 'true' : 'false' ?>" <?= !$write || $closed ? 'disabled' : '' ?>>
                        <i aria-hidden="true" class="fa <?= $picked ? 'fa-check-square' : 'fa-square-o' ?>"></i>
                        <span><?= $e($item['title']) ?></span>
                    </button>
                    <?php if ($item['action']): ?>
                        <small data-action="<?= $item['action'] ?>"><?= $item['planned'] ? t('Planned amount: %s', $e($item['planned'])) : t('No longer planned') ?> · <?= $item['action'] === 'review' ? t('Kept for review in the task') : t('Updates on refresh') ?></small>
                    <?php endif ?>
                </form>
            <?php endforeach ?>
            </div>
        <?php endif ?>
    <?php endif ?>
    <?php endif ?>
</main>
