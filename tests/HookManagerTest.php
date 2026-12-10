<?php

declare(strict_types=1);

use App\Services\Hooks\HookManager;
use PHPUnit\Framework\TestCase;

final class HookManagerTest extends TestCase
{
    public function testActionsRunInPriorityOrder(): void
    {
        $hooks = new HookManager();
        $order = [];

        $hooks->addAction('test.hook', static function () use (&$order): void {
            $order[] = 'late';
        }, 20);
        $hooks->addAction('test.hook', static function () use (&$order): void {
            $order[] = 'early';
        }, 5);

        $hooks->doAction('test.hook');

        $this->assertSame(['early', 'late'], $order);
    }

    public function testFiltersPassValueThrough(): void
    {
        $hooks = new HookManager();

        $hooks->addFilter('test.value', static fn (string $value): string => $value . '-a');
        $hooks->addFilter('test.value', static fn (string $value, string $suffix): string => $value . $suffix, 20);

        $this->assertSame('x-a!', $hooks->applyFilters('test.value', 'x', '!'));
    }

    public function testBrokenFilterKeepsPreviousValue(): void
    {
        $hooks = new HookManager();

        $hooks->addFilter('test.value', static function (string $value): string {
            return $value . '-ok';
        });
        $hooks->addFilter('test.value', static function (): string {
            throw new RuntimeException('плагин упал');
        }, 20);
        $hooks->addFilter('test.value', static fn (string $value): string => $value . '-tail', 30);

        $this->assertSame('x-ok-tail', $hooks->applyFilters('test.value', 'x'));
    }

    public function testBrokenActionDoesNotBreakRequest(): void
    {
        $hooks = new HookManager();
        $reached = false;

        $hooks->addAction('test.action', static function (): void {
            throw new RuntimeException('плагин упал');
        }, 5);
        $hooks->addAction('test.action', static function () use (&$reached): void {
            $reached = true;
        }, 10);

        $hooks->doAction('test.action');

        $this->assertTrue($reached);
    }

    public function testRemoveAllDetachesHandlers(): void
    {
        $hooks = new HookManager();
        $called = false;

        $hooks->addAction('test.hook', static function () use (&$called): void {
            $called = true;
        });
        $hooks->removeAll('test.hook');

        $hooks->doAction('test.hook');

        $this->assertFalse($called);
        $this->assertFalse($hooks->hasAction('test.hook'));
    }
}
