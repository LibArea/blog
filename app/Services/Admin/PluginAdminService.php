<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Services\Content\EntryTypes;
use App\Services\I18n\TranslatorService;
use App\Services\Plugins\PluginInstaller;
use App\Services\Plugins\PluginManager;
use App\Services\Settings\TypedSettings;

/**
 * Сценарии админки плагинов: установка из ZIP, удаление, включение и выключение.
 *
 * Контроллер отвечает за чтение запроса, flash и редирект.
 */
final class PluginAdminService
{
    public function __construct(
        private readonly PluginManager $manager,
        private readonly TypedSettings $settings
    ) {
    }

    /**
     * Установить плагин из ZIP-архива.
     *
     * @param array<string, mixed> $file элемент из getFiles('plugin_zip')
     * @return array{ok: bool, message: string, warning?: string}
     */
    public function install(array $file): array
    {
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))
        ) {
            return ['ok' => false, 'message' => $this->t('admin.plugin_not_uploaded')];
        }

        $name = (string) ($file['name'] ?? '');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
            return ['ok' => false, 'message' => $this->t('admin.plugin_zip_bad')];
        }

        $result = (new PluginInstaller($this->pluginsPath()))->install((string) $file['tmp_name']);
        if ($result['status'] === 'error') {
            return [
                'ok' => false,
                'message' => $this->t((string) ($result['error'] ?? 'admin.plugin_zip_bad')),
            ];
        }

        $installed = [
            'ok' => true,
            'message' => $this->t('admin.plugin_installed', [
                'slug' => (string) ($result['slug'] ?? ''),
                'version' => (string) ($result['version'] ?? ''),
            ]),
        ];

        if (($result['signed'] ?? false) !== true) {
            $installed['warning'] = $this->t('admin.plugin_unsigned');
        }

        return $installed;
    }

    /**
     * Удалить выключенный плагин с диска и очистить его настройки.
     *
     * @return array{ok: bool, message: string}
     */
    public function delete(string $slug): array
    {
        // Прочитать типы плагинов до вывода: иначе ошибки секции types
        // останутся только в логе.
        EntryTypes::all();

        if ($slug === '' || !isset($this->manager->all()[$slug])) {
            return ['ok' => false, 'message' => $this->t('admin.plugin_not_found')];
        }

        if ($this->manager->isActive($slug)) {
            return ['ok' => false, 'message' => $this->t('admin.plugin_delete_active')];
        }

        $result = (new PluginInstaller($this->pluginsPath()))->delete($slug);
        if ($result['status'] === 'error') {
            return [
                'ok' => false,
                'message' => $this->t((string) ($result['error'] ?? 'admin.plugin_delete_failed')),
            ];
        }

        $this->settings->removePrefix('plugin.' . $slug . '.');

        return ['ok' => true, 'message' => $this->t('admin.plugin_deleted', ['slug' => $slug])];
    }

    /**
     * Включить плагин.
     *
     * @return array{ok: bool, message: string}
     */
    public function activate(string $slug): array
    {
        if ($slug !== '' && $this->manager->activate($slug)) {
            return ['ok' => true, 'message' => $this->t('admin.plugin_enabled_msg', ['slug' => $slug])];
        }

        return ['ok' => false, 'message' => $this->t('admin.plugin_activate_failed')];
    }

    /**
     * Выключить плагин.
     *
     * @return array{ok: bool, message: string}
     */
    public function deactivate(string $slug): array
    {
        if ($slug === '') {
            return ['ok' => true, 'message' => ''];
        }

        $this->manager->deactivate($slug);

        return ['ok' => true, 'message' => $this->t('admin.plugin_disabled_msg', ['slug' => $slug])];
    }

    private function pluginsPath(): string
    {
        return dirname(__DIR__, 3) . '/plugins';
    }

    /** @param array<string, mixed> $params */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }
}
