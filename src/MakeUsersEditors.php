<?php

namespace Noo\CraftModules;

use Craft;
use craft\base\Element;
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

        /** @var array<int, bool> $hadAccessBeforeSave */
        $hadAccessBeforeSave = [];

        Event::on(
            User::class,
            Element::EVENT_AFTER_SAVE,
            static function (ModelEvent $event): void {
                /** @var User $user */
                $user = $event->sender;

                if (! $user->firstSave || $user->propagating || $user->resaving) {
                    return;
                }

                if (! $user->getIsCredentialed() || ElementHelper::isDraftOrRevision($user)) {
                    return;
                }

                self::assignEditorGroup($user);
            }
        );

        Event::on(
            UsersController::class,
            UsersController::EVENT_BEFORE_ASSIGN_GROUPS_AND_PERMISSIONS,
            static function (UserEvent $event) use (&$hadAccessBeforeSave): void {
                $user = $event->user;
                if ($user->id !== null) {
                    $hadAccessBeforeSave[$user->id] = self::hasAccess($user);
                }
            }
        );

        Event::on(
            UsersController::class,
            UsersController::EVENT_AFTER_ASSIGN_GROUPS_AND_PERMISSIONS,
            static function (UserEvent $event) use (&$hadAccessBeforeSave): void {
                $user = $event->user;
                $hadAccess = $user->id !== null && ($hadAccessBeforeSave[$user->id] ?? false);
                if ($user->id !== null) {
                    unset($hadAccessBeforeSave[$user->id]);
                }

                if ($user->id === null || $user->getIsCredentialed() || ElementHelper::isDraftOrRevision($user)) {
                    return;
                }

                if ($user->admin || $user->lastLoginDate !== null || ! $user->username || ! $user->email) {
                    return;
                }

                if ($hadAccess || self::hasAccess($user)) {
                    return;
                }

                $request = Craft::$app->getRequest();
                if (! $request->getBodyParam('sendActivationEmail')) {
                    return;
                }

                $postedPermissions = array_filter(
                    (array) $request->getBodyParam('permissions'),
                    static fn ($permission): bool => is_string($permission) && $permission !== ''
                );
                if ($postedPermissions !== []) {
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
