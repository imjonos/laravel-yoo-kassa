<?php

declare(strict_types=1);

namespace Nos\Yookassa\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Class IndexRequest
 * @package Nos\CRUD
 */
final class IndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:notification'],
            'event' => ['required', 'string', 'in:payment.succeeded,payment.waiting_for_capture,payment.canceled'],
            'object' => ['required', 'array'],
            'object.id' => ['required', 'string', 'uuid'],
            'object.status' => ['required', 'string', 'in:succeeded,waiting_for_capture,canceled'],
            'object.amount' => ['required', 'array'],
            'object.amount.value' => ['required', 'numeric', 'gt:0'],
            'object.amount.currency' => ['required', 'string', 'size:3'],
        ];
    }
}
