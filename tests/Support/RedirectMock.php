<?php

declare(strict_types=1);

use App\Contracts\Redirect;

/**
 * In-memory заглушка редиректа для юнит-тестов.
 */
final class RedirectMock implements Redirect
{
    /** @var list<string> */
    public array $urls = [];

    public function to(string $url, int $code = 302): void
    {
        $this->urls[] = $url;
    }
}
