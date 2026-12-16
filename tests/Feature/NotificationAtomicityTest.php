<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Nos\Yookassa\Events\YookassaPaymentNotification;
use Nos\Yookassa\Interfaces\Repositories\PaymentRepositoryInterface;
use Nos\Yookassa\Models\YookassaPayment;
use YooKassa\Client;
use YooKassa\Common\Exceptions\ApiConnectionException;
use YooKassa\Request\Payments\PaymentResponse;

final class NotificationAtomicityTest extends TestCase
{
    private const PAYMENT_ID = '22d6d597-000f-5000-9000-145f6df21d6f';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('yookassa_payments');
        $migrationPath = dirname(__DIR__, 2) . '/database/migrations/2023_10_22_160046_create_yookassa_payments.php';
        if (!is_file($migrationPath)) {
            $migrationPath = base_path('packages/laravel-yoo-kassa/database/migrations/2023_10_22_160046_create_yookassa_payments.php');
        }
        $migration = require $migrationPath;
        $migration->up();

        @unlink(storage_path('logs/laravel.log'));
    }

    public function testConcurrentHandlersPreserveSucceededAndLateHandlerEmitsNoEvent(): void
    {
        $id = self::PAYMENT_ID;
        $this->createLocalPayment($id, 'pending', 2.00, 'RUB');

        $syncDir = sys_get_temp_dir() . '/yookassa-atomicity-' . bin2hex(random_bytes(6));
        mkdir($syncDir, 0777, true);
        $barrier = $syncDir . '/child-api-waiting';
        $release = $syncDir . '/child-api-release';
        $apiReturned = $syncDir . '/child-api-returned';
        $childEvents = $syncDir . '/child-events.ndjson';
        $childResult = $syncDir . '/child-result.json';
        $childError = $syncDir . '/child-error.txt';
        $childConfig = $syncDir . '/child-config.json';

        $env = [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'true',
            'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'APP_URL' => 'http://localhost',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => getenv('DB_HOST') ?: 'mariadb',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_DATABASE' => getenv('DB_DATABASE') ?: 'yookassa_verify',
            'DB_USERNAME' => getenv('DB_USERNAME') ?: 'root',
            'DB_PASSWORD' => getenv('DB_PASSWORD') ?: 'docker',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'LOG_CHANNEL' => 'single',
            'LOG_LEVEL' => 'debug',
            'TELESCOPE_ENABLED' => 'false',
            'PULSE_ENABLED' => 'false',
            'YOOKASSA_SHOP_ID' => 'test-shop',
            'YOOKASSA_API_KEY' => 'test-secret-key',
            'YOOKASSA_RETURN_URL' => 'http://localhost/return',
        ];

        file_put_contents($childConfig, json_encode([
            'env' => $env,
            'wait_api_barrier' => true,
            'barrier' => $barrier,
            'release' => $release,
            'api_returned' => $apiReturned,
            'events_file' => $childEvents,
            'result_file' => $childResult,
            'error_file' => $childError,
            'remote_payment' => $this->remotePaymentData($id, 'waiting_for_capture', '2.00', 'RUB'),
            'payload' => $this->notificationPayload('payment.waiting_for_capture', 'waiting_for_capture', '2.00', 'RUB', $id),
        ], JSON_THROW_ON_ERROR));

        $process = proc_open(
            [PHP_BINARY, '-d', 'xdebug.mode=off', (__DIR__ . '/../Support/slow_webhook_worker.php'), $childConfig],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $syncDir . '/child-stdout.log', 'a'],
                2 => ['file', $syncDir . '/child-stderr.log', 'a'],
            ],
            $pipes,
            base_path(),
            $env
        );
        $this->assertIsResource($process, 'Worker process failed to start');

        try {
            $this->waitForPath($barrier, 'child did not reach YooKassa API call', $childError);

            $parentEvents = [];
            Event::listen(YookassaPaymentNotification::class, function (YookassaPaymentNotification $event) use (&$parentEvents): void {
                $parentEvents[] = [
                    'payment_id' => $event->payment->id,
                    'status' => $event->payment->status,
                    'statusChanged' => $event->statusChanged,
                ];
            });

            $this->mockRemotePayment('succeeded', '2.00', 'RUB');

            $parentResponse = $this->postJson(
                route('yookassa.notifications'),
                $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $id)
            );

            $parentResponse->assertStatus(200);
            $this->assertSame('succeeded', YookassaPayment::find($id)?->status);
            $this->assertCount(1, $parentEvents);
            $this->assertSame('succeeded', $parentEvents[0]['status']);
            $this->assertTrue($parentEvents[0]['statusChanged']);

            touch($release);
            $this->waitForPath($apiReturned, 'child did not receive API response after release');
            $this->waitForPath($childResult, 'child webhook did not finish', $childError);

            $result = json_decode((string) file_get_contents($childResult), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(200, $result['status']);
            $this->assertFileDoesNotExist($childEvents, 'Late handler must not dispatch an event');
            $this->assertSame('succeeded', YookassaPayment::find($id)?->status);
        } finally {
            @touch($release);
            $exitCode = proc_close($process);
        }

        $this->assertSame(0, $exitCode, 'Worker exited with error: ' . @file_get_contents($childError));
        $this->removeDirectory($syncDir);
    }

    public function testRowLockSerializesTransactionsForSamePayment(): void
    {
        $id = self::PAYMENT_ID;
        $this->createLocalPayment($id, 'pending', 2.00, 'RUB');

        $syncDir = sys_get_temp_dir() . '/yookassa-lock-' . bin2hex(random_bytes(6));
        mkdir($syncDir, 0777, true);
        $lockHeld = $syncDir . '/lock-held';
        $lockRelease = $syncDir . '/lock-release';
        $aEvents = $syncDir . '/a-events.ndjson';
        $aResult = $syncDir . '/a-result.json';
        $aError = $syncDir . '/a-error.txt';
        $aConfig = $syncDir . '/a-config.json';
        $bApiReturned = $syncDir . '/b-api-returned';
        $bEvents = $syncDir . '/b-events.ndjson';
        $bResult = $syncDir . '/b-result.json';
        $bError = $syncDir . '/b-error.txt';
        $bConfig = $syncDir . '/b-config.json';

        $env = [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'true',
            'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'APP_URL' => 'http://localhost',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => getenv('DB_HOST') ?: 'mariadb',
            'DB_PORT' => getenv('DB_PORT') ?: '3306',
            'DB_DATABASE' => getenv('DB_DATABASE') ?: 'yookassa_verify',
            'DB_USERNAME' => getenv('DB_USERNAME') ?: 'root',
            'DB_PASSWORD' => getenv('DB_PASSWORD') ?: 'docker',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'LOG_CHANNEL' => 'single',
            'LOG_LEVEL' => 'debug',
            'TELESCOPE_ENABLED' => 'false',
            'PULSE_ENABLED' => 'false',
            'YOOKASSA_SHOP_ID' => 'test-shop',
            'YOOKASSA_API_KEY' => 'test-secret-key',
            'YOOKASSA_RETURN_URL' => 'http://localhost/return',
        ];

        $succeededData = $this->remotePaymentData($id, 'succeeded', '2.00', 'RUB');
        $earlyData = $this->remotePaymentData($id, 'waiting_for_capture', '2.00', 'RUB');

        file_put_contents($aConfig, json_encode([
            'env' => $env,
            'pause_after_lock' => true,
            'lock_held' => $lockHeld,
            'lock_release' => $lockRelease,
            'events_file' => $aEvents,
            'result_file' => $aResult,
            'error_file' => $aError,
            'remote_payment' => $succeededData,
            'payload' => $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $id),
        ], JSON_THROW_ON_ERROR));
        file_put_contents($bConfig, json_encode([
            'env' => $env,
            'events_file' => $bEvents,
            'result_file' => $bResult,
            'error_file' => $bError,
            'api_returned' => $bApiReturned,
            'remote_payment' => $earlyData,
            'payload' => $this->notificationPayload('payment.waiting_for_capture', 'waiting_for_capture', '2.00', 'RUB', $id),
        ], JSON_THROW_ON_ERROR));

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $syncDir . '/workers.log', 'a'],
            2 => ['file', $syncDir . '/workers.log', 'a'],
        ];
        $workerScript = __DIR__ . '/../Support/slow_webhook_worker.php';
        $workerA = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $workerScript, $aConfig], $descriptors, $pipesA, base_path(), $env);
        $this->assertIsResource($workerA);

        try {
            $this->waitForPath($lockHeld, 'first handler did not acquire row lock', $aError);

            $workerB = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $workerScript, $bConfig], $descriptors, $pipesB, base_path(), $env);
            $this->assertIsResource($workerB);

            try {
                $this->waitForPath($bApiReturned, 'second handler did not receive API response', $bError);
                usleep(300000);

                $this->assertFileDoesNotExist($bResult, 'Second handler must wait for the row lock held by the first handler');
                $this->assertSame('pending', YookassaPayment::find($id)?->status);

                touch($lockRelease);
                $this->waitForPath($aResult, 'first handler did not finish', $aError);
                $this->waitForPath($bResult, 'second handler did not finish', $bError);
            } finally {
                @touch($lockRelease);
                proc_close($workerB);
            }

            $resultA = json_decode((string) file_get_contents($aResult), true, 512, JSON_THROW_ON_ERROR);
            $resultB = json_decode((string) file_get_contents($bResult), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(200, $resultA['status']);
            $this->assertSame(200, $resultB['status']);
            $this->assertFileExists($aEvents);
            $this->assertFileDoesNotExist($bEvents);

            $aEventLines = array_values(array_filter(explode("\n", (string) file_get_contents($aEvents))));
            $this->assertCount(1, $aEventLines);
            $aEvent = json_decode($aEventLines[0], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('succeeded', $aEvent['status']);
            $this->assertTrue($aEvent['statusChanged']);
            $this->assertSame('succeeded', YookassaPayment::find($id)?->status);
        } finally {
            @touch($lockRelease);
            proc_close($workerA);
            $this->removeDirectory($syncDir);
        }
    }

    public function testTwoSucceededDeliveriesProduceOneTransitionAndIdempotentConsumerAction(): void
    {
        $id = self::PAYMENT_ID;
        $this->createLocalPayment($id, 'pending', 2.00, 'RUB');
        $this->mockRemotePayment('succeeded', '2.00', 'RUB');

        $events = [];
        $processed = [];
        $actions = 0;
        Event::listen(YookassaPaymentNotification::class, function (YookassaPaymentNotification $event) use (&$events, &$processed, &$actions): void {
            $events[] = $event->statusChanged;
            if (!in_array($event->payment->id, $processed, true)) {
                $processed[] = $event->payment->id;
                $actions++;
            }
        });

        $first = $this->postJson(route('yookassa.notifications'), $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $id));
        $second = $this->postJson(route('yookassa.notifications'), $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $id));

        $first->assertStatus(200);
        $second->assertStatus(200);
        $this->assertSame([true, false], $events);
        $this->assertSame(1, $actions);
        $this->assertSame('succeeded', YookassaPayment::find($id)?->status);
    }

    public function testFailedListenerIsRetriedOnRedelivery(): void
    {
        $id = self::PAYMENT_ID;
        $this->createLocalPayment($id, 'pending', 2.00, 'RUB');
        $this->mockRemotePayment('succeeded', '2.00', 'RUB');

        $attempts = 0;
        $flags = [];
        $actions = 0;
        Event::listen(YookassaPaymentNotification::class, function (YookassaPaymentNotification $event) use (&$attempts, &$flags, &$actions): void {
            $attempts++;
            $flags[] = $event->statusChanged;
            if ($attempts === 1) {
                throw new \RuntimeException('listener failure');
            }
            $actions++;
        });

        $first = $this->postJson(route('yookassa.notifications'), $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $id));
        $this->assertSame('succeeded', YookassaPayment::find($id)?->status);

        $second = $this->postJson(route('yookassa.notifications'), $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $id));

        $first->assertStatus(500);
        $second->assertStatus(200);
        $this->assertSame(2, $attempts);
        $this->assertSame([true, false], $flags);
        $this->assertSame(1, $actions);
    }

    public function testStatusUpdateFailureReturnsErrorNoEventAndAllowsRedelivery(): void
    {
        $id = self::PAYMENT_ID;
        $this->createLocalPayment($id, 'pending', 2.00, 'RUB');
        $this->mockRemotePayment('succeeded', '2.00', 'RUB');

        $realRepository = $this->app->make(PaymentRepositoryInterface::class);
        $updateCalls = 0;
        $repository = Mockery::mock(PaymentRepositoryInterface::class);
        $repository->shouldReceive('findByUuid')->andReturnUsing(
            fn (string $paymentId) => $realRepository->findByUuid($paymentId)
        );
        $repository->shouldReceive('findByUuidForUpdate')->andReturnUsing(
            fn (string $paymentId) => $realRepository->findByUuidForUpdate($paymentId)
        );
        $repository->shouldReceive('updateByUuid')->andReturnUsing(
            function (string $paymentId, array $data) use (&$updateCalls, $realRepository): bool {
                $updateCalls++;
                if ($updateCalls === 1) {
                    return false;
                }

                return $realRepository->updateByUuid($paymentId, $data);
            }
        );
        $this->app->instance(PaymentRepositoryInterface::class, $repository);

        $events = 0;
        Event::listen(YookassaPaymentNotification::class, function () use (&$events): void {
            $events++;
        });

        $first = $this->postJson(route('yookassa.notifications'), $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $id));
        $first->assertStatus(500);
        $this->assertSame(0, $events);
        $this->assertSame('pending', YookassaPayment::find($id)?->status);

        $second = $this->postJson(route('yookassa.notifications'), $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $id));
        $second->assertStatus(200);
        $this->assertSame(1, $events);
        $this->assertSame('succeeded', YookassaPayment::find($id)?->status);
    }

    public function testApiErrorAndAmountMismatchRegressions(): void
    {
        $events = 0;
        Event::listen(YookassaPaymentNotification::class, function () use (&$events): void {
            $events++;
        });

        $ids = [
            '22d6d597-000f-5000-9000-145f6df21d6a',
            '22d6d597-000f-5000-9000-145f6df21d6b',
            '22d6d597-000f-5000-9000-145f6df21d6c',
        ];
        foreach ($ids as $id) {
            $this->createLocalPayment($id, 'pending', 2.00, 'RUB');
        }

        $client = Mockery::mock(Client::class);
        $results = [
            new ApiConnectionException('timeout'),
            new PaymentResponse($this->remotePaymentData($ids[1], 'succeeded', '1.00', 'RUB')),
            new PaymentResponse($this->remotePaymentData($ids[2], 'succeeded', '2.00', 'USD')),
        ];
        $client->shouldReceive('getPaymentInfo')->andReturnUsing(function () use (&$results) {
            $result = array_shift($results);
            if ($result instanceof \Throwable) {
                throw $result;
            }

            return $result;
        });
        $this->app->instance(Client::class, $client);

        $this->postJson(route('yookassa.notifications'), $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $ids[0]))->assertStatus(503);
        $this->postJson(route('yookassa.notifications'), $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $ids[1]))->assertStatus(422);
        $this->postJson(route('yookassa.notifications'), $this->notificationPayload('payment.succeeded', 'succeeded', '2.00', 'RUB', $ids[2]))->assertStatus(422);

        foreach ($ids as $id) {
            $this->assertSame('pending', YookassaPayment::find($id)?->status);
        }
        $this->assertSame(0, $events);
    }

    private function createLocalPayment(string $id, string $status, float $amount, string $currency): void
    {
        $payment = new YookassaPayment();
        $payment->id = $id;
        $payment->status = $status;
        $payment->amount = $amount;
        $payment->currency = $currency;
        $payment->description = 'Test order';
        $payment->metadata = json_encode([]);
        $payment->refundable = false;
        $payment->test = true;
        $payment->save();
    }

    private function mockRemotePayment(string $status, string $amount, string $currency, string $id = self::PAYMENT_ID): void
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('getPaymentInfo')
            ->andReturn(new PaymentResponse($this->remotePaymentData($id, $status, $amount, $currency)));

        $this->app->instance(Client::class, $client);
    }

    private function remotePaymentData(string $id, string $status, string $amount, string $currency): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'paid' => $status === 'succeeded',
            'amount' => [
                'value' => $amount,
                'currency' => $currency,
            ],
            'created_at' => '2024-07-10T14:27:54.691Z',
            'description' => 'Test order',
            'metadata' => [],
            'payment_method' => [
                'type' => 'bank_card',
                'id' => $id,
                'saved' => false,
                'card' => [
                    'first6' => '555555',
                    'last4' => '4444',
                    'expiry_month' => '07',
                    'expiry_year' => '2030',
                    'card_type' => 'MasterCard',
                    'issuer_country' => 'RU',
                    'issuer_name' => 'Sberbank',
                ],
                'title' => 'Bank card *4444',
            ],
            'recipient' => [
                'account_id' => 1,
                'gateway_id' => 1,
            ],
            'refundable' => $status === 'succeeded',
            'test' => true,
        ];
    }

    private function notificationPayload(
        string $event,
        string $status,
        string $amount,
        string $currency,
        string $id = self::PAYMENT_ID
    ): array {
        $object = $this->remotePaymentData($id, $status, $amount, $currency);
        $object['expires_at'] = '2024-07-17T14:28:32.484Z';
        $object['authorization_details'] = [
            'rrn' => '10000000000',
            'auth_code' => '000000',
            'three_d_secure' => ['applied' => true],
        ];

        return [
            'type' => 'notification',
            'event' => $event,
            'object' => $object,
        ];
    }

    private function waitForPath(string $path, string $message, ?string $errorPath = null): void
    {
        $deadline = microtime(true) + 15;
        while (!file_exists($path)) {
            if ($errorPath !== null && file_exists($errorPath)) {
                $this->fail($message . ': ' . file_get_contents($errorPath));
            }
            if (microtime(true) > $deadline) {
                $this->fail($message);
            }
            usleep(10000);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
