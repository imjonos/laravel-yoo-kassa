<?php

declare(strict_types=1);

namespace Nos\Yookassa\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Nos\Yookassa\Enums\Currency;
use Nos\Yookassa\Enums\PaymentStatus;
use Nos\Yookassa\Exceptions\PaymentStatusUpdateException;
use Nos\Yookassa\Exceptions\PaymentVerificationException;
use Nos\Yookassa\Interfaces\Repositories\PaymentRepositoryInterface;
use Nos\Yookassa\Models\YookassaPayment;
use YooKassa\Client;
use YooKassa\Common\Exceptions\ApiConnectionException;
use YooKassa\Common\Exceptions\ApiException;
use YooKassa\Common\Exceptions\AuthorizeException;
use YooKassa\Common\Exceptions\BadApiRequestException;
use YooKassa\Common\Exceptions\ExtensionNotFoundException;
use YooKassa\Common\Exceptions\ForbiddenException;
use YooKassa\Common\Exceptions\InternalServerError;
use YooKassa\Common\Exceptions\NotFoundException;
use YooKassa\Common\Exceptions\ResponseProcessingException;
use YooKassa\Common\Exceptions\TooManyRequestsException;
use YooKassa\Common\Exceptions\UnauthorizedException;
use YooKassa\Model\Payment\PaymentInterface;
use YooKassa\Model\Receipt\ReceiptItem;

/**
 * @method PaymentRepositoryInterface getRepository()
 */
final class PaymentService
{
    public function __construct(
        private readonly Client $client,
        private readonly PaymentRepositoryInterface $paymentRepository,
        private readonly string $returnUrl
    ) {
    }

    public function create(
        float $amount,
        string $description = '',
        string $email = '',
        Currency $currency = Currency::RUB,
        bool $capture = true
    ): YookassaPayment {
        $receiptItem = new ReceiptItem();
        $receiptItem->setQuantity(1);
        $receiptItem->setDescription($description);
        $receiptItem->setPrice([
            'value' => $amount,
            'currency' => $currency->name,
        ]);
        $receiptItem->setVatCode(1);
        $receiptItem->setPaymentMode('full_payment');
        $receiptItem->setPaymentSubject('payment');

        $payment = $this->client->createPayment(
            [
                'amount' => [
                    'value' => $amount,
                    'currency' => $currency->name,
                ],
                'confirmation' => [
                    'type' => 'redirect',
                    'return_url' => $this->returnUrl,
                ],
                'capture' => $capture,
                'description' => $description,
                'receipt' => [
                    'customer' => [
                        'email' => $email,
                    ],
                    'items' => [
                        $receiptItem
                    ]
                ],
            ],
            uniqid('', true)
        );

        return $this->paymentRepository->create([
            'id' => $payment->getId(),
            'confirmation_url' => $payment->getConfirmation()->getConfirmationUrl(),
            'status' => $payment->getStatus(),
            'amount' => $payment->getAmount()->getValue(),
            'currency' => $payment->getAmount()->getCurrency(),
            'description' => $payment->getDescription(),
            'metadata' => json_encode($payment->getMetadata() ? $payment->getMetadata()->toArray() : []),
            'recipient_account_id' => $payment->getRecipient()->getAccountId(),
            'recipient_gateway_id' => $payment->getRecipient()->getGatewayId(),
            'refundable' => $payment->getRefundable(),
            'test' => $payment->getTest()
        ]);
    }

    public function find(string $id): ?YookassaPayment
    {
        return $this->paymentRepository->findByUuid($id);
    }

    public function getPayment(string $id): PaymentInterface
    {
        try {
            $payment = $this->client->getPaymentInfo($id);
        } catch (\Throwable $e) {
            $temporary = $this->isTemporaryVerificationError($e);

            Log::warning(
                $temporary
                    ? 'YooKassa payment verification temporarily unavailable'
                    : 'YooKassa payment verification failed',
                [
                    'payment_id' => $id,
                    'error_class' => $e::class,
                    'error_code' => $e->getCode(),
                    'temporary' => $temporary,
                ]
            );

            throw new PaymentVerificationException($temporary, 'YooKassa payment verification failed', $e);
        }

        if ($payment === null) {
            Log::warning('YooKassa payment verification failed', [
                'payment_id' => $id,
                'error_code' => 0,
                'temporary' => false,
            ]);

            throw new PaymentVerificationException(false, 'YooKassa payment verification failed');
        }

        return $payment;
    }

    private function isTemporaryVerificationError(\Throwable $e): bool
    {
        if ($e instanceof ApiConnectionException) {
            return true;
        }

        if ($e instanceof TooManyRequestsException || $e instanceof InternalServerError || $e instanceof ResponseProcessingException) {
            return true;
        }

        if ($e instanceof ApiException) {
            $code = $e->getCode();

            return $code === 429 || $code >= 500;
        }

        return false;
    }

    /**
     * @return array{payment: ?YookassaPayment, statusChanged: bool, shouldDispatch: bool, amountMismatch: bool}
     */
    public function applyVerifiedStatus(string $id, PaymentStatus $status, PaymentInterface $remote): array
    {
        return DB::transaction(function () use ($id, $status, $remote): array {
            $payment = $this->paymentRepository->findByUuidForUpdate($id);
            if ($payment === null) {
                return [
                    'payment' => null,
                    'statusChanged' => false,
                    'shouldDispatch' => false,
                    'amountMismatch' => false,
                ];
            }

            if ($status === PaymentStatus::SUCCEEDED && !$this->amountsMatch($payment, $remote)) {
                Log::warning('YooKassa payment amount mismatch', [
                    'payment_id' => $id,
                    'local_amount' => (string) $payment->amount,
                    'local_currency' => (string) $payment->currency,
                    'remote_amount' => (string) $remote->getAmount()?->getValue(),
                    'remote_currency' => (string) $remote->getAmount()?->getCurrency(),
                ]);

                return [
                    'payment' => $payment,
                    'statusChanged' => false,
                    'shouldDispatch' => false,
                    'amountMismatch' => true,
                ];
            }

            $effectiveStatus = $status;
            if (!$this->isTransitionAllowed($payment->status, $status)) {
                $effectiveStatus = PaymentStatus::tryFrom((string) $payment->status);

                Log::warning('Ignoring forbidden YooKassa payment status transition', [
                    'payment_id' => $id,
                    'local_status' => $payment->status,
                    'remote_status' => $status->value,
                ]);
            }

            $changed = $effectiveStatus !== null && $payment->status !== $effectiveStatus->value;
            if ($changed) {
                if (!$this->paymentRepository->updateByUuid($id, ['status' => $effectiveStatus->value])) {
                    throw new PaymentStatusUpdateException('Failed to update YooKassa payment status');
                }
                $payment->refresh();
            }

            $shouldDispatch = $changed
                || ($status === PaymentStatus::SUCCEEDED
                    && $effectiveStatus === PaymentStatus::SUCCEEDED);

            return [
                'payment' => $payment,
                'statusChanged' => $changed,
                'shouldDispatch' => $shouldDispatch,
                'amountMismatch' => false,
            ];
        });
    }

    private function isTransitionAllowed(?string $currentStatus, PaymentStatus $nextStatus): bool
    {
        if ($currentStatus === $nextStatus->value) {
            return true;
        }

        if ($currentStatus === null) {
            return true;
        }

        if ($currentStatus === PaymentStatus::PENDING->value) {
            return true;
        }

        if ($currentStatus === PaymentStatus::WAITING_FOR_CAPTURE->value) {
            return $nextStatus === PaymentStatus::SUCCEEDED
                || $nextStatus === PaymentStatus::CANCELED;
        }

        return false;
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

    public function setStatus(string $id, PaymentStatus $status): bool
    {
        return $this->paymentRepository->updateByUuid($id, [
            'status' => $status->value
        ]);
    }
}
