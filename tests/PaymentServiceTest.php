<?php

declare(strict_types=1);

use App\Models\AccessGrant;
use App\Models\Db;
use App\Models\EntryAuthor;
use App\Models\EntryQuery;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentOrder;
use App\Services\Payments\PaymentService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Ядро оплаты: создание заказов, привязка попытки и подтверждение платежа.
 */
final class PaymentServiceTest extends TestCase
{
    private function service(MockDatabase $mock): PaymentService
    {
        return new PaymentService(
            $mock,
            new EntryQuery($mock),
            new EntryAuthor($mock),
            new AccessGrant($mock),
            new PaymentOrder($mock),
            new Payment($mock),
            new PaymentEvent($mock),
        );
    }

    protected function tearDown(): void
    {
        Db::setAdapter(null);
    }

    public function testCreatePostOrderValidatesAndStoresSnapshot(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            [
                'id' => 42,
                'title' => 'Закрытая статья',
                'price' => 29900,
                'currency' => 'RUB',
                'author_id' => 1,
            ],
        ]);
        $mock->rowsForNext([]);
        $mock->rowsForNext([]);
        $mock->rowsForNext([]);
        $mock->rowsForNext([['locked' => 1]]);
        $mock->rowsForNext([]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->createPostOrder(42, 5);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['order_id']);
        $this->assertSame(29900, $result['amount']);
        $this->assertSame('RUB', $result['currency']);

        $queries = $mock->queries();
        $insert = null;
        foreach ($queries as [$sql, $params]) {
            if (str_starts_with($sql, 'INSERT INTO `payment_orders`')) {
                $insert = [$sql, $params];
            }
        }
        $this->assertNotNull($insert);
        $this->assertSame(5, $insert[1][0]);
        $this->assertSame('post', $insert[1][2]);
        $this->assertSame('post', $insert[1][3]);
        $this->assertSame(42, $insert[1][4]);
        $this->assertSame('Закрытая статья', $insert[1][5]);
        $this->assertSame(29900, $insert[1][6]);
        $this->assertTrue($mock->executedPrefix('SELECT GET_LOCK'));
        $this->assertTrue($mock->executedPrefix('SELECT RELEASE_LOCK'));
    }

    public function testCreatePostOrderReusesPendingOrderWithSameSnapshot(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT `setting_key`, `setting_value` FROM `settings`', [
            ['setting_key' => 'site.blog_mode', 'setting_value' => 'personal'],
        ]);
        $mock->rowsForNext([
            ['id' => 42, 'title' => 'Закрытая статья', 'price' => 29900, 'currency' => 'RUB', 'author_id' => 1],
        ]);
        $mock->rowsForNext([]);
        $mock->rowsForNext([]);
        $mock->rowsForNext([['locked' => 1]]);
        $mock->rowsForNext([
            ['id' => 17, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'pending'],
        ]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->createPostOrder(42, 5);

        $this->assertTrue($result['ok']);
        $this->assertSame(17, $result['order_id']);
        $this->assertSame(29900, $result['amount']);
        $this->assertSame('RUB', $result['currency']);
        foreach ($mock->queries() as [$sql]) {
            $this->assertStringNotContainsString('INSERT INTO `payment_orders`', $sql);
        }
    }

    public function testCreatePostOrderRejectsFreePost(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 42, 'title' => 'Бесплатная', 'price' => 0, 'currency' => 'RUB', 'author_id' => 1],
        ]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->createPostOrder(42, 5);

        $this->assertFalse($result['ok']);
        $this->assertSame('not_paid', $result['error']);
        $this->assertCount(1, $mock->queries());
    }

    public function testCreateDonationValidatesAmountAndStoresOrder(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        $service = $this->service($mock);
        $this->assertSame('amount_invalid', $service->createDonation(['amount' => 50])['error']);
        $this->assertSame('email_invalid', $service->createDonation([
            'amount' => 50000,
            'email' => 'not-an-email',
        ])['error']);
        $this->assertSame([], $mock->queries());

        $result = $service->createDonation([
            'amount' => 50000,
            'user_id' => 7,
            'email' => 'reader@example.com',
            'currency' => 'rub',
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['order_id']);
        $this->assertSame(50000, $result['amount']);

        $queries = $mock->queries();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('INSERT INTO `payment_orders`', $queries[0][0]);
        $this->assertSame(7, $queries[0][1][0]);
        $this->assertSame('reader@example.com', $queries[0][1][1]);
        $this->assertSame('donation', $queries[0][1][2]);
        $this->assertNull($queries[0][1][3]);
        $this->assertNull($queries[0][1][4]);
        $this->assertSame('RUB', $queries[0][1][7]);
    }

    public function testCreateDonationStoresAuthorAttribution(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        $result = $this->service($mock)->createDonation([
            'amount' => 30000,
            'user_id' => 7,
            'resource_type' => 'author',
            'resource_id' => 21,
            'title' => 'Поддержать автора: reader',
        ]);

        $this->assertTrue($result['ok']);
        $queries = $mock->queries();
        $this->assertCount(1, $queries);
        $this->assertSame('author', $queries[0][1][3]);
        $this->assertSame(21, $queries[0][1][4]);
        $this->assertSame('Поддержать автора: reader', $queries[0][1][5]);
    }

    public function testCompletePaymentMarksPaidAndGrantsPostAccess(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            [
                'id' => 3,
                'order_id' => 9,
                'provider' => 'demo',
                'provider_payment_id' => 'pay-1',
                'status' => 'pending',
                'amount' => 29900,
                'currency' => 'RUB',
            ],
        ]);
        $mock->rowsForNext([
            [
                'id' => 9,
                'user_id' => 5,
                'kind' => 'post',
                'resource_type' => 'post',
                'resource_id' => 42,
                'amount' => 29900,
                'currency' => 'RUB',
                'status' => 'pending',
            ],
        ]);
        // Повторное чтение под блокировкой внутри транзакции.
        $mock->rowsForNext([
            [
                'id' => 3,
                'order_id' => 9,
                'provider' => 'demo',
                'provider_payment_id' => 'pay-1',
                'status' => 'pending',
                'amount' => 29900,
                'currency' => 'RUB',
            ],
        ]);
        $mock->rowsForNext([
            [
                'id' => 9,
                'user_id' => 5,
                'kind' => 'post',
                'resource_type' => 'post',
                'resource_id' => 42,
                'amount' => 29900,
                'currency' => 'RUB',
                'status' => 'pending',
            ],
        ]);
        $mock->rowsForNext([['ok' => 1]]);
        $mock->rowsForNext([['ok' => 1]]);
        $mock->rowsForNext([]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->completePayment('demo', 'pay-1', 29900, 'RUB');

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['duplicate']);
        $this->assertTrue($result['granted']);
        $this->assertSame(9, $result['order_id']);

        $sql = implode("\n", array_map(static fn (array $q): string => $q[0], $mock->queries()));
        $this->assertStringContainsString('UPDATE `payments`', $sql);
        $this->assertStringContainsString('UPDATE `payment_orders`', $sql);
        $this->assertStringContainsString('INSERT INTO `access_grants`', $sql);

        $grant = null;
        foreach ($mock->queries() as [$query, $params]) {
            if (str_starts_with($query, 'INSERT INTO `access_grants`')) {
                $grant = $params;
            }
        }
        $this->assertNotNull($grant);
        $this->assertSame(5, $grant[0]);
        $this->assertSame('post', $grant[1]);
        $this->assertSame(42, $grant[2]);
        $this->assertSame(9, $grant[4]);
    }

    public function testCompletePaymentIsIdempotentForPaidOrder(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            [
                'id' => 3,
                'order_id' => 9,
                'status' => 'succeeded',
                'amount' => 29900,
                'currency' => 'RUB',
            ],
        ]);
        $mock->rowsForNext([
            [
                'id' => 9,
                'user_id' => 5,
                'kind' => 'post',
                'resource_type' => 'post',
                'resource_id' => 42,
                'amount' => 29900,
                'currency' => 'RUB',
                'status' => 'paid',
            ],
        ]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->completePayment('demo', 'pay-1');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['duplicate']);
        $this->assertCount(2, $mock->queries());
    }

    public function testCompletePaymentRejectsAmountMismatch(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'pending', 'amount' => 29900, 'currency' => 'RUB'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'pending'],
        ]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->completePayment('demo', 'pay-1', 100);

        $this->assertFalse($result['ok']);
        $this->assertSame('amount_mismatch', $result['error']);
    }

    public function testCompletePaymentRejectsCurrencyMismatch(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'pending', 'amount' => 29900, 'currency' => 'USD'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'USD', 'status' => 'pending'],
        ]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->completePayment('robokassa', '42', 29900, 'RUB');

        $this->assertFalse($result['ok']);
        $this->assertSame('currency_mismatch', $result['error']);
    }

    public function testConcurrentConfirmationIsRecognizedAsSuccessfulDuplicate(): void
    {
        $mock = new MockDatabase();
        // Первичное чтение до транзакции видит ожидание...
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'pending', 'amount' => 29900, 'currency' => 'RUB'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'pending'],
        ]);
        // ...но после блокировки строк в транзакции платёж уже завершён параллельным обработчиком.
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'succeeded', 'amount' => 29900, 'currency' => 'RUB'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'paid'],
        ]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->completePayment('demo', 'pay-1', 29900, 'RUB');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['duplicate']);
        $this->assertSame(9, $result['order_id']);

        $queries = $mock->queries();
        $this->assertStringContainsString('FOR UPDATE', $queries[2][0]);
        $this->assertStringContainsString('FOR UPDATE', $queries[3][0]);
        foreach ($queries as [$sql]) {
            $this->assertStringNotContainsString('UPDATE `payments`', $sql);
            $this->assertStringNotContainsString('UPDATE `payment_orders`', $sql);
            $this->assertStringNotContainsString('INSERT INTO `access_grants`', $sql);
        }
    }

    public function testZeroUpdatedRowsFallBackToFinalStateCheck(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'pending', 'amount' => 29900, 'currency' => 'RUB'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'pending'],
        ]);
        // Чтение под блокировкой ещё видит ожидание.
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'pending', 'amount' => 29900, 'currency' => 'RUB'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'pending'],
        ]);
        // Оба условных UPDATE изменили 0 строк.
        $mock->rowsForNext([]);
        $mock->rowsForNext([]);
        // Сверка итогового состояния показывает завершённый платёж.
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'succeeded', 'amount' => 29900, 'currency' => 'RUB'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'paid'],
        ]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->completePayment('demo', 'pay-1', 29900, 'RUB');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['duplicate']);
        $this->assertSame(9, $result['order_id']);
    }

    public function testCancelPaymentCancelsAttemptAndOrderWithoutOtherActiveAttempts(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'pending', 'amount' => 29900, 'currency' => 'RUB'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'pending'],
        ]);
        $mock->rowsForNext([['ok' => 1]]); // отмена попытки
        $mock->rowsForNext([]);            // других действующих попыток нет
        $mock->rowsForNext([['ok' => 1]]); // отмена заказа
        Db::setAdapter($mock);

        $result = $this->service($mock)->cancelPayment('yookassa', 'pay-1');

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['duplicate']);
        $this->assertTrue($result['order_cancelled']);
        $this->assertSame(9, $result['order_id']);

        $sql = implode("\n", array_map(static fn (array $q): string => $q[0], $mock->queries()));
        $this->assertStringContainsString('UPDATE `payments`', $sql);
        $this->assertStringContainsString('UPDATE `payment_orders`', $sql);
        $this->assertStringContainsString('FOR UPDATE', $sql);
    }

    public function testCancelPaymentKeepsOrderPendingWhenAnotherAttemptIsActive(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'pending', 'amount' => 29900, 'currency' => 'RUB'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'pending'],
        ]);
        $mock->rowsForNext([['ok' => 1]]);       // отмена попытки
        $mock->rowsForNext([['active' => 1]]);   // есть другая pending-попытка
        Db::setAdapter($mock);

        $result = $this->service($mock)->cancelPayment('yookassa', 'pay-1');

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['order_cancelled']);
        $sql = implode("\n", array_map(static fn (array $q): string => $q[0], $mock->queries()));
        $this->assertStringContainsString('UPDATE `payments`', $sql);
        $this->assertStringNotContainsString('UPDATE `payment_orders`', $sql);
    }

    public function testCancelPaymentIsIdempotentForAlreadyCancelled(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'cancelled', 'amount' => 29900, 'currency' => 'RUB'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'cancelled'],
        ]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->cancelPayment('yookassa', 'pay-1');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['duplicate']);
        $this->assertFalse($result['order_cancelled']);
        $this->assertCount(2, $mock->queries());
    }

    public function testCancelPaymentIgnoresAlreadyPaidOrder(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            ['id' => 3, 'order_id' => 9, 'status' => 'succeeded', 'amount' => 29900, 'currency' => 'RUB'],
        ]);
        $mock->rowsForNext([
            ['id' => 9, 'user_id' => 5, 'kind' => 'post', 'resource_type' => 'post', 'resource_id' => 42, 'amount' => 29900, 'currency' => 'RUB', 'status' => 'paid'],
        ]);
        Db::setAdapter($mock);

        $result = $this->service($mock)->cancelPayment('yookassa', 'pay-1');

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['duplicate']);
        $this->assertFalse($result['order_cancelled']);
        $sql = implode("\n", array_map(static fn (array $q): string => $q[0], $mock->queries()));
        $this->assertStringNotContainsString('UPDATE `payments`', $sql);
        $this->assertStringNotContainsString('UPDATE `payment_orders`', $sql);
    }

    public function testAdminPageSearchUsesEscapedLike(): void
    {
        $mock = new MockDatabase();
        $mock->rowsForNext([
            [
                'id' => 9,
                'user_id' => 5,
                'email' => null,
                'kind' => 'post',
                'resource_type' => 'post',
                'resource_id' => 42,
                'title' => '100% статья',
                'amount' => 29900,
                'currency' => 'RUB',
                'status' => 'paid',
                'provider' => 'demo',
                'created_at' => '2026-12-19 10:00:00',
                'paid_at' => '2026-12-19 10:01:00',
                'username' => 'alice',
                'user_email' => 'alice@example.com',
                'total' => 1,
            ],
        ]);
        Db::setAdapter($mock);

        [$orders, $total] = (new PaymentOrder(Db::adapter()))->adminPage('100%', 'paid', 30, 0);

        $this->assertCount(1, $orders);
        $this->assertSame(1, $total);
        $this->assertArrayNotHasKey('total', $orders[0]);

        $queries = $mock->queries();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('LIKE ? ESCAPE', $queries[0][0]);
        $this->assertStringContainsString("o.`status` = ?", $queries[0][0]);
        $this->assertSame('%100\\%%', $queries[0][1][0]);
        $this->assertSame('paid', $queries[0][1][4]);
        $this->assertSame(30, $queries[0][1][5]);
    }
}
