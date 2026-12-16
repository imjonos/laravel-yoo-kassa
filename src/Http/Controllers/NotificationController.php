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
use Nos\Yookassa\Exceptions\PaymentStatusUpdateException;
use Nos\Yookassa\Exceptions\PaymentVerificationException;
use Nos\Yookassa\Http\Requests\IndexRequest;
use Nos\Yookassa\Services\PaymentService;
use YooKassa\Model\Notification\NotificationCanceled;
use YooKassa\Model\Notification\NotificationEventType;
use YooKassa\Model\Notification\NotificationSucceeded;
use YooKassa\Model\Notification\NotificationWaitingForCapture;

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

        $remoteStatus = $remote->getStatus();
        $status = $remoteStatus === null ? null : PaymentStatus::tryFrom($remoteStatus);
        if ($status === null) {
            return response()->json(['message' => 'Unknown payment status'], 400);
        }

        try {
            $result = $this->paymentService->applyVerifiedStatus($paymentId, $status, $remote);
        } catch (PaymentStatusUpdateException $e) {
            Log::error('YooKassa payment status update failed', [
                'payment_id' => $paymentId,
            ]);

            return response()->json(['message' => 'Payment status update failed'], 500);
        }

        if ($result['amountMismatch']) {
            return response()->json(['message' => 'Payment amount mismatch'], 422);
        }

        if ($result['payment'] === null) {
            return response()->json(['message' => 'Payment not found'], 404);
        }

        if ($result['shouldDispatch']) {
            YookassaPaymentNotification::dispatch($result['payment'], $result['statusChanged']);
        }

        return response()->json();
    }
}
