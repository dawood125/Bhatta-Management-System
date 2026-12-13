<?php

namespace App\Actions\Machines;

use App\Accounting\JournalPoster;
use App\Accounting\LedgerIntegrityException;
use App\Accounting\PendingLine;
use App\Actions\Accounting\Concerns\GuardsBalances;
use App\Actions\Settings\Concerns\ValidatesSettings;
use App\Enums\JournalType;
use App\Enums\PartyRole;
use App\Enums\Permission;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\Machine;
use App\Models\MachineCost;
use App\Models\Party;
use App\Models\User;
use App\Models\Worker;
use App\Rules\MoneyAmount;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Oil or maintenance of a machine that the kiln paid (entry MC-…). It comes out of what the
 * driver earned with the machine: debit the driver's wages account; credit the cash/bank account
 * that paid, or the supplier (e.g. a pump) who is owed. It is not a kiln expense, because the
 * full rent already is.
 */
class RecordMachineCost
{
    use GuardsBalances, ValidatesSettings;

    public const FROM_ACCOUNT = 'account';

    public const ON_CREDIT = 'credit';

    public function __construct(private readonly JournalPoster $poster) {}

    /**
     * @param  array<string, mixed>  $input  machine_id, worker_id, cost_date, kind, amount, paid_from, account_id, supplier_id, description
     */
    public function handle(User $actor, array $input, string $idempotencyKey): MachineCost
    {
        $this->authorizeSettings($actor, Permission::ExpensesRecord);

        if (($existing = $this->findByKey($idempotencyKey)) !== null) {
            return $existing;
        }

        $input = $this->clean($input, ['account_id', 'supplier_id', 'description']);
        $kilnId = $this->kilnId();
        $onCredit = ($input['paid_from'] ?? null) === self::ON_CREDIT;

        $data = Validator::make($input, [
            'machine_id' => ['required', 'integer', Rule::exists('machines', 'id')->where('kiln_id', $kilnId)->where('is_active', true)],
            'worker_id' => ['required', 'integer', Rule::exists('workers', 'id')->where('kiln_id', $kilnId)->where('is_active', true)],
            'cost_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'kind' => ['required', Rule::in(array_keys(MachineCost::kinds()))],
            'amount' => ['required', new MoneyAmount],
            'paid_from' => ['required', Rule::in([self::FROM_ACCOUNT, self::ON_CREDIT])],
            'account_id' => [$onCredit ? 'nullable' : 'required', 'integer', Rule::exists('treasury_accounts', 'id')->where('kiln_id', $kilnId)->where('is_active', true)],
            'supplier_id' => [$onCredit ? 'required' : 'nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:255'],
        ], [
            'machine_id.exists' => __('This machine is archived or does not exist.'),
            'worker_id.exists' => __('This worker is archived or does not exist.'),
            'account_id.exists' => __('This account is archived or does not exist.'),
        ], [
            'machine_id' => __('machine'),
            'worker_id' => __('driver'),
            'cost_date' => __('date'),
            'account_id' => __('account'),
            'supplier_id' => __('supplier'),
        ])->validate();

        $amount = Money::fromRupees((string) $data['amount']);
        $date = Carbon::createFromFormat('Y-m-d', $data['cost_date'])->startOfDay();
        $worker = Worker::query()->findOrFail((int) $data['worker_id']);

        $supplier = null;
        if ($onCredit) {
            $supplier = Party::query()->withRole(PartyRole::Supplier)->where('is_active', true)->find((int) $data['supplier_id']);
            if ($supplier === null) {
                throw ValidationException::withMessages(['supplier_id' => __('Choose an active party with the supplier role.')]);
            }
        }

        return DB::transaction(function () use ($actor, $data, $amount, $date, $worker, $supplier, $onCredit, $idempotencyKey): MachineCost {
            $treasury = $onCredit ? null : $this->lockTreasuryAccounts([(int) $data['account_id']])->sole();

            if ($treasury !== null && $date->lt($treasury->opening_date)) {
                throw ValidationException::withMessages(['cost_date' => __('The date is before the opening date of :account (:date).', [
                    'account' => $treasury->displayName(),
                    'date' => $treasury->opening_date->format('d-m-Y'),
                ])]);
            }

            $entry = $this->poster->post(JournalType::MachineCost, $date, [
                PendingLine::debit(LedgerAccount::bySystemKey(LedgerAccount::WAGES_PAYABLE), $amount)->forWorker($worker),
                $treasury !== null
                    ? PendingLine::credit($treasury->ledgerAccount, $amount)
                    : PendingLine::credit($supplier->controlAccount(), $amount)->forParty($supplier),
            ], $idempotencyKey, $actor, $data['description']);

            if (! $entry->wasRecentlyCreated) {
                return MachineCost::query()->where('journal_entry_id', $entry->id)->firstOrFail();
            }

            if ($treasury !== null) {
                $this->assertNotNegative($treasury, 'amount');
            }

            return MachineCost::query()->create([
                'journal_entry_id' => $entry->id,
                'machine_id' => (int) $data['machine_id'],
                'worker_id' => $worker->id,
                'cost_date' => $date->format('Y-m-d'),
                'kind' => $data['kind'],
                'treasury_account_id' => $treasury?->id,
                'supplier_id' => $supplier?->id,
                'amount' => $amount,
                'description' => $data['description'],
                'created_by' => $actor->id,
            ]);
        });
    }

    private function findByKey(string $idempotencyKey): ?MachineCost
    {
        $entry = JournalEntry::query()->where('idempotency_key', trim($idempotencyKey))->first();

        if ($entry === null) {
            return null;
        }

        if ($entry->type !== JournalType::MachineCost) {
            throw new LedgerIntegrityException('This idempotency key was already used for a different kind of entry.');
        }

        return MachineCost::query()->where('journal_entry_id', $entry->id)->firstOrFail();
    }
}
