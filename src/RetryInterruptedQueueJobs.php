<?php

namespace Noo\CraftModules;

use Craft;
use craft\queue\Queue;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use yii\base\Event;
use yii\queue\cli\WorkerEvent;
use yii\queue\ExecEvent;

final class RetryInterruptedQueueJobs
{
    private const SIGTERM = 15;

    public static function register(): void
    {
        Event::on(Queue::class, Queue::EVENT_WORKER_START, static function (WorkerEvent $event) {
            $event->sender->on(Queue::EVENT_AFTER_ERROR, [self::class, 'handle'], $event->loop);
        });

        Event::on(Queue::class, Queue::EVENT_WORKER_STOP, static function (WorkerEvent $event) {
            $event->sender->off(Queue::EVENT_AFTER_ERROR, [self::class, 'handle']);
        });
    }

    public static function handle(ExecEvent $event): void
    {
        if (! $event->error instanceof ProcessSignaledException || $event->error->getSignal() !== self::SIGTERM) {
            return;
        }

        // A job's own subprocess can receive SIGTERM while its worker is still healthy.
        if ($event->id === null || $event->data->canContinue()) {
            return;
        }

        $event->sender->retry((string) $event->id);
        $event->retry = true;
        $event->handled = true;

        Craft::warning("Queue job {$event->id} was stopped by a worker restart and will run again.", __METHOD__);
    }
}
