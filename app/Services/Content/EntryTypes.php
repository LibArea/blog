<?php

declare(strict_types=1);

namespace App\Services\Content;

/**
 * Совместимый статический слой над EntryTypesService (DI) до 1.0.
 */
final class EntryTypes
{
    public const FIELD_TYPES = ['string', 'text', 'int', 'bool', 'select'];

    public const CAPABILITIES = ['public', 'feed', 'comments', 'search', 'sitemap', 'best_answer'];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->all();
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function normalizeType(string $key, array $config): array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->normalizeType($key, $config);
    }

    /** @return array<string, array<string, mixed>> */
    public static function adminTypes(): array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->adminTypes();
    }

    /** @return array<string, mixed>|null */
    public static function get(string $type): ?array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->get($type);
    }

    public static function exists(string $type): bool
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->exists($type);
    }

    public static function isPublic(string $type): bool
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->isPublic($type);
    }

    /** @return array<string, array<string, mixed>> */
    public static function publicTypes(): array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->publicTypes();
    }

    /** @return array<string, array<string, mixed>> */
    public static function routable(): array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->routable();
    }

    public static function url(string $type, string $slug, ?string $locale = null): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->url($type, $slug, $locale);
    }

    /** @return array<string, array<string, mixed>> */
    public static function fields(string $type): array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->fields($type);
    }

    public static function template(string $type): ?string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->template($type);
    }

    public static function listTemplate(string $type): ?string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->listTemplate($type);
    }

    public static function capability(string $type, string $fallback = 'content.edit'): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->capability($type, $fallback);
    }

    public static function allowsAuthorCreate(string $type): bool
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->allowsAuthorCreate($type);
    }

    public static function adminRecordUrl(string $type, int $id): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->adminRecordUrl($type, $id);
    }

    public static function inFeed(string $type): bool
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->inFeed($type);
    }

    public static function inSearch(string $type): bool
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->inSearch($type);
    }

    public static function inSitemap(string $type): bool
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->inSitemap($type);
    }

    public static function hasComments(string $type): bool
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->hasComments($type);
    }

    public static function hasBestAnswer(string $type): bool
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->hasBestAnswer($type);
    }

    public static function notifyFirstComment(string $type): bool
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->notifyFirstComment($type);
    }

    public static function authorEmailMeta(string $type): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->authorEmailMeta($type);
    }

    public static function commentsTitleKey(string $type): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->commentsTitleKey($type);
    }

    public static function commentsEmptyKey(string $type): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->commentsEmptyKey($type);
    }

    public static function commentsReplyKey(string $type): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->commentsReplyKey($type);
    }

    public static function commentsSubmitKey(string $type): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->commentsSubmitKey($type);
    }

    public static function commentsSort(string $type): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->commentsSort($type);
    }

    public static function notifyMailSubjectKey(string $type): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->notifyMailSubjectKey($type);
    }

    public static function notifyMailIntroKey(string $type): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->notifyMailIntroKey($type);
    }

    public static function notifyMailButtonKey(string $type): string
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->notifyMailButtonKey($type);
    }

    /** @return list<string> */
    public static function feedTypes(): array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->feedTypes();
    }

    /** @return list<string> */
    public static function commentableTypes(): array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->commentableTypes();
    }

    /**
     * @param array<int, string> $types
     * @return array{0: string, 1: array<int, int|string>}
     */
    public static function sqlIn(array $types, string $column = 'p.`type`'): array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->sqlIn($types, $column);
    }

    /** @return array{0: string, 1: array<int, int|string>} */
    public static function feedSql(string $alias = 'p'): array
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->feedSql($alias);
    }

    public static function moderation(string $type): bool
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->moderation($type);
    }

    /** @param array<string, array<string, mixed>>|null $types */
    public static function useTypes(?array $types): void
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        $service->useTypes($types);
    }

    public static function forget(): void
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        $service->forget();
    }

    public static function definition(string $type): ?TypeDefinition
    {
        $service = \App\Bootstrap\ContainerFactory::getSingleton(\App\Services\Content\EntryTypesService::class);
        if (!$service instanceof \App\Services\Content\EntryTypesService) {
            throw new \RuntimeException('EntryTypesService is not configured');
        }

        return $service->definition($type);
    }

}
