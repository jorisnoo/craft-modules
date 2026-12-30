<?php

namespace Noo\CraftModules;

use craft\helpers\App;
use craft\web\Application;
use craft\web\Request;
use craft\web\Response;
use Noo\CraftModules\formie\CheckRun;
use verbb\formie\fields\Payment;
use verbb\formie\Formie;
use verbb\formie\helpers\SiteHelper;
use verbb\formie\services\SubmissionDispatches;
use yii\base\BaseObject;
use yii\base\BootstrapInterface;
use yii\web\Cookie;
use yii\web\ForbiddenHttpException;

/** Explicit web bootstrap for single-request Formie 4.6 visitor submissions. */
final class FormieChecks extends BaseObject implements BootstrapInterface
{
    public const HEADER = 'X-Synthetic-Check';

    public const RESULT = 'X-Synthetic-Check-Result';

    private const COOKIE = 'noo_formie_check';

    /** @var array<string, array<string, string>> Craft site handle => absolute URL path => form handle */
    public array $forms = [];

    public function bootstrap($app): void
    {
        if (! $app instanceof Application) {
            return;
        }

        $request = $app->getRequest();
        $headers = $request->getHeaders();
        // A corrupted or expired cookie must still prevent a headerless POST going live.
        $markedPost = isset($_COOKIE[self::COOKIE]) && $request->getIsPost();
        if (! $headers->has(self::HEADER) && ! $markedPost) {
            return;
        }

        // Keep the presence check used by site analytics, without passing the secret on to handlers.
        $values = $headers->get(self::HEADER, [], false);
        $headers->set(self::HEADER, '[redacted]');
        unset($_SERVER['HTTP_X_SYNTHETIC_CHECK']);
        $token = App::env('SYNTHETIC_CHECK_TOKEN');
        $valid = is_string($token) && trim($token) !== '' && count($values) === 1
            && is_string($values[0]) && hash_equals($token, $values[0]);

        $app->on(Application::EVENT_BEFORE_REQUEST, function () use ($app, $request, $valid) {
            $response = $app->getResponse();
            $response->getHeaders()->set('Cache-Control', 'private, no-store');
            $response->getHeaders()->set(self::RESULT, 'rejected');

            if (! $valid
                || ! $request->enableCookieValidation
                || ! $request->getIsSiteRequest()
                || ! $app->getPlugins()->isPluginEnabled('formie')
                || ! class_exists(SubmissionDispatches::class)
            ) {
                throw new ForbiddenHttpException;
            }

            $this->authorize($app, $request, $response);
        });
    }

    private function authorize(Application $app, Request $request, Response $response): void
    {
        $site = $app->getSites()->getCurrentSite();
        $path = parse_url($request->getUrl(), PHP_URL_PATH);
        $handle = $this->forms[$site->handle][$path] ?? null;
        if (! is_string($handle) || $handle === '') {
            throw new ForbiddenHttpException;
        }

        $form = Formie::$plugin->getForms()->getFormByHandle($handle, $site->id);
        if (! $form || $form->handle !== $handle || $form->siteId !== $site->id) {
            throw new ForbiddenHttpException;
        }
        foreach ($form->getFieldsRecursively() as $field) {
            if ($field instanceof Payment) {
                throw new ForbiddenHttpException;
            }
        }

        // A signed session cookie independently marks this browser if a proxy drops the POST header.
        $target = [$site->id, $path, $form->id];
        if ($request->getIsGet() && ! $request->getIsActionRequest()) {
            $response->getCookies()->add(new Cookie([
                'name' => self::COOKIE,
                'value' => [$target, time() + 600],
                'httpOnly' => true,
                'secure' => $request->getIsSecureConnection(),
                'sameSite' => Cookie::SAME_SITE_STRICT,
            ]));
            $response->on(Response::EVENT_BEFORE_SEND, static function () use ($response) {
                $response->getHeaders()->set('Cache-Control', 'private, no-store');
                if ($response->getIsOk()) {
                    $response->getHeaders()->set(self::RESULT, 'accepted');
                }
            });

            return;
        }

        $cookie = $request->getCookies()->getValue(self::COOKIE);
        if (! $request->getIsPost()
            || ($cookie[0] ?? null) !== $target
            || ($cookie[1] ?? 0) < time()
            || $request->getActionSegments() !== ['formie', 'submissions', 'submit']
            || $request->getBodyParam('handle') !== $handle
            || SiteHelper::resolveSiteIdFromRequest($site->id) !== $site->id
        ) {
            throw new ForbiddenHttpException;
        }

        (new CheckRun)->start($app, $form);
    }
}
