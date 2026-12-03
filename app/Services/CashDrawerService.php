<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\CafeBranch;
use App\Models\CafeStaff;
use App\Models\CashDrawerSession;
use App\Models\CashMovement;
use App\Models\PosDevice;
use App\Models\Transaction;
use App\Models\User;
use App\Repository\CashDrawerRepository;
use App\Repository\OwnerDashboardRepository;
use App\Repository\PosDeviceRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cash on hand: one drawer per register.
 *
 *   Open      — the cashier enters the starting cash. Sales need an open drawer.
 *   Live      — expected cash = starting cash + cash sales + cash in - cash out - cash refunds.
 *   Close     — the cashier counts the drawer without seeing what was expected (blind count);
 *               the difference is saved. Over the limit, a manager or owner accepts it with their PIN.
 *   Handover  — branch setting. When on, a drawer belongs to the cashier who opened it. A
 *               different cashier must count it to take over, which closes it and opens the
 *               next one with the counted cash, so each cashier has their own short/over.
 *
 * Results carry an `http` key on failure that the controller turns into the status code.
 */
class CashDrawerService
{
    private const MAX_AMOUNT = 1_000_000;

    public function __construct(
        private readonly CashDrawerRepository $repo,
        private readonly PosDeviceRepository $devices,
        private readonly RegisterApprovalService $approvals,
        private readonly StaffPinService $pins,
        private readonly BranchAlertService $alerts,
        private readonly ActivityLogService $activity,
        private readonly OwnerDashboardRepository $dashboard,
    ) {}

    /** Differences up to this many pesos are accepted without a manager. */
    public static function varianceLimit(): float
    {
        return (float) config('pos.cash_variance_limit', 50);
    }

    // ── On the register ──────────────────────────────────────────────────

    public function state(PosDevice $device): array
    {
        return ['success' => true, 'drawer' => $this->deviceState($device)];
    }

    /**
     * Whether the register can take money right now. Checkout, cash in/out and cash
     * refunds call this; on success `session` is the open drawer.
     *
     * @return array{success: true, session: CashDrawerSession}|array{success: false, http: int, message: string, drawer: array}
     */
    public function readyForSale(PosDevice $device): array
    {
        $session = $this->repo->findOpenForDevice($device->device_id);

        if (! $session) {
            return [
                'success' => false,
                'http'    => 409,
                'message' => 'Open the cash drawer first.',
                'drawer'  => $this->deviceState($device),
            ];
        }

        if ($this->needsHandover($device, $session)) {
            $holder = $session->openedBy?->user?->firstname ?? 'the last cashier';

            return [
                'success' => false,
                'http'    => 409,
                'message' => "Count the drawer to take over from {$holder}.",
                'drawer'  => $this->deviceState($device),
            ];
        }

        return ['success' => true, 'session' => $session];
    }

    public function open(PosDevice $device, float $openingFloat): array
    {
        $staff = $this->activeStaff($device);
        if (! $staff) {
            return ['success' => false, 'http' => 403, 'message' => 'Register is locked.'];
        }

        if ($error = $this->invalidAmount($openingFloat, 'Starting cash', allowZero: true)) {
            return $error;
        }

        $session = DB::transaction(function () use ($device, $staff, $openingFloat) {
            $this->repo->lockDevice($device);

            if ($this->repo->findOpenForDevice($device->device_id)) {
                return null;
            }

            return $this->repo->create([
                'branch_id'          => $device->branch_id,
                'device_id'          => $device->device_id,
                'opened_by_staff_id' => $staff->staff_id,
                'opened_at'          => Carbon::now(),
                'opening_float'      => round($openingFloat, 2),
                'status'             => CashDrawerSession::OPEN,
            ]);
        });

        if (! $session) {
            return ['success' => false, 'http' => 409, 'message' => 'The cash drawer is already open.', 'drawer' => $this->deviceState($device)];
        }

        $this->activity->cashDrawer($device, $staff, ActivityLog::POS_DRAWER_OPENED,
            "Opened the cash drawer with {$this->peso($session->opening_float)}",
            ['drawer_uuid' => $session->uuid, 'opening_float' => (float) $session->opening_float]);

        return ['success' => true, 'message' => 'Cash drawer opened.', 'drawer' => $this->deviceState($device)];
    }

    /**
     * Count and close the drawer.
     *
     * During opening hours the cashier signed in on the register counts. After closing
     * time nobody is signed in, so the person counting picks their name and enters their
     * PIN ($staffUuid, $staffPin).
     *
     * @param  array{counted_cash: float, close_reason?: string|null, denominations?: array|null, note?: string|null, manager_uuid?: string|null, manager_pin?: string|null, staff_uuid?: string|null, staff_pin?: string|null}  $data
     */
    public function close(PosDevice $device, array $data): array
    {
        $counter = $this->counter($device, $data['staff_uuid'] ?? null, $data['staff_pin'] ?? null);
        if (isset($counter['http'])) {
            return $counter;
        }
        /** @var CafeStaff $counter */

        $reason = ($data['close_reason'] ?? null) === CashDrawerSession::CLOSE_HANDOVER
            ? CashDrawerSession::CLOSE_HANDOVER
            : CashDrawerSession::CLOSE_END_OF_DAY;

        $result = $this->countAndClose($device, $counter, $reason, $data);
        if (! $result['success']) {
            return $result;
        }

        return [
            'success' => true,
            'message' => 'Cash drawer closed.',
            'report'  => $result['report'],
            'drawer'  => $this->deviceState($device),
        ];
    }

    /**
     * Handover on: a cashier who did not open the drawer counts it, which closes the
     * previous cashier's drawer and opens theirs with the counted cash.
     *
     * @param  array{counted_cash: float, denominations?: array|null, note?: string|null, manager_uuid?: string|null, manager_pin?: string|null}  $data
     */
    public function takeOver(PosDevice $device, array $data): array
    {
        $staff = $this->activeStaff($device);
        if (! $staff) {
            return ['success' => false, 'http' => 403, 'message' => 'Register is locked.'];
        }

        $session = $this->repo->findOpenForDevice($device->device_id);
        if (! $session || ! $this->needsHandover($device, $session)) {
            return ['success' => false, 'http' => 409, 'message' => 'There is no drawer to take over.', 'drawer' => $this->deviceState($device)];
        }

        $result = $this->countAndClose($device, $staff, CashDrawerSession::CLOSE_HANDOVER, $data, openNext: true);
        if (! $result['success']) {
            return $result;
        }

        return [
            'success' => true,
            'message' => 'Drawer counted. It is yours now.',
            'report'  => $result['report'],
            'drawer'  => $this->deviceState($device),
        ];
    }

    /** Cash added to or taken out of the drawer. Taking cash out needs a manager or owner. */
    public function addMovement(PosDevice $device, string $type, float $amount, string $reason, ?string $managerUuid, ?string $managerPin): array
    {
        $staff = $this->activeStaff($device);
        if (! $staff) {
            return ['success' => false, 'http' => 403, 'message' => 'Register is locked.'];
        }

        if (! in_array($type, [CashMovement::CASH_IN, CashMovement::CASH_OUT], true)) {
            return ['success' => false, 'http' => 422, 'message' => 'Choose cash in or cash out.'];
        }

        if ($error = $this->invalidAmount($amount, 'Amount')) {
            return $error;
        }

        $ready = $this->readyForSale($device);
        if (! $ready['success']) {
            return $ready;
        }

        if ($type === CashMovement::CASH_OUT && $amount > $this->expected($ready['session'])) {
            return ['success' => false, 'http' => 422, 'message' => 'That is more cash than the drawer should hold.'];
        }

        $approver = null;
        if ($type === CashMovement::CASH_OUT) {
            if (! $managerUuid || ! $managerPin) {
                return ['success' => false, 'http' => 422, 'requires_approval' => true, 'message' => 'A manager must approve taking cash out.'];
            }

            $approval = $this->approvals->approve($device, $managerUuid, $managerPin, 'cash out');
            if (! $approval['success']) {
                return $approval;
            }
            $approver = $approval['user'];
        }

        $movement = DB::transaction(function () use ($device, $staff, $type, $amount, $reason, $approver) {
            $session = $this->repo->lockOpenForDevice($device->device_id);
            if (! $session) {
                return null;
            }

            if ($type === CashMovement::CASH_OUT && $amount > $this->expected($session)) {
                return 'too_much';
            }

            return $this->repo->addMovement($session, [
                'type'        => $type,
                'amount'      => round($amount, 2),
                'reason'      => trim($reason),
                'staff_id'    => $staff->staff_id,
                'approved_by' => $approver?->user_id,
            ]);
        });

        if ($movement === null) {
            return ['success' => false, 'http' => 409, 'message' => 'Open the cash drawer first.', 'drawer' => $this->deviceState($device)];
        }
        if ($movement === 'too_much') {
            return ['success' => false, 'http' => 422, 'message' => 'That is more cash than the drawer should hold.'];
        }

        $isIn = $type === CashMovement::CASH_IN;
        $description = ($isIn ? 'Added ' : 'Took out ') . $this->peso($movement->amount) . ($isIn ? ' to' : ' from') . ' the cash drawer: ' . $movement->reason;
        if ($approver) {
            $description .= " (approved by {$approver->firstname} {$approver->lastname})";
        }

        $this->activity->cashDrawer($device, $staff, $isIn ? ActivityLog::POS_CASH_IN : ActivityLog::POS_CASH_OUT, $description, [
            'amount' => (float) $movement->amount,
            'reason' => $movement->reason,
        ]);

        return [
            'success' => true,
            'message' => $isIn ? 'Cash added.' : 'Cash taken out.',
            'drawer'  => $this->deviceState($device),
        ];
    }

    /**
     * Cash handed back for a refund or void comes out of the drawer open now, which may
     * not be the one the sale was rung up in. Called inside the refund's DB transaction.
     */
    public function recordRefund(CashDrawerSession $session, PosDevice $device, Transaction $transaction, float $amount, User $approver, ?string $reason): void
    {
        if ($amount <= 0) {
            return;
        }

        $this->repo->addMovement($session, [
            'type'           => CashMovement::REFUND,
            'amount'         => round($amount, 2),
            'reason'         => $reason ? trim($reason) : null,
            'staff_id'       => $device->active_staff_id,
            'approved_by'    => $approver->user_id,
            'transaction_id' => $transaction->transaction_id,
        ]);
    }

    /** Whether a sale was paid in cash, so refunding it hands cash back. */
    public static function paidInCash(Transaction $transaction): bool
    {
        $transaction->loadMissing('payments');

        return $transaction->payments->contains('payment_method_type', 'cash');
    }

    // ── Dashboard (owner / manager) ──────────────────────────────────────

    /** @param  array{from?: string|null, to?: string|null, status?: string|null, per_page?: int}  $filters */
    public function listForBranch(CafeBranch $branch, array $filters): array
    {
        $page = $this->repo->paginateForBranch($branch->branch_id, $filters);

        return [
            'success'  => true,
            'settings' => $this->settings($branch),
            'sessions' => collect($page->items())->map(fn (CashDrawerSession $s) => $this->summary($s))->values(),
            'meta'     => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
            ],
        ];
    }

    public function showForBranch(CafeBranch $branch, string $uuid): array
    {
        $session = $this->repo->findForBranch($branch->branch_id, $uuid);

        if (! $session) {
            return ['success' => false, 'http' => 404, 'message' => 'Cash drawer not found.'];
        }

        return ['success' => true, 'session' => $this->report($session)];
    }

    public function updateSettings(User $actor, CafeBranch $branch, bool $countOnHandover): array
    {
        if ($branch->cash_count_on_handover !== $countOnHandover) {
            $branch->forceFill(['cash_count_on_handover' => $countOnHandover])->save();

            $this->activity->posSettings($actor, $branch, ActivityLog::POS_DRAWER_SETTINGS,
                $countOnHandover
                    ? 'Turned on drawer counts when a different cashier takes over the register'
                    : 'Turned off drawer counts when a different cashier takes over the register',
                ['cash_count_on_handover' => $countOnHandover]);
        }

        return ['success' => true, 'message' => 'Cash drawer settings saved.', 'settings' => $this->settings($branch)];
    }

    // ── Owner dashboard ──────────────────────────────────────────────────

    /**
     * Cash across the owner's branches: what the open drawers should hold now, and today's
     * cash taken out, cash refunds and count differences. Branches that can't operate
     * (pending, rejected) are left out.
     */
    public function ownerSummary(User $owner): array
    {
        return $this->todaySummary($this->dashboard->branchesByOwner($owner->user_id)
            ->filter(fn ($b) => in_array($b->status, CafeBranch::OPERATIONAL_STATUSES, true))
            ->values());
    }

    /** The same picture for one branch (manager dashboard). */
    public function branchToday(CafeBranch $branch): array
    {
        return $this->todaySummary(collect([$branch]));
    }

    /** @param  \Illuminate\Support\Collection<int, CafeBranch>  $branches */
    private function todaySummary(\Illuminate\Support\Collection $branches): array
    {
        $ids = $branches->pluck('branch_id')->all();

        $from = Carbon::today();
        $to = Carbon::now();

        $open = $this->repo->openForBranches($ids)->groupBy('branch_id');
        $closed = $this->repo->closedBetween($ids, $from, $to)->groupBy('branch_id');
        $moves = $this->repo->movementTotalsBetween($ids, $from, $to)->groupBy('branch_id');

        $rows = $branches->map(function ($branch) use ($open, $closed, $moves) {
            $drawers = ($open->get($branch->branch_id) ?? collect())->map(fn (CashDrawerSession $s) => [
                'uuid'          => $s->uuid,
                'device_name'   => $s->device?->name,
                'opened_by'     => $this->personName($s->openedBy),
                'opened_at'     => $s->opened_at?->toIso8601String(),
                'expected_cash' => $this->expected($s),
                'is_today'      => (bool) $s->opened_at?->isToday(),
            ])->values();

            $counts = $closed->get($branch->branch_id) ?? collect();
            $byType = ($moves->get($branch->branch_id) ?? collect())->pluck('total', 'type');
            $variances = $counts->map(fn ($s) => (float) $s->variance);

            return [
                'uuid'           => $branch->uuid,
                'name'           => $branch->branch_name,
                'branch_type'    => $branch->branch_type,
                'cash_on_hand'   => round($drawers->sum('expected_cash'), 2),
                'open_drawers'   => $drawers->all(),
                'stale_drawers'  => $drawers->where('is_today', false)->count(), // left open from an earlier day
                'counts_today'   => $counts->count(),
                'counted_today'  => round((float) $counts->sum('counted_cash'), 2),
                'short_today'    => round(abs($variances->filter(fn ($v) => $v < 0)->sum()), 2),
                'over_today'     => round($variances->filter(fn ($v) => $v > 0)->sum(), 2),
                'cash_in_today'  => round((float) ($byType[CashMovement::CASH_IN] ?? 0), 2),
                'cash_out_today' => round((float) ($byType[CashMovement::CASH_OUT] ?? 0), 2),
                'refunds_today'  => round((float) ($byType[CashMovement::REFUND] ?? 0), 2),
            ];
        })->sortByDesc('cash_on_hand')->values();

        $sum = fn (string $key) => round((float) $rows->sum($key), 2);

        return [
            'success'      => true,
            'generated_at' => $to->toIso8601String(),
            'totals'       => [
                'cash_on_hand'   => $sum('cash_on_hand'),
                'open_drawers'   => $rows->sum(fn ($r) => count($r['open_drawers'])),
                'stale_drawers'  => $rows->sum('stale_drawers'),
                'counts_today'   => $rows->sum('counts_today'),
                'counted_today'  => $sum('counted_today'),
                'short_today'    => $sum('short_today'),
                'over_today'     => $sum('over_today'),
                'cash_in_today'  => $sum('cash_in_today'),
                'cash_out_today' => $sum('cash_out_today'),
                'refunds_today'  => $sum('refunds_today'),
            ],
            'branches' => $rows->all(),
        ];
    }

    /**
     * Analytics, Cash tab: cash taken in, taken out, refunded and counted over a date range,
     * per branch and per day, with every count and cash out listed.
     *
     * @param  array{from?: string, to?: string, branch?: string|null}  $filters
     */
    public function ownerAnalytics(User $owner, array $filters): array
    {
        $to = isset($filters['to']) ? Carbon::parse($filters['to'])->endOfDay() : Carbon::today()->endOfDay();
        $from = isset($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        $all = $this->dashboard->branchesByOwner($owner->user_id);
        $branch = null;
        if (! empty($filters['branch'])) {
            $branch = $all->firstWhere('uuid', $filters['branch']);
            if (! $branch) {
                return ['success' => false, 'http' => 404, 'message' => 'Branch not found.'];
            }
        }
        $branches = $branch ? collect([$branch]) : $all->filter(fn ($b) => in_array($b->status, CafeBranch::OPERATIONAL_STATUSES, true))->values();
        $ids = $branches->pluck('branch_id')->all();
        $names = $branches->pluck('branch_name', 'branch_id');

        $sales = $this->repo->cashSalesBetween($ids, $from, $to);
        $moves = $this->repo->movementTotalsBetween($ids, $from, $to)->groupBy('branch_id');
        $counts = $this->repo->countsBetween($ids, $from, $to);
        $cashOuts = $this->repo->cashOutsBetween($ids, $from, $to);
        $countsBy = $counts->groupBy('branch_id');

        $rows = $branches->map(function ($b) use ($sales, $moves, $countsBy) {
            $byType = ($moves->get($b->branch_id) ?? collect())->pluck('total', 'type');
            $variances = ($countsBy->get($b->branch_id) ?? collect())->map(fn ($s) => (float) $s->variance);
            $short = round(abs($variances->filter(fn ($v) => $v < 0)->sum()), 2);
            $over = round($variances->filter(fn ($v) => $v > 0)->sum(), 2);

            return [
                'uuid'        => $b->uuid,
                'name'        => $b->branch_name,
                'branch_type' => $b->branch_type,
                'cash_sales'  => round((float) ($sales->get($b->branch_id)->total ?? 0), 2),
                'cash_orders' => (int) ($sales->get($b->branch_id)->count ?? 0),
                'cash_in'     => round((float) ($byType[CashMovement::CASH_IN] ?? 0), 2),
                'cash_out'    => round((float) ($byType[CashMovement::CASH_OUT] ?? 0), 2),
                'refunds'     => round((float) ($byType[CashMovement::REFUND] ?? 0), 2),
                'counts'      => $variances->count(),
                'short'       => $short,
                'over'        => $over,
                'difference'  => round($over - $short, 2),
            ];
        })->sortByDesc('cash_sales')->values();

        // One point per day in the range: cash taken out, and the net count difference.
        $outByDay = $cashOuts->groupBy(fn ($m) => $m->created_at->toDateString())->map(fn ($g) => $g->sum(fn ($m) => (float) $m->amount));
        $diffByDay = $counts->groupBy(fn ($s) => $s->closed_at->toDateString())->map(fn ($g) => $g->sum(fn ($s) => (float) $s->variance));
        $days = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $key = $d->toDateString();
            $days[] = [
                'date'       => $key,
                'cash_out'   => round((float) ($outByDay[$key] ?? 0), 2),
                'difference' => round((float) ($diffByDay[$key] ?? 0), 2),
            ];
        }

        $sum = fn (string $key) => round((float) $rows->sum($key), 2);

        return [
            'success' => true,
            'filters' => [
                'from'   => $from->toDateString(),
                'to'     => $to->toDateString(),
                'branch' => $branch ? ['uuid' => $branch->uuid, 'name' => $branch->branch_name] : null,
            ],
            'totals' => [
                'cash_sales'  => $sum('cash_sales'),
                'cash_orders' => $rows->sum('cash_orders'),
                'cash_in'     => $sum('cash_in'),
                'cash_out'    => $sum('cash_out'),
                'refunds'     => $sum('refunds'),
                'counts'      => $rows->sum('counts'),
                'short'       => $sum('short'),
                'over'        => $sum('over'),
                'difference'  => $sum('difference'),
            ],
            'branches' => $rows->all(),
            'days'     => $days,
            'counts'   => $counts->map(fn (CashDrawerSession $s) => [
                'uuid'         => $s->uuid,
                'branch'       => $names[$s->branch_id] ?? null,
                'device_name'  => $s->device?->name,
                'closed_at'    => $s->closed_at?->toIso8601String(),
                'closed_by'    => $this->personName($s->closedBy),
                'close_reason' => $s->close_reason,
                'expected'     => (float) $s->expected_cash,
                'counted'      => (float) $s->counted_cash,
                'variance'     => (float) $s->variance,
                'approved_by'  => $s->approver ? trim("{$s->approver->firstname} {$s->approver->lastname}") : null,
            ])->values()->all(),
            'cash_outs' => $cashOuts->map(fn (CashMovement $m) => [
                'uuid'        => $m->uuid,
                'branch'      => $names[$m->session?->branch_id] ?? null,
                'device_name' => $m->session?->device?->name,
                'created_at'  => $m->created_at?->toIso8601String(),
                'amount'      => (float) $m->amount,
                'reason'      => $m->reason,
                'staff'       => $this->personName($m->staff),
                'approved_by' => $m->approver ? trim("{$m->approver->firstname} {$m->approver->lastname}") : null,
            ])->values()->all(),
        ];
    }

    // ── Internals ────────────────────────────────────────────────────────

    /**
     * Shared by close and take over: works out what was expected, asks for a manager when
     * the difference is over the limit, then closes (and for a takeover, opens the next drawer).
     *
     * @return array{success: true, report: array}|array{success: false, http: int, message: string}
     */
    private function countAndClose(PosDevice $device, CafeStaff $counter, string $reason, array $data, bool $openNext = false): array
    {
        $counted = (float) $data['counted_cash'];
        if ($error = $this->invalidAmount($counted, 'Counted cash', allowZero: true)) {
            return $error;
        }

        $session = $this->repo->findOpenForDevice($device->device_id);
        if (! $session) {
            return ['success' => false, 'http' => 409, 'message' => 'The cash drawer is not open.', 'drawer' => $this->deviceState($device)];
        }

        // Checked before the PIN, so a count within the limit never needs one.
        $variance = round($counted - $this->expected($session), 2);
        $approver = null;

        if (abs($variance) > self::varianceLimit()) {
            if (empty($data['manager_uuid']) || empty($data['manager_pin'])) {
                // The count is in, so showing the difference no longer spoils the blind count.
                return [
                    'success'           => false,
                    'http'              => 422,
                    'requires_approval' => true,
                    'variance'          => $variance,
                    'limit'             => self::varianceLimit(),
                    'message'           => 'The count is ' . ($variance < 0 ? 'short' : 'over') . ' by ' . $this->peso(abs($variance)) . '. A manager must approve it.',
                ];
            }

            $approval = $this->approvals->approve($device, $data['manager_uuid'], $data['manager_pin'], 'cash differences');
            if (! $approval['success']) {
                return $approval;
            }
            $approver = $approval['user'];
        }

        $closed = DB::transaction(function () use ($device, $counter, $reason, $data, $counted, $approver, $openNext) {
            $locked = $this->repo->lockOpenForDevice($device->device_id);
            if (! $locked) {
                return null;
            }

            $expected = $this->expected($locked);
            $variance = round($counted - $expected, 2);

            // A sale or refund landed between the check and now and pushed it over the limit.
            if (abs($variance) > self::varianceLimit() && ! $approver) {
                return 'needs_approval';
            }

            $locked->fill([
                'status'             => CashDrawerSession::CLOSED,
                'closed_by_staff_id' => $counter->staff_id,
                'closed_at'          => Carbon::now(),
                'close_reason'       => $reason,
                'expected_cash'      => $expected,
                'counted_cash'       => round($counted, 2),
                'variance'           => $variance,
                'denominations'      => $this->cleanDenominations($data['denominations'] ?? null),
                'close_note'         => ! empty($data['note']) ? trim($data['note']) : null,
                'approved_by'        => $approver?->user_id,
            ]);
            $this->repo->save($locked);

            if ($openNext) {
                $this->repo->create([
                    'branch_id'          => $device->branch_id,
                    'device_id'          => $device->device_id,
                    'opened_by_staff_id' => $counter->staff_id,
                    'opened_at'          => Carbon::now(),
                    'opening_float'      => round($counted, 2),
                    'status'             => CashDrawerSession::OPEN,
                ]);
            }

            return $locked;
        });

        if ($closed === null) {
            return ['success' => false, 'http' => 409, 'message' => 'The cash drawer is not open.', 'drawer' => $this->deviceState($device)];
        }
        if ($closed === 'needs_approval') {
            return ['success' => false, 'http' => 409, 'message' => 'The drawer changed while you were counting. Count it again.'];
        }

        $difference = (float) $closed->variance == 0.0
            ? 'no difference'
            : ((float) $closed->variance < 0 ? 'short ' : 'over ') . $this->peso(abs((float) $closed->variance));

        $this->activity->cashDrawer($device, $counter, ActivityLog::POS_DRAWER_CLOSED,
            ($reason === CashDrawerSession::CLOSE_HANDOVER ? 'Counted the cash drawer for a handover: ' : 'Closed the cash drawer: ')
                . "counted {$this->peso($closed->counted_cash)}, {$difference}",
            [
                'drawer_uuid' => $closed->uuid,
                'reason'      => $reason,
                'expected'    => (float) $closed->expected_cash,
                'counted'     => (float) $closed->counted_cash,
                'variance'    => (float) $closed->variance,
            ]);

        return ['success' => true, 'report' => $this->report($closed->fresh(['device', 'openedBy.user', 'closedBy.user', 'approver']))];
    }

    /** What the register needs to show: is there a drawer, whose is it, and the live total. */
    private function deviceState(PosDevice $device): array
    {
        $device->loadMissing('branch');
        $session = $this->repo->findOpenForDevice($device->device_id);
        $countOnHandover = (bool) $device->branch?->cash_count_on_handover;

        $status = 'closed';
        if ($session) {
            $status = $this->needsHandover($device, $session) ? 'handover' : 'open';
        }

        // Starting cash to suggest: what the last drawer was counted at, when it was handed over.
        $suggested = null;
        if (! $session) {
            $last = $this->repo->lastClosedForDevice($device->device_id);
            if ($last && $last->close_reason === CashDrawerSession::CLOSE_HANDOVER) {
                $suggested = (float) $last->counted_cash;
            }
        }

        return [
            'status'            => $status, // closed | open | handover
            'count_on_handover' => $countOnHandover,
            'variance_limit'    => self::varianceLimit(),
            'suggested_float'   => $suggested,
            'session'           => $session ? $this->summary($session, live: true) : null,
            // After closing time nobody is signed in: whoever counts picks their name.
            'counters'          => $device->active_staff_id ? [] : $this->counters($device),
        ];
    }

    private function needsHandover(PosDevice $device, CashDrawerSession $session): bool
    {
        $device->loadMissing('branch');

        return (bool) $device->branch?->cash_count_on_handover
            && $device->active_staff_id
            && (int) $session->opened_by_staff_id !== (int) $device->active_staff_id;
    }

    private function expected(CashDrawerSession $session): float
    {
        $t = $this->repo->totals($session);

        return round((float) $session->opening_float + $t['cash_sales'] + $t['cash_in'] - $t['cash_out'] - $t['refunds'], 2);
    }

    /** One drawer for lists. `live` adds the running expected cash of an open drawer. */
    private function summary(CashDrawerSession $session, bool $live = false): array
    {
        $session->loadMissing(['device', 'openedBy.user', 'closedBy.user', 'approver']);
        $totals = $this->repo->totals($session);
        $expected = $session->isOpen()
            ? round((float) $session->opening_float + $totals['cash_sales'] + $totals['cash_in'] - $totals['cash_out'] - $totals['refunds'], 2)
            : (float) $session->expected_cash;

        return [
            'uuid'          => $session->uuid,
            'status'        => $session->status,
            'device_name'   => $session->device?->name,
            'opened_at'     => $session->opened_at?->toIso8601String(),
            'opened_by'     => $this->personName($session->openedBy),
            'opening_float' => (float) $session->opening_float,
            'totals'        => $totals,
            'expected_cash' => $expected,
            'closed_at'     => $session->closed_at?->toIso8601String(),
            'closed_by'     => $this->personName($session->closedBy),
            'close_reason'  => $session->close_reason,
            'counted_cash'  => $session->counted_cash !== null ? (float) $session->counted_cash : null,
            'variance'      => $session->variance !== null ? (float) $session->variance : null,
            'approved_by'   => $session->approver ? trim("{$session->approver->firstname} {$session->approver->lastname}") : null,
            'close_note'    => $session->close_note,
            'is_today'      => $live ? $session->opened_at?->isToday() : null,
        ];
    }

    /** One drawer in full: the summary plus its bills and coins and every cash movement. */
    private function report(CashDrawerSession $session): array
    {
        return [
            ...$this->summary($session),
            'denominations' => $session->denominations,
            'movements'     => $this->repo->movements($session)->map(fn (CashMovement $m) => [
                'uuid'           => $m->uuid,
                'type'           => $m->type,
                'amount'         => (float) $m->amount,
                'reason'         => $m->reason,
                'by'             => $this->personName($m->staff),
                'approved_by'    => $m->approver ? trim("{$m->approver->firstname} {$m->approver->lastname}") : null,
                'receipt_number' => $m->transaction?->receipt_number,
                'created_at'     => $m->created_at?->toIso8601String(),
            ])->values(),
        ];
    }

    private function settings(CafeBranch $branch): array
    {
        return [
            'count_on_handover' => (bool) $branch->cash_count_on_handover,
            'variance_limit'    => self::varianceLimit(),
        ];
    }

    private function activeStaff(PosDevice $device): ?CafeStaff
    {
        return $device->active_staff_id ? $this->devices->findStaff($device->active_staff_id)?->loadMissing('user.role') : null;
    }

    /**
     * Who is counting: the signed-in cashier, or after hours whoever enters their PIN.
     *
     * @return CafeStaff|array{success: false, http: int, message: string}
     */
    private function counter(PosDevice $device, ?string $staffUuid, ?string $staffPin): CafeStaff|array
    {
        if ($active = $this->activeStaff($device)) {
            return $active;
        }

        if (! $staffUuid || ! $staffPin) {
            return ['success' => false, 'http' => 422, 'message' => 'Choose your name and enter your PIN to count the drawer.'];
        }

        $assignment = $this->devices->findUnlockableAssignment($staffUuid, $device->branch_id);
        if (! $assignment) {
            return ['success' => false, 'http' => 404, 'message' => 'This person is not active at this branch.'];
        }

        if ($assignment->user->mustChangePin()) {
            return ['success' => false, 'http' => 409, 'message' => 'Replace your temporary PIN on the register during opening hours first.'];
        }

        $check = $this->pins->verify($assignment->user, $staffPin);
        if (! $check['success']) {
            if (! empty($check['just_locked'])) {
                $device->loadMissing('branch');
                $this->alerts->pinLocked($device->branch, $assignment->user);
            }

            return [
                'success'       => false,
                'http'          => ! empty($check['locked']) ? 423 : 422,
                'message'       => $check['message'] ?? 'Incorrect PIN.',
                'attempts_left' => $check['attempts_left'] ?? null,
            ];
        }

        return $assignment;
    }

    private function counters(PosDevice $device): array
    {
        return $this->devices->findUnlockableStaff($device->branch_id)
            ->filter(fn (CafeStaff $a) => $a->user->hasPin() && ! $a->user->isPinLocked())
            ->map(fn (CafeStaff $a) => [
                'uuid'      => $a->user->uuid,
                'firstname' => $a->user->firstname,
                'lastname'  => $a->user->lastname,
                'role'      => $a->user->roleName(),
            ])->values()->all();
    }

    private function personName(?CafeStaff $staff): ?string
    {
        $user = $staff?->user;

        return $user ? trim("{$user->firstname} {$user->lastname}") : null;
    }

    /** Keep only real bill/coin values with whole, positive counts. */
    private function cleanDenominations(?array $denominations): ?array
    {
        if (! $denominations) {
            return null;
        }

        $clean = [];
        foreach ($denominations as $value => $count) {
            if (is_numeric($value) && (float) $value > 0 && is_numeric($count) && (int) $count > 0) {
                $clean[(string) $value] = (int) $count;
            }
        }

        return $clean ?: null;
    }

    private function invalidAmount(float $amount, string $label, bool $allowZero = false): ?array
    {
        if ($amount < 0 || (! $allowZero && $amount == 0) || $amount > self::MAX_AMOUNT) {
            return ['success' => false, 'http' => 422, 'message' => $allowZero
                ? "{$label} must be between ₱0 and ₱" . number_format(self::MAX_AMOUNT) . '.'
                : "{$label} must be more than ₱0 and at most ₱" . number_format(self::MAX_AMOUNT) . '.'];
        }

        return null;
    }

    private function peso(float|string|null $amount): string
    {
        return '₱' . number_format((float) $amount, 2);
    }
}
