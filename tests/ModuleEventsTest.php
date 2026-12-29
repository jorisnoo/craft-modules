<?php

use craft\base\Element;
use craft\base\FieldInterface;
use craft\console\Application;
use craft\controllers\ElementsController;
use craft\controllers\UsersController;
use craft\elements\Entry;
use craft\elements\User;
use craft\events\ModelEvent;
use craft\events\UserEvent;
use craft\models\FieldLayout;
use craft\models\Site;
use craft\models\UserGroup;
use craft\services\Sites;
use craft\services\UserGroups;
use craft\services\UserPermissions;
use craft\services\Users;
use craft\web\Request;
use craft\web\twig\Environment;
use craft\web\View;
use Noo\CraftModules\MakeUsersEditors;
use Noo\CraftModules\TextSnippetTwigExtension;
use Noo\CraftModules\TextSnippetTwigFunction;
use Twig\Loader\ArrayLoader;
use Twig\Markup;
use yii\base\Action;
use yii\base\Event;
use yii\caching\ArrayCache;
use yii\queue\Queue;

require_once dirname(__DIR__).'/vendor/yiisoft/yii2/Yii.php';
require_once dirname(__DIR__).'/vendor/craftcms/cms/src/Craft.php';

beforeEach(function () {
    $this->previousApp = Craft::$app;
});

afterEach(function () {
    Craft::$app = $this->previousApp;
    Event::off(User::class, Element::EVENT_AFTER_SAVE);
    Event::off(UsersController::class, UsersController::EVENT_BEFORE_ASSIGN_GROUPS_AND_PERMISSIONS);
    Event::off(UsersController::class, UsersController::EVENT_AFTER_ASSIGN_GROUPS_AND_PERMISSIONS);
    Event::off(Queue::class, Queue::EVENT_BEFORE_EXEC);
});

it('renders trusted and ordinary snippets in a console site template and resets them before another job', function () {
    Craft::$app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
    $view = (new ReflectionClass(View::class))->newInstanceWithoutConstructor();
    $twig = new Environment(new ArrayLoader(['mail' => "{{ textSnippet('notice') }} {{ textSnippet('label') }}"]), ['autoescape' => 'html']);
    (new ReflectionProperty(View::class, '_siteTwig'))->setValue($view, $twig);
    Craft::$app->set('view', $view);
    $sites = $this->createStub(Sites::class);
    $site = $this->createStub(Site::class);
    $site->id = 1;
    $sites->method('getCurrentSite')->willReturn($site);
    Craft::$app->set('sites', $sites);

    (new TextSnippetTwigFunction)->attachEventHandlers();
    $extension = $twig->getExtension(TextSnippetTwigExtension::class);
    $entry = $this->createStub(Entry::class);
    $layout = $this->createStub(FieldLayout::class);
    $layout->method('getFieldByHandle')->willReturn($this->createStub(FieldInterface::class));
    $entry->method('getFieldLayout')->willReturn($layout);
    $entry->method('getFieldValue')->willReturnMap([
        ['notice', new Markup('<b>Notice</b>', 'UTF-8')], ['label', '<i>Label</i>'],
    ]);
    $entries = new ReflectionProperty($extension, 'entries');
    $entries->setValue($extension, ['translations|1' => [$entry]]);

    expect($view->getTwig(View::TEMPLATE_MODE_SITE)->render('mail'))->toBe('<b>Notice</b> &lt;i&gt;Label&lt;/i&gt;');
    Event::trigger(Queue::class, Queue::EVENT_BEFORE_EXEC);
    expect($entries->getValue($extension))->toBe([]);
});

it('adds the editor group only for an authorized CP creation', function (bool $cp, bool $credentialed, bool $register, bool $assign, bool $elevated, bool $expected) {
    $actor = $this->createStub(User::class);
    $actor->method('can')->willReturnMap([['registerUsers', $register], ['assignUserGroup:editor-uid', $assign]]);
    $user = $this->createStub(User::class);
    $user->id = 71;
    $user->firstSave = true;
    $user->method('getIsCredentialed')->willReturn($credentialed);
    $user->method('getGroups')->willReturn([(object) ['id' => 4]]);
    $group = $this->createStub(UserGroup::class);
    $group->id = 9;
    $group->uid = 'editor-uid';
    $groups = $this->createStub(UserGroups::class);
    $groups->method('getGroupByHandle')->willReturn($group);
    $session = $this->createStub(craft\web\User::class);
    $session->method('getIdentity')->willReturn($actor);
    $session->method('getHasElevatedSession')->willReturn($elevated);
    $users = $this->createMock(Users::class);
    $users->expects($expected ? $this->once() : $this->never())->method('assignUserToGroups')->with(71, [4, 9]);
    $request = $this->createStub(Request::class);
    $request->method('getIsCpRequest')->willReturn($cp);
    Craft::$app = (new ReflectionClass(craft\web\Application::class))->newInstanceWithoutConstructor();
    Craft::$app->setComponents(['request' => $request, 'user' => $session, 'users' => $users, 'userGroups' => $groups]);

    (new MakeUsersEditors)->attachEventHandlers();
    Event::trigger($user, Element::EVENT_AFTER_SAVE, new ModelEvent);
})->with([
    'public registration' => [false, true, true, true, true, false],
    'uncredentialed account' => [true, false, true, true, true, false],
    'cannot register' => [true, true, false, true, true, false],
    'cannot grant this group' => [true, true, true, false, true, false],
    'session not elevated' => [true, true, true, true, false, false],
    'authorized CP registration' => [true, true, true, true, true, true],
]);

function saveInactiveCpUser(User $user, bool $creatingUser = true): void
{
    $created = test()->createStub(User::class);
    $created->id = $user->id;
    $created->uid = $user->uid;
    $created->username = $user->username;
    $created->email = $user->email;
    $created->firstSave = true;
    $created->method('getIsCredentialed')->willReturn(false);

    $controller = (new ReflectionClass(ElementsController::class))->newInstanceWithoutConstructor();
    $controller->action = new Action('apply-draft', $controller);
    $controller->element = $creatingUser ? $created : test()->createStub(Entry::class);
    Craft::$app->controller = $controller;
    Event::trigger($created, Element::EVENT_AFTER_SAVE, new ModelEvent);
    Craft::$app->controller = null;
}

it('adds the editor group during the Craft 5 CP new user activation flow and refreshes cached groups and permissions', function () {
    $actor = $this->createStub(User::class);
    $actor->method('can')->willReturnMap([
        ['registerUsers', true],
        ['moderateUsers', true],
        ['assignUserGroup:editor-uid', true],
    ]);

    $group = $this->createStub(UserGroup::class);
    $group->id = 9;
    $group->uid = 'editor-uid';

    $groups = $this->createStub(UserGroups::class);
    $groups->method('getGroupByHandle')->willReturn($group);

    $session = $this->createStub(craft\web\User::class);
    $session->method('getIdentity')->willReturn($actor);
    $session->method('getHasElevatedSession')->willReturn(true);

    $users = $this->createMock(Users::class);
    $users->expects($this->once())->method('assignUserToGroups')->with(71, [9]);

    $userPermissions = $this->createMock(UserPermissions::class);
    $userPermissions->method('getPermissionsByUserId')->with(71)->willReturn([]);
    $userPermissions->expects($this->once())->method('reset');

    $request = $this->createStub(Request::class);
    $request->method('getIsCpRequest')->willReturn(true);
    $request->method('getBodyParam')->willReturnMap([
        ['sendActivationEmail', null, '1'],
        ['permissions', null, ''],
    ]);

    Craft::$app = (new ReflectionClass(craft\web\Application::class))->newInstanceWithoutConstructor();
    Craft::$app->setComponents([
        'cache' => new ArrayCache,
        'request' => $request,
        'user' => $session,
        'users' => $users,
        'userGroups' => $groups,
        'userPermissions' => $userPermissions,
    ]);
    // Instantiate userPermissions so has('userPermissions', true) mirrors a real Craft request
    Craft::$app->getUserPermissions();

    $user = $this->createMock(User::class);
    $user->id = 71;
    $user->uid = 'new-user-uid';
    $user->username = 'colleague@example.com';
    $user->email = 'colleague@example.com';
    $user->admin = false;
    $user->lastLoginDate = null;
    $user->method('getIsCredentialed')->willReturn(false);
    $user->method('getGroups')->willReturn([]);
    $user->expects($this->once())->method('setGroups')->with([$group]);

    (new MakeUsersEditors)->attachEventHandlers();

    // Step 1: elements/apply-draft saves the inactive canonical user (must NOT assign editor yet)
    saveInactiveCpUser($user);

    // Re-register the module as Craft does after the redirect.
    Event::off(User::class, Element::EVENT_AFTER_SAVE);
    Event::off(UsersController::class, UsersController::EVENT_BEFORE_ASSIGN_GROUPS_AND_PERMISSIONS);
    Event::off(UsersController::class, UsersController::EVENT_AFTER_ASSIGN_GROUPS_AND_PERMISSIONS);
    (new MakeUsersEditors)->attachEventHandlers();

    // Step 2: users/save-permissions with "Save and send activation email" and no groups selected
    $controller = (new ReflectionClass(UsersController::class))->newInstanceWithoutConstructor();
    Event::trigger($controller, UsersController::EVENT_BEFORE_ASSIGN_GROUPS_AND_PERMISSIONS, new UserEvent(['user' => $user]));
    Event::trigger($controller, UsersController::EVENT_AFTER_ASSIGN_GROUPS_AND_PERMISSIONS, new UserEvent(['user' => $user]));
});

it('enforces authorization and intentional exclusions on the CP permissions activation flow', function (array $overrides, bool $expected) {
    $config = array_merge([
        'createdInCp' => true,
        'creatingUser' => true,
        'differentUser' => false,
        'cacheCleared' => false,
        'priorSave' => false,
        'retry' => false,
        'cp' => true,
        'credentialed' => false,
        'register' => true,
        'moderate' => true,
        'assign' => true,
        'elevated' => true,
        'sendActivationEmail' => '1',
        'username' => 'colleague@example.com',
        'email' => 'colleague@example.com',
        'admin' => false,
        'lastLoginDate' => null,
        'groupsBefore' => [],
        'groupsAfter' => [],
        'postedPermissions' => '',
        'existingPermissions' => [],
    ], $overrides);

    $actor = $this->createStub(User::class);
    $actor->method('can')->willReturnMap([
        ['registerUsers', $config['register']],
        ['moderateUsers', $config['moderate']],
        ['assignUserGroup:editor-uid', $config['assign']],
    ]);

    $editorGroup = $this->createStub(UserGroup::class);
    $editorGroup->id = 9;
    $editorGroup->uid = 'editor-uid';

    $groups = $this->createStub(UserGroups::class);
    $groups->method('getGroupByHandle')->willReturn($editorGroup);

    $session = $this->createStub(craft\web\User::class);
    $session->method('getIdentity')->willReturn($actor);
    $session->method('getHasElevatedSession')->willReturn($config['elevated']);

    $users = $this->createMock(Users::class);
    $users->expects($expected ? $this->once() : $this->never())->method('assignUserToGroups')->with(71, [9]);

    $userPermissions = $this->createStub(UserPermissions::class);
    $currentPermissions = $config['existingPermissions'];
    $userPermissions->method('getPermissionsByUserId')->willReturnCallback(static function () use (&$currentPermissions): array {
        return $currentPermissions;
    });

    $request = $this->createStub(Request::class);
    $request->method('getIsCpRequest')->willReturn($config['cp']);
    $send = $config['priorSave'] ? null : $config['sendActivationEmail'];
    $request->method('getBodyParam')->willReturnCallback(static function ($name) use (&$send, $config) {
        return match ($name) {
            'sendActivationEmail' => $send,
            'permissions' => $config['postedPermissions'],
            default => null,
        };
    });

    Craft::$app = (new ReflectionClass(craft\web\Application::class))->newInstanceWithoutConstructor();
    Craft::$app->setComponents([
        'cache' => new ArrayCache,
        'request' => $request,
        'user' => $session,
        'users' => $users,
        'userGroups' => $groups,
        'userPermissions' => $userPermissions,
    ]);
    Craft::$app->getUserPermissions();

    $currentGroups = $config['groupsBefore'];
    $user = $this->createStub(User::class);
    $user->id = 71;
    $user->uid = 'new-user-uid';
    $user->username = $config['username'];
    $user->email = $config['email'];
    $user->admin = $config['admin'];
    $user->lastLoginDate = $config['lastLoginDate'];
    $user->method('getIsCredentialed')->willReturn($config['credentialed']);
    $user->method('getGroups')->willReturnCallback(static function () use (&$currentGroups): array {
        return $currentGroups;
    });

    (new MakeUsersEditors)->attachEventHandlers();

    if ($config['createdInCp']) {
        saveInactiveCpUser($user, $config['creatingUser']);
    }
    if ($config['cacheCleared']) {
        Craft::$app->getCache()->flush();
    }
    if ($config['differentUser']) {
        $user->uid = 'existing-user-uid';
    }

    $controller = (new ReflectionClass(UsersController::class))->newInstanceWithoutConstructor();
    Event::trigger($controller, UsersController::EVENT_BEFORE_ASSIGN_GROUPS_AND_PERMISSIONS, new UserEvent(['user' => $user]));
    $currentGroups = $config['groupsAfter'];
    if ($config['postedPermissions'] === '') {
        $currentPermissions = [];
    }
    Event::trigger($controller, UsersController::EVENT_AFTER_ASSIGN_GROUPS_AND_PERMISSIONS, new UserEvent(['user' => $user]));

    if ($config['priorSave'] || $config['retry']) {
        $send = '1';
        Event::trigger($controller, UsersController::EVENT_BEFORE_ASSIGN_GROUPS_AND_PERMISSIONS, new UserEvent(['user' => $user]));
        Event::trigger($controller, UsersController::EVENT_AFTER_ASSIGN_GROUPS_AND_PERMISSIONS, new UserEvent(['user' => $user]));
    }
})->with([
    'existing inactive public registration' => [['createdInCp' => false], false],
    'cache cleared before invitation' => [['cacheCleared' => true], false],
    'unrelated inactive account while another invitation is pending' => [['differentUser' => true], false],
    'inactive record created while applying an entry draft' => [['creatingUser' => false], false],
    'group removed in an earlier save' => [['groupsBefore' => [(object) ['id' => 9]], 'priorSave' => true], false],
    'direct permission removed in an earlier save' => [['existingPermissions' => ['accessSiteWhenSystemIsOff'], 'priorSave' => true], false],
    'blank save followed by invitation' => [['priorSave' => true], true],
    'invitation retried without membership' => [['retry' => true], true],
    'invited new editor without groups' => [[], true],
    'non-CP request' => [['cp' => false], false],
    'plain Save without activation email (guest/customer record)' => [['sendActivationEmail' => null], false],
    'username-less guest/customer record' => [['username' => null], false],
    'cannot register users' => [['register' => false], false],
    'cannot moderate users' => [['moderate' => false], false],
    'cannot assign editor group' => [['assign' => false], false],
    'session not elevated' => [['elevated' => false], false],
    'already credentialed user' => [['credentialed' => true], false],
    'explicitly marked admin' => [['admin' => true], false],
    'explicitly assigned another group' => [['groupsAfter' => [(object) ['id' => 4]]], false],
    'explicitly assigned direct permissions' => [['postedPermissions' => ['accessSiteWhenSystemIsOff']], false],
    'already has direct permissions omitted by delta save' => [['postedPermissions' => null, 'existingPermissions' => ['accessSiteWhenSystemIsOff']], false],
    'last direct permission cleared while inviting' => [['existingPermissions' => ['accessSiteWhenSystemIsOff'], 'postedPermissions' => ''], false],
    'existing groups intentionally removed before invite' => [['groupsBefore' => [(object) ['id' => 9]], 'groupsAfter' => []], false],
    'previously logged-in deactivated user' => [['lastLoginDate' => new DateTime('2026-01-01')], false],
]);

it('checks existing direct permissions even when userPermissions has not been instantiated yet', function () {
    $actor = $this->createStub(User::class);
    $actor->method('can')->willReturnMap([
        ['registerUsers', true],
        ['moderateUsers', true],
        ['assignUserGroup:editor-uid', true],
    ]);

    $editorGroup = $this->createStub(UserGroup::class);
    $editorGroup->id = 9;
    $editorGroup->uid = 'editor-uid';

    $groups = $this->createStub(UserGroups::class);
    $groups->method('getGroupByHandle')->willReturn($editorGroup);

    $session = $this->createStub(craft\web\User::class);
    $session->method('getIdentity')->willReturn($actor);
    $session->method('getHasElevatedSession')->willReturn(true);

    $users = $this->createMock(Users::class);
    $users->expects($this->never())->method('assignUserToGroups');

    $userPermissions = $this->createMock(UserPermissions::class);
    $userPermissions->expects($this->once())
        ->method('getPermissionsByUserId')
        ->with(71)
        ->willReturn(['accessSiteWhenSystemIsOff']);

    $request = $this->createStub(Request::class);
    $request->method('getIsCpRequest')->willReturn(true);
    $request->method('getBodyParam')->willReturnMap([
        ['sendActivationEmail', null, '1'],
        ['permissions', null, null],
    ]);

    Craft::$app = (new ReflectionClass(craft\web\Application::class))->newInstanceWithoutConstructor();
    Craft::$app->setComponents([
        'cache' => new ArrayCache,
        'request' => $request,
        'user' => $session,
        'users' => $users,
        'userGroups' => $groups,
        'userPermissions' => $userPermissions,
    ]);
    // Intentionally do NOT call Craft::$app->getUserPermissions() beforehand, mirroring
    // an admin delta save where permissions were omitted and User::can() short-circuited.
    expect(Craft::$app->has('userPermissions', true))->toBeFalse();

    $user = $this->createStub(User::class);
    $user->id = 71;
    $user->uid = 'new-user-uid';
    $user->username = 'colleague@example.com';
    $user->email = 'colleague@example.com';
    $user->admin = false;
    $user->lastLoginDate = null;
    $user->method('getIsCredentialed')->willReturn(false);
    $user->method('getGroups')->willReturn([]);

    (new MakeUsersEditors)->attachEventHandlers();

    saveInactiveCpUser($user);
    expect(Craft::$app->has('userPermissions', true))->toBeFalse();

    $controller = (new ReflectionClass(UsersController::class))->newInstanceWithoutConstructor();
    Event::trigger($controller, UsersController::EVENT_BEFORE_ASSIGN_GROUPS_AND_PERMISSIONS, new UserEvent(['user' => $user]));
    Event::trigger($controller, UsersController::EVENT_AFTER_ASSIGN_GROUPS_AND_PERMISSIONS, new UserEvent(['user' => $user]));
});
