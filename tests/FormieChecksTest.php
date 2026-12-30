<?php

use craft\config\GeneralConfig;
use craft\elements\Entry;
use craft\events\ModelEvent;
use craft\fs\Local;
use craft\fs\Temp;
use craft\helpers\FileHelper;
use craft\models\Site;
use craft\models\Volume;
use craft\services\Assets;
use craft\services\Config;
use craft\services\Path;
use craft\services\Plugins;
use craft\services\Sites;
use craft\services\Volumes;
use craft\web\Application;
use craft\web\Request;
use craft\web\Response;
use Noo\CraftModules\formie\CheckStorage;
use Noo\CraftModules\FormieChecks;
use verbb\formie\elements\Form;
use verbb\formie\elements\Submission;
use verbb\formie\enums\NavigationIntent;
use verbb\formie\enums\SubmissionAuthorityType;
use verbb\formie\enums\SubmissionOperation;
use verbb\formie\enums\SubmissionOutcomeType;
use verbb\formie\enums\workflow\Stage;
use verbb\formie\events\SendNotificationEvent;
use verbb\formie\events\SubmissionWorkflowStageEvent;
use verbb\formie\events\TriggerIntegrationEvent;
use verbb\formie\Formie;
use verbb\formie\models\SubmissionAuthority;
use verbb\formie\models\SubmissionCommand;
use verbb\formie\models\SubmissionOutcome;
use verbb\formie\services\Forms;
use verbb\formie\services\Integrations;
use verbb\formie\services\Notifications;
use verbb\formie\services\SubmissionWorkflow;
use verbb\formie\workflow\tasks\TaskResult;
use verbb\formie\workflow\WorkflowContext;
use yii\base\Event;
use yii\db\Connection;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;
use yii\queue\PushEvent;
use yii\queue\Queue;
use yii\web\Cookie;
use yii\web\CookieCollection;
use yii\web\ForbiddenHttpException;
use yii\web\HeaderCollection;

require_once dirname(__DIR__).'/vendor/yiisoft/yii2/Yii.php';
require_once dirname(__DIR__).'/vendor/craftcms/cms/src/Craft.php';

beforeEach(function () {
    $this->oldApp = Craft::$app;
    $this->oldYii = Yii::$app;
    $this->oldRuntime = Craft::getAlias('@runtime', false);
    $this->oldPlugin = Formie::$plugin;
    $this->oldServer = $_SERVER;
    $this->oldCookies = $_COOKIE;
    $this->root = sys_get_temp_dir().'/formie-test-'.bin2hex(random_bytes(8));
    $this->app = Craft::$app = Yii::$app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
    $this->app->set('response', new Response);
    $this->request = $this->createStub(Request::class);
    $this->request->enableCookieValidation = true;
    $this->headers = new HeaderCollection;
    $this->request->method('getHeaders')->willReturn($this->headers);
    $this->request->method('getIsSiteRequest')->willReturn(true);
    $this->request->method('getUrl')->willReturn('/de/form');
    $this->app->set('request', $this->request);

    $site = $this->createStub(Site::class);
    $site->handle = 'de';
    $site->id = 1;
    $sites = $this->createStub(Sites::class);
    $sites->method('getCurrentSite')->willReturn($site);
    $this->app->set('sites', $sites);
    $this->form = $this->createStub(Form::class);
    $this->form->handle = 'soundguide';
    $this->form->id = 10;
    $this->form->siteId = 1;
    $forms = $this->createStub(Forms::class);
    $forms->method('getFormByHandle')->willReturn($this->form);
    $plugin = Formie::$plugin = (new ReflectionClass(Formie::class))->newInstanceWithoutConstructor();
    $plugin->set('forms', $forms);
    $plugin->set('submissionWorkflow', $this->workflow = new SubmissionWorkflow);
    $this->plugins = $this->createStub(Plugins::class);
    $this->app->set('plugins', $this->plugins);
    $this->checks = new FormieChecks(['forms' => ['de' => ['/de/form' => 'soundguide']]]);
    $_SERVER['SYNTHETIC_CHECK_TOKEN'] = 'fixture';
    $this->boot = function () {
        $this->checks->bootstrap($this->app);
        $this->app->trigger(Application::EVENT_BEFORE_REQUEST);
    };
});

afterEach(function () {
    if ($this->app->has('db', true) && $this->app->getDb()->getTransaction()) {
        $this->app->getResponse()->trigger(Response::EVENT_BEFORE_SEND);
    }
    Event::off(Queue::class, Queue::EVENT_BEFORE_PUSH);
    Event::off(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND);
    Event::off(Entry::class, Entry::EVENT_BEFORE_SAVE);
    Event::off(Notifications::class, Notifications::EVENT_BEFORE_SEND_NOTIFICATION);
    Event::off(Integrations::class, Integrations::EVENT_BEFORE_TRIGGER_INTEGRATION);
    FileHelper::removeDirectory($this->root);
    $_SERVER = $this->oldServer;
    $_COOKIE = $this->oldCookies;
    Craft::setAlias('@runtime', $this->oldRuntime ?: null);
    Formie::$plugin = $this->oldPlugin;
    Craft::$app = $this->oldApp;
    Yii::$app = $this->oldYii;
});

it('leaves an ordinary POST alone even without a Formie installation', function () {
    $this->request->method('getIsPost')->willReturn(true);
    Formie::$plugin = null;
    ($this->boot)();
    expect($this->app->getResponse()->getHeaders()->has(FormieChecks::RESULT))->toBeFalse()
        ->and($this->headers->has(FormieChecks::HEADER))->toBeFalse();
});

it('rejects marked requests before an action can run', function (string $case) {
    $this->request->method('getIsPost')->willReturn(true);
    $this->plugins->method('isPluginEnabled')->willReturn($case !== 'plugin missing');
    if ($case === 'header stripped') {
        $_COOKIE['noo_formie_check'] = 'browser marker';
    } else {
        $this->headers->set(FormieChecks::HEADER, $case === 'wrong secret' ? 'invalid' : 'fixture');
    }
    if ($case === 'empty secret') {
        $_SERVER['SYNTHETIC_CHECK_TOKEN'] = '';
    }
    if ($case === 'wrong site') {
        $this->checks->forms = ['en' => ['/de/form' => 'soundguide']];
    }
    $cookies = new CookieCollection;
    $cookies->add(new Cookie([
        'name' => 'noo_formie_check',
        'value' => [[1, $case === 'different path' ? '/other' : '/de/form', 10], time() + ($case === 'expired' ? -60 : 60)],
    ]));
    $this->request->method('getCookies')->willReturn($case === 'no preflight' ? new CookieCollection : $cookies);
    $this->request->method('getActionSegments')->willReturn(['formie', 'submissions', $case === 'wrong action' ? 'edit' : 'submit']);
    $this->request->method('getBodyParam')->willReturnCallback(fn ($name) => match ($name) {
        'handle' => $case === 'wrong form' ? 'other' : 'soundguide',
        'siteId' => $case === 'wrong site ID' ? '2' : '1',
        default => null,
    });
    expect($this->boot)->toThrow(ForbiddenHttpException::class);
    expect($this->app->getResponse()->getHeaders()->get(FormieChecks::RESULT))->toBe('rejected');
})->with(['header stripped', 'wrong secret', 'empty secret', 'plugin missing', 'wrong site', 'no preflight', 'expired', 'different path', 'wrong action', 'wrong form', 'wrong site ID']);

it('acknowledges only a matching page and removes the credential before later handlers', function () {
    $this->request->method('getIsGet')->willReturn(true);
    $this->plugins->method('isPluginEnabled')->willReturn(true);
    $this->headers->set(FormieChecks::HEADER, $_SERVER['HTTP_X_SYNTHETIC_CHECK'] = 'fixture');
    ($this->boot)();
    $response = $this->app->getResponse();
    $response->trigger(Response::EVENT_BEFORE_SEND);
    expect($response->getHeaders()->get(FormieChecks::RESULT))->toBe('accepted')
        ->and($response->getHeaders()->get('Cache-Control'))->toContain('no-store')
        ->and($response->getCookies()->get('noo_formie_check')->httpOnly)->toBeTrue()
        ->and($this->headers->get(FormieChecks::HEADER))->toBe('[redacted]')
        ->and(isset($_SERVER['HTTP_X_SYNTHETIC_CHECK']))->toBeFalse();
});

it('preserves visitor files while exposing filename collisions to Formie', function () {
    $config = $this->createStub(Config::class);
    $config->method('getGeneral')->willReturn($this->createStub(GeneralConfig::class));
    $this->app->set('config', $config);
    $this->app->setRuntimePath($this->root.'/runtime');
    $temp = $this->createStub(Temp::class);
    $assets = $this->createStub(Assets::class);
    $assets->method('getTempAssetUploadFs')->willReturn($temp);
    $this->app->set('assets', $assets);
    $original = new Local(['path' => $this->root.'/visitor']);
    $original->write('check.png', 'original');
    $volume = (new ReflectionClass(Volume::class))->newInstanceWithoutConstructor();
    $volume->id = 4;
    $volume->setFs($original);
    $volumes = $this->createStub(Volumes::class);
    $volumes->method('getAllVolumes')->willReturn([$volume]);
    $this->app->set('volumes', $volumes);

    $storage = new CheckStorage($this->root.'/checks');
    $storage->isolate($this->app);
    // HTML Purifier writes here for styled success messages and fails if the folder is missing.
    expect($this->app->getRuntimePath())->toBeDirectory()
        ->and($volume->fileExists('check.png'))->toBeTrue();
    $volume->write('check.png', 'test');
    $volume->write('new.png', 'new');
    FileHelper::createDirectory($temp->path);
    touch($temp->path.'/staged.png');
    FileHelper::createDirectory($this->app->getRuntimePath().'/temp');
    touch($this->app->getRuntimePath().'/temp/preview.png');
    $storage->close();
    expect($volume->getFs())->toBe($original)
        ->and($original->read('check.png'))->toBe('original')
        ->and($original->fileExists('new.png'))->toBeFalse()
        ->and(glob($this->root.'/checks/*'))->toBeEmpty();
});

it('recovers interrupted uploads without removing concurrent runs or unrelated files', function () {
    $active = new CheckStorage($this->root);
    $abandoned = $this->root.'/run-'.str_repeat('a', 32);
    mkdir($abandoned);
    touch($abandoned.'.lock');
    touch($abandoned.'/image.png');
    touch($this->root.'/visitor.png');
    symlink($this->root.'/visitor.png', $abandoned.'/link');
    $other = new CheckStorage($this->root);
    $other->close();
    expect(is_dir($abandoned))->toBeFalse()
        ->and(is_file($this->root.'/visitor.png'))->toBeTrue()
        ->and(glob($this->root.'/*.lock'))->toHaveCount(1);
    $active->close();
    expect(glob($this->root.'/*'))->toBe([$this->root.'/visitor.png']);
});

describe('guarded Formie POST', function () {
    beforeEach(function () {
        $this->db = new Connection(['dsn' => 'sqlite::memory:']);
        $this->app->set('db', $this->db);
        $this->db->createCommand('CREATE TABLE formie_submissions (id INTEGER, formId INTEGER, isSpam INTEGER, isIncomplete INTEGER)')->execute();
        $this->db->createCommand('CREATE TABLE formie_pending_uploads (submissionId INTEGER, isFinalized INTEGER)')->execute();
        $this->db->createCommand('INSERT INTO formie_submissions VALUES (8,10,0,0)')->execute();

        $path = $this->createStub(Path::class);
        $path->method('getStoragePath')->willReturn($this->root);
        $this->app->set('path', $path);
        $this->app->setRuntimePath($this->root.'/runtime');
        $assets = $this->createStub(Assets::class);
        $assets->method('getTempAssetUploadFs')->willReturn($this->createStub(Temp::class));
        $this->app->set('assets', $assets);
        $volumes = $this->createStub(Volumes::class);
        $volumes->method('getAllVolumes')->willReturn([]);
        $this->app->set('volumes', $volumes);

        $cookies = new CookieCollection;
        $cookies->add(new Cookie(['name' => 'noo_formie_check', 'value' => [[1, '/de/form', 10], time() + 60]]));
        $this->request->method('getCookies')->willReturn($cookies);
        $this->request->method('getIsPost')->willReturn(true);
        $this->request->method('getActionSegments')->willReturn(['formie', 'submissions', 'submit']);
        $this->request->method('getBodyParam')->willReturnCallback(fn ($name) => $name === 'handle' ? 'soundguide' : null);
        $this->plugins->method('isPluginEnabled')->willReturn(true);
        $this->headers->set(FormieChecks::HEADER, 'fixture');
        ($this->boot)();
        $this->submission = (new ReflectionClass(Submission::class))->newInstanceWithoutConstructor();
        $this->command = new SubmissionCommand(
            SubmissionOperation::SUBMIT, NavigationIntent::ADVANCE,
            new SubmissionAuthority(SubmissionAuthorityType::VISITOR, 10, null, 'guest'),
            $this->form, $this->submission,
        );
        $this->context = new WorkflowContext($this->command);
        $this->stage = new SubmissionWorkflowStageEvent([
            'stage' => Stage::PREFLIGHT->value, 'command' => $this->command, 'context' => $this->context,
        ]);
        $this->workflow->trigger(SubmissionWorkflow::EVENT_BEFORE_STAGE, $this->stage);
    });

    it('only acknowledges a complete persisted submission after rolling back the run', function (string $case, string $expected) {
        $this->submission->id = 9;
        $this->submission->isSpam = $case === 'spam';
        $this->submission->isIncomplete = $case === 'incomplete';
        $this->context->processingSuccess = $case !== 'failed save';
        if ($case !== 'missing row') {
            $this->db->createCommand('INSERT INTO formie_submissions VALUES (9,10,0,0)')->execute();
        }
        if ($case === 'unexpected upload') {
            $this->db->createCommand('INSERT INTO formie_pending_uploads VALUES (9,1)')->execute();
        }
        $this->stage->stage = $case === 'early exit' ? Stage::PERSIST->value : Stage::FINALIZE->value;
        $this->stage->result = TaskResult::stop(new SubmissionOutcome(
            $case === 'draft' ? SubmissionOutcomeType::DRAFT_SAVED : SubmissionOutcomeType::COMPLETED,
            $case === 'different id' ? 8 : 9,
        ));
        $this->workflow->trigger(SubmissionWorkflow::EVENT_AFTER_STAGE, $this->stage);
        $response = $this->app->getResponse();
        if ($case === 'server error') {
            $response->setStatusCode(500);
        }
        if ($case === 'lost transaction') {
            $this->db->getTransaction()->rollBack();
        }
        expect($response->getHeaders()->get(FormieChecks::RESULT))->not->toBe('saved');
        $response->trigger(Response::EVENT_BEFORE_SEND);
        expect($response->getHeaders()->get(FormieChecks::RESULT))->toBe($expected)
            ->and($this->db->createCommand('SELECT id FROM formie_submissions')->queryColumn())->toEqual([8])
            ->and(glob($this->root.'/formie-checks/*'))->toBeEmpty();
    })->with([
        ['complete', 'saved'], ['spam', 'spam'], ['incomplete', 'failed'], ['failed save', 'failed'],
        ['missing row', 'failed'], ['early exit', 'failed'], ['draft', 'failed'], ['different id', 'failed'],
        ['unexpected upload', 'failed'], ['server error', 'failed'], ['lost transaction', 'cleanup-failed'],
    ]);

    it('prevents dispatch, queued calls, immediate delivery and entry creation', function () {
        $this->submission->id = 9;
        $dispatches = Formie::$plugin->getSubmissionDispatches();
        expect($dispatches->recordIntent($this->context))->toBeNull()
            ->and($dispatches->begin($this->context))->toBeFalse();
        $this->stage->stage = Stage::DISPATCH->value;
        expect(fn () => $this->workflow->trigger(SubmissionWorkflow::EVENT_BEFORE_STAGE, $this->stage))
            ->toThrow(ForbiddenHttpException::class);
        Event::trigger(Queue::class, Queue::EVENT_BEFORE_PUSH, $push = new PushEvent);
        Event::trigger(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, $mail = new MailEvent);
        Event::trigger(Entry::class, Entry::EVENT_BEFORE_SAVE, $entry = new ModelEvent);
        Event::trigger(Notifications::class, Notifications::EVENT_BEFORE_SEND_NOTIFICATION, $notification = new SendNotificationEvent);
        Event::trigger(Integrations::class, Integrations::EVENT_BEFORE_TRIGGER_INTEGRATION, $integration = new TriggerIntegrationEvent);
        expect($push->handled)->toBeTrue()
            ->and($mail->isValid)->toBeFalse()
            ->and($entry->isValid)->toBeFalse()
            ->and($notification->isValid)->toBeFalse()
            ->and($integration->isValid)->toBeFalse();
    });
});
