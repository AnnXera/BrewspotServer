<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One register's cash drawer, from opening with starting cash to the closing count.
 *
 * Expected cash = opening float + cash sales + cash in - cash out - cash refunds.
 * Variance = counted - expected (negative: short, positive: over).
 *
 * @property int $cash_drawer_session_id
 * @property string $uuid
 * @property int $branch_id
 * @property int|null $device_id
 * @property int|null $opened_by_staff_id
 * @property \Illuminate\Support\Carbon $opened_at
 * @property float $opening_float
 * @property string $status
 * @property int|null $closed_by_staff_id
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property string|null $close_reason
 * @property float|null $expected_cash
 * @property float|null $counted_cash
 * @property float|null $variance
 * @property array|null $denominations
 * @property string|null $close_note
 * @property int|null $approved_by
 */
class CashDrawerSession extends Model
{
    protected $primaryKey = 'cash_drawer_session_id';

    public const OPEN = 'open';
    public const CLOSED = 'closed';

    /** Counted because another cashier took over the register. */
    public const CLOSE_HANDOVER = 'handover';
    /** Counted at the end of the day. */
    public const CLOSE_END_OF_DAY = 'end_of_day';

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected $fillable = [
        'uuid',
        'branch_id',
        'device_id',
        'opened_by_staff_id',
        'opened_at',
        'opening_float',
        'status',
        'closed_by_staff_id',
        'closed_at',
        'close_reason',
        'expected_cash',
        'counted_cash',
        'variance',
        'denominations',
        'close_note',
        'approved_by',
    ];

    protected $casts = [
        'opened_at'     => 'datetime',
        'closed_at'     => 'datetime',
        'opening_float' => 'decimal:2',
        'expected_cash' => 'decimal:2',
        'counted_cash'  => 'decimal:2',
        'variance'      => 'decimal:2',
        'denominations' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(fn ($session) => $session->uuid = (string) Str::uuid());
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(CafeBranch::class, 'branch_id', 'branch_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class, 'device_id', 'device_id');
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(CafeStaff::class, 'opened_by_staff_id', 'staff_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(CafeStaff::class, 'closed_by_staff_id', 'staff_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by', 'user_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class, 'cash_drawer_session_id', 'cash_drawer_session_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'cash_drawer_session_id', 'cash_drawer_session_id');
    }
}
