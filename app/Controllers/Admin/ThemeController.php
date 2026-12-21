<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Images\ImageProcessor;
use App\Services\Images\UploadException;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Themes\ThemeInstaller;
use App\Services\Themes\ThemeManager;
use Hleb\Base\Controller;
use Hleb\Static\Log;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: список тем, установка из ZIP и удаление.
 */
final class ThemeController extends Controller
{
    use AdminHelpers;

    /** Список тем и форма установки. */
    public function themes(): string
    {
        $themes = $this->container->themes();

        return $this->adminRender('admin/themes/index', [
            'title' => $this->t('admin.themes_title'),
            'active' => 'themes',
            'items' => $themes->themes(),
            'activeTheme' => $themes->active(),
            'supports' => $themes->supportsMap($themes->active()),
            'values' => $this->container->typedSettings()->withDefaults(),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Установить тему из ZIP (POST). */
    public function install(): void
    {

        $file = $this->request()->getFiles('theme_zip');
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            Session::setFlash('admin_error', $this->t('admin.theme_not_uploaded'));
            Redirect::to(route('admin.themes.index'));

            return;
        }

        $name = (string) ($file['name'] ?? '');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
            Session::setFlash('admin_error', $this->t('admin.theme_zip_bad'));
            Redirect::to(route('admin.themes.index'));

            return;
        }

        $result = (new ThemeInstaller($this->container->themes()))->install((string) $file['tmp_name']);

        if ($result['status'] === 'error') {
            Session::setFlash('admin_error', $this->t((string) ($result['error'] ?? 'admin.theme_zip_bad')));
            Redirect::to(route('admin.themes.index'));
        }

        Session::setFlash('admin', $this->t('admin.theme_installed', ['name' => (string) ($result['slug'] ?? '')]));
        Redirect::to(route('admin.themes.index'));
    }

    /** Сохранить настройки вида (POST): акцент, шрифт, ширина, шапка. */
    public function saveDesign(): void
    {

        $themes = $this->container->themes();
        $supports = $themes->supportsMap($themes->active());

        $flag = fn (string $field): string =>
            trim((string) $this->request()->post($field)->asString()) === '1' ? '1' : '0';

        // Сохраняем только то, что поддерживает активная тема: скрытые поля
        // не должны затирать значения, выставленные для другой темы.
        $values = [];

        if ($supports['accent']) {
            $accent = trim((string) $this->request()->post('design_accent')->asString());
            $values['design.accent'] = preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? $accent : '#4f46e5';
        }

        if ($supports['font']) {
            $font = trim((string) $this->request()->post('design_font')->asString());
            $values['design.font'] = in_array($font, ['sans', 'serif'], true) ? $font : 'serif';
        }

        if ($supports['width']) {
            $width = trim((string) $this->request()->post('design_width')->asString());
            $values['design.width'] = in_array($width, ['narrow', 'normal', 'wide'], true) ? $width : 'normal';
        }

        if ($supports['header']) {
            $header = trim((string) $this->request()->post('design_header')->asString());
            $values['design.header'] = in_array($header, ['split', 'centered', 'bare'], true) ? $header : 'split';
        }

        if ($supports['masthead']) {
            $values['design.show_masthead'] = $flag('design_show_masthead');
        }

        if ($supports['greeting']) {
            $values['design.greeting'] = mb_substr(trim((string) $this->request()->post('design_greeting')->asString()), 0, 600);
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

        $this->container->typedSettings()->setMany($values);
        $this->saveSiteLogo();

        Audit::log('settings.save', 'settings', null, ['section' => 'design']);

        Session::setFlash('admin', $this->t('admin.settings_saved'));
        Redirect::to(route('admin.themes.index') . '#design');
    }

    /** Загрузить, заменить или снять логотип сайта. */
    private function saveSiteLogo(): void
    {
        $settings = $this->container->typedSettings();
        $current = (string) $settings->get('site.logo', '');
        $file = $this->request()->getFiles('site_logo');
        $remove = trim((string) $this->request()->post('remove_site_logo')->asString()) === '1';

        if (is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            try {
                $image = (new ImageProcessor())->storeUpload($file, 'uploads/branding');
            } catch (UploadException $e) {
                Session::setFlash('admin_error', $e->getMessage());
                Redirect::to(route('admin.themes.index') . '#design');
                return;
            } catch (\Throwable $e) {
                Log::error('theme.logo: ' . $e->getMessage(), [
                    'request_id' => $this->container->requestId()->get(),
                    'place' => $e->getFile() . ':' . $e->getLine(),
                ]);
                Session::setFlash('admin_error', $this->t('admin.upload_failed'));
                Redirect::to(route('admin.themes.index') . '#design');
                return;
            }

            $settings->set('site.logo', (string) $image['path']);
            if ($current !== '') {
                ImageProcessor::deleteFiles($current);
            }

            return;
        }

        if ($remove && $current !== '') {
            ImageProcessor::deleteFiles($current);
            $settings->set('site.logo', '');
        }
    }
    /** Сбросить оформление к значениям по умолчанию (POST). */
    public function resetDesign(): void
    {

        $removed = $this->container->typedSettings()->removePrefix('design.');

        Audit::log('settings.reset', 'settings', null, ['section' => 'design', 'keys' => $removed]);
        Session::setFlash('admin', $this->t('admin.design_reset_done'));
        Redirect::to(route('admin.themes.index') . '#design');
    }
    /** Включить тему (POST). */
    public function activate(): void
    {

        $slug = trim((string) $this->request()->post('slug')->asString());
        $themes = $this->container->themes();

        if (!$themes->activate($slug)) {
            Session::setFlash('admin_error', $this->t('admin.theme_bad_manifest'));
            Redirect::to(route('admin.themes.index'));
        }

        Session::setFlash('admin', $this->t('admin.theme_activated', ['name' => $slug]));
        Redirect::to(route('admin.themes.index'));
    }

    /** Удалить тему (POST). */
    public function delete(): void
    {

        $slug = trim((string) $this->request()->post('slug')->asString());
        $result = (new ThemeInstaller($this->container->themes()))->delete($slug);

        if ($result['status'] === 'error') {
            Session::setFlash('admin_error', $this->t((string) ($result['error'] ?? 'admin.theme_zip_bad')));
            Redirect::to(route('admin.themes.index'));
        }

        Session::setFlash('admin', $this->t('admin.theme_deleted', ['name' => $slug]));
        Redirect::to(route('admin.themes.index'));
    }
}
