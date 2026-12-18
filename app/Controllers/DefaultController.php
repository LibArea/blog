<?php

declare(strict_types=1);

namespace App\Controllers;

use Hleb\Base\Controller;
use Hleb\Constructor\Data\View;
use Hleb\Static\View as ViewFactory;

class DefaultController extends Controller
{
    public function index(): View
    {
        return ViewFactory::view('default');
    }
}
