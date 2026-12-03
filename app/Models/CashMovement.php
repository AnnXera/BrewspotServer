<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Cash in or out of a drawer other than a sale. Amount is always positive.
 *
 * @property int $cash_movement_id
 * @property string $uuid
 * @property int $cash_drawer_session_id
 * @property string $type
 * @property float $amount
 * @property string|null $reason
 * @property int|null $staff_id
 * @property int|null $approved_by
 * @property int|null $transaction_id
 */
class CashMovement extends Model
{
    protected $primaryKey = 'cash_movement_id';

    public const UPDATED_AT = null;

    /** Cash added to the drawer, e.g. more coins for change. */
    public const CASH_IN = 'cash_in';
    /** Cash taken out, e.g. paid a supplier or moved to the safe. Needs a manager. */
    public const CASH_OUT = 'cash_out';
    /** Cash handed back to a customer for a refund or void. */
    public const REFUND = 'refund';

    public const TYPES = [self::CASH_IN, self::CASH_OUT, self::REFUND];

    protected $fillable = [
        'uuid',
        'cash_drawer_session_id',
        'type',
        'amount',
        'reason',
        'staff_id',
        'approved_by',
        'transaction_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(fn ($movement) => $movement->uuid = (string) Str::uuid());
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(CashDrawerSession::class, 'cash_drawer_session_id', 'cash_drawer_session_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(CafeStaff::class, 'staff_id', 'staff_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by', 'user_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'transaction_id', 'transaction_id');
    }
}
