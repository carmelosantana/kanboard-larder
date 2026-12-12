<?php if (!empty($project['id']) && $this->app->larder->allowed((int) $project['id'])): ?>
<li><?= $this->url->icon('cutlery', t('Larder'), 'LarderController', 'index', ['plugin' => 'Larder', 'project_id' => $project['id']]) ?></li>
<?php endif ?>
