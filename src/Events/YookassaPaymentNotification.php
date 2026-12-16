<?php

declare(strict_types=1);

namespace Nos\Yookassa\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Nos\Yookassa\Models\YookassaPayment;

final class YookassaPaymentNotification
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public YookassaPayment $payment,
        public bool $statusChanged = false
    ) {
    }
}
