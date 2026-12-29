<?php

use craft\elements\Asset;
use craft\i18n\I18N;
use craft\imagetransforms\FallbackTransformer;
use craft\models\ImageTransform;
use craft\services\Elements;
use craft\services\Images;
use craft\web\Application;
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

    $registeredJs = [];
    $view = $this->createStub(View::class);
    $view->method('namespaceInputId')->willReturnCallback(static fn (string $id): string => $id);
    $view->method('registerJs')->willReturnCallback(static function (string $js) use (&$registeredJs): void {
        $registeredJs[] = $js;
    });
    $app->method('getView')->willReturn($view);

    Craft::$app = $app;

    $asset = $this->createStub(Asset::class);
    $asset->kind = Asset::KIND_IMAGE;
    $asset->mimeType = 'image/jpeg';
    $asset->uid = 'asset-uid-123';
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
