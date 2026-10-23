<?php

namespace App\Http\Requests;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OrderStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->is_admin === true;
    }

    public function rules(): array
    {
        return ['status' => ['required', Rule::in(Order::STATUSES)], 'payment_status' => ['required', Rule::in(['pending', 'paid', 'failed', 'refunded'])]];
    }
}
