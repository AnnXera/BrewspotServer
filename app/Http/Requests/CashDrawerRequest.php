<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\RespondsWithFirstJsonError;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Register cash drawer actions. Which fields apply depends on the route:
 *
 *   POST /api/pos/device/cash-drawer/open       opening_float
 *   POST /api/pos/device/cash-drawer/close      counted_cash, close_reason, denominations, note,
 *                                               manager_uuid + manager_pin (difference over the limit),
 *                                               staff_uuid + staff_pin (after hours, nobody signed in)
 *   POST /api/pos/device/cash-drawer/take-over  counted_cash, denominations, note, manager_uuid + manager_pin
 *   POST /api/pos/device/cash-drawer/movements  type, amount, reason, manager_uuid + manager_pin (cash out)
 */
class CashDrawerRequest extends FormRequest
{
    use RespondsWithFirstJsonError;

    public function rules(): array
    {
        $money = ['numeric', 'min:0', 'max:1000000'];

        return match (true) {
            $this->routeIs('pos.cash-drawer.open') => [
                'opening_float' => ['required', ...$money],
            ],
            $this->routeIs('pos.cash-drawer.movements') => [
                'type'         => ['required', 'in:cash_in,cash_out'],
                'amount'       => ['required', ...$money],
                'reason'       => ['required', 'string', 'max:255', 'not_regex:/^\s*$/'],
                'manager_uuid' => ['nullable', 'string'],
                'manager_pin'  => ['nullable', 'string'],
            ],
            default => [ // close, take-over
                'counted_cash'    => ['required', ...$money],
                'close_reason'    => ['nullable', 'in:handover,end_of_day'],
                'denominations'   => ['nullable', 'array', 'max:20'],
                'denominations.*' => ['integer', 'min:0', 'max:100000'],
                'note'            => ['nullable', 'string', 'max:255'],
                'manager_uuid'    => ['nullable', 'string'],
                'manager_pin'     => ['nullable', 'string'],
                'staff_uuid'      => ['nullable', 'string'],
                'staff_pin'       => ['nullable', 'string'],
            ],
        };
    }

    public function messages(): array
    {
        return [
            'reason.required'  => 'Give a reason.',
            'reason.not_regex' => 'Give a reason.',
        ];
    }
}
