<?php

namespace App\Http\Requests;

use App\Services\Money;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SendPaymentRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'regex:'.Money::DOLLARS_PATTERN, 'numeric', 'gt:0'],
            'counterparty_name' => ['required', 'string', 'max:22'],
            'routing_number' => ['required', 'digits:9'],
            'account_number' => ['required', 'regex:/^\d{4,17}$/'],
            'request_key' => ['required', 'uuid'],
        ];
    }
}
