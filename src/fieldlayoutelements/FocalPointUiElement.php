<?php

namespace Noo\CraftModules\fieldlayoutelements;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\fieldlayoutelements\BaseUiElement;
use craft\helpers\Cp;
use craft\helpers\Html;
use craft\helpers\Image;
use craft\helpers\Json;
use craft\imagetransforms\FallbackTransformer;
use craft\models\ImageTransform;
use craft\web\assets\focalpoint\FocalPointAsset;
use Throwable;

class FocalPointUiElement extends BaseUiElement
{
    public string $label = '';

    public string $instructions = '';

    protected function selectorLabel(): string
    {
        $label = trim($this->label);

        return $label !== '' ? $label : Craft::t('app', 'Focal Point');
    }

    protected function selectorIcon(): ?string
    {
        return 'crosshairs';
    }

    public function hasSettings(): bool
    {
        return true;
    }

    protected function settingsHtml(): ?string
    {
        return
            Cp::textFieldHtml([
                'label' => Craft::t('app', 'Label'),
                'instructions' => Craft::t('app', 'Heading shown above the focal point picker. Defaults to "Focal Point".'),
                'id' => 'label',
                'name' => 'label',
                'value' => $this->label,
            ]).
            Cp::textareaFieldHtml([
                'label' => Craft::t('app', 'Instructions'),
                'instructions' => Craft::t('app', 'Optional helper text shown below the label.'),
                'class' => ['nicetext'],
                'id' => 'instructions',
                'name' => 'instructions',
                'value' => $this->instructions,
            ]);
    }

    public function formHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if (! $element instanceof Asset) {
            return null;
        }

        if (! in_array($element->kind, [Asset::KIND_IMAGE, Asset::KIND_VIDEO], true)) {
            return null;
        }

        if ($element->mimeType === 'image/svg+xml') {
            return null;
        }

        $thumbnailUrl = self::resolveThumbnailUrl($element);

        if (! $thumbnailUrl) {
            return Html::tag('div', Html::tag('p', Craft::t('app', 'No preview available to set a focal point on.'), [
                'class' => 'light',
            ]), $this->containerAttributes($element, $static));
        }

        if (! Craft::$app->getElements()->canSave($element) || ! self::canEditFocalPoint($element)) {
            return null;
        }

        $view = Craft::$app->getView();
        $view->registerAssetBundle(FocalPointAsset::class);
        $view->registerTranslations('app', [
            'Enable focal point',
            'Disable focal point',
            'Saved',
            'Saving…',
        ]);

        $containerId = sprintf('focal-point-%s', mt_rand());
        $toggleId = sprintf('focal-toggle-%s', mt_rand());
        $revealId = sprintf('focal-reveal-%s', mt_rand());
        $panelId = sprintf('focal-panel-%s', mt_rand());
        $namespacedContainerId = $view->namespaceInputId($containerId);
        $namespacedToggleId = $view->namespaceInputId($toggleId);
        $namespacedRevealId = $view->namespaceInputId($revealId);
        $namespacedPanelId = $view->namespaceInputId($panelId);

        $focal = implode(';', $element->getFocalPoint());
        $hasFocal = $element->getHasFocalPoint();
        $openLabel = Craft::t('app', 'Set focal point');
        $editLabel = Craft::t('app', 'Edit focal point');
        $closeLabel = Craft::t('app', 'Done');
        $revealLabel = $hasFocal ? $editLabel : $openLabel;
        $openLabelJs = Json::encode($openLabel);
        $editLabelJs = Json::encode($editLabel);
        $closeLabelJs = Json::encode($closeLabel);
        $hasFocalJs = Json::encode($hasFocal);
        $unavailableJs = Json::encode(Craft::t('app', 'No preview available to set a focal point on.'));
        $saveErrorJs = Json::encode(Craft::t('app', 'Couldn’t save focal point.'));

        $view->registerCss(<<<'CSS'
            [data-focal-ui-element] .button-fade .buttons { opacity: 1; }
            [data-focal-ui-element] .asset-image-preview { max-width: 100%; }
            [data-focal-ui-element] [data-focal-panel][hidden] { display: none; }
            [data-focal-ui-element] [data-focal-panel] { margin-top: 8px; }
        CSS);

        $view->registerJs(<<<JS
            (() => {
                const \$reveal = $('#$namespacedRevealId');
                const \$panel = $('#$namespacedPanelId');
                const \$container = $('#$namespacedContainerId');
                const \$toggle = $('#$namespacedToggleId');
                if (!\$reveal.length || !\$panel.length || !\$container.length || !\$toggle.length) {
                    return;
                }
                if (typeof Craft === 'undefined' || typeof Craft.FocalPoint === 'undefined') {
                    return;
                }
                const openLabel = $openLabelJs;
                const editLabel = $editLabelJs;
                const closeLabel = $closeLabelJs;
                const saveErrorLabel = $saveErrorJs;
                let hasFocal = $hasFocalJs;
                let initialized = false;
                let fp = null;
                let pendingSave = false;
                let savePromise = null;
                let waitingToSubmit = false;
                let bypassSubmit = false;

                const isConnected = () => !\$container[0] || !document || typeof document.contains !== 'function' || document.contains(\$container[0]);

                const reportError = (error) => {
                    console.error('[focal-point] save failed', error);
                    if (Craft.cp && typeof Craft.cp.displayError === 'function') {
                        Craft.cp.displayError(saveErrorLabel);
                    }
                };

                const hasPendingOrSaving = () => Boolean(fp && (pendingSave || savePromise));

                const flush = () => {
                    if (!fp) {
                        return Promise.resolve();
                    }
                    fp.dragging = false;
                    if (savePromise) {
                        return savePromise;
                    }
                    if (pendingSave) {
                        return fp.storeFocalPosition();
                    }
                    return Promise.resolve();
                };

                const init = () => {
                    if (initialized) return;
                    initialized = true;
                    try {
                        fp = new Craft.FocalPoint(\$container, \$toggle, true);
                        fp.visible = true;
                        fp.renderFocal();

                        fp.debouncedSave = function () {
                            if (this.saving) {
                                return;
                            }
                            pendingSave = true;
                            clearTimeout(this.debounceTimer);
                            this.debounceTimer = window.setTimeout(() => {
                                this.debounceTimer = null;
                                this.storeFocalPosition().catch(reportError);
                            }, this.debounceTimeout);
                        };

                        fp.storeFocalPosition = function () {
                            if (savePromise) {
                                return savePromise;
                            }
                            clearTimeout(this.debounceTimer);
                            this.debounceTimer = null;
                            pendingSave = false;
                            this.saving = true;
                            this.renderButton();
                            if (Craft.cp && typeof Craft.cp.announce === 'function') {
                                Craft.cp.announce(Craft.t('app', 'Saving...'));
                            }
                            const data = {
                                assetUid: this.assetUid,
                                focal: (this.visible ? this.focalPos : [0.5, 0.5]).join(';'),
                                focalEnabled: this.visible,
                            };
                            this.\$button.parents('.buttons').css({ opacity: 1 });
                            let rawRequest;
                            try {
                                rawRequest = Craft.sendActionRequest('POST', 'assets/update-focal-position', {
                                    data,
                                });
                            } catch (error) {
                                rawRequest = Promise.reject(error);
                            }
                            const request = Promise.resolve(rawRequest).then(
                                (response) => {
                                    this.saving = false;
                                    this.shouldSave = false;
                                    savePromise = null;
                                    this.\$button.parents('.buttons').css({ opacity: '' });
                                    this.renderButton();
                                    if (Craft.cp && typeof Craft.cp.announce === 'function') {
                                        Craft.cp.announce(Craft.t('app', 'Saved'));
                                    }
                                    if (Craft.Preview && typeof Craft.Preview.refresh === 'function') {
                                        Craft.Preview.refresh();
                                    }
                                    return response;
                                },
                                (error) => {
                                    this.saving = false;
                                    pendingSave = true;
                                    savePromise = null;
                                    this.\$button.parents('.buttons').css({ opacity: '' });
                                    this.renderButton();
                                    throw error;
                                }
                            );
                            savePromise = request;
                            return request;
                        };
                    } catch (e) {
                        console.error('[focal-point] init failed', e);
                    }
                };
                const open = () => {
                    \$panel.prop('hidden', false);
                    \$reveal.text(closeLabel);
                    const \$img = \$container.find('img');
                    // Set the src on first reveal so we don't load the image
                    // for users who never open the picker.
                    if (!\$img.attr('src') && \$img.attr('data-src')) {
                        \$img.one('load', init).one('error', () => {
                            \$panel.text($unavailableJs);
                        });
                        \$img.attr('src', \$img.attr('data-src'));
                    }
                    if (\$img[0] && \$img[0].complete && \$img[0].naturalWidth > 0) {
                        init();
                    }
                };
                const close = () => {
                    \$panel.prop('hidden', true);
                    if (fp) {
                        hasFocal = fp.visible && !fp.isCentered();
                        flush().catch(reportError);
                    }
                    \$reveal.text(hasFocal ? editLabel : openLabel);
                };
                \$reveal.on('click', (e) => {
                    e.preventDefault();
                    if (\$panel.prop('hidden')) {
                        open();
                    } else {
                        close();
                    }
                });

                const \$form = \$container.closest('form');
                const slideout = \$form.length ? (\$form.data('cpScreen') || \$form.data('slideout') || null) : null;
                const isSlideoutClosed = () => Boolean(slideout && slideout.isOpen === false);
                if (\$form.length) {
                    const resubmit = (ev) => {
                        bypassSubmit = true;
                        try {
                            const formEl = \$form[0];
                            if (ev.originalEvent) {
                                const submitter = ev.originalEvent.submitter || null;
                                if (formEl && typeof formEl.requestSubmit === 'function') {
                                    const canUseSubmitter = submitter
                                        && submitter.form === formEl
                                        && !submitter.disabled
                                        && (!document || typeof document.contains !== 'function' || document.contains(submitter));
                                    if (canUseSubmitter) {
                                        formEl.requestSubmit(submitter);
                                    } else {
                                        formEl.requestSubmit();
                                    }
                                    return;
                                }
                                \$form.trigger('submit');
                                return;
                            }
                            const nextEv = $.Event('submit');
                            const baseKeys = new Set(Object.keys($.Event('submit')));
                            const ignoredKeys = new Set([
                                'originalEvent',
                                'handleObj',
                                'delegateTarget',
                                'currentTarget',
                                'target',
                                'rnamespace',
                            ]);
                            for (const key of Object.keys(ev)) {
                                if (!baseKeys.has(key) && !ignoredKeys.has(key)) {
                                    nextEv[key] = ev[key];
                                }
                            }
                            \$form.trigger(nextEv);
                        } finally {
                            bypassSubmit = false;
                        }
                    };

                    const handleFormSubmit = (ev) => {
                        if (!isConnected()) {
                            \$form.off('submit', handleFormSubmit);
                            return;
                        }
                        if (isSlideoutClosed()) {
                            return;
                        }
                        if (bypassSubmit) {
                            bypassSubmit = false;
                            return;
                        }
                        if (waitingToSubmit) {
                            ev.preventDefault();
                            ev.stopPropagation();
                            ev.stopImmediatePropagation();
                            return;
                        }
                        if (!hasPendingOrSaving()) {
                            return;
                        }
                        ev.preventDefault();
                        ev.stopPropagation();
                        ev.stopImmediatePropagation();
                        waitingToSubmit = true;
                        flush().then(
                            () => {
                                waitingToSubmit = false;
                                if (!isConnected() || isSlideoutClosed()) {
                                    return;
                                }
                                resubmit(ev);
                            },
                            (error) => {
                                waitingToSubmit = false;
                                if (!isConnected() || isSlideoutClosed()) {
                                    return;
                                }
                                reportError(error);
                            }
                        );
                    };

                    \$form.on('submit.focalPoint', handleFormSubmit);
                    const submitHandlers = $._data && \$form[0] ? $._data(\$form[0], 'events')?.submit : null;
                    if (Array.isArray(submitHandlers)) {
                        const directStart = submitHandlers.delegateCount || 0;
                        if (submitHandlers.length > directStart + 1) {
                            submitHandlers.splice(directStart, 0, submitHandlers.pop());
                        }
                    }

                    if (slideout && slideout.settings && typeof slideout.settings.onBeforeSubmit === 'function') {
                        const previousBeforeSubmit = slideout.settings.onBeforeSubmit;
                        slideout.settings.onBeforeSubmit = async () => {
                            if (isSlideoutClosed()) {
                                if (typeof slideout.hideSubmitSpinner === 'function') {
                                    slideout.hideSubmitSpinner();
                                }
                                return new Promise(() => {});
                            }
                            if (!isConnected()) {
                                return previousBeforeSubmit();
                            }
                            try {
                                await flush();
                            } catch (error) {
                                if (typeof slideout.hideSubmitSpinner === 'function') {
                                    slideout.hideSubmitSpinner();
                                }
                                if (isSlideoutClosed() || !isConnected()) {
                                    return new Promise(() => {});
                                }
                                reportError(error);
                                throw error;
                            }
                            if (isSlideoutClosed() || !isConnected()) {
                                if (typeof slideout.hideSubmitSpinner === 'function') {
                                    slideout.hideSubmitSpinner();
                                }
                                return new Promise(() => {});
                            }
                            return previousBeforeSubmit();
                        };
                    }
                }

                const handleBeforeUnload = (ev) => {
                    if (!isConnected()) {
                        window.removeEventListener('beforeunload', handleBeforeUnload);
                        return;
                    }
                    if (isSlideoutClosed() || !hasPendingOrSaving()) {
                        return;
                    }
                    flush().catch(reportError);
                    ev.preventDefault();
                    ev.returnValue = '';
                };
                if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
                    window.addEventListener('beforeunload', handleBeforeUnload);
                }
            })();
        JS);

        $imgHtml = Html::tag('img', '', [
            'alt' => '',
            'style' => 'display:block;max-width:100%;height:auto;',
            'data' => [
                'src' => $thumbnailUrl,
                'uid' => $element->uid,
                'focal' => $focal,
            ],
        ]);

        $buttonsHtml = Html::tag(
            'div',
            Html::tag('div', '', ['class' => 'btn', 'id' => $toggleId]),
            ['class' => 'buttons'],
        );

        $previewHtml = Html::tag('div', $buttonsHtml.$imgHtml, [
            'id' => $containerId,
            'class' => ['button-fade', 'asset-image-preview'],
            'style' => 'position:relative;display:inline-block;max-width:100%;',
        ]);

        $revealButton = Html::button($revealLabel, [
            'id' => $revealId,
            'type' => 'button',
            'class' => 'btn',
        ]);

        $panel = Html::tag('div', $previewHtml, [
            'id' => $panelId,
            'data' => ['focal-panel' => true],
            'hidden' => true,
        ]);

        $inputHtml = Html::tag('div', $revealButton.$panel, [
            'data' => ['focal-ui-element' => true],
        ]);

        $label = trim($this->label) !== '' ? trim($this->label) : Craft::t('app', 'Focal Point');
        $instructions = trim($this->instructions);

        $fieldHtml = Cp::fieldHtml($inputHtml, [
            'label' => $label,
            'instructions' => $instructions !== '' ? $instructions : null,
        ]);

        return Html::tag('div', $fieldHtml, $this->containerAttributes($element, $static));
    }

    private static function canEditFocalPoint(Asset $asset): bool
    {
        $volumeId = $asset->getVolumeId();

        if (! $volumeId && $asset->folderId !== null) {
            try {
                $tempFolder = Craft::$app->getAssets()->getUserTemporaryUploadFolder();
            } catch (Throwable) {
                $tempFolder = null;
            }

            if ($tempFolder && $tempFolder->id !== null && $tempFolder->id == $asset->folderId) {
                return true;
            }
        }

        $userSession = method_exists(Craft::$app, 'getUser') ? Craft::$app->getUser() : null;
        if (! $userSession) {
            return false;
        }

        try {
            $volume = $asset->getVolume();
        } catch (Throwable) {
            return false;
        }

        if (! $volume->uid || ! $userSession->checkPermission("editImages:$volume->uid")) {
            return false;
        }

        if ($volumeId && $asset->uploaderId != $userSession->getId()) {
            return $userSession->checkPermission("editPeerImages:$volume->uid");
        }

        return true;
    }

    private static function resolveThumbnailUrl(Asset $asset): ?string
    {
        if ($asset->kind === Asset::KIND_VIDEO) {
            $helper = '\\Noo\\CraftBunnyStream\\helpers\\BunnyStreamHelper';
            if (class_exists($helper) && method_exists($helper, 'getThumbnailUrl')) {
                return $helper::getThumbnailUrl($asset) ?: null;
            }

            return null;
        }

        if (! Image::canManipulateAsImage($asset->getExtension())) {
            return null;
        }

        $transform = new ImageTransform([
            'width' => 1200,
            'height' => 1200,
            'mode' => 'fit',
            'format' => 'jpg',
            'upscale' => false,
        ]);
        $url = $asset->getUrl($transform);
        if ($url === null) {
            $transform->setTransformer(FallbackTransformer::class);
            $url = $asset->getUrl($transform);
        }

        return $url;
    }
}
