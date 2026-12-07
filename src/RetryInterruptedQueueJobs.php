<?php

namespace Noo\CraftModules;

use Craft;
use craft\queue\Queue;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use yii\queue\ExecEvent;

/**
 * Restarting the queue worker for a deploy or maintenance sends SIGTERM to its whole process
 * group, which kills the child running the current job. Put that job back in line instead of
 * marking it failed, and keep the expected restart out of error reports.
 */
final class RetryInterruptedQueueJobs
{
    private const SIGTERM = 15;

    public static function handle(ExecEvent $event): void
    {
        if (! $event->error instanceof ProcessSignaledException || $event->error->getSignal() !== self::SIGTERM) {
            return;
        }

        $event->retry = true;
        // Later handlers, such as Craft Flare's on yii\queue\Queue, would report the restart.
        $event->handled = true;

        if ($event->sender instanceof Queue && $event->id !== null) {
            $event->sender->retry((string) $event->id);
        }

        Craft::warning("Queue job {$event->id} was stopped by a worker restart and will run again.", __METHOD__);
    }
}
