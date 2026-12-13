<?php

namespace App\Actions\Machines;

use App\Accounting\JournalPoster;
use App\Accounting\LedgerIntegrityException;
use App\Accounting\PendingLine;
use App\Actions\Settings\Concerns\ValidatesSettings;
use App\Enums\JournalType;
use App\Enums\PayBasis;
use App\Enums\Permission;
use App\Enums\RentBasis;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\Machine;
use App\Models\MachineWork;
use App\Models\User;
use App\Models\WorkEntry;
use App\Models\Worker;
use App\Support\Quantity;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * A machine worked for the kiln (entry MW-…): hours or days × its rent, debited to "Machine
 * rent" (a labour cost) and credited to the driver's wages account. Oil and maintenance come off
 * separately (RecordMachineCost), so the kiln's cost is the rent and nothing is counted twice.
 *
 * A driver on a monthly salary keeps it in full. One paid by the day earns only the machine's
 * money on that day, so his daily wage and machine work are refused on the same date
 * (client, 2026-12-13).
 */
class RecordMachineWork
{
    use ValidatesSettings;

    public function __construct(private readonly JournalPoster $poster) {}

    /**
     * @param  array<string, mixed>  $input  machine_id, worker_id, work_date, quantity, description
     */
    public function handle(User $actor, array $input, string $idempotencyKey): MachineWork
    {
        $this->authorizeSettings($actor, Permission::LabourRecord);

        if (($existing = $this->findByKey($idempotencyKey)) !== null) {
            return $existing;
        }

        $input = $this->clean($input, ['description']);
        $kilnId = $this->kilnId();

        $data = Validator::make($input, [
            'machine_id' => ['required', 'integer', Rule::exists('machines', 'id')->where('kiln_id', $kilnId)->where('is_active', true)],
            'worker_id' => ['required', 'integer', Rule::exists('workers', 'id')->where('kiln_id', $kilnId)->where('is_active', true)],
            'work_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'quantity' => ['required', 'numeric'],
            'description' => ['nullable', 'string', 'max:255'],
        ], [
            'machine_id.exists' => __('This machine is archived or does not exist.'),
            'worker_id.exists' => __('This worker is archived or does not exist.'),
        ], [
            'machine_id' => __('machine'),
            'worker_id' => __('driver'),
            'work_date' => __('date'),
            'quantity' => __('quantity'),
        ])->validate();

        $date = Carbon::createFromFormat('Y-m-d', $data['work_date'])->startOfDay();

        return DB::transaction(function () use ($actor, $data, $date, $idempotencyKey): MachineWork {
            // One entry at a time per machine and driver, so the checks below cannot be raced.
            $machine = Machine::query()->whereKey((int) $data['machine_id'])->lockForUpdate()->firstOrFail();
            $worker = Worker::query()->whereKey((int) $data['worker_id'])->lockForUpdate()->firstOrFail()->load('category');
            $basis = $machine->rent_basis;

            $quantity = $this->quantity((string) $data['quantity'], $machine, $date);
            $this->assertNoDailyWage($worker, $date);

            $amount = $machine->rate->timesQuantity($quantity->toDecimal());
            if (! $amount->isPositive()) {
                throw ValidationException::withMessages(['quantity' => __('The rent comes to less than one paisa.')]);
            }

            $entry = $this->poster->post(JournalType::MachineWork, $date, [
                PendingLine::debit(LedgerAccount::bySystemKey(LedgerAccount::MACHINE_RENT), $amount),
                PendingLine::credit(LedgerAccount::bySystemKey(LedgerAccount::WAGES_PAYABLE), $amount)->forWorker($worker),
            ], $idempotencyKey, $actor, $data['description']);

            if (! $entry->wasRecentlyCreated) {
                return MachineWork::query()->where('journal_entry_id', $entry->id)->firstOrFail();
            }

            return MachineWork::query()->create([
                'journal_entry_id' => $entry->id,
                'machine_id' => $machine->id,
                'worker_id' => $worker->id,
                'work_date' => $date->format('Y-m-d'),
                'rent_basis' => $basis,
                'quantity' => $quantity,
                'rate' => $machine->rate,
                'amount' => $amount,
                'description' => $data['description'],
                'created_by' => $actor->id,
            ]);
        });
    }

    /** Whether the worker has machine work (not reversed) on this date. */
    public static function workedOn(Worker $worker, CarbonInterface $date): bool
    {
        return MachineWork::query()
            ->where('worker_id', $worker->id)
            ->whereDate('work_date', $date->format('Y-m-d'))
            ->whereHas('entry', fn ($q) => $q->where('status', JournalEntry::STATUS_POSTED))
            ->exists();
    }

    /** Hours or days, never more on one date than a machine can work: that is an entry made twice. */
    private function quantity(string $value, Machine $machine, CarbonInterface $date): Quantity
    {
        $basis = $machine->rent_basis;

        try {
            $quantity = Quantity::fromInput($value, $basis->decimals());
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['quantity' => __('Enter a valid quantity with at most :decimals decimal places.', ['decimals' => $basis->decimals()])]);
        }

        if (! $quantity->isPositive()) {
            throw ValidationException::withMessages(['quantity' => __('The quantity must be more than zero.')]);
        }

        $already = Quantity::fromMilli((int) MachineWork::query()
            ->where('machine_id', $machine->id)
            ->where('rent_basis', $basis)
            ->whereDate('work_date', $date->format('Y-m-d'))
            ->whereHas('entry', fn ($q) => $q->where('status', JournalEntry::STATUS_POSTED))
            ->sum('quantity'));

        if ($already->add($quantity)->greaterThan(Quantity::fromMilli($basis->maxPerDate() * Quantity::SCALE))) {
            $message = $already->isPositive()
                ? match ($basis) {
                    RentBasis::PerHour => __(':machine already has :count hours on this date. One date cannot have more than 24 hours.', ['machine' => $machine->displayName(), 'count' => $already->toInput(2)]),
                    RentBasis::PerDay => __(':machine already has :count day on this date. One date cannot have more than 1 day.', ['machine' => $machine->displayName(), 'count' => $already->toInput(1)]),
                }
            : match ($basis) {
                RentBasis::PerHour => __('One date cannot have more than 24 hours. Make one entry for each date.'),
                RentBasis::PerDay => __('One date cannot have more than 1 day. Make one entry for each date.'),
            };

            throw ValidationException::withMessages(['quantity' => $message]);
        }

        return $quantity;
    }

    private function assertNoDailyWage(Worker $worker, CarbonInterface $date): void
    {
        if ($worker->category->basis !== PayBasis::PerDay) {
            return;
        }

        $wage = WorkEntry::query()
            ->with('entry')
            ->where('worker_id', $worker->id)
            ->whereDate('work_date', $date->format('Y-m-d'))
            ->whereHas('entry', fn ($q) => $q->where('status', JournalEntry::STATUS_POSTED))
            ->first();

        if ($wage !== null) {
            throw ValidationException::withMessages(['work_date' => __(':worker already has a daily wage on this date (:number). A machine day earns only the machine money: reverse that wage first.', [
                'worker' => $worker->displayName(),
                'number' => $wage->entry->number,
            ])]);
        }
    }

    private function findByKey(string $idempotencyKey): ?MachineWork
    {
        $entry = JournalEntry::query()->where('idempotency_key', trim($idempotencyKey))->first();

        if ($entry === null) {
            return null;
        }

        if ($entry->type !== JournalType::MachineWork) {
            throw new LedgerIntegrityException('This idempotency key was already used for a different kind of entry.');
        }

        return MachineWork::query()->where('journal_entry_id', $entry->id)->firstOrFail();
    }
}
