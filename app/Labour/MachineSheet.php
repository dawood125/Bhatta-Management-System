<?php

namespace App\Labour;

use App\Enums\RentBasis;
use App\Models\JournalEntry;
use App\Models\Machine;
use App\Models\MachineCost;
use App\Models\MachineWork;
use App\Models\Worker;
use App\Support\Money;
use App\Support\Quantity;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The machines' work of a period, one row per machine and driver:
 * rent − oil − maintenance − other costs = left for the driver. Reversed entries are left out.
 * His normal pay, advances and payments are on his own account (WorkerLedger).
 */
class MachineSheet
{
    /**
     * @return list<array{machine: Machine, worker: Worker, hours: Quantity, days: Quantity, rent: Money, oil: Money, maintenance: Money, other: Money, left: Money}>
     */
    public function forPeriod(CarbonInterface $from, CarbonInterface $to): array
    {
        $range = [$from->format('Y-m-d'), $to->format('Y-m-d')];
        $posted = fn (Builder $q) => $q->where('status', JournalEntry::STATUS_POSTED);

        $work = MachineWork::query()->whereBetween('work_date', $range)->whereHas('entry', $posted)->toBase()
            ->groupBy('machine_id', 'worker_id', 'rent_basis')
            ->selectRaw('machine_id, worker_id, rent_basis, SUM(quantity) AS quantity, SUM(amount) AS amount')
            ->get();
        $costs = MachineCost::query()->whereBetween('cost_date', $range)->whereHas('entry', $posted)->toBase()
            ->groupBy('machine_id', 'worker_id', 'kind')
            ->selectRaw('machine_id, worker_id, kind, SUM(amount) AS amount')
            ->get();

        $sums = [];
        $empty = [RentBasis::PerHour->value => 0, RentBasis::PerDay->value => 0, 'rent' => 0, MachineCost::OIL => 0, MachineCost::MAINTENANCE => 0, MachineCost::OTHER => 0];
        foreach ($work as $row) {
            $key = $row->machine_id.':'.$row->worker_id;
            $sums[$key] ??= $empty;
            $sums[$key][$row->rent_basis] += (int) $row->quantity;
            $sums[$key]['rent'] += (int) $row->amount;
        }
        foreach ($costs as $row) {
            $key = $row->machine_id.':'.$row->worker_id;
            $sums[$key] ??= $empty;
            $sums[$key][$row->kind] += (int) $row->amount;
        }

        $machines = Machine::query()->whereKey($work->pluck('machine_id')->merge($costs->pluck('machine_id'))->unique()->all())->get()->keyBy('id');
        $workers = Worker::query()->whereKey($work->pluck('worker_id')->merge($costs->pluck('worker_id'))->unique()->all())->get()->keyBy('id');

        $rows = [];
        foreach ($sums as $key => $sum) {
            [$machineId, $workerId] = array_map('intval', explode(':', $key));
            $rows[] = [
                'machine' => $machines[$machineId],
                'worker' => $workers[$workerId],
                'hours' => Quantity::fromMilli($sum[RentBasis::PerHour->value]),
                'days' => Quantity::fromMilli($sum[RentBasis::PerDay->value]),
                'rent' => Money::fromPaisa($sum['rent']),
                'oil' => Money::fromPaisa($sum[MachineCost::OIL]),
                'maintenance' => Money::fromPaisa($sum[MachineCost::MAINTENANCE]),
                'other' => Money::fromPaisa($sum[MachineCost::OTHER]),
                'left' => Money::fromPaisa($sum['rent'] - $sum[MachineCost::OIL] - $sum[MachineCost::MAINTENANCE] - $sum[MachineCost::OTHER]),
            ];
        }

        usort($rows, fn (array $a, array $b) => [$a['machine']->name, $a['worker']->name] <=> [$b['machine']->name, $b['worker']->name]);

        return $rows;
    }
}
