<?php

namespace App\Models;

use App\Casts\MoneyCast;
use App\Enums\RentBasis;
use App\Models\Concerns\BelongsToKiln;
use App\Models\Concerns\HasLocalizedName;
use App\Support\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * A machine the kiln owns and uses itself (front blade, bucket trolley, tractor), its rent per
 * hour or day, and the worker who usually drives it.
 *
 * @property int $id
 * @property int $kiln_id
 * @property string $name
 * @property string|null $name_ur
 * @property RentBasis $rent_basis
 * @property Money $rate
 * @property int $worker_id
 * @property bool $is_active
 * @property-read Worker $driver
 */
#[Fillable(['name', 'name_ur', 'rent_basis', 'rate', 'worker_id', 'is_active'])]
class Machine extends Model
{
    use BelongsToKiln, HasLocalizedName, LogsActivity;

    protected function casts(): array
    {
        return [
            'rent_basis' => RentBasis::class,
            'rate' => MoneyCast::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Worker, $this>
     */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Worker::class, 'worker_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'name_ur', 'rent_basis', 'rate', 'worker_id', 'is_active'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}
