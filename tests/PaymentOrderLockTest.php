<?php

declare(strict_types=1);

use App\Models\PaymentOrder;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/MockDatabase.php';

final class PaymentOrderLockTest extends TestCase
{
    public function testAcquireAndReleaseNamedLock(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT GET_LOCK', [['locked' => 1]]);
        $orders = new PaymentOrder($mock);

        $this->assertTrue($orders->acquireNamedLock('payment-order:5:42', 3));
        $orders->releaseNamedLock('payment-order:5:42');

        $this->assertTrue($mock->executedPrefix('SELECT GET_LOCK'));
        $this->assertTrue($mock->executedPrefix('SELECT RELEASE_LOCK'));
    }

    public function testBusyNamedLockReturnsFalse(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT GET_LOCK', [['locked' => 0]]);
        $orders = new PaymentOrder($mock);

        $this->assertFalse($orders->acquireNamedLock('payment-order:5:42', 3));
    }
}
