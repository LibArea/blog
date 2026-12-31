<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Services\I18n\TranslatorService;
use App\Services\Images\ImageProcessor;
use App\Services\Images\UploadException;
use App\Services\Security\Audit;
use App\Services\Settings\TypedSettings;
use App\Services\Themes\ThemeInstaller;
use App\Services\Themes\ThemeManager;

/**
 * Сценарии админки тем: установка/удаление, активация, настройки дизайна
 * и логотип сайта. Контроллер только читает запрос и показывает результат.
 */
final class ThemeAdminService
{
    public function __construct(
        private readonly ThemeManager $themes,
        private readonly TypedSettings $settings,
        private readonly Audit $audit,
        private readonly ThemeInstaller $installer,
        private readonly ImageProcessor $images,
    ) {
    }

    /**
     * Установить тему из ZIP-архива.
     *
     * @param array<string, mixed> $file элемент из getFiles('theme_zip')
     * @return array{ok: bool, message: string}
     */
    public function install(array $file): array
    {
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))
        ) {
            return ['ok' => false, 'message' => $this->t('admin.theme_not_uploaded')];
        }

        $name = (string) ($file['name'] ?? '');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
            return ['ok' => false, 'message' => $this->t('admin.theme_zip_bad')];
        }

        $result = $this->installer->install((string) $file['tmp_name']);
        if ($result['status'] === 'error') {
            return [
                'ok' => false,
                'message' => $this->t((string) ($result['error'] ?? 'admin.theme_zip_bad')),
            ];
        }

        return [
            'ok' => true,
            'message' => $this->t('admin.theme_installed', ['name' => (string) ($result['slug'] ?? '')]),
        ];
    }

    /**
     * Включить тему.
     *
     * @return array{ok: bool, message: string}
     */
    public function activate(string $slug): array
    {
        if (!$this->themes->activate($slug)) {
            return ['ok' => false, 'message' => $this->t('admin.theme_bad_manifest')];
        }

        return ['ok' => true, 'message' => $this->t('admin.theme_activated', ['name' => $slug])];
    }

    /**
     * Удалить тему.
     *
     * @return array{ok: bool, message: string}
     */
    public function delete(string $slug): array
    {
        $result = $this->installer->delete($slug);
        if ($result['status'] === 'error') {
            return [
                'ok' => false,
                'message' => $this->t((string) ($result['error'] ?? 'admin.theme_zip_bad')),
            ];
        }

        return ['ok' => true, 'message' => $this->t('admin.theme_deleted', ['name' => $slug])];
    }

    /**
     * Сбросить настройки оформления к значениям по умолчанию.
     *
     * @return array{ok: bool, message: string}
     */
    public function resetDesign(): array
    {
        $removed = $this->settings->removePrefix('design.');

        $this->audit->log('settings.reset', 'settings', null, ['section' => 'design', 'keys' => $removed]);

        return ['ok' => true, 'message' => $this->t('admin.design_reset_done')];
    }

    /**
     * Сохранить настройки дизайна активной темы и логотип сайта.
     *
     * @param array<string, mixed> $post POST-поля формы
     * @return array{
     *   ok: bool,
     *   message: string,
     *   log?: array{message: string, context: array{request_id: string, place: string}}
     * }
     */
    public function saveDesign(array $post, mixed $logoFile, string $requestId): array
    {
        $supports = $this->themes->supportsMap($this->themes->active());
        $flag = fn (string $field): string => $this->postString($post, $field) === '1' ? '1' : '0';

        // Сохраняем только то, что поддерживает активная тема: скрытые поля
        // не должны затирать значения, выставленные для другой темы.
        $values = [];

        if ($supports['accent']) {
            $accent = $this->postString($post, 'design_accent');
            $values['design.accent'] = preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? $accent : '#4f46e5';
        }

        if ($supports['font']) {
            $font = $this->postString($post, 'design_font');
            $values['design.font'] = in_array($font, ['sans', 'serif'], true) ? $font : 'serif';
        }

        if ($supports['width']) {
            $width = $this->postString($post, 'design_width');
            $values['design.width'] = in_array($width, ['narrow', 'normal', 'wide'], true) ? $width : 'normal';
        }

        if ($supports['header']) {
            $header = $this->postString($post, 'design_header');
            $values['design.header'] = in_array($header, ['split', 'centered', 'bare'], true) ? $header : 'split';
        }

        if ($supports['masthead']) {
            $values['design.show_masthead'] = $flag('design_show_masthead');
        }

        if ($supports['greeting']) {
            $values['design.greeting'] = mb_substr($this->postString($post, 'design_greeting'), 0, 600);
        }

        if ($supports['cover']) {
            $values['design.show_cover'] = $flag('design_show_cover');
        }

        if ($supports['progress']) {
            $values['design.show_progress'] = $flag('design_show_progress');
        }

        if ($supports['sidebar']) {
            $values['design.show_sidebar'] = $flag('design_show_sidebar');
        }

        $this->settings->setMany($values);
        $logoError = $this->saveSiteLogo($logoFile, $post, $requestId);
        if ($logoError !== null) {
            return $logoError;
        }

        $this->audit->log('settings.save', 'settings', null, ['section' => 'design']);

        return ['ok' => true, 'message' => $this->t('admin.settings_saved')];
    }

    /**
     * Загрузить, заменить или снять логотип сайта.
     *
     * @param array<string, mixed> $post
     * @return array{ok: false, message: string, log?: array{message: string, context: array{request_id: string, place: string}}}|null
     */
    private function saveSiteLogo(mixed $file, array $post, string $requestId): ?array
    {
        $current = (string) $this->settings->get('site.logo', '');
        $remove = $this->postString($post, 'remove_site_logo') === '1';

        if (is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            try {
                $image = $this->images->storeUpload($file, 'uploads/branding');
            } catch (UploadException $e) {
                return ['ok' => false, 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                return [
                    'ok' => false,
                    'message' => $this->t('admin.upload_failed'),
                    'log' => [
                        'message' => 'theme.logo: ' . $e->getMessage(),
                        'context' => [
                            'request_id' => $requestId,
                            'place' => $e->getFile() . ':' . $e->getLine(),
                        ],
                    ],
                ];
            }

            $this->settings->set('site.logo', (string) $image['path']);
            if ($current !== '') {
                ImageProcessor::deleteFiles($current);
            }

            return null;
        }

        if ($remove && $current !== '') {
            ImageProcessor::deleteFiles($current);
            $this->settings->set('site.logo', '');
        }

        return null;
    }

    /** @param array<string, mixed> $post */
    private function postString(array $post, string $field): string
    {
        $value = $post[$field] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @param array<string, mixed> $params */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }
}
