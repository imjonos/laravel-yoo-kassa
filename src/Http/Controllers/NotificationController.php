<?php

declare(strict_types=1);

namespace Nos\Yookassa\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Nos\Yookassa\Enums\PaymentStatus;
use Nos\Yookassa\Events\YookassaPaymentNotification;
use Nos\Yookassa\Exceptions\PaymentVerificationException;
use Nos\Yookassa\Http\Requests\IndexRequest;
use Nos\Yookassa\Models\YookassaPayment;
use Nos\Yookassa\Services\PaymentService;
use YooKassa\Model\Notification\NotificationCanceled;
use YooKassa\Model\Notification\NotificationEventType;
use YooKassa\Model\Notification\NotificationSucceeded;
use YooKassa\Model\Notification\NotificationWaitingForCapture;
use YooKassa\Model\Payment\PaymentInterface;

abstract class BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;
}

final class NotificationController extends BaseController
{
    public function __construct(private readonly PaymentService $paymentService)
    {
    }

    public function index(IndexRequest $request): JsonResponse
    {
        $requestBody = $request->all();
        if (($requestBody['event'] === NotificationEventType::PAYMENT_SUCCEEDED)) {
            $notification = new NotificationSucceeded($requestBody);
        } elseif ($requestBody['event'] === NotificationEventType::PAYMENT_WAITING_FOR_CAPTURE) {
            $notification = new NotificationWaitingForCapture($requestBody);
        } else {
            $notification = new NotificationCanceled($requestBody);
        }

        $paymentId = $notification->getObject()->getId();

        $local = $this->paymentService->find($paymentId);
        if ($local === null) {
            return response()->json(['message' => 'Payment not found'], 404);
        }

        try {
            $remote = $this->paymentService->getPayment($paymentId);
        } catch (PaymentVerificationException $e) {
            return response()->json(
                ['message' => $e->temporary ? 'Verification unavailable' : 'Verification failed'],
                $e->temporary ? 503 : 400
            );
        }

        if ($remote === null) {
            return response()->json(['message' => 'Verification failed'], 400);
        }

        $remoteStatus = $remote->getStatus();
        $status = $remoteStatus === null ? null : PaymentStatus::tryFrom($remoteStatus);
        if ($status === null) {
            return response()->json(['message' => 'Unknown payment status'], 400);
        }

        if ($status === PaymentStatus::SUCCEEDED && !$this->amountsMatch($local, $remote)) {
            Log::warning('YooKassa payment amount mismatch', [
                'payment_id' => $paymentId,
                'local_amount' => (string) $local->amount,
                'local_currency' => (string) $local->currency,
                'remote_amount' => (string) $remote->getAmount()?->getValue(),
                'remote_currency' => (string) $remote->getAmount()?->getCurrency(),
            ]);

            return response()->json(['message' => 'Payment amount mismatch'], 422);
        }

        $effectiveStatus = $status;
        if ($this->isFinalStatus($local->status) && $local->status !== $status->value) {
            $effectiveStatus = PaymentStatus::from($local->status);

            Log::warning('Ignoring status downgrade for final YooKassa payment', [
                'payment_id' => $paymentId,
                'local_status' => $local->status,
                'remote_status' => $status->value,
            ]);
        }

        $changed = $local->status !== $effectiveStatus->value;
        if ($changed) {
            $this->paymentService->setStatus($paymentId, $effectiveStatus);
            $local->refresh();
        }

        if ($changed || ($status === PaymentStatus::SUCCEEDED && $effectiveStatus === PaymentStatus::SUCCEEDED)) {
            YookassaPaymentNotification::dispatch($local->refresh(), $changed);
        }

        return response()->json();
    }

    private function isFinalStatus(?string $status): bool
    {
        return $status === PaymentStatus::SUCCEEDED->value
            || $status === PaymentStatus::CANCELED->value;
    }

    private function amountsMatch(YookassaPayment $local, PaymentInterface $remote): bool
    {
        $remoteAmount = $remote->getAmount();
        if ($remoteAmount === null) {
            return false;
        }

        $localCurrency = strtoupper((string) $local->currency);
        $remoteCurrency = strtoupper((string) $remoteAmount->getCurrency());
        if ($localCurrency === '' || $localCurrency !== $remoteCurrency) {
            return false;
        }

        $scale = $this->fractionDigits($localCurrency);
        $localMinorUnits = $this->localMinorUnits($local->amount, $scale);
        $remoteMinorUnits = $this->decimalMinorUnits((string) $remoteAmount->getValue(), $scale);

        return $localMinorUnits !== null
            && $remoteMinorUnits !== null
            && $localMinorUnits === $remoteMinorUnits;
    }

    private function fractionDigits(string $currency): int
    {
        return match ($currency) {
            'JPY', 'KRW' => 0,
            default => 2,
        };
    }

    private function localMinorUnits(mixed $amount, int $scale): ?int
    {
        if (!is_numeric($amount)) {
            return null;
        }

        return $this->decimalMinorUnits(number_format((float) $amount, $scale, '.', ''), $scale);
    }

    private function decimalMinorUnits(string $value, int $scale): ?int
    {
        $value = trim($value);
        if (!preg_match('/^\d+(?:\.\d+)?$/', $value)) {
            return null;
        }

        $parts = explode('.', $value, 2);
        $whole = $parts[0];
        $fraction = $parts[1] ?? '';

        if (strlen($fraction) > $scale) {
            if (trim(substr($fraction, $scale), '0') !== '') {
                return null;
            }
            $fraction = substr($fraction, 0, $scale);
        }

        $fraction = str_pad($fraction, $scale, '0');
        $factor = 10 ** $scale;

        return ((int) $whole) * $factor + (int) ($fraction === '' ? '0' : $fraction);
    }
}
