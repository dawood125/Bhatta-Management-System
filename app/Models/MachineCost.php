<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Models\Concerns\BelongsToKiln;
use App\Models\Concerns\WriteOnce;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Oil, maintenance or another running cost of a machine that the kiln paid (entry MC-…), taken
 * out of its driver's rent.
 *
 * @property int $id
 * @property int $kiln_id
 * @property int $journal_entry_id
 * @property int $machine_id
 * @property int $worker_id
 * @property Carbon $cost_date
 * @property string $kind
 * @property int|null $treasury_account_id
 * @property int|null $supplier_id
 * @property Money $amount
 * @property string|null $description
 * @property int|null $created_by
 * @property-read JournalEntry $entry
 * @property-read Machine $machine
 * @property-read Worker $worker
 */
class MachineCost extends Model
{
    use BelongsToKiln, WriteOnce;

    public const OIL = 'oil';

    public const MAINTENANCE = 'maintenance';

    public const OTHER = 'other';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cost_date' => 'date', 'amount' => MoneyCast::class];
    }

    /** @return array<string, string> */
    public static function kinds(): array
    {
        return [self::OIL => __('Oil / diesel'), self::MAINTENANCE => __('Maintenance'), self::OTHER => __('Other')];
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    /**
     * @return BelongsTo<Machine, $this>
     */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /**
     * @return BelongsTo<Worker, $this>
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }
}
