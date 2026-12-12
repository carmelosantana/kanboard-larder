<?php
namespace Kanboard\Plugin\Larder\Model;

use Kanboard\Core\Base;
use Kanboard\EventBuilder\SubtaskEventBuilder;
use Kanboard\Job\BaseJob;
use Kanboard\Job\SubtaskEventJob;
use Kanboard\Model\SubtaskModel;
use Kanboard\Model\TaskCreationModel;

// Kanboard executes jobs synchronously by default. A listener can commit a
// surrounding transaction. Override the event sinks only on these two instances.
final class ShoppingEvents extends Base
{
    private array $pending = [];

    public function tasks(): TaskCreationModel
    {
        $model = new class($this->container) extends TaskCreationModel {
            public ShoppingEvents $queueManager;
        };
        $model->queueManager = $this;
        return $model;
    }

    public function subtasks(): SubtaskModel
    {
        $model = new class($this->container) extends SubtaskModel {
            public ShoppingEvents $queueManager;
            public ShoppingEvents $subtaskEventJob;
        };
        $model->queueManager = $model->subtaskEventJob = $this;
        return $model;
    }

    public function withParams($id, array $events, array $values = []): SubtaskEventJob
    {
        return $this->subtaskEventJob->withParams($id, $events, $values);
    }

    public function push(BaseJob $job): void
    {
        $copy = clone $job;
        $this->pending[] = fn () => $this->queueManager->push($copy);
    }

    // Core removes synchronously. Capture the full event while the row exists.
    public function execute($id, array $events): void
    {
        $event = SubtaskEventBuilder::getInstance($this->container)->withSubtaskId($id)->buildEvent();
        if ($event) {
            foreach ($events as $name) {
                $this->pending[] = fn () => $this->dispatcher->dispatch($event, $name);
            }
        }
    }

    public function deliver(): void
    {
        foreach ($this->pending as $send) {
            try {
                $send();
            } catch (\Exception $e) {
                // A listener failure cannot undo committed work. Still deliver the other jobs.
                $this->logger->error('Larder shopping event delivery failed in '.$e::class);
            }
        }
    }
}
