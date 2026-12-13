<?php

namespace App\Labour;

use App\Accounting\StatementPager;
use App\Enums\JournalType;
use App\Models\JournalLine;
use App\Models\LabourRate;
use App\Models\Worker;
use App\Support\Kiln\CurrentKiln;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Read-only views of workers' accounts, all from the journal (the "Wages payable" lines that
 * name the worker): balances, statements, the period figures of a settlement, and rates.
 *
 * Sign: positive means the kiln owes the worker; negative means the worker owes the kiln.
 */
class WorkerLedger
{
    public function __construct(private readonly CurrentKiln $currentKiln) {}

    /**
     * @param  list<int>  $workerIds
     * @return array<int, Money>
     */
    public function balances(array $workerIds, ?CarbonInterface $asOf = null): array
    {
        $result = [];
        foreach ($workerIds as $id) {
            $result[$id] = Money::zero();
        }

        if ($workerIds === []) {
            return $result;
        }

        $rows = DB::table('journal_lines')
            ->where('journal_lines.kiln_id', $this->currentKiln->id())
            ->whereIn('journal_lines.worker_id', $workerIds)
            ->when($asOf, fn ($q) => $q->where('journal_lines.entry_date', '<=', $asOf->format('Y-m-d')))
            ->groupBy('journal_lines.worker_id')
            ->select('journal_lines.worker_id')
            ->selectRaw('SUM(journal_lines.credit) - SUM(journal_lines.debit) AS net')
            ->get();

        foreach ($rows as $row) {
            $result[(int) $row->worker_id] = Money::fromPaisa((int) $row->net);
        }

        return $result;
    }

    /**
     * Totals across workers: what the kiln owes them, and what they owe the kiln (advances).
     *
     * @return array{owed_to_workers: Money, advances_out: Money}
     */
    public function totals(): array
    {
        $perWorker = DB::table('journal_lines')
            ->where('kiln_id', $this->currentKiln->id())
            ->whereNotNull('worker_id')
            ->groupBy('worker_id')
            ->selectRaw('SUM(credit) - SUM(debit) AS net');

        $totals = DB::query()->fromSub($perWorker, 'w')
            ->selectRaw('COALESCE(SUM(CASE WHEN net > 0 THEN net ELSE 0 END), 0) AS owed')
            ->selectRaw('COALESCE(SUM(CASE WHEN net < 0 THEN -net ELSE 0 END), 0) AS advances')
            ->first();

        return [
            'owed_to_workers' => Money::fromPaisa((int) ($totals->owed ?? 0)),
            'advances_out' => Money::fromPaisa((int) ($totals->advances ?? 0)),
        ];
    }

    /**
     * What happened on each worker's account in a period: the balance brought forward, earned,
     * advances and payments (net of money paid back), deductions, and the balance at the end.
     * A reversal counts against what it reverses. "payments" is the part of "advances" that was
     * wages paid (used to tell wages from advance in advanceSplit()). "machine_rent" is the part of
     * "earned" that a driver earned with the kiln's machines, and "machine_costs" the part of
     * "deductions" that is their oil and maintenance.
     *
     * @param  list<int>  $workerIds
     * @return array<int, array{brought_forward: Money, earned: Money, machine_rent: Money, advances: Money, deductions: Money, machine_costs: Money, payments: Money, payable: Money}>
     */
    public function periodSummary(array $workerIds, CarbonInterface $from, CarbonInterface $to): array
    {
        $opening = $this->balances($workerIds, $from->copy()->subDay());
        $sums = [];
        foreach ($workerIds as $id) {
            $sums[$id] = ['opening' => 0, 'earned' => 0, 'advances' => 0, 'deductions' => 0, 'payments' => 0, 'machine_rent' => 0, 'machine_costs' => 0];
        }

        if ($workerIds !== []) {
            $rows = DB::table('journal_lines as l')
                ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->where('e.kiln_id', $this->currentKiln->id())
                ->leftJoin('journal_entries as o', 'o.id', '=', 'e.reversal_of_id')
                ->where('l.kiln_id', $this->currentKiln->id())
                ->whereIn('l.worker_id', $workerIds)
                ->whereBetween('l.entry_date', [$from->format('Y-m-d'), $to->format('Y-m-d')])
                ->groupBy('l.worker_id', DB::raw('COALESCE(o.type, e.type)'))
                ->select('l.worker_id')
                ->selectRaw('COALESCE(o.type, e.type) AS kind')
                ->selectRaw('SUM(l.credit) - SUM(l.debit) AS net')
                ->get();

            foreach ($rows as $row) {
                $kind = JournalType::tryFrom($row->kind);
                $bucket = match ($kind) {
                    JournalType::Wages, JournalType::MachineWork => 'earned',
                    JournalType::WorkerDeduction, JournalType::MachineCost => 'deductions',
                    // An opening balance dated inside the period counts as brought forward.
                    JournalType::OpeningBalance => 'opening',
                    default => 'advances', // advances, earlier payments, money paid back
                };
                // Earned is money owed to the worker (credit); the others are taken off (debit).
                $sums[(int) $row->worker_id][$bucket] += in_array($bucket, ['earned', 'opening'], true) ? (int) $row->net : -(int) $row->net;
                // Wages already paid in the period are part of "advances" but are not an advance.
                if ($kind === JournalType::WagePayment) {
                    $sums[(int) $row->worker_id]['payments'] -= (int) $row->net;
                } elseif ($kind === JournalType::MachineWork) {
                    $sums[(int) $row->worker_id]['machine_rent'] += (int) $row->net;
                } elseif ($kind === JournalType::MachineCost) {
                    $sums[(int) $row->worker_id]['machine_costs'] -= (int) $row->net;
                }
            }
        }

        $result = [];
        foreach ($workerIds as $id) {
            $broughtForward = $opening[$id]->paisa + $sums[$id]['opening'];
            $payable = $broughtForward + $sums[$id]['earned'] - $sums[$id]['advances'] - $sums[$id]['deductions'];
            $result[$id] = [
                'brought_forward' => Money::fromPaisa($broughtForward),
                'earned' => Money::fromPaisa($sums[$id]['earned']),
                'machine_rent' => Money::fromPaisa($sums[$id]['machine_rent']),
                'advances' => Money::fromPaisa($sums[$id]['advances']),
                'deductions' => Money::fromPaisa($sums[$id]['deductions']),
                'machine_costs' => Money::fromPaisa($sums[$id]['machine_costs']),
                'payments' => Money::fromPaisa($sums[$id]['payments']),
                'payable' => Money::fromPaisa($payable),
            ];
        }

        return $result;
    }

    /**
     * A worker's position on the payment date split in two: the wages due to him and the
     * advance he still owes (the ledger keeps only the net of the two). Wages are what he
     * earned in the period, less deductions, plus any wages still due from before and anything
     * earned after the period, less wages already paid in the period; the advance is whatever
     * brings that back to the net balance.
     * wages − advance = owed now, always.
     *
     * @param  array{brought_forward: Money, earned: Money, advances: Money, deductions: Money, payments: Money, payable: Money}  $summary  from periodSummary()
     * @return array{wages: Money, advance: Money}
     */
    public static function advanceSplit(array $summary, Money $owedNow): array
    {
        $later = $owedNow->paisa - $summary['payable']->paisa;
        $wages = max(0, max(0, $summary['brought_forward']->paisa) + $summary['earned']->paisa - $summary['deductions']->paisa - $summary['payments']->paisa + max(0, $later));
        $advance = max(0, $wages - $owedNow->paisa);

        return ['wages' => Money::fromPaisa($wages), 'advance' => Money::fromPaisa($advance)];
    }

    /**
     * A worker's statement for a period: balance brought forward, each earning, advance,
     * deduction and payment with the running balance, and the closing balance. Paged like the
     * account statement (LedgerQueries::statement()).
     *
     * @return array{opening: Money, brought_forward: Money, rows: list<array{line: JournalLine, earned: Money, taken: Money, balance: Money}>, closing: Money, total_earned: Money, total_taken: Money, page: int, pages: int, count: int}
     */
    public function statement(Worker $worker, CarbonInterface $from, CarbonInterface $to, ?int $page = null, ?int $perPage = null): array
    {
        $opening = $this->balances([$worker->id], $from->copy()->subDay())[$worker->id];

        $slice = StatementPager::slice(JournalLine::query()
            ->where('journal_lines.worker_id', $worker->id)
            ->whereBetween('journal_lines.entry_date', [$from->format('Y-m-d'), $to->format('Y-m-d')]), $page, $perPage);
        $slice['lines']->load(['entry.lines.account', 'entry.lines.party', 'entry.lines.worker', 'entry.creator']);

        $broughtForward = $opening->add(Money::fromPaisa($slice['before_credit'] - $slice['before_debit']));
        $running = $broughtForward;
        $rows = [];

        foreach ($slice['lines'] as $line) {
            $running = $running->add($line->credit)->subtract($line->debit);
            $rows[] = ['line' => $line, 'earned' => $line->credit, 'taken' => $line->debit, 'balance' => $running];
        }

        return [
            'opening' => $opening,
            'brought_forward' => $broughtForward,
            'rows' => $rows,
            'closing' => $opening->add(Money::fromPaisa($slice['credit'] - $slice['debit'])),
            'total_earned' => Money::fromPaisa($slice['credit']),
            'total_taken' => Money::fromPaisa($slice['debit']),
            'page' => $slice['page'],
            'pages' => $slice['pages'],
            'count' => $slice['count'],
        ];
    }

    /**
     * The rate of a day for a worker: their own latest rate on or before it, otherwise their
     * category's. Null when neither has one.
     */
    public function rateFor(Worker $worker, CarbonInterface $date): ?LabourRate
    {
        $query = fn (?int $workerId) => LabourRate::query()
            ->where('labour_category_id', $worker->labour_category_id)
            ->when($workerId, fn ($q) => $q->where('worker_id', $workerId), fn ($q) => $q->whereNull('worker_id'))
            ->where('effective_from', '<=', $date->format('Y-m-d'))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        return $query($worker->id) ?? $query(null);
    }
}
