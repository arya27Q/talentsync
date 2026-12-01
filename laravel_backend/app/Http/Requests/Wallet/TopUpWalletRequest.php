<?php

namespace App\Http\Requests\Wallet;

use Illuminate\Foundation\Http\FormRequest;

class TopUpWalletRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount_tc' => ['required', 'integer', 'min:10', 'max:100000'],
            'payment_channel' => ['sometimes', 'string', 'in:qris_sandbox,va_bca,va_mandiri,gopay'],
            'payment_reference' => ['sometimes', 'nullable', 'string', 'max:80'],
            'settlement_status' => ['sometimes', 'nullable', 'string', 'max:30'],
        ];
    }

    public function messages(): array
    {
        return [
            'amount_tc.required' => 'Nominal top-up wajib diisi.',
            'amount_tc.integer' => 'Nominal top-up harus berupa angka bulat.',
            'amount_tc.min' => 'Minimal top-up adalah 10 TC (Rp10.000).',
            'amount_tc.max' => 'Maksimal top-up adalah 100.000 TC per transaksi.',
            'payment_channel.in' => 'Metode pembayaran tidak dikenali oleh sistem.',
        ];
    }
}
