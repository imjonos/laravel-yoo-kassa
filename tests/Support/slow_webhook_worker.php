<?php

declare(strict_types=1);

$configPath = $argv[1] ?? null;
if ($configPath === null || !is_file($configPath)) {
    fwrite(STDERR, "Config path required\n");
    exit(2);
}

$config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);

foreach ($config['env'] as $key => $value) {
    putenv($key . '=' . $value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

$basePath = dirname(__DIR__, 2);
$app = require $basePath . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

try {
    $app->make('events')->listen(
        \Nos\Yookassa\Events\YookassaPaymentNotification::class,
        function (\Nos\Yookassa\Events\YookassaPaymentNotification $event) use ($config): void {
            file_put_contents(
                $config['events_file'],
                json_encode([
                    'payment_id' => $event->payment->id,
                    'status' => $event->payment->status,
                    'statusChanged' => $event->statusChanged,
                ], JSON_THROW_ON_ERROR) . "\n",
                FILE_APPEND | LOCK_EX
            );
        }
    );

    if (!empty($config['pause_after_lock'])) {
        $realRepository = $app->make(\Nos\Yookassa\Interfaces\Repositories\PaymentRepositoryInterface::class);
        $repository = \Mockery::mock(\Nos\Yookassa\Interfaces\Repositories\PaymentRepositoryInterface::class);
        $repository->shouldReceive('findByUuid')->andReturnUsing(
            fn (string $paymentId) => $realRepository->findByUuid($paymentId)
        );
        $repository->shouldReceive('updateByUuid')->andReturnUsing(
            fn (string $paymentId, array $data) => $realRepository->updateByUuid($paymentId, $data)
        );
        $repository->shouldReceive('findByUuidForUpdate')->andReturnUsing(
            function (string $paymentId) use ($realRepository, $config) {
                $payment = $realRepository->findByUuidForUpdate($paymentId);
                touch($config['lock_held']);
                $deadline = microtime(true) + 20;
                while (!file_exists($config['lock_release'])) {
                    if (microtime(true) > $deadline) {
                        throw new \RuntimeException('Worker lock pause timeout');
                    }
                    usleep(10000);
                }

                return $payment;
            }
        );
        $app->instance(\Nos\Yookassa\Interfaces\Repositories\PaymentRepositoryInterface::class, $repository);
    }

    $client = \Mockery::mock(\YooKassa\Client::class);
    $client->shouldReceive('getPaymentInfo')->andReturnUsing(function () use ($config) {
        if (!empty($config['wait_api_barrier'])) {
            touch($config['barrier']);
            $deadline = microtime(true) + 20;
            while (!file_exists($config['release'])) {
                if (microtime(true) > $deadline) {
                    throw new \RuntimeException('Worker barrier timeout');
                }
                usleep(10000);
            }
        }
        if (isset($config['api_returned'])) {
            touch($config['api_returned']);
        }

        return new \YooKassa\Request\Payments\PaymentResponse($config['remote_payment']);
    });
    $app->instance(\YooKassa\Client::class, $client);

    $request = \Illuminate\Http\Request::create(
        '/yookassa/notifications',
        'POST',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ],
        json_encode($config['payload'], JSON_THROW_ON_ERROR)
    );

    $response = $app->make(\Illuminate\Contracts\Http\Kernel::class)->handle($request);
    file_put_contents($config['result_file'], json_encode([
        'status' => $response->getStatusCode(),
        'body' => $response->getContent(),
    ], JSON_THROW_ON_ERROR));
} catch (\Throwable $e) {
    file_put_contents($config['error_file'], get_class($e) . ': ' . $e->getMessage());
    exit(1);
}
