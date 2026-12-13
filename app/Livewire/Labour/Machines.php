<?php

namespace App\Livewire\Labour;

use App\Actions\Machines\RecordMachineCost;
use App\Actions\Machines\RecordMachineWork;
use App\Actions\Machines\SaveMachine;
use App\Enums\PartyRole;
use App\Enums\PayBasis;
use App\Enums\Permission;
use App\Enums\RentBasis;
use App\Labour\MachineSheet;
use App\Livewire\Concerns\RunsActions;
use App\Models\Machine;
use App\Models\MachineCost;
use App\Models\MachineWork;
use App\Models\Party;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Worker;
use App\Support\Money;
use App\Support\Quantity;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The kiln's own machines: their rent and drivers, the work of a month, the oil and maintenance
 * the kiln paid, and what is left for each driver. He is paid with his wages (New settlement).
 *
 * @property-read list<array{machine: Machine, worker: Worker, hours: Quantity, days: Quantity, rent: Money, oil: Money, maintenance: Money, other: Money, left: Money}> $rows Livewire computed property
 * @property-read Collection<int, Machine> $machines Livewire computed property
 * @property-read Collection<int, MachineWork> $work Livewire computed property
 * @property-read Collection<int, MachineCost> $costs Livewire computed property
 * @property-read array<int, string> $machineOptions Livewire computed property
 * @property-read array<int, string> $driverOptions Livewire computed property
 * @property-read Machine|null $formMachine Livewire computed property
 * @property-read Worker|null $formDriver Livewire computed property
 * @property-read Money|null $formRent Livewire computed property
 */
class Machines extends Component
{
    use RunsActions;

    #[Url(except: '')]
    public string $month = '';

    public bool $showWork = false;

    public bool $showCost = false;

    public bool $showMachine = false;

    #[Locked]
    public ?int $editingMachine = null;

    public string $workKey = '';

    public string $costKey = '';

    /** @var array<string, mixed> */
    public array $workForm = [];

    /** @var array<string, mixed> */
    public array $costForm = [];

    /** @var array<string, mixed> */
    public array $machineForm = [];

    public function mount(): void
    {
        $this->authorize(Permission::LabourView->value);
        $this->month = $this->monthStart()->format('Y-m');
    }

    public function monthStart(): Carbon
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) === 1) {
            return Carbon::createFromFormat('!Y-m', $this->month)->startOfMonth();
        }

        return now()->startOfMonth();
    }

    public function updated(string $property, mixed $value): void
    {
        if ($property === 'month') {
            unset($this->rows, $this->work, $this->costs);
        }

        if (str_starts_with($property, 'workForm.') || str_starts_with($property, 'costForm.')) {
            $this->resetErrorBag($property);
        }

        // The machine's own driver, until someone else is chosen.
        if ($property === 'workForm.machine_id') {
            $this->workForm['worker_id'] = $this->driverOf($value);
            $this->workForm['quantity'] = '';
        }
        if ($property === 'costForm.machine_id') {
            $this->costForm['worker_id'] = $this->driverOf($value);
        }
    }

    /**
     * @return list<array{machine: Machine, worker: Worker, hours: Quantity, days: Quantity, rent: Money, oil: Money, maintenance: Money, other: Money, left: Money}>
     */
    #[Computed]
    public function rows(): array
    {
        return app(MachineSheet::class)->forPeriod($this->monthStart(), $this->monthStart()->endOfMonth());
    }

    /**
     * @return Collection<int, Machine>
     */
    #[Computed]
    public function machines(): Collection
    {
        return Machine::query()->with('driver')->orderByDesc('is_active')->orderBy('name')->get()->toBase();
    }

    /**
     * The month's machine work, newest first (reversed entries stay visible).
     *
     * @return Collection<int, MachineWork>
     */
    #[Computed]
    public function work(): Collection
    {
        return MachineWork::query()
            ->with(['entry', 'machine', 'worker'])
            ->whereBetween('work_date', $this->monthRange())
            ->orderByDesc('work_date')->orderByDesc('id')
            ->get()->toBase();
    }

    /**
     * @return Collection<int, MachineCost>
     */
    #[Computed]
    public function costs(): Collection
    {
        return MachineCost::query()
            ->with(['entry', 'machine', 'worker'])
            ->whereBetween('cost_date', $this->monthRange())
            ->orderByDesc('cost_date')->orderByDesc('id')
            ->get()->toBase();
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function machineOptions(): array
    {
        return $this->machines->where('is_active', true)->mapWithKeys(fn (Machine $m) => [$m->id => $m->displayName()])->all();
    }

    /**
     * Active workers, those in a driver category first.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function driverOptions(): array
    {
        return Worker::query()->with('category')->where('is_active', true)->orderBy('name')->get()
            ->sortBy(fn (Worker $w) => str_starts_with((string) $w->category->code, 'driver') ? 0 : 1)
            ->mapWithKeys(fn (Worker $w) => [$w->id => $w->displayName().' · '.$w->category->displayName()])
            ->all();
    }

    #[Computed]
    public function formMachine(): ?Machine
    {
        return $this->machines->firstWhere('id', (int) ($this->workForm['machine_id'] ?? 0));
    }

    #[Computed]
    public function formDriver(): ?Worker
    {
        $id = (string) ($this->workForm['worker_id'] ?? '');

        return ctype_digit($id) ? Worker::query()->with('category')->find((int) $id) : null;
    }

    /** What the hours or days typed so far come to. */
    #[Computed]
    public function formRent(): ?Money
    {
        if ($this->formMachine === null) {
            return null;
        }

        try {
            $quantity = Quantity::fromInput((string) ($this->workForm['quantity'] ?? ''), $this->formMachine->rent_basis->decimals());
        } catch (InvalidArgumentException) {
            return null;
        }

        return $quantity->isPositive() ? $this->formMachine->rate->timesQuantity($quantity->toDecimal()) : null;
    }

    public function openWork(): void
    {
        $this->authorize(Permission::LabourRecord->value);
        $this->resetErrorBag();
        $this->workForm = ['machine_id' => '', 'worker_id' => '', 'work_date' => now()->format('Y-m-d'), 'quantity' => '', 'description' => ''];
        $this->workKey = (string) Str::uuid();
        $this->showWork = true;
    }

    public function saveWork(RecordMachineWork $record): void
    {
        $work = $this->runAction(fn () => $record->handle($this->actor(), $this->workForm, $this->workKey), 'workForm');

        $this->showWork = false;
        unset($this->rows, $this->work);
        $this->toast(__('Machine rent :number recorded: :amount.', ['number' => $work->entry->number, 'amount' => $work->amount->formatWithCurrency()]));
    }

    public function openCost(): void
    {
        $this->authorize(Permission::ExpensesRecord->value);
        $this->resetErrorBag();
        $this->costForm = [
            'machine_id' => '',
            'worker_id' => '',
            'cost_date' => now()->format('Y-m-d'),
            'kind' => MachineCost::OIL,
            'amount' => '',
            'paid_from' => RecordMachineCost::FROM_ACCOUNT,
            'account_id' => '',
            'supplier_id' => '',
            'description' => '',
        ];
        $this->costKey = (string) Str::uuid();
        $this->showCost = true;
    }

    public function saveCost(RecordMachineCost $record): void
    {
        $cost = $this->runAction(fn () => $record->handle($this->actor(), $this->costForm, $this->costKey), 'costForm');

        $this->showCost = false;
        unset($this->rows, $this->costs);
        $this->toast(__(':number recorded.', ['number' => $cost->entry->number]));
    }

    public function openMachine(?int $id = null): void
    {
        $this->authorize(Permission::LabourRates->value);
        $this->resetErrorBag();
        $machine = $id !== null ? Machine::query()->findOrFail($id) : null;
        $this->editingMachine = $machine?->id;
        $this->machineForm = [
            'name' => $machine->name ?? '',
            'name_ur' => $machine->name_ur ?? '',
            'rent_basis' => ($machine->rent_basis ?? RentBasis::PerDay)->value,
            'rate' => $machine !== null ? $machine->rate->toDecimal() : '',
            'worker_id' => (string) ($machine->worker_id ?? ''),
            'is_active' => $machine->is_active ?? true,
        ];
        $this->showMachine = true;
    }

    public function saveMachine(SaveMachine $save): void
    {
        $machine = $this->editingMachine !== null ? Machine::query()->findOrFail($this->editingMachine) : null;
        $this->runAction(fn () => $save->handle($this->actor(), $machine, $this->machineForm), 'machineForm');

        $this->showMachine = false;
        unset($this->rows, $this->machines, $this->machineOptions);
        $this->toast(__('Machine saved.'));
    }

    public function render(): View
    {
        $actor = $this->actor();

        return view('livewire.labour.machines', [
            'canRecord' => $actor->can(Permission::LabourRecord->value),
            'canCost' => $actor->can(Permission::ExpensesRecord->value),
            'canPay' => $actor->can(Permission::LabourPay->value),
            'canManage' => $actor->can(Permission::LabourRates->value),
            'driverPaidDaily' => $this->showWork && $this->formDriver?->category->basis === PayBasis::PerDay,
            'accountOptions' => $this->showCost ? TreasuryAccount::query()->where('is_active', true)->orderBy('name')->get()->mapWithKeys(fn (TreasuryAccount $a) => [$a->id => $a->displayName()])->all() : [],
            'supplierOptions' => $this->showCost ? Party::query()->withRole(PartyRole::Supplier)->where('is_active', true)->orderBy('name')->get()->mapWithKeys(fn (Party $p) => [$p->id => $p->displayName()])->all() : [],
        ])->title(__('Machines'));
    }

    private function driverOf(mixed $machineId): string
    {
        $machine = $this->machines->firstWhere('id', (int) $machineId);

        return $machine !== null && isset($this->driverOptions[$machine->worker_id]) ? (string) $machine->worker_id : '';
    }

    /** @return array{string, string} */
    private function monthRange(): array
    {
        return [$this->monthStart()->format('Y-m-d'), $this->monthStart()->endOfMonth()->format('Y-m-d')];
    }

    private function actor(): User
    {
        /** @var User $actor */
        $actor = auth()->user();

        return $actor;
    }
}
