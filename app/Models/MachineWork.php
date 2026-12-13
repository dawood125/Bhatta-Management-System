<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Casts\QuantityCast;
use App\Enums\RentBasis;
use App\Models\Concerns\BelongsToKiln;
use App\Models\Concerns\WriteOnce;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A day's work of a machine (entry MW-…): hours or days at the machine's rent, earned by its
 * driver. The rent is copied from the machine, so changing it later leaves old entries alone.
 *
 * @property int $id
 * @property int $kiln_id
 * @property int $journal_entry_id
 * @property int $machine_id
 * @property int $worker_id
 * @property Carbon $work_date
 * @property RentBasis $rent_basis
 * @property Quantity $quantity
 * @property Money $rate
 * @property Money $amount
 * @property string|null $description
 * @property int|null $created_by
 * @property-read JournalEntry $entry
 * @property-read Machine $machine
 * @property-read Worker $worker
 */
class MachineWork extends Model
{
    use BelongsToKiln, WriteOnce;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'rent_basis' => RentBasis::class,
            'quantity' => QuantityCast::class,
            'rate' => MoneyCast::class,
            'amount' => MoneyCast::class,
        ];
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
