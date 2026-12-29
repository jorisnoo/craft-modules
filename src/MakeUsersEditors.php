<?php

namespace Noo\CraftModules;

use Craft;
use craft\base\Element;
use craft\controllers\ElementsController;
use craft\controllers\UsersController;
use craft\elements\User;
use craft\events\ModelEvent;
use craft\events\UserEvent;
use craft\helpers\ElementHelper;
use craft\models\UserGroup;
use yii\base\Event;

class MakeUsersEditors extends BaseModule
{
    public function attachEventHandlers(): void
    {
        if (! Craft::$app->getRequest()->getIsCpRequest()) {
            return;
        }

        Event::on(
            User::class,
            Element::EVENT_AFTER_SAVE,
            static function (ModelEvent $event): void {
                /** @var User $user */
                $user = $event->sender;

                if (! $user->firstSave || $user->propagating || $user->resaving) {
                    return;
                }

                if (ElementHelper::isDraftOrRevision($user)) {
                    return;
                }

                if ($user->getIsCredentialed()) {
                    self::assignEditorGroup($user);

                    return;
                }

                // Only "Create and set permissions" should carry a default across the redirect.
                $controller = Craft::$app->controller;
                if (
                    ! $controller instanceof ElementsController ||
                    $controller->action?->id !== 'apply-draft' ||
                    $controller->element !== $user
                ) {
                    return;
                }

                if ($user->id !== null && $user->uid && $user->username && $user->email && ! $user->admin) {
                    Craft::$app->getCache()->set(
                        [self::class, $user->uid],
                        true,
                        Craft::$app->getUser()->authTimeout ?? 3600,
                    );
                }
            }
        );

        Event::on(
            UsersController::class,
            UsersController::EVENT_BEFORE_ASSIGN_GROUPS_AND_PERMISSIONS,
            static function (UserEvent $event): void {
                $user = $event->user;

                // Craft can remove the last group or direct permission before the after-event.
                if (self::hasPendingInvitation($user) && self::hasAccess($user)) {
                    Craft::$app->getCache()->delete([self::class, $user->uid]);
                }
            }
        );

        Event::on(
            UsersController::class,
            UsersController::EVENT_AFTER_ASSIGN_GROUPS_AND_PERMISSIONS,
            static function (UserEvent $event): void {
                $user = $event->user;
                if (! self::hasPendingInvitation($user)) {
                    return;
                }

                $request = Craft::$app->getRequest();
                $send = $request->getBodyParam('sendActivationEmail');
                $postedPermissions = array_filter(
                    (array) $request->getBodyParam('permissions'),
                    static fn ($permission): bool => is_string($permission) && $permission !== ''
                );
                if ($user->admin || $postedPermissions !== [] || self::hasAccess($user)) {
                    Craft::$app->getCache()->delete([self::class, $user->uid]);

                    return;
                }

                // Leave a blank save pending, but consume an invitation before assigning access.
                if (! $send || ! Craft::$app->getCache()->delete([self::class, $user->uid])) {
                    return;
                }

                if ($user->getIsCredentialed() || ElementHelper::isDraftOrRevision($user)) {
                    return;
                }

                if ($user->lastLoginDate !== null || ! $user->username || ! $user->email) {
                    return;
                }

                $actor = Craft::$app->getUser()->getIdentity();
                if (! $actor?->can('moderateUsers')) {
                    return;
                }

                self::assignEditorGroup($user);
            }
        );
    }

    private static function hasPendingInvitation(User $user): bool
    {
        return $user->id !== null && $user->uid !== null &&
            Craft::$app->getCache()->get([self::class, $user->uid]) === true;
    }

    private static function hasAccess(User $user): bool
    {
        return $user->getGroups() !== [] ||
            (Craft::$app->has('userPermissions') && Craft::$app->getUserPermissions()->getPermissionsByUserId($user->id) !== []);
    }

    private static function assignEditorGroup(User $user): void
    {
        if ($user->id === null) {
            return;
        }

        $session = Craft::$app->getUser();
        $actor = $session->getIdentity();
        if (! $actor?->can('registerUsers') || ! $session->getHasElevatedSession()) {
            return;
        }

        $group = Craft::$app->getUserGroups()->getGroupByHandle('editor');
        if (! $group instanceof UserGroup || ! $actor->can("assignUserGroup:$group->uid")) {
            return;
        }

        $groups = $user->getGroups();
        $groupIds = array_map(fn ($g) => $g->id, $groups);
        if (in_array($group->id, $groupIds, false)) {
            return;
        }

        $groupIds[] = $group->id;
        Craft::$app->getUsers()->assignUserToGroups($user->id, $groupIds);

        $groups[] = $group;
        $user->setGroups($groups);

        if (Craft::$app->has('userPermissions', true)) {
            Craft::$app->getUserPermissions()->reset();
        }
    }
}
