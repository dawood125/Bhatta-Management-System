<?php

namespace App\Actions\Machines;

use App\Actions\Settings\Concerns\ValidatesSettings;
use App\Enums\Permission;
use App\Enums\RentBasis;
use App\Models\Machine;
use App\Models\User;
use App\Rules\MoneyAmount;
use App\Support\Money;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Add or edit one of the kiln's machines. A new rent or driver applies to new entries only:
 * work already recorded keeps the rent and the driver it was entered with.
 */
class SaveMachine
{
    use ValidatesSettings;

    /**
     * @param  array<string, mixed>  $input  name, name_ur, rent_basis, rate, worker_id, is_active
     */
    public function handle(User $actor, ?Machine $machine, array $input): Machine
    {
        $this->authorizeSettings($actor, Permission::LabourRates);
        $input = $this->clean($input);

        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:60', $this->uniqueInKiln('machines', 'name', $machine?->id)],
            'name_ur' => ['nullable', 'string', 'max:60'],
            'rent_basis' => ['required', Rule::enum(RentBasis::class)],
            'rate' => ['required', new MoneyAmount],
            'worker_id' => ['required', 'integer', Rule::exists('workers', 'id')->where('kiln_id', $this->kilnId())->where('is_active', true)],
            'is_active' => ['boolean'],
        ], [
            'worker_id.exists' => __('This worker is archived or does not exist.'),
        ], [
            'name' => __('name'),
            'rent_basis' => __('rent basis'),
            'rate' => __('rent'),
            'worker_id' => __('driver'),
        ])->validate();

        $machine ??= new Machine;
        $machine->fill([
            'name' => $data['name'],
            'name_ur' => $data['name_ur'] ?? null,
            'rent_basis' => $data['rent_basis'],
            'rate' => Money::fromRupees((string) $data['rate']),
            'worker_id' => (int) $data['worker_id'],
            'is_active' => (bool) ($data['is_active'] ?? true),
        ])->save();

        return $machine;
    }
}
