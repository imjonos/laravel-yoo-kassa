<?php

declare(strict_types=1);

namespace Nos\Yookassa\Services;

use Illuminate\Support\Facades\Log;
use Nos\Yookassa\Enums\Currency;
use Nos\Yookassa\Enums\PaymentStatus;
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

    public function setStatus(string $id, PaymentStatus $status): bool
    {
        return $this->paymentRepository->updateByUuid($id, [
            'status' => $status->value
        ]);
    }
}
