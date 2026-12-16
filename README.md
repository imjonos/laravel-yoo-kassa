# Laravel Yookassa

[![Latest Version on Packagist](https://img.shields.io/packagist/v/imjonos/laravel-yoo-kassa.svg?style=flat-square)](https://packagist.org/packages/imjonos/laravel-yoo-kassa)  [![Total Downloads](https://img.shields.io/packagist/dt/imjonos/laravel-yoo-kassa.svg?style=flat-square)](https://packagist.org/packages/imjonos/laravel-yoo-kassa)

## О пакете

Интеграция Yookassa на основе SDK yoomoney/yookassa-sdk-php.<br>
Предоставляет URL для уведомлений /yookassa/notifications<br>
Возвращает модель платежа Nos\Yookassa\Models\YookassaPayment<br>
Событие о смене статуса Nos\Yookassa\Events\YooKassaPaymentNotification<br>
Привязка к плательщику на стороне приложения.

## Установка

```bash
composer require imjonos/laravel-yoo-kassa
```

```bash
php artisan vendor:publish --tag=yookassa.migrations
php artisan migrate
```

Если нужно

```bash
php artisan vendor:publish --tag=yookassa.config
```

## Как использовать

Добавить в .env <br>

YOOKASSA_SHOP_ID= <br>
YOOKASSA_API_KEY= <br>
YOOKASSA_RETURN_URL= <br>

```php
//Фасад
use Nos\Yookassa\Facades\YookassaFacade;
$yookassaPayment = YookassaFacade::createPayment(10, 'test'); 

//Сервис
$service = app(Nos\Yookassa\Services\PaymentService::class);
$yookassaPayment = $service->createPayment(10, 'test');
```

```php
Класс YookassaPayment
@property string $id
@property string $confirmation_url
@property string $status
@property float $amount
@property string $currency
@property string $description
@property array $metadata
@property int $recipient_account_id
@property int $recipient_gateway_id
@property bool $refundable
@property bool $test
```

Для приема уведомлений нужно добавить URL

![img.png](img.png)

И подписаться на событие Nos\Yookassa\Events\YookassaPaymentNotification<br>

```php
namespace App\Providers;
class EventServiceProvider extends ServiceProvider
...
    protected $listen = [
        YookassaPaymentNotification::class => [
        YookassaPaymentStatus::class
    ]
];
...
```

```php
namespace App\Listeners;
class YookassaPaymentStatus implements ShouldQueue
...
public function handle(YookassaPaymentNotification $event): void
{
    if ($event->payment->status === PaymentStatus::SUCCEEDED->value) {
    }
}
```

### Контракт уведомлений и событий

Пакет проверяет уведомление через API YooKassa (`getPaymentInfo`) и отдаёт `200` только после успешного вызова синхронного слушателя или принятия асинхронного события очередью. Если слушатель или постановка в очередь завершились ошибкой, ответ будет с ошибкой, чтобы YooKassa повторила уведомление.

Событие `YookassaPaymentNotification` отправляется при каждом успешно проверенном уведомлении о подтверждённой оплате (`succeeded`), в том числе при повторной доставке. Свойство `$event->statusChanged` показывает, изменился ли локальный статус в этом запросе (`true` — изменился, `false` — платёж уже был в этом статусе). Прикладной слушатель должен быть идемпотентным по ID платежа: повторная доставка уведомления может повторно вызвать слушателя, и действие должно выполниться один раз.

Успешная оплата засчитывается только при полном совпадении суммы и валюты с сохранёнными в `yookassa_payments`. При несовпадении, включая частичное списание, статус не меняется, событие не отправляется, а уведомление получает ответ `422`.

Если API YooKassa временно недоступен (таймаут, ошибка соединения, `429` или `5xx`), пакет возвращает `503`, сохраняет прежний локальный статус и не отправляет событие, чтобы YooKassa повторила уведомление позже. Запоздавшие ответы API не понижают уже сохранённый финальный статус (`succeeded` / `canceled`).

# MIT License

Copyright (c) 2023 Eugeny Nosenko

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
