<?php

namespace Noo\CraftModules;

use Craft;
use craft\queue\Queue;
use Noo\CraftTwigHelpers\TwigHelpers;
use webhubworks\ohdear\health\jobs\QueueHealthJob;
use yii\base\Event;
use yii\base\Module;
use yii\queue\ExecEvent;

class CraftModules extends Module
{
    public function init(): void
    {
        Craft::setAlias('@Noo/CraftModules', __DIR__);

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerNamespace = 'Noo\\CraftModules\\console\\controllers';
        }

        parent::init();

        Craft::$app->setModules([
            'craft-sitemap' => \Noo\CraftSitemap\Module::class,
            'remote-sync' => \Noo\CraftRemoteSync\Module::class,
            'twig-helpers' => TwigHelpers::class,
        ]);
        Craft::$app->getModule('craft-sitemap');
        Craft::$app->getModule('remote-sync');
        Craft::$app->getModule('twig-helpers');

        // Registered on craft\queue\Queue, it runs before handlers on yii\queue\Queue such as Craft Flare's.
        Event::on(Queue::class, Queue::EVENT_AFTER_ERROR, [RetryInterruptedQueueJobs::class, 'handle']);

        if (class_exists(QueueHealthJob::class)) {
            Event::on(
                Queue::class,
                Queue::EVENT_AFTER_ERROR,
                function (ExecEvent $event) {
                    if ($event->job instanceof QueueHealthJob) {
                        Craft::$app->getQueue()->release($event->id);
                    }
                }
            );
        }

        Craft::$app->onInit(function () {
            $modules = [
                new AnalyticsNavLink,
                new CpCss,
                new CpNavItems,
                new EnvironmentIndicator,
                new FlareExceptionFilter,
                new FlareLogs,
                new FocalPointPicker,
                new HideSlugWithoutUri,
                new MakeUsersEditors,
                new RedirectDashboard,
                new TextSnippetTwigFunction,
            ];

            foreach ($modules as $module) {
                $module->attachEventHandlers();
            }
        });
    }
}
