<?php

use craft\queue\Queue;
use Noo\CraftModules\RetryInterruptedQueueJobs;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use yii\base\Event;
use yii\queue\ExecEvent;
use yii\queue\Queue as YiiQueue;

require_once dirname(__DIR__).'/vendor/yiisoft/yii2/Yii.php';
require_once dirname(__DIR__).'/vendor/craftcms/cms/src/Craft.php';

function signaledError(string $signal): ProcessSignaledException
{
    try {
        (new Process(['sh', '-c', 'kill -'.$signal.' $$']))->run();
    } catch (ProcessSignaledException $error) {
        return $error;
    }

    throw new RuntimeException('The process was not signaled.');
}

beforeEach(function () {
    Event::on(Queue::class, Queue::EVENT_AFTER_ERROR, [RetryInterruptedQueueJobs::class, 'handle']);
    $this->reported = [];
    Event::on(YiiQueue::class, YiiQueue::EVENT_AFTER_ERROR, function (ExecEvent $event) {
        $this->reported[] = $event->error;
    });
    $this->queue = $this->createPartialMock(Queue::class, ['retry']);
});

afterEach(function () {
    Event::off(Queue::class, Queue::EVENT_AFTER_ERROR);
    Event::off(YiiQueue::class, YiiQueue::EVENT_AFTER_ERROR);
});

it('puts a job killed by a worker restart back in line without failing or reporting it', function () {
    $this->queue->expects($this->once())->method('retry')->with('42');

    $event = new ExecEvent(['id' => 42, 'attempt' => 1, 'error' => signaledError('TERM')]);

    expect($this->queue->handleError($event))->toBeFalse()
        ->and($event->retry)->toBeTrue()
        ->and($this->reported)->toBe([]);
});

it('leaves other job failures to fail and be reported', function (Closure $error) {
    $this->queue->expects($this->never())->method('retry');

    $event = new ExecEvent(['id' => 42, 'attempt' => 1, 'error' => $error()]);
    $this->queue->trigger(Queue::EVENT_AFTER_ERROR, $event);

    expect($event->retry)->toBeNull()
        ->and($this->reported)->toBe([$event->error]);
})->with([
    'a thrown exception' => fn () => new RuntimeException('Job failed'),
    'a killed process' => fn () => signaledError('KILL'),
]);
