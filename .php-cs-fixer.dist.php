<?php

$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/app', __DIR__ . '/bin', __DIR__ . '/config', __DIR__ . '/plugins', __DIR__ . '/public', __DIR__ . '/routes', __DIR__ . '/tests'])
    ->exclude(['vendor', 'storage'])
    ->name('*.php')
    ->ignoreDotFiles(true);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PSR12' => true,
        'declare_strict_types' => true,
    ])
    ->setFinder($finder);
