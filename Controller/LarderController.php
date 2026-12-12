<?php
namespace Kanboard\Plugin\Larder\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;

final class LarderController extends BaseController
{
    public function index(): void
    {
        $projects = $this->projectUserRoleModel->getActiveProjectsByUser($this->userSession->getId());
        $today = date('Y-m-d', strtotime('monday this week'));
        $week = $this->request->getStringParam('week', $today);
        $current = $this->request->getIntegerParam('project_id', $this->request->isPost() ? 0 : (int) array_key_first($projects));
        if ((!$current && $this->request->isPost()) || ($current && !$this->larder->allowed($current))) {
            throw new AccessForbiddenException();
        }
        if (!is_string($week)) {
            throw new PageNotFoundException();
        }
        $write = $current && $this->larder->allowed($current, true);
        $params = ['plugin' => 'Larder', 'project_id' => $current, 'week' => $week];
        $panel = $this->request->getStringParam('panel', 'plan');
        $recipe = $this->request->getStringParam('recipe');
        if (!is_string($recipe) || !in_array($panel, ['plan','recipes','cook','edit','shop'], true)) {
            throw new PageNotFoundException();
        }
        if ($panel === 'edit' && !$write) {
            throw new AccessForbiddenException();
        }
        if ($panel === 'cook' && $recipe === '') {
            throw new PageNotFoundException();
        }
        $origin = $this->request->getStringParam('from', 'recipes');
        if (!in_array($origin, ['plan', 'recipes', 'cook'], true) || ($origin === 'cook' && $recipe === '')) {
            $origin = 'recipes';
        }
        $back = $origin === 'cook' ? ['recipe' => $recipe] : [];
        $input = [];
        $error = '';
        if ($this->request->isPost()) {
            if (!$write) {
                throw new AccessForbiddenException();
            }
            $this->checkCSRFForm();
            $input = array_filter($this->request->getRawFormValues(), 'is_string');
            try {
                $this->larder->change($current, $week, (int) ($input['revision'] ?? -1), $input);
                $target = match ($input['op']) {
                    'recipe' => $origin, 'plan' => 'plan', default => 'shop',
                };
                $this->response->redirect($this->helper->url->to('LarderController', 'index', $params + ['panel' => $target] + ($target === 'cook' ? $back : [])));
                return;
            } catch (\DomainException $e) {
                $error = $e->getMessage();
            } catch (\Exception $e) {
                $this->logger->error('Larder save failed in '.$e::class);
                $error = 'Unable to save. Reload the page and try again.';
            }
        }
        try {
            $data = $current ? $this->larder->view($current, $week) : [];
        } catch (\DomainException) {
            throw new PageNotFoundException();
        }
        if ($recipe !== '' && !isset($data['recipes'][$recipe])) {
            throw new PageNotFoundException();
        }
        $this->response->withoutCache();
        $this->response->html($this->helper->layout->app('Larder:index', ['title' => t('Larder')]
            + compact('projects','current','today','params','write','panel','recipe','origin','back','input','error') + $data));
    }
}
