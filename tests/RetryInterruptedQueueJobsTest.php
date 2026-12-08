<?php

use craft\queue\Queue;
use Noo\CraftModules\RetryInterruptedQueueJobs;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use yii\base\Event;
use yii\queue\cli\LoopInterface;
use yii\queue\cli\WorkerEvent;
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
    RetryInterruptedQueueJobs::register();
    $this->reported = [];
    Event::on(YiiQueue::class, YiiQueue::EVENT_AFTER_ERROR, function (ExecEvent $event) {
        $this->reported[] = $event->error;
    });
    $this->queue = $this->createPartialMock(Queue::class, ['retry']);
    $this->loop = $this->createStub(LoopInterface::class);
    $this->queue->trigger(Queue::EVENT_WORKER_START, new WorkerEvent(['loop' => $this->loop]));
});

afterEach(function () {
    Event::off(Queue::class, Queue::EVENT_WORKER_START);
    Event::off(Queue::class, Queue::EVENT_WORKER_STOP);
    Event::off(YiiQueue::class, YiiQueue::EVENT_AFTER_ERROR);
});

it('puts a job killed by a worker restart back in line without failing or reporting it', function () {
    $this->loop->method('canContinue')->willReturn(false);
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

it('reports a terminated subprocess when its worker is still running', function () {
    $this->loop->method('canContinue')->willReturn(true);
    $this->queue->expects($this->never())->method('retry');

    $event = new ExecEvent(['id' => 42, 'error' => signaledError('TERM')]);
    $this->queue->trigger(Queue::EVENT_AFTER_ERROR, $event);

    expect($event->retry)->toBeNull()
        ->and($this->reported)->toBe([$event->error]);
});

it('removes the retry handler when the worker stops', function () {
    $this->queue->trigger(Queue::EVENT_WORKER_STOP, new WorkerEvent(['loop' => $this->loop]));
    $this->queue->expects($this->never())->method('retry');

    $event = new ExecEvent(['id' => 42, 'error' => signaledError('TERM')]);
    $this->queue->trigger(Queue::EVENT_AFTER_ERROR, $event);

    expect($this->reported)->toBe([$event->error]);
});
