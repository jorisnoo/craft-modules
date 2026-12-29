<?php

use craft\elements\Asset;
use craft\i18n\I18N;
use craft\imagetransforms\FallbackTransformer;
use craft\models\ImageTransform;
use craft\models\Volume;
use craft\models\VolumeFolder;
use craft\services\Assets;
use craft\services\Elements;
use craft\services\Images;
use craft\web\Application;
use craft\web\User as WebUser;
use craft\web\View;
use Noo\CraftModules\fieldlayoutelements\FocalPointUiElement;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__).'/vendor/yiisoft/yii2/Yii.php';
require_once dirname(__DIR__).'/vendor/craftcms/cms/src/Craft.php';

it('requests an uncropped JPEG for an image in a private volume and handles unsupported drivers', function (bool $supported) {
    $previous = Craft::$app;
    Craft::$app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
    $images = $this->createStub(Images::class);
    $images->method('getSupportedImageFormats')->willReturn($supported ? ['heic'] : ['jpeg']);
    Craft::$app->set('images', $images);
    $asset = $this->createMock(Asset::class);
    $asset->kind = Asset::KIND_IMAGE;
    $asset->method('getExtension')->willReturn('heic');
    $asset->expects($supported ? $this->exactly(2) : $this->never())->method('getUrl')->willReturnCallback(static function (ImageTransform $transform) {
        expect([$transform->mode, $transform->width, $transform->height, $transform->format, $transform->upscale])->toBe(['fit', 1200, 1200, 'jpg', false]);

        return $transform->transformer === FallbackTransformer::class ? '/private-preview.jpg' : null;
    });
    try {
        $preview = (new ReflectionMethod(FocalPointUiElement::class, 'resolveThumbnailUrl'))->invoke(null, $asset);
        expect($preview)->toBe($supported ? '/private-preview.jpg' : null);
    } finally {
        Craft::$app = $previous;
    }
})->with([true, false]);

it('flushes pending focal point changes on Done and before asset form submission', function () {
    $previous = Craft::$app;
    $app = $this->createStub(Application::class);
    $app->language = 'en-US';
    $app->method('getIsMultiSite')->willReturn(false);

    $i18n = $this->createStub(I18N::class);
    $i18n->method('translate')->willReturnCallback(static fn (string $category, string $message): string => $message);
    $app->method('getI18n')->willReturn($i18n);

    $images = $this->createStub(Images::class);
    $images->method('getSupportedImageFormats')->willReturn(['jpg', 'jpeg']);
    $app->method('getImages')->willReturn($images);

    $elements = $this->createStub(Elements::class);
    $elements->method('canSave')->willReturn(true);
    $app->method('getElements')->willReturn($elements);

    $userSession = $this->createStub(WebUser::class);
    $userSession->method('getId')->willReturn(10);
    $userSession->method('checkPermission')->willReturnCallback(
        static fn (string $permission): bool => $permission === 'editImages:volume-uid-1'
    );
    $app->method('getUser')->willReturn($userSession);

    $registeredJs = [];
    $view = $this->createStub(View::class);
    $view->method('namespaceInputId')->willReturnCallback(static fn (string $id): string => $id);
    $view->method('registerJs')->willReturnCallback(static function (string $js) use (&$registeredJs): void {
        $registeredJs[] = $js;
    });
    $app->method('getView')->willReturn($view);

    Craft::$app = $app;

    $volume = $this->createStub(Volume::class);
    $volume->uid = 'volume-uid-1';

    $asset = $this->createStub(Asset::class);
    $asset->kind = Asset::KIND_IMAGE;
    $asset->mimeType = 'image/jpeg';
    $asset->uid = 'asset-uid-123';
    $asset->uploaderId = 10;
    $asset->method('getVolumeId')->willReturn(1);
    $asset->method('getVolume')->willReturn($volume);
    $asset->method('getExtension')->willReturn('jpg');
    $asset->method('getUrl')->willReturn('/preview.jpg');
    $asset->method('getFocalPoint')->willReturn(['x' => 0.5, 'y' => 0.5]);
    $asset->method('getHasFocalPoint')->willReturn(false);

    try {
        $html = (new FocalPointUiElement)->formHtml($asset);
    } finally {
        Craft::$app = $previous;
    }

    expect($html)->not->toBeNull();
    expect($registeredJs)->toHaveCount(1);

    preg_match('/id="(focal-reveal-\d+)"/', $html, $revealMatch);
    preg_match('/id="(focal-panel-\d+)"/', $html, $panelMatch);
    preg_match('/id="(focal-point-\d+)"/', $html, $containerMatch);
    preg_match('/id="(focal-toggle-\d+)"/', $html, $toggleMatch);

    expect($revealMatch[1] ?? null)->not->toBeNull();
    expect($panelMatch[1] ?? null)->not->toBeNull();
    expect($containerMatch[1] ?? null)->not->toBeNull();
    expect($toggleMatch[1] ?? null)->not->toBeNull();

    $payload = json_encode([
        'focalPointJsPath' => dirname(__DIR__).'/vendor/craftcms/cms/src/web/assets/focalpoint/dist/FocalPoint.js',
        'widgetJs' => $registeredJs[0],
        'ids' => [
            'revealId' => $revealMatch[1],
            'panelId' => $panelMatch[1],
            'containerId' => $containerMatch[1],
            'toggleId' => $toggleMatch[1],
        ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process(['node', __DIR__.'/Support/focal-point-harness.mjs']);
    $process->setInput($payload);
    $process->setTimeout(30);
    $process->mustRun();

    expect(trim($process->getOutput()))->toBe('ALL_FOCAL_POINT_SCENARIOS_PASSED');
});

it('renders the focal point picker only when the user has Craft image-editing permission for the asset', function (
    ?int $volumeId,
    ?int $folderId,
    int $uploaderId,
    array $grantedPermissions,
    bool $expectedRendered,
) {
    $previous = Craft::$app;
    $app = $this->createStub(Application::class);
    $app->language = 'en-US';
    $app->method('getIsMultiSite')->willReturn(false);

    $i18n = $this->createStub(I18N::class);
    $i18n->method('translate')->willReturnCallback(static fn (string $category, string $message): string => $message);
    $app->method('getI18n')->willReturn($i18n);

    $images = $this->createStub(Images::class);
    $images->method('getSupportedImageFormats')->willReturn(['jpg', 'jpeg']);
    $app->method('getImages')->willReturn($images);

    $elements = $this->createStub(Elements::class);
    $elements->method('canSave')->willReturn(true);
    $app->method('getElements')->willReturn($elements);

    $tempFolder = new VolumeFolder;
    $tempFolder->id = 99;
    $assetsService = $this->createStub(Assets::class);
    $assetsService->method('getUserTemporaryUploadFolder')->willReturn($tempFolder);
    $app->method('getAssets')->willReturn($assetsService);

    $userSession = $this->createStub(WebUser::class);
    $userSession->method('getId')->willReturn(10);
    $userSession->method('checkPermission')->willReturnCallback(
        static fn (string $permission): bool => in_array($permission, $grantedPermissions, true)
    );
    $app->method('getUser')->willReturn($userSession);

    $registeredJs = [];
    $view = $this->createStub(View::class);
    $view->method('namespaceInputId')->willReturnCallback(static fn (string $id): string => $id);
    $view->method('registerJs')->willReturnCallback(static function (string $js) use (&$registeredJs): void {
        $registeredJs[] = $js;
    });
    $app->method('getView')->willReturn($view);

    Craft::$app = $app;

    $volume = $this->createStub(Volume::class);
    $volume->uid = $volumeId !== null ? 'volume-uid-1' : 'temp-volume-uid';

    $asset = $this->createStub(Asset::class);
    $asset->kind = Asset::KIND_IMAGE;
    $asset->mimeType = 'image/jpeg';
    $asset->uid = 'asset-uid-123';
    $asset->folderId = $folderId;
    $asset->uploaderId = $uploaderId;
    $asset->method('getVolumeId')->willReturn($volumeId);
    $asset->method('getVolume')->willReturn($volume);
    $asset->method('getExtension')->willReturn('jpg');
    $asset->method('getUrl')->willReturn('/preview.jpg');
    $asset->method('getFocalPoint')->willReturn(['x' => 0.5, 'y' => 0.5]);
    $asset->method('getHasFocalPoint')->willReturn(false);

    try {
        $html = (new FocalPointUiElement)->formHtml($asset);
    } finally {
        Craft::$app = $previous;
    }

    if ($expectedRendered) {
        expect($html)->not->toBeNull();
        expect($registeredJs)->toHaveCount(1);
    } else {
        expect($html)->toBeNull();
        expect($registeredJs)->toBeEmpty();
    }
})->with([
    'own volume asset without editImages' => [1, 5, 10, [], false],
    'own volume asset with editImages' => [1, 5, 10, ['editImages:volume-uid-1'], true],
    'peer volume asset without editPeerImages' => [1, 5, 20, ['editImages:volume-uid-1'], false],
    'peer volume asset without editImages' => [1, 5, 20, ['editPeerImages:volume-uid-1'], false],
    'peer volume asset with editImages and editPeerImages' => [1, 5, 20, ['editImages:volume-uid-1', 'editPeerImages:volume-uid-1'], true],
    'own temporary upload folder without volume permissions' => [null, 99, 10, [], true],
    'other temporary folder without temp volume editImages' => [null, 88, 20, [], false],
]);
