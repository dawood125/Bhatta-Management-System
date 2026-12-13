<?php

use App\Accounting\LedgerVerifier;
use App\Actions\Accounting\ReverseEntry;
use App\Actions\Machines\RecordMachineCost;
use App\Actions\Machines\RecordMachineWork;
use App\Actions\Machines\SaveMachine;
use App\Enums\PartyRole;
use App\Enums\PayBasis;
use App\Enums\RentBasis;
use App\Enums\Role;
use App\Labour\MachineSheet;
use App\Livewire\Labour\Machines;
use App\Livewire\Labour\SettlementForm;
use App\Livewire\Labour\SettlementShow;
use App\Livewire\Labour\WorkerAccount;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\Machine;
use App\Models\MachineCost;
use App\Models\MachineWork;
use App\Models\WorkEntry;
use App\Reports\FinancialStatements;
use App\Support\Kiln\CurrentKiln;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Client, 2026-12-13: three drivers are ordinary workers (monthly or daily) who also drive the
 * kiln's machines inside the kiln when needed. Front blade Rs 2,500 an hour, bucket trolley
 * Rs 7,000 a day, 240 machine Rs 5,000 a day; oil and maintenance come out, the rest is his.
 * A monthly driver keeps his full salary; a daily one earns only the machine money that day.
 */
beforeEach(function () {
    $this->kiln = makeSeededKiln();
    $this->owner = makeUser($this->kiln, Role::Owner);
    actingInKiln($this->owner, $this->kiln);

    $this->cash = makeTreasuryAccount($this->owner, 'Cash box', '100000');
    setLabourRate($this->owner, 'driver_monthly', '30000');
    setLabourRate($this->owner, 'driver_daily', '1200');
    $this->monthly = makeWorker($this->owner, 'Monthly driver', 'driver_monthly');
    $this->daily = makeWorker($this->owner, 'Daily driver', 'driver_daily');
    $this->blade = makeMachine($this->owner, 'Front blade', RentBasis::PerHour, '2500', $this->monthly);
    $this->bucket = makeMachine($this->owner, 'Bucket trolley', RentBasis::PerDay, '7000', $this->daily);
    $this->tractor = makeMachine($this->owner, '240 machine', RentBasis::PerDay, '5000', $this->daily);
    $this->fromCash = ['account_id' => (string) $this->cash->id];
    $this->today = now()->format('Y-m-d');
    $this->day = fn (int $ago) => now()->subDays($ago)->format('Y-m-d');
    $this->expense = fn (string $key) => collect(app(FinancialStatements::class)->profitAndLoss(now()->subDays(60), now())['groups'])
        ->flatMap(fn (array $g) => array_map(fn (array $r) => $r + ['group' => $g['key']], $g['rows']))
        ->first(fn (array $r) => $r['account']->system_key === $key);
});

it('adds the two driver categories to a kiln', function () {
    expect(labourCategory('driver_monthly')->basis)->toBe(PayBasis::PerMonth)
        ->and(labourCategory('driver_daily')->basis)->toBe(PayBasis::PerDay);
});

describe('what a driver earns', function () {
    it('pays the front blade by the hour, less oil and maintenance', function () {
        $work = recordMachineWork($this->owner, $this->blade, '4');
        recordMachineCost($this->owner, $this->blade, MachineCost::OIL, '3000', $this->fromCash);
        recordMachineCost($this->owner, $this->blade, MachineCost::MAINTENANCE, '500', $this->fromCash);

        expect($work->amount->toDecimal())->toBe('10000.00')
            ->and($work->entry->number)->toStartWith('MW-')
            ->and(workerBalance($this->monthly))->toBe('6500.00')
            ->and(balanceOf($this->cash))->toBe('96500.00')
            ->and(app(LedgerVerifier::class)->verify())->toBe([]);
    });

    it('pays the bucket trolley and the 240 by the day, halves allowed', function () {
        expect(recordMachineWork($this->owner, $this->bucket, '1')->amount->toDecimal())->toBe('7000.00')
            ->and(recordMachineWork($this->owner, $this->tractor, '0.5')->amount->toDecimal())->toBe('2500.00')
            ->and(recordMachineWork($this->owner, $this->blade, '1.25')->amount->toDecimal())->toBe('3125.00');
    });

    it('costs the kiln the full rent once, as labour, and never the oil again', function () {
        recordMachineWork($this->owner, $this->blade, '4');
        recordMachineCost($this->owner, $this->blade, MachineCost::OIL, '3000', $this->fromCash);

        $pnl = app(FinancialStatements::class)->profitAndLoss(now()->subDay(), now());
        $rent = ($this->expense)(LedgerAccount::MACHINE_RENT);

        expect($pnl['total_expenses']->toDecimal())->toBe('10000.00')
            ->and($rent['amount']->toDecimal())->toBe('10000.00')
            ->and($rent['group'])->toBe(FinancialStatements::GROUP_LABOUR)
            ->and(app(FinancialStatements::class)->balanceSheet(now())['balanced'])->toBeTrue();
    });

    it('keeps what the driver owes when the costs are more than the rent', function () {
        recordMachineWork($this->owner, $this->tractor, '1');
        recordMachineCost($this->owner, $this->tractor, MachineCost::MAINTENANCE, '8000', $this->fromCash);

        expect(workerBalance($this->daily))->toBe('-3000.00');

        // The next day's rent pays it back first.
        $this->travel(1)->days();
        recordMachineWork($this->owner, $this->tractor, '1');
        expect(workerBalance($this->daily))->toBe('2000.00');
    });

    it('owes a pump on credit instead of taking cash', function () {
        $pump = makeParty($this->owner, 'Fuel Pump', [PartyRole::Supplier]);
        recordMachineWork($this->owner, $this->tractor, '1');
        recordMachineCost($this->owner, $this->tractor, MachineCost::OIL, '1800', ['paid_from' => RecordMachineCost::ON_CREDIT, 'supplier_id' => (string) $pump->id]);

        expect(balanceOf($this->cash))->toBe('100000.00')
            ->and(partyBalance($pump))->toBe('-1800.00')
            ->and(workerBalance($this->daily))->toBe('3200.00')
            ->and(app(LedgerVerifier::class)->verify())->toBe([]);
    });

    it('can be another driver than the usual one', function () {
        $other = makeWorker($this->owner, 'Stand-in', 'pathai');
        recordMachineWork($this->owner, $this->blade, '2', null, $other);

        expect(workerBalance($other))->toBe('5000.00')->and(workerBalance($this->monthly))->toBe('0.00');
    });

    it('keeps the rent of old entries when the machine gets a new rent', function () {
        $old = recordMachineWork($this->owner, $this->blade, '1', ($this->day)(1));
        app(SaveMachine::class)->handle($this->owner, $this->blade, ['name' => 'Front blade', 'name_ur' => '', 'rent_basis' => 'per_hour', 'rate' => '3000', 'worker_id' => (string) $this->monthly->id, 'is_active' => true]);
        $new = recordMachineWork($this->owner, $this->blade->fresh(), '1');

        expect($old->fresh()->amount->toDecimal())->toBe('2500.00')
            ->and($old->fresh()->rate->toDecimal())->toBe('2500.00')
            ->and($new->amount->toDecimal())->toBe('3000.00');
    });
});

describe('machine money and normal pay', function () {
    it('gives a monthly driver his full salary and the machine money', function () {
        $this->travelTo(now()->startOfMonth()->addDays(9));
        $lastMonth = now()->subMonthNoOverflow();
        recordMachineWork($this->owner, $this->blade, '4', $lastMonth->copy()->startOfMonth()->addDays(3)->format('Y-m-d'));
        postSalaries($this->owner, $lastMonth->format('Y-m'), [$this->monthly->id]);

        expect(workerBalance($this->monthly))->toBe('40000.00');
    });

    it('gives a daily driver only the machine money on a machine day', function () {
        recordMachineWork($this->owner, $this->bucket, '1');

        expect(validationErrors(fn () => recordWork($this->owner, $this->daily, '1')))->toHaveKey('work_date')
            ->and(workerBalance($this->daily))->toBe('7000.00');

        // Any other day he earns his daily wage as usual.
        recordWork($this->owner, $this->daily, '1', ($this->day)(1));
        expect(workerBalance($this->daily))->toBe('8200.00');
    });

    it('refuses machine work on a day whose daily wage is already entered, until it is reversed', function () {
        $wage = recordWork($this->owner, $this->daily, '1');

        $errors = validationErrors(fn () => recordMachineWork($this->owner, $this->bucket, '1'));
        expect($errors)->toHaveKey('work_date')
            ->and($errors['work_date'])->toContain($wage->entry->number)
            ->and(MachineWork::query()->count())->toBe(0);

        app(ReverseEntry::class)->handle($this->owner, $wage->entry, ['reason' => 'He drove the trolley'], (string) Str::uuid());
        recordMachineWork($this->owner, $this->bucket, '1');
        expect(workerBalance($this->daily))->toBe('7000.00');
    });

    it('lets the daily wage be entered once the machine work is reversed', function () {
        $work = recordMachineWork($this->owner, $this->bucket, '1');
        app(ReverseEntry::class)->handle($this->owner, $work->entry, ['reason' => 'Wrong driver'], (string) Str::uuid());

        recordWork($this->owner, $this->daily, '1');
        expect(workerBalance($this->daily))->toBe('1200.00')
            ->and(app(LedgerVerifier::class)->verify())->toBe([]);
    });

    it('adds no day wage for running the brick machine on a day he drove for rent', function () {
        recordMachineWork($this->owner, $this->bucket, '1');
        recordPathai($this->owner, '4000', '0', ['made_by' => 'machine', 'worker_id' => (string) $this->daily->id]);

        expect(WorkEntry::query()->count())->toBe(0)->and(workerBalance($this->daily))->toBe('7000.00');
    });
});

describe('paying a driver', function () {
    beforeEach(function () {
        recordMachineWork($this->owner, $this->blade, '4', ($this->day)(2));
        recordMachineCost($this->owner, $this->blade, MachineCost::OIL, '3000', $this->fromCash + ['cost_date' => ($this->day)(2)]);
        recordMachineCost($this->owner, $this->blade, MachineCost::MAINTENANCE, '500', $this->fromCash + ['cost_date' => ($this->day)(1)]);
        giveAdvance($this->owner, $this->monthly, $this->cash, '1000', ($this->day)(1));
    });

    it('settles rent, oil, maintenance and advance together in one payment', function () {
        $settlement = settleWages($this->owner, $this->cash, [$this->monthly->id => '5500']);
        $line = $settlement->lines->first();

        expect($line->earned->toDecimal())->toBe('10000.00')
            ->and($line->machine_rent->toDecimal())->toBe('10000.00')
            ->and($line->deductions->toDecimal())->toBe('3500.00')
            ->and($line->machine_costs->toDecimal())->toBe('3500.00')
            ->and($line->payable->toDecimal())->toBe('5500.00')
            ->and(workerBalance($this->monthly))->toBe('0.00')
            ->and(app(LedgerVerifier::class)->verify())->toBe([]);
    });

    it('never pays more than is left after the oil and maintenance', function () {
        expect(validationErrors(fn () => settleWages($this->owner, $this->cash, [$this->monthly->id => '6501'])))->toHaveKey('lines.0.paid');
    });

    it('shows the machine money on the settlement form, the payslip and his account', function () {
        Livewire::test(SettlementForm::class)->assertSee('Machine rent')->assertSee('Oil and maintenance')->assertSee('3,500.00');

        $settlement = settleWages($this->owner, $this->cash, [$this->monthly->id => '5500']);
        Livewire::test(SettlementShow::class, ['settlement' => $settlement])->assertSee('Machine rent')->assertSee('Oil and maintenance')->assertSee('Wages in the period');

        Livewire::test(WorkerAccount::class, ['worker' => $this->monthly])
            ->assertSee('Front blade')
            ->assertSee('per hour')
            ->assertSee('Oil / diesel');
    });

    it('leaves the payslip of an ordinary worker as it was', function () {
        setLabourRate($this->owner, 'pathai', '1000');
        $worker = makeWorker($this->owner, 'Pathai family', 'pathai');
        recordWork($this->owner, $worker, '2000');
        $settlement = settleWages($this->owner, $this->cash, [$worker->id => '2000']);

        Livewire::test(SettlementShow::class, ['settlement' => $settlement])->assertSee('Earned in the period')->assertDontSee('Machine rent');
    });
});

describe('mistakes are refused', function () {
    it('allows no more than 24 hours or 1 day of a machine on one date', function () {
        recordMachineWork($this->owner, $this->bucket, '1');
        recordMachineWork($this->owner, $this->blade, '20');

        expect(validationErrors(fn () => recordMachineWork($this->owner, $this->bucket, '1')))->toHaveKey('quantity')
            ->and(validationErrors(fn () => recordMachineWork($this->owner, $this->blade, '5')))->toHaveKey('quantity')
            ->and(validationErrors(fn () => recordMachineWork($this->owner, $this->tractor, '2')))->toHaveKey('quantity')
            ->and(MachineWork::query()->count())->toBe(2);

        // Two half days, and a reversed entry gives its day back.
        recordMachineWork($this->owner, $this->tractor, '0.5');
        $second = recordMachineWork($this->owner, $this->tractor, '0.5');
        app(ReverseEntry::class)->handle($this->owner, $second->entry, ['reason' => 'Only half a day'], (string) Str::uuid());
        expect(recordMachineWork($this->owner, $this->tractor, '0.5')->amount->toDecimal())->toBe('2500.00');
    });

    it('refuses zero, negative, text, future dates and archived machines', function (array $input, string $field) {
        $errors = validationErrors(fn () => app(RecordMachineWork::class)->handle($this->owner, $input + [
            'machine_id' => (string) $this->blade->id, 'worker_id' => (string) $this->monthly->id, 'work_date' => now()->format('Y-m-d'), 'quantity' => '1', 'description' => '',
        ], (string) Str::uuid()));

        expect($errors)->toHaveKey($field)->and(JournalEntry::query()->where('type', 'machine_work')->count())->toBe(0);
    })->with([
        'zero' => [['quantity' => '0'], 'quantity'],
        'negative' => [['quantity' => '-2'], 'quantity'],
        'text' => [['quantity' => 'four'], 'quantity'],
        'empty' => [['quantity' => ''], 'quantity'],
        'too many decimals' => [['quantity' => '1.333'], 'quantity'],
        'tomorrow' => [fn () => ['work_date' => now()->addDay()->format('Y-m-d')], 'work_date'],
        'no machine' => [['machine_id' => ''], 'machine_id'],
        'unknown machine' => [['machine_id' => '999999'], 'machine_id'],
        'no driver' => [['worker_id' => ''], 'worker_id'],
    ]);

    it('does not take work for a machine that is not in use', function () {
        app(SaveMachine::class)->handle($this->owner, $this->blade, ['name' => 'Front blade', 'rent_basis' => 'per_hour', 'rate' => '2500', 'worker_id' => (string) $this->monthly->id, 'is_active' => false]);

        expect(validationErrors(fn () => recordMachineWork($this->owner, $this->blade, '1')))->toHaveKey('machine_id')
            ->and(validationErrors(fn () => recordMachineCost($this->owner, $this->blade, MachineCost::OIL, '100', $this->fromCash)))->toHaveKey('machine_id');
    });

    it('saves the same form only once', function () {
        $key = (string) Str::uuid();
        $first = recordMachineWork($this->owner, $this->blade, '1', null, null, $key);
        expect(recordMachineWork($this->owner, $this->blade, '1', null, null, $key)->id)->toBe($first->id);

        $key = (string) Str::uuid();
        $first = recordMachineCost($this->owner, $this->blade, MachineCost::OIL, '100', $this->fromCash, $key);
        expect(recordMachineCost($this->owner, $this->blade, MachineCost::OIL, '100', $this->fromCash, $key)->id)->toBe($first->id)
            ->and(workerBalance($this->monthly))->toBe('2400.00');
    });

    it('refuses a cost that the cash account cannot pay', function () {
        expect(validationErrors(fn () => recordMachineCost($this->owner, $this->blade, MachineCost::OIL, '100001', $this->fromCash)))->toHaveKey('amount')
            ->and(MachineCost::query()->count())->toBe(0);
    });

    it('needs a supplier for oil on credit and an account otherwise', function () {
        expect(validationErrors(fn () => recordMachineCost($this->owner, $this->blade, MachineCost::OIL, '100')))->toHaveKey('account_id')
            ->and(validationErrors(fn () => recordMachineCost($this->owner, $this->blade, MachineCost::OIL, '100', ['paid_from' => 'credit'])))->toHaveKey('supplier_id');
    });

    it('refuses a machine without a rent, with a used name or with a driver of another kiln', function () {
        $other = makeSeededKiln();
        $stranger = app(CurrentKiln::class)->run($other, function () use ($other) {
            $owner = makeUser($other, Role::Owner);
            actingInKiln($owner, $other);

            return makeWorker($owner, 'Stranger', 'daily');
        });
        actingInKiln($this->owner, $this->kiln);
        $save = fn (array $input) => validationErrors(fn () => app(SaveMachine::class)->handle($this->owner, null, $input + ['name' => 'New', 'rent_basis' => 'per_day', 'rate' => '100', 'worker_id' => (string) $this->daily->id]));

        expect($save(['rate' => '0']))->toHaveKey('rate')
            ->and($save(['name' => 'Front blade']))->toHaveKey('name')
            ->and($save(['rent_basis' => 'per_week']))->toHaveKey('rent_basis')
            ->and($save(['worker_id' => (string) $stranger->id]))->toHaveKey('worker_id');
    });

    it('lets a viewer look but not record', function () {
        $viewer = makeUser($this->kiln, Role::Viewer);
        actingInKiln($viewer, $this->kiln);

        expect(fn () => recordMachineWork($viewer, $this->blade, '1'))->toThrow(AuthorizationException::class)
            ->and(fn () => recordMachineCost($viewer, $this->blade, MachineCost::OIL, '100', $this->fromCash))->toThrow(AuthorizationException::class)
            ->and(fn () => makeMachine($viewer, 'X', RentBasis::PerDay, '1', $this->daily))->toThrow(AuthorizationException::class);
        Livewire::test(Machines::class)->assertOk()->assertSee('Front blade')->call('openWork')->assertForbidden();
    });

    it('gives the money back when a cost is reversed', function () {
        recordMachineWork($this->owner, $this->blade, '2');
        $cost = recordMachineCost($this->owner, $this->blade, MachineCost::OIL, '900', $this->fromCash);
        app(ReverseEntry::class)->handle($this->owner, $cost->entry, ['reason' => 'Wrong machine'], (string) Str::uuid());

        $row = app(MachineSheet::class)->forPeriod(now()->startOfMonth(), now())[0];
        expect($row['oil']->isZero())->toBeTrue()
            ->and($row['left']->toDecimal())->toBe('5000.00')
            ->and(workerBalance($this->monthly))->toBe('5000.00')
            ->and(balanceOf($this->cash))->toBe('100000.00')
            ->and(app(LedgerVerifier::class)->verify())->toBe([]);
    });
});

describe('the Machines page', function () {
    it('adds a machine, records work and oil, and shows what is left', function () {
        $page = Livewire::test(Machines::class)
            ->call('openMachine')
            ->set('machineForm.name', 'Loader')
            ->set('machineForm.name_ur', 'لوڈر')
            ->set('machineForm.rent_basis', 'per_hour')
            ->set('machineForm.rate', '2500')
            ->set('machineForm.worker_id', (string) $this->monthly->id)
            ->call('saveMachine')
            ->assertHasNoErrors()
            ->assertSee('Loader');
        $loader = Machine::query()->where('name', 'Loader')->sole();

        $page->call('openWork')
            ->set('workForm.machine_id', (string) $loader->id)
            ->assertSet('workForm.worker_id', (string) $this->monthly->id)
            ->set('workForm.quantity', '4')
            ->assertSee('10,000.00')
            ->call('saveWork')
            ->assertHasNoErrors()
            ->call('openCost')
            ->set('costForm.machine_id', (string) $loader->id)
            ->assertSet('costForm.worker_id', (string) $this->monthly->id)
            ->set('costForm.amount', '3500')
            ->set('costForm.account_id', (string) $this->cash->id)
            ->call('saveCost')
            ->assertHasNoErrors()
            ->assertSee('6,500.00');

        expect(workerBalance($this->monthly))->toBe('6500.00');
    });

    it('tells that a daily driver gets no daily wage that day, and shows errors on the field', function () {
        recordWork($this->owner, $this->daily, '1');

        Livewire::test(Machines::class)
            ->call('openWork')
            ->set('workForm.machine_id', (string) $this->bucket->id)
            ->assertSee('there is no daily wage on a machine day')
            ->set('workForm.quantity', '1')
            ->call('saveWork')
            ->assertHasErrors(['workForm.work_date']);
    });

    it('keeps months and drivers apart', function () {
        $this->travelTo(now()->startOfMonth()->addDays(9));
        recordMachineWork($this->owner, $this->blade, '1', now()->startOfMonth()->format('Y-m-d'));
        recordMachineWork($this->owner, $this->blade, '2', now()->startOfMonth()->format('Y-m-d'), $this->daily);
        recordMachineWork($this->owner, $this->blade, '8', now()->startOfMonth()->subDay()->format('Y-m-d'));

        $rows = collect(app(MachineSheet::class)->forPeriod(now()->startOfMonth(), now()->endOfMonth()));
        expect($rows)->toHaveCount(2)
            ->and($rows->map(fn ($r) => $r['rent']->toDecimal())->sort()->values()->all())->toBe(['2500.00', '5000.00']);

        Livewire::test(Machines::class)->assertDontSee('20,000.00')
            ->set('month', now()->startOfMonth()->subDay()->format('Y-m'))->assertSee('20,000.00');
    });

    it('opens in Urdu', function () {
        $this->owner->update(['locale' => 'ur']);
        recordMachineWork($this->owner, $this->blade, '1');

        $this->actingAs($this->owner)->get(route('labour.machines'))->assertOk()->assertSee('مشین کا کام درج کریں')->assertSee('ڈرائیور کا بقایا');
    });
});
