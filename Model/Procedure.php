<?php
namespace Kanboard\Plugin\Larder\Model;

use JsonRPC\Exception\AccessDeniedException;
use Pimple\Container;

final class Procedure
{
    public function __construct(private Container $container) {}

    public function getMealPlan(mixed $project_id, mixed $week = null): array
    {
        $project = is_int($project_id) || is_string($project_id) ? filter_var($project_id, FILTER_VALIDATE_INT) : false;
        $book = $this->container['larder'];
        if (!$project || $this->container['api']->getUsername() === 'jsonrpc' || !$book->allowed($project)
            || ($week !== null && !is_string($week))) {
            throw new AccessDeniedException();
        }
        try {
            $view = $book->view($project, $week ?? date('Y-m-d', strtotime('monday this week')));
        } catch (\DomainException) {
            throw new AccessDeniedException();
        }
        return array_intersect_key($view, array_flip(['week','recipes','slots','task','closed','items','refresh']));
    }
}
