<?php
namespace Kanboard\Plugin\Larder;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Larder\Model\Larder;
use Kanboard\Plugin\Larder\Model\McpTools;
use Kanboard\Plugin\Larder\Model\Procedure;

class Plugin extends Base
{
    public function initialize()
    {
        $this->container['larder'] = static fn ($c) => new Larder($c);
        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new Procedure($this->container));
        }
        $this->hook->on('kit:apps', fn () => [[
            'id' => 'larder.meals', 'label' => t('Larder'), 'icon' => 'cutlery',
            'keywords' => ['recipes', 'shopping', 'meals', 'groceries'],
            'route' => ['LarderController', 'index', 'plugin' => 'Larder'],
            'can' => fn (array $user): bool => $this->helper->user->hasAccess('LarderController', 'index'),
        ]]);
        $this->hook->on('template:header:dropdown', ['template' => 'Larder:link']);
        $this->hook->on('template:project-header:view-switcher', ['template' => 'Larder:tab']);
    }

    public function onStartup()
    {
        if (strcasecmp((string) $this->router->getPlugin(), 'Larder') === 0) {
            foreach (['css', 'js'] as $type) {
                $this->hook->on('template:layout:'.$type, ['template' => 'plugins/Larder/Assets/larder.'.$type]);
            }
        }
    }

    /** Local handlers behind mcp-tools.json, called by McpServer when it is installed. */
    public function getMcpHandlers(): array
    {
        return (new McpTools($this->container))->handlers();
    }

    public function getPluginName() { return 'Larder'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginDescription() { return t('Plan meals, cook from shared recipes and shop from a weekly Kanboard task.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-larder'; }
    public function getPluginLicense() { return 'MIT'; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
}
