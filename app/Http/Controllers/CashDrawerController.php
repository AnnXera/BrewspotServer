<?php

namespace App\Http\Controllers;

use App\Http\Requests\CashDrawerRequest;
use App\Http\Requests\OwnerAnalyticsRequest;
use App\Services\CashDrawerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Cash on hand.
 *   Register (device token, pos.device):  /api/pos/device/cash-drawer
 *   Dashboard (branch.access):             /api/{owner|manager}/branches/{branchUuid}/cash-drawers
 */
class CashDrawerController extends Controller
{
    public function __construct(
        private readonly CashDrawerService $service
    ) {}

    // ── On the register ──────────────────────────────────────────────────

    /** GET /api/pos/device/cash-drawer — the open drawer and its live expected cash. */
    public function state(Request $request): JsonResponse
    {
        return $this->respond($this->service->state($request->user()));
    }

    /** POST /api/pos/device/cash-drawer/open */
    public function open(CashDrawerRequest $request): JsonResponse
    {
        return $this->respond($this->service->open($request->user(), (float) $request->validated('opening_float')), 201);
    }

    /** POST /api/pos/device/cash-drawer/close — count and close (end of day, or ending a shift). */
    public function close(CashDrawerRequest $request): JsonResponse
    {
        return $this->respond($this->service->close($request->user(), $request->validated()));
    }

    /** POST /api/pos/device/cash-drawer/take-over — count another cashier's drawer to take it over. */
    public function takeOver(CashDrawerRequest $request): JsonResponse
    {
        return $this->respond($this->service->takeOver($request->user(), $request->validated()));
    }

    /** POST /api/pos/device/cash-drawer/movements — cash in / cash out. */
    public function movement(CashDrawerRequest $request): JsonResponse
    {
        $data = $request->validated();

        return $this->respond($this->service->addMovement(
            $request->user(),
            $data['type'],
            (float) $data['amount'],
            $data['reason'],
            $data['manager_uuid'] ?? null,
            $data['manager_pin'] ?? null
        ), 201);
    }

    // ── Dashboard ────────────────────────────────────────────────────────

    /** GET .../branches/{branchUuid}/cash-drawers?from=&to=&status=&page= */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from'     => ['nullable', 'date'],
            'to'       => ['nullable', 'date'],
            'status'   => ['nullable', 'in:open,closed'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->respond($this->service->listForBranch($request->attributes->get('branch'), $filters));
    }

    /** GET .../branches/{branchUuid}/cash-drawers/today: cash on hand now, today's cash out and count differences. */
    public function today(Request $request): JsonResponse
    {
        return $this->respond($this->service->branchToday($request->attributes->get('branch')));
    }

    /** GET .../branches/{branchUuid}/cash-drawers/{sessionUuid} — full report with every movement. */
    public function show(Request $request, string $branchUuid, string $sessionUuid): JsonResponse
    {
        return $this->respond($this->service->showForBranch($request->attributes->get('branch'), $sessionUuid));
    }

    /** GET /api/owner/cash-drawers/summary — cash in every branch's drawers now, and today's cash out and differences. */
    public function ownerSummary(Request $request): JsonResponse
    {
        return $this->respond($this->service->ownerSummary($request->user()));
    }

    /** GET /api/owner/analytics/cash?from=&to=&branch= — Analytics, Cash tab. */
    public function ownerAnalytics(OwnerAnalyticsRequest $request): JsonResponse
    {
        return $this->respond($this->service->ownerAnalytics($request->user(), $request->validated()));
    }

    /** PUT .../branches/{branchUuid}/cash-drawers/settings */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['count_on_handover' => ['required', 'boolean']]);

        return $this->respond($this->service->updateSettings(
            $request->user(),
            $request->attributes->get('branch'),
            (bool) $data['count_on_handover']
        ));
    }
}
