<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Models\Comment;
use App\Models\Entry;
use App\Models\EntryAuthor;
use App\Models\EntryMeta;
use App\Models\Media;
use App\Models\MenuItem;
use App\Models\Taxonomy;
use App\Models\User;
use App\Services\Settings\TypedSettings;
use App\Services\System\Version;
use PharData;
use RuntimeException;
use Throwable;

/**
 * Полный экспорт контента: JSON со всеми данными и Markdown каждой записи.
 *
 * Нужен как страховка от привязки к движку: импорт из WordPress есть, обратного
 * пути не было. Формат простой и документирован в README внутри архива.
 *
 * Секреты в архив не попадают: пароли, TOTP, ключи подтверждения почты,
 * токены и пароли сторонних сервисов. Это архив для переноса контента,
 * а не резервная копия для восстановления — для восстановления есть backup.
 */
final class ContentExport
{
    /** Настройки, которые нельзя выносить за пределы сайта. */
    private const SECRET_SETTING = '/secret|token|password|pass$|_key$/i';

    public function __construct(
        private readonly string $root,
        private readonly Entry $entry,
        private readonly Taxonomy $taxonomy,
        private readonly Comment $comment,
        private readonly User $user,
        private readonly Media $media,
        private readonly MenuItem $menuItem,
        private readonly EntryMeta $entryMeta,
        private readonly EntryAuthor $entryAuthor,
        private readonly Version $version,
        private readonly TypedSettings $settings,
    ) {
    }

    /**
     * @param string|null $dir каталог для архива (по умолчанию storage/exports)
     * @return array{ok:false,error:string}|array{ok:true,path:string,size:int,posts:int,pages:int,comments:int,users:int,media:int,omitted:list<string>}
     */
    public function build(?string $dir = null): array
    {
        if (!class_exists(PharData::class)) {
            return ['ok' => false, 'error' => 'Расширение Phar недоступно — архив не собрать.'];
        }

        $dir ??= $this->root . '/storage/exports';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'Не удалось создать ' . $dir];
        }

        $entries = $this->entry->allForExport();
        $terms = $this->taxonomy->allForExport();
        $links = $this->taxonomy->relationshipsForExport();
        $comments = $this->comment->allForExport();
        $users = $this->user->allForExport();
        $media = $this->media->allForExport();
        $menu = $this->menuItem->allForExport();
        $postMeta = $this->entryMeta->allForExport();
        $postAuthors = $this->entryAuthor->allForExport();

        [$settings, $omitted] = $this->settings();

        $taxonomyById = [];
        foreach ($terms as $term) {
            $taxonomyById[(int) $term['id']] = $term;
        }

        $termsByPost = [];
        foreach ($links as $link) {
            $term = $taxonomyById[(int) $link['taxonomy_id']] ?? null;
            if ($term === null) {
                continue;
            }
            $termsByPost[(int) $link['entry_id']][] = [
                'taxonomy' => (string) $term['taxonomy'],
                'name' => (string) $term['name'],
                'slug' => (string) $term['slug'],
                'term_id' => (int) $term['id'],
                'locale' => (string) ($term['locale'] ?? ''),
                'translation_group' => (string) ($term['translation_group'] ?? ''),
            ];
        }

        $withLegacyKey = static function (array $rows): array {
            foreach ($rows as $i => $row) {
                if (is_array($row) && array_key_exists('entry_id', $row) && !array_key_exists('post_id', $row)) {
                    $row['post_id'] = $row['entry_id'];
                    $rows[$i] = $row;
                }
            }

            return $rows;
        };
        $json = [
            'meta' => [
                'format' => 'libarea-blog-export',
                'format_version' => 2,
                'engine' => Version::current(),
                'schema' => $this->version->schema(),
                'exported_at' => date('c'),
                'counts' => [
                    'posts' => count(array_filter($entries, static fn (array $p): bool => ($p['type'] ?? 'post') === 'post')),
                    'pages' => count(array_filter($entries, static fn (array $p): bool => ($p['type'] ?? '') === 'page')),
                    'comments' => count($comments),
                    'users' => count($users),
                    'taxonomies' => count($terms),
                    'media' => count($media),
                ],
                'omitted_settings' => $omitted,
                'notes' => 'Секреты (пароли, TOTP, токены) в экспорт не включены. Пароли пользователей не переносятся: после импорта их нужно задать заново.',
            ],
            'posts' => $entries,
            'entries' => $entries,
            'terms' => $terms,
            'post_terms' => $termsByPost,
            'entry_terms' => $termsByPost,
            'comments' => $withLegacyKey($comments),
            'users' => $users,
            'media' => $media,
            'menu' => $menu,
            'post_meta' => $withLegacyKey($postMeta),
            'entry_meta' => $withLegacyKey($postMeta),
            'post_authors' => $withLegacyKey($postAuthors),
            'entry_authors' => $withLegacyKey($postAuthors),
            'settings' => $settings,
        ];

        $path = $dir . '/export-' . $this->safeVersion() . '-' . date('Ymd-His') . '.zip';

        try {
            $archive = new PharData($path);
            $archive->addFromString('export.json', $this->json($json));
            $archive->addFromString('README.txt', $this->readme());

            $markdown = new EntryMarkdown();
            $used = [];

            foreach ($entries as $entry) {
                $slug = trim((string) ($entry['slug'] ?? ''));
                $base = $slug !== '' ? $slug : 'item-' . $entry['id'];
                // Одинаковые слаги теоретически возможны между постами и страницами.
                $name = $base;
                $suffix = 1;
                while (isset($used[$name])) {
                    $suffix++;
                    $name = $base . '-' . $suffix;
                }
                $used[$name] = true;

                $folder = ($entry['type'] ?? 'post') === 'page' ? 'pages' : 'posts';
                $archive->addFromString(
                    $folder . '/' . $name . '.md',
                    $markdown->render($entry, $termsByPost[(int) $entry['id']] ?? [])
                );
            }

            unset($archive);
        } catch (Throwable $e) {
            @unlink($path);

            return ['ok' => false, 'error' => 'Архив не создан: ' . $e->getMessage()];
        }

        return [
            'ok' => true,
            'path' => $path,
            'size' => is_file($path) ? (int) filesize($path) : 0,
            'posts' => $json['meta']['counts']['posts'],
            'pages' => $json['meta']['counts']['pages'],
            'comments' => count($comments),
            'users' => count($users),
            'media' => count($media),
            'omitted' => $omitted,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        return $json === false ? '{}' : $json;
    }

    /**
     * Настройки без секретов.
     *
     * @return array{0: array<string, string>, 1: list<string>}
     */
    private function settings(): array
    {
        $rows = $this->settings->all();

        $settings = [];
        $omitted = [];

        foreach ($rows as $key => $value) {
            if (self::isSecretSetting($key)) {
                $omitted[] = $key;

                continue;
            }
            $settings[$key] = (string) $value;
        }

        return [$settings, $omitted];
    }

    /** Считать ли настройку секретом, который нельзя выносить в экспорт. */
    public static function isSecretSetting(string $key): bool
    {
        return preg_match(self::SECRET_SETTING, $key) === 1;
    }
    private function safeVersion(): string
    {
        $clean = (string) preg_replace('/[^0-9A-Za-z._-]/', '', Version::current());

        return $clean !== '' ? $clean : 'export';
    }

    private function readme(): string
    {
        return <<<'TXT'
Экспорт контента блога
======================

export.json   — все записи, страницы, таксономии, комментарии, пользователи,
                медиа, меню и настройки одним файлом.
posts/*.md    — записи в Markdown: front matter (title, slug, date, status,
                category, tags, description, cover) и текст.
pages/*.md    — статические страницы в том же формате.

Пароли, TOTP-секреты, ключи подтверждения почты, токены и пароли сервисов
в экспорт НЕ включены. Пользователей после импорта нужно создать заново
или сбросить им пароль.

Изображения здесь не дублируются: в export.json есть пути media; сами файлы
лежат в public/uploads резервной копии (php console backup).
TXT;
    }
}
