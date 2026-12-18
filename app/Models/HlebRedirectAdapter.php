<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Redirect as RedirectContract;
use Hleb\Static\Redirect as HlebRedirect;

/**
 * Адаптер Hleb2 → App\Contracts\Redirect.
 */
final class HlebRedirectAdapter implements RedirectContract
{
    public function to(string $url): void
    {
        HlebRedirect::to($url);
    }
}
