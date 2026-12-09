<?php

declare(strict_types=1);

namespace App\Services\Themes;

use Twig\Loader\FilesystemLoader;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * Загрузчик шаблонов с двумя наборами путей.
 *
 * Обычные шаблоны ищутся в активной теме (затем `default`), а служебные —
 * `admin/`, `auth/`, `errors/`, `maintenance` — только в `default`.
 */
final class ThemeLoader implements LoaderInterface
{
    public function __construct(
        private readonly FilesystemLoader $themed,
        private readonly FilesystemLoader $base,
    ) {
    }

    public function getSourceContext(string $name): Source
    {
        return $this->loaderFor($name)->getSourceContext($name);
    }

    public function getCacheKey(string $name): string
    {
        return $this->loaderFor($name)->getCacheKey($name);
    }

    public function isFresh(string $name, int $time): bool
    {
        return $this->loaderFor($name)->isFresh($name, $time);
    }

    public function exists(string $name): bool
    {
        return $this->loaderFor($name)->exists($name);
    }

    private function loaderFor(string $name): FilesystemLoader
    {
        return ThemeTemplatePolicy::isProtected($name) ? $this->base : $this->themed;
    }
}
