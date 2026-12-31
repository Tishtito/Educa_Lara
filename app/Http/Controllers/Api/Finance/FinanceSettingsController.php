<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Finance;

use App\Domain\Finance\Reports\FinanceSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET/PUT /api/finance/settings: how to pay, and automatic reminders. */
class FinanceSettingsController extends Controller
{
    public function __construct(private readonly FinanceSettings $settings) {}

    public function show(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->settings->get()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'payment_instructions' => ['present', 'nullable', 'string', 'max:2000'],
            'reminders' => ['required', 'array'],
            'reminders.enabled' => ['required', 'boolean'],
            'reminders.days_before' => ['required', 'integer', 'between:0,60'],
            'reminders.every_days_after' => ['required', 'integer', 'between:1,90'],
        ]);

        $this->settings->save([
            'payment_instructions' => $data['payment_instructions'],
            'reminders' => [
                'enabled' => $request->boolean('reminders.enabled'),
                'days_before' => (int) $data['reminders']['days_before'],
                'every_days_after' => (int) $data['reminders']['every_days_after'],
            ],
        ]);

        return $this->show();
    }
}
