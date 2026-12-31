<?php

namespace Noo\CraftModules\formie;

use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\web\Application;
use craft\web\Response;
use craft\web\UploadedFile;
use Noo\CraftModules\FormieChecks;
use RuntimeException;
use Throwable;
use verbb\formie\elements\Form;
use verbb\formie\enums\SubmissionOperation;
use verbb\formie\enums\SubmissionOutcomeType;
use verbb\formie\enums\workflow\Stage;
use verbb\formie\events\SubmissionWorkflowStageEvent;
use verbb\formie\Formie;
use verbb\formie\helpers\Table;
use verbb\formie\services\Integrations;
use verbb\formie\services\Notifications;
use verbb\formie\services\SubmissionDispatches;
use verbb\formie\services\SubmissionWorkflow;
use verbb\formie\workflow\WorkflowContext;
use yii\base\Event;
use yii\db\Transaction;
use yii\mail\BaseMailer;
use yii\queue\Queue;
use yii\web\ForbiddenHttpException;

/** One authenticated POST, from before controller execution until the response is sent. */
final class CheckRun
{
    private ?CheckStorage $storage = null;

    private ?Transaction $transaction = null;

    private string $result = 'failed';

    public function start(Application $app, Form $form): void
    {
        $response = $app->getResponse();
        $response->on(Response::EVENT_BEFORE_SEND, function () use ($response) {
            if ($this->result === 'saved' && ! $response->getIsSuccessful() && ! $response->getIsRedirection()) {
                $this->result = 'failed';
            }
            $this->finish();
            $response->getHeaders()->set('Cache-Control', 'private, no-store');
            $response->getHeaders()->set(FormieChecks::RESULT, $this->result);
        });
        register_shutdown_function($this->finish(...));

        if ($app->getDb()->getTransaction()) {
            throw new RuntimeException('Formie checks require their own transaction.');
        }
        $this->disableDelivery(Formie::$plugin);
        $this->transaction = $app->getDb()->beginTransaction();
        $this->storage = new CheckStorage($app->getPath()->getStoragePath().'/formie-checks');
        $this->storage->isolate($app);

        $uploads = count(UploadedFile::getInstancesByName('fields'));
        $workflow = Formie::$plugin->getSubmissionWorkflow();
        $workflow->on(SubmissionWorkflow::EVENT_BEFORE_STAGE, static function (SubmissionWorkflowStageEvent $event) use ($form) {
            $command = $event->command;
            if ($event->stage === Stage::DISPATCH->value
                || ! $command?->isInteractive()
                || $command->operation !== SubmissionOperation::SUBMIT
                || $command->form->id !== $form->id
                || $command->form->siteId !== $form->siteId
                || $command->authority->submissionId !== null
            ) {
                throw new ForbiddenHttpException;
            }
        });
        $workflow->on(SubmissionWorkflow::EVENT_AFTER_STAGE, function (SubmissionWorkflowStageEvent $event) use ($uploads) {
            if ($event->stage === Stage::FINALIZE->value) {
                $this->result = $this->outcome($event, $uploads);
            }
        });
    }

    private function disableDelivery(Formie $plugin): void
    {
        // Without a delivery intent Formie skips all dispatch tasks, including immediate
        // integrations and spam notifications. No resumable work is left for a worker.
        $plugin->set('submissionDispatches', new class extends SubmissionDispatches
        {
            public function recordIntent(WorkflowContext $context): ?string
            {
                return null;
            }
        });

        // Also stop direct calls from completion listeners and non-database queue drivers.
        $cancel = static fn ($event) => $event->isValid = false;
        Event::on(Queue::class, Queue::EVENT_BEFORE_PUSH, static fn ($event) => $event->handled = true);
        Event::on(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, $cancel);
        Event::on(Entry::class, Entry::EVENT_BEFORE_SAVE, $cancel);
        Event::on(Notifications::class, Notifications::EVENT_BEFORE_SEND_NOTIFICATION, $cancel);
        Event::on(Integrations::class, Integrations::EVENT_BEFORE_TRIGGER_INTEGRATION, $cancel);
    }

    private function outcome(SubmissionWorkflowStageEvent $event, int $uploads): string
    {
        $submission = $event->command->submission;
        $outcome = $event->result?->outcome;
        if ($submission->isSpam) {
            return 'spam';
        }

        if ($outcome?->type !== SubmissionOutcomeType::COMPLETED
            || ! $outcome->submissionId || $outcome->submissionId !== $submission->id
            || $submission->isIncomplete || $submission->hasErrors()
            || ! $event->context->processingSuccess
        ) {
            return 'failed';
        }

        $saved = (new Query)->from(Table::FORMIE_SUBMISSIONS)->where([
            'id' => $submission->id,
            'formId' => $event->command->form->id,
            'isSpam' => false,
            'isIncomplete' => false,
        ])->exists();
        $finalized = (new Query)->from(Table::FORMIE_PENDING_UPLOADS)->where([
            'submissionId' => $submission->id,
            'isFinalized' => true,
        ])->count();

        return $saved && (int) $finalized === $uploads ? 'saved' : 'failed';
    }

    private function finish(): void
    {
        try {
            if ($this->transaction) {
                if (! $this->transaction->getIsActive() || ! $this->transaction->db->pdo->inTransaction()) {
                    throw new RuntimeException('Formie check transaction was lost.');
                }
                while ($this->transaction->getIsActive()) {
                    $this->transaction->rollBack();
                }
            }
        } catch (Throwable) {
            $this->result = 'cleanup-failed';
            Craft::error('Could not roll back Formie check.', __METHOD__);
        } finally {
            $this->transaction = null;
        }

        try {
            $this->storage?->close();
        } catch (Throwable) {
            $this->result = 'cleanup-failed';
            Craft::error('Could not remove Formie check files.', __METHOD__);
        } finally {
            $this->storage = null;
        }
    }
}
