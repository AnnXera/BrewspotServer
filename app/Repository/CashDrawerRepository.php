<?php

namespace App\Repository;

use App\Models\CashDrawerSession;
use App\Models\CashMovement;
use App\Models\PosDevice;
use App\Models\Transaction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

class CashDrawerRepository
{
    public function findOpenForDevice(int $deviceId): ?CashDrawerSession
    {
        return CashDrawerSession::where('device_id', $deviceId)
            ->where('status', CashDrawerSession::OPEN)
            ->latest('cash_drawer_session_id')
            ->first();
    }

    /** The open drawer, locked, so two requests can't close or take it over at once. */
    public function lockOpenForDevice(int $deviceId): ?CashDrawerSession
    {
        return CashDrawerSession::where('device_id', $deviceId)
            ->where('status', CashDrawerSession::OPEN)
            ->lockForUpdate()
            ->latest('cash_drawer_session_id')
            ->first();
    }

    /** Lock the register row: serialises opening a drawer on the same register. */
    public function lockDevice(PosDevice $device): void
    {
        PosDevice::whereKey($device->device_id)->lockForUpdate()->first();
    }

    public function lastClosedForDevice(int $deviceId): ?CashDrawerSession
    {
        return CashDrawerSession::where('device_id', $deviceId)
            ->where('status', CashDrawerSession::CLOSED)
            ->latest('closed_at')
            ->latest('cash_drawer_session_id')
            ->first();
    }

    public function create(array $data): CashDrawerSession
    {
        return CashDrawerSession::create($data);
    }

    public function save(CashDrawerSession $session): void
    {
        $session->save();
    }

    public function addMovement(CashDrawerSession $session, array $data): CashMovement
    {
        return CashMovement::create([...$data, 'cash_drawer_session_id' => $session->cash_drawer_session_id]);
    }

    /**
     * Totals for one drawer, by payment method and movement type.
     *
     * @return array{cash_sales: float, cash_sales_count: int, card_sales: float, ewallet_sales: float, other_sales: float, cash_in: float, cash_out: float, refunds: float}
     */
    public function totals(CashDrawerSession $session): array
    {
        // Cash: every sale rung up in this drawer, whatever happened to it later. A refund
        // or void hands cash back and is recorded as its own movement.
        $sales = Transaction::query()
            ->join('payments', function ($join) {
                $join->on('payments.payable_id', '=', 'transactions.transaction_id')
                    ->where('payments.payable_type', Transaction::class);
            })
            ->where('transactions.cash_drawer_session_id', $session->cash_drawer_session_id)
            ->groupBy('payments.payment_method_type')
            // total: everything rung up (what came into the drawer for cash).
            // net: what the sale still brings in after refunds and voids (for card / e-wallet, which never touch the drawer).
            ->selectRaw("payments.payment_method_type as method, SUM(transactions.total_amount) as total, COUNT(*) as count,
                SUM(CASE WHEN transactions.status = 'voided' THEN 0 ELSE transactions.total_amount - COALESCE(transactions.refunded_amount, 0) END) as net")
            ->get()
            ->keyBy('method');

        $movements = CashMovement::where('cash_drawer_session_id', $session->cash_drawer_session_id)
            ->groupBy('type')
            ->selectRaw('type, SUM(amount) as total')
            ->pluck('total', 'type');

        $known = ['cash', 'card', 'ewallet'];
        $other = $sales->reject(fn ($row, $method) => in_array($method, $known, true))->sum('net');

        return [
            'cash_sales'       => round((float) ($sales['cash']->total ?? 0), 2),
            'cash_sales_count' => (int) ($sales['cash']->count ?? 0),
            'card_sales'       => round((float) ($sales['card']->net ?? 0), 2),
            'ewallet_sales'    => round((float) ($sales['ewallet']->net ?? 0), 2),
            'other_sales'      => round((float) $other, 2),
            'cash_in'          => round((float) ($movements[CashMovement::CASH_IN] ?? 0), 2),
            'cash_out'         => round((float) ($movements[CashMovement::CASH_OUT] ?? 0), 2),
            'refunds'          => round((float) ($movements[CashMovement::REFUND] ?? 0), 2),
        ];
    }

    public function movements(CashDrawerSession $session)
    {
        return CashMovement::where('cash_drawer_session_id', $session->cash_drawer_session_id)
            ->with(['staff.user', 'approver', 'transaction:transaction_id,uuid,receipt_number'])
            ->orderBy('created_at')
            ->orderBy('cash_movement_id')
            ->get();
    }

    /**
     * A branch's drawers, newest first.
     *
     * @param  array{from?: string|null, to?: string|null, status?: string|null, per_page?: int}  $filters
     */
    public function paginateForBranch(int $branchId, array $filters): LengthAwarePaginator
    {
        return CashDrawerSession::where('branch_id', $branchId)
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('opened_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('opened_at', '<=', Carbon::parse($to)->endOfDay()))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->with(['device', 'openedBy.user', 'closedBy.user', 'approver'])
            ->orderByDesc('opened_at')
            ->orderByDesc('cash_drawer_session_id')
            ->paginate($filters['per_page'] ?? 20);
    }

    /** Drawers open now at these branches, oldest first. */
    public function openForBranches(array $branchIds): \Illuminate\Support\Collection
    {
        return CashDrawerSession::whereIn('branch_id', $branchIds)
            ->where('status', CashDrawerSession::OPEN)
            ->with(['device', 'openedBy.user'])
            ->orderBy('opened_at')
            ->get();
    }

    /** Drawers counted and closed between two times at these branches. */
    public function closedBetween(array $branchIds, Carbon $from, Carbon $to): \Illuminate\Support\Collection
    {
        return CashDrawerSession::whereIn('branch_id', $branchIds)
            ->where('status', CashDrawerSession::CLOSED)
            ->whereBetween('closed_at', [$from, $to])
            ->get(['cash_drawer_session_id', 'branch_id', 'counted_cash', 'variance', 'close_reason']);
    }

    /**
     * Cash in / out / refunds recorded between two times, per branch and type.
     *
     * @return \Illuminate\Support\Collection<int, object{branch_id: int, type: string, total: string}>
     */
    public function movementTotalsBetween(array $branchIds, Carbon $from, Carbon $to): \Illuminate\Support\Collection
    {
        return CashMovement::query()
            ->join('cash_drawer_sessions', 'cash_drawer_sessions.cash_drawer_session_id', '=', 'cash_movements.cash_drawer_session_id')
            ->whereIn('cash_drawer_sessions.branch_id', $branchIds)
            ->whereBetween('cash_movements.created_at', [$from, $to])
            ->groupBy('cash_drawer_sessions.branch_id', 'cash_movements.type')
            ->selectRaw('cash_drawer_sessions.branch_id as branch_id, cash_movements.type as type, SUM(cash_movements.amount) as total')
            ->get();
    }

    /**
     * Cash sales rung up in a drawer between two times, per branch (everything taken in,
     * before refunds; those are their own movements).
     */
    public function cashSalesBetween(array $branchIds, Carbon $from, Carbon $to): \Illuminate\Support\Collection
    {
        return Transaction::query()
            ->join('payments', function ($join) {
                $join->on('payments.payable_id', '=', 'transactions.transaction_id')
                    ->where('payments.payable_type', Transaction::class);
            })
            ->whereIn('transactions.branch_id', $branchIds)
            ->whereNotNull('transactions.cash_drawer_session_id')
            ->where('payments.payment_method_type', 'cash')
            ->whereBetween('transactions.created_at', [$from, $to])
            ->groupBy('transactions.branch_id')
            ->selectRaw('transactions.branch_id as branch_id, SUM(transactions.total_amount) as total, COUNT(*) as count')
            ->get()
            ->keyBy('branch_id');
    }

    /** Drawers counted between two times, newest first, with who counted and approved. */
    public function countsBetween(array $branchIds, Carbon $from, Carbon $to): \Illuminate\Support\Collection
    {
        return CashDrawerSession::whereIn('branch_id', $branchIds)
            ->where('status', CashDrawerSession::CLOSED)
            ->whereBetween('closed_at', [$from, $to])
            ->with(['device', 'closedBy.user', 'approver'])
            ->orderByDesc('closed_at')
            ->orderByDesc('cash_drawer_session_id')
            ->get();
    }

    /** Cash taken out between two times, newest first. */
    public function cashOutsBetween(array $branchIds, Carbon $from, Carbon $to): \Illuminate\Support\Collection
    {
        return CashMovement::where('type', CashMovement::CASH_OUT)
            ->whereBetween('created_at', [$from, $to])
            ->whereHas('session', fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->with(['session.device', 'staff.user', 'approver'])
            ->orderByDesc('created_at')
            ->orderByDesc('cash_movement_id')
            ->get();
    }

    public function findForBranch(int $branchId, string $uuid): ?CashDrawerSession
    {
        return CashDrawerSession::where('branch_id', $branchId)
            ->where('uuid', $uuid)
            ->with(['device', 'openedBy.user', 'closedBy.user', 'approver'])
            ->first();
    }
}
