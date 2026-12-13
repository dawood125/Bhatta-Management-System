@php use App\Actions\Machines\RecordMachineCost; use App\Enums\RentBasis; use App\Models\MachineCost; @endphp
<div>
    <div class="print:hidden">
        <x-ui.page-header :title="__('Labour')" :description="__('The kiln’s own machines. The driver earns the rent of the machine, less the oil and maintenance the kiln paid.')">
            <x-slot:actions>
                <x-ui.button variant="secondary" icon="printer" x-on:click="window.print()">{{ __('Print') }}</x-ui.button>
                @if ($canCost && $this->machineOptions !== [])
                    <x-ui.button variant="secondary" icon="fuel" wire:click="openCost">{{ __('Add oil or maintenance') }}</x-ui.button>
                @endif
                @if ($canRecord && $this->machineOptions !== [])
                    <x-ui.button icon="tractor" wire:click="openWork">{{ __('Record machine work') }}</x-ui.button>
                @endif
            </x-slot:actions>
        </x-ui.page-header>
    </div>

    <x-labour.tabs active="machines" />

    {{-- Printed heading --}}
    <div class="mb-4 hidden print:block">
        <p class="text-sm font-semibold text-stone-700">{{ app(\App\Support\Kiln\CurrentKiln::class)->get()->displayName() }}</p>
        <h1 class="text-xl font-semibold text-stone-900">{{ __('Machines') }} · <span dir="ltr">{{ $this->monthStart()->format('m-Y') }}</span></h1>
    </div>

    <x-ui.card class="mb-4 print:hidden">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <x-ui.field :label="__('Month')" for="machine-month" class="sm:w-56">
                <x-ui.input id="machine-month" type="month" wire:model.live="month" dir="ltr" max="{{ now()->format('Y-m') }}" />
            </x-ui.field>
            @if ($canPay && $this->rows !== [])
                <x-ui.button variant="secondary" icon="hand-coins" :href="route('labour.settlements.create')" wire:navigate>{{ __('Pay the drivers') }}</x-ui.button>
            @endif
        </div>
    </x-ui.card>

    {{-- "Other" costs are rare: their column shows only when there are some. --}}
    @php($columns = array_filter(['rent', 'oil', 'maintenance', 'other'], fn ($c) => $c !== 'other' || collect($this->rows)->contains(fn ($r) => ! $r['other']->isZero())))
    <x-ui.table>
        <x-slot:head>
            <x-ui.th class="min-w-28">{{ __('Machine') }}</x-ui.th>
            <x-ui.th class="min-w-28">{{ __('Driver') }}</x-ui.th>
            <x-ui.th align="end">{{ __('Work') }}</x-ui.th>
            <x-ui.th align="end">{{ __('Rent') }}</x-ui.th>
            <x-ui.th align="end">{{ __('Oil / diesel') }}</x-ui.th>
            <x-ui.th align="end">{{ __('Maintenance') }}</x-ui.th>
            @if (in_array('other', $columns, true))
                <x-ui.th align="end">{{ __('Other') }}</x-ui.th>
            @endif
            <x-ui.th align="end" class="min-w-44">{{ __('Left for the driver') }}</x-ui.th>
        </x-slot:head>

        @forelse ($this->rows as $row)
            <tr wire:key="sheet-{{ $row['machine']->id }}-{{ $row['worker']->id }}" class="transition-colors hover:bg-stone-50/70">
                <x-ui.td class="font-medium text-stone-900">{{ $row['machine']->displayName() }}</x-ui.td>
                <x-ui.td><a href="{{ route('labour.workers.show', $row['worker']) }}" wire:navigate class="font-medium text-stone-900 hover:underline">{{ $row['worker']->displayName() }}</a></x-ui.td>
                <x-ui.td align="end" class="whitespace-nowrap">
                    @foreach ([[$row['hours'], RentBasis::PerHour], [$row['days'], RentBasis::PerDay]] as [$quantity, $basis])
                        @if ($quantity->isPositive())
                            <span class="block"><bdi>{{ $quantity->format() }}</bdi> {{ mb_strtolower($basis->quantityLabel()) }}</span>
                        @endif
                    @endforeach
                </x-ui.td>
                @foreach ($columns as $column)
                    <x-ui.td align="end"><x-ui.money :amount="$row[$column]" :currency="false" :muted="$row[$column]->isZero()" /></x-ui.td>
                @endforeach
                <x-ui.td align="end" class="font-semibold">
                    <x-ui.money :amount="$row['left']" :currency="false" />
                    @if ($row['left']->isNegative())
                        <p class="text-xs font-normal text-amber-700">{{ __('The costs are more than the rent: taken from the driver’s next pay') }}</p>
                    @endif
                </x-ui.td>
            </tr>
        @empty
            <tr>
                <td colspan="8"><x-ui.empty-state icon="tractor" :title="__('No machine work this month')" :description="$this->machineOptions === [] ? __('Add a machine below with its rent and driver first.') : __('Record the hours or days each machine worked.')" /></td>
            </tr>
        @endforelse
        @if (count($this->rows) > 1)
            <tr class="bg-stone-50/80 font-semibold">
                <x-ui.td colspan="3">{{ __('Total') }}</x-ui.td>
                @foreach ([...$columns, 'left'] as $column)
                    <x-ui.td align="end"><x-ui.money :amount="\App\Support\Money::sum(array_column($this->rows, $column))" :currency="false" /></x-ui.td>
                @endforeach
            </tr>
        @endif
    </x-ui.table>
    <p class="mt-2 text-xs text-stone-500 print:hidden">{{ __('The driver’s normal pay, advances and payments are on the worker’s account. Everything is paid together in a settlement.') }}</p>

    <div class="mt-6 grid gap-6 lg:grid-cols-2 print:hidden">
        <section>
            <h2 class="mb-2 py-1 text-sm font-semibold text-stone-900">{{ __('Work this month') }}</h2>
            <x-ui.card class="divide-y divide-stone-100 py-1!">
                @forelse ($this->work as $work)
                    <div wire:key="mwork-{{ $work->id }}" @class(['flex items-start justify-between gap-3 py-2 text-sm', 'opacity-60' => $work->entry->isReversed()])>
                        <span>
                            <span class="font-medium text-stone-900">{{ $work->machine->displayName() }}</span> · {{ $work->worker->displayName() }}
                            <span class="block text-xs text-stone-500"><span dir="ltr">{{ $work->entry->number }} · {{ $work->work_date->format('d-m-Y') }}</span> · <bdi>{{ $work->quantity->format() }}</bdi> {{ mb_strtolower($work->rent_basis->quantityLabel()) }} × <x-ui.money :amount="$work->rate" />@if ($work->description) · <bdi>{{ $work->description }}</bdi>@endif</span>
                            @if ($work->entry->isReversed()) <x-ui.badge tone="danger" icon="undo-2">{{ __('Reversed') }}</x-ui.badge> @endif
                        </span>
                        <x-ui.money :amount="$work->amount" :currency="false" class="font-medium" />
                    </div>
                @empty
                    <p class="py-3 text-sm text-stone-500">{{ __('No machine work this month') }}</p>
                @endforelse
            </x-ui.card>
        </section>

        <section>
            <h2 class="mb-2 py-1 text-sm font-semibold text-stone-900">{{ __('Oil and maintenance this month') }}</h2>
            <x-ui.card class="divide-y divide-stone-100 py-1!">
                @forelse ($this->costs as $cost)
                    <div wire:key="mcost-{{ $cost->id }}" @class(['flex items-start justify-between gap-3 py-2 text-sm', 'opacity-60' => $cost->entry->isReversed()])>
                        <span>
                            <span class="font-medium text-stone-900">{{ MachineCost::kinds()[$cost->kind] }}</span> · {{ $cost->machine->displayName() }} · {{ $cost->worker->displayName() }}
                            <span class="block text-xs text-stone-500"><span dir="ltr">{{ $cost->entry->number }} · {{ $cost->cost_date->format('d-m-Y') }}</span>@if ($cost->description) · <bdi>{{ $cost->description }}</bdi>@endif</span>
                            @if ($cost->entry->isReversed()) <x-ui.badge tone="danger" icon="undo-2">{{ __('Reversed') }}</x-ui.badge> @endif
                        </span>
                        <x-ui.money :amount="$cost->amount" :currency="false" class="font-medium" />
                    </div>
                @empty
                    <p class="py-3 text-sm text-stone-500">{{ __('No costs this month.') }}</p>
                @endforelse
            </x-ui.card>
            <p class="mt-2 text-xs text-stone-500">{{ __('To correct an entry, open the driver’s account and reverse it there.') }}</p>
        </section>

        <section class="lg:col-span-2">
            <div class="mb-2 flex items-center justify-between gap-2">
                <h2 class="text-sm font-semibold text-stone-900">{{ __('Machines and their rent') }}</h2>
                @if ($canManage)
                    <x-ui.button size="sm" variant="secondary" icon="plus" wire:click="openMachine">{{ __('Add machine') }}</x-ui.button>
                @endif
            </div>
            <x-ui.card class="divide-y divide-stone-100 py-1!">
                @forelse ($this->machines as $machine)
                    <div wire:key="machine-{{ $machine->id }}" @class(['flex items-center justify-between gap-3 py-2 text-sm', 'opacity-60' => ! $machine->is_active])>
                        <span>
                            <span class="font-medium text-stone-900">{{ $machine->displayName() }}</span> · <x-ui.money :amount="$machine->rate" /> {{ $machine->rent_basis->rateUnit() }} · {{ $machine->driver->displayName() }}
                            @unless ($machine->is_active) <x-ui.badge tone="neutral">{{ __('Archived') }}</x-ui.badge> @endunless
                        </span>
                        @if ($canManage)
                            <x-ui.button size="sm" variant="ghost" icon="pencil" wire:click="openMachine({{ $machine->id }})" :aria-label="__('Edit :name', ['name' => $machine->displayName()])" />
                        @endif
                    </div>
                @empty
                    <p class="py-3 text-sm text-stone-500">{{ __('No machines yet.') }}</p>
                @endforelse
            </x-ui.card>
        </section>
    </div>

    <x-ui.modal wire:model="showWork" :title="__('Record machine work')" :description="__('One entry for each machine and date. The rent goes to the driver’s account.')">
        @if ($showWork)
            @php($machine = $this->formMachine)
            <form id="machine-work-form" wire:submit="saveWork" class="grid gap-4 sm:grid-cols-2">
                <x-ui.field :label="__('Machine')" for="mwork-machine" error="workForm.machine_id" required>
                    <x-ui.select id="mwork-machine" wire:model.live="workForm.machine_id" :placeholder="__('Choose a machine')" :options="$this->machineOptions" />
                </x-ui.field>
                <x-ui.field :label="__('Driver')" for="mwork-driver" error="workForm.worker_id" required>
                    <x-ui.select id="mwork-driver" wire:model.live="workForm.worker_id" :placeholder="__('Choose a driver')" :options="$this->driverOptions" />
                </x-ui.field>
                <x-ui.field :label="__('Date')" for="mwork-date" error="workForm.work_date" required>
                    <x-ui.input id="mwork-date" type="date" wire:model="workForm.work_date" dir="ltr" max="{{ now()->format('Y-m-d') }}" />
                </x-ui.field>
                <x-ui.field :label="$machine?->rent_basis->quantityLabel() ?? __('Hours or days')" for="mwork-quantity" error="workForm.quantity" required :hint="match ($machine?->rent_basis) { RentBasis::PerHour => __('Half an hour as .5'), RentBasis::PerDay => __('Half days as .5'), default => null }">
                    <x-ui.input id="mwork-quantity" wire:model.live.debounce.400ms="workForm.quantity" inputmode="decimal" dir="ltr" autocomplete="off" />
                </x-ui.field>
                @if ($machine)
                    <div class="rounded-[var(--radius-control)] bg-stone-50 px-3 py-2 text-sm ring-1 ring-stone-200 sm:col-span-2" aria-live="polite">
                        <p class="text-stone-600">{{ __('Rent') }}: <x-ui.money :amount="$machine->rate" class="font-medium text-stone-800" /> {{ $machine->rent_basis->rateUnit() }}</p>
                        @if ($this->formRent)
                            <p class="mt-0.5 font-medium text-stone-900">{{ __('Earned by the driver') }}: <x-ui.money :amount="$this->formRent" /></p>
                        @endif
                        @if ($driverPaidDaily)
                            <p class="mt-0.5 text-stone-600">{{ __('This driver is paid by the day: there is no daily wage on a machine day.') }}</p>
                        @endif
                    </div>
                @endif
                <x-ui.field :label="__('Note')" for="mwork-description" error="workForm.description" :hint="__('Optional')" class="sm:col-span-2">
                    <x-ui.input id="mwork-description" wire:model="workForm.description" />
                </x-ui.field>
            </form>
        @endif
        <x-slot:footer>
            <x-ui.button variant="secondary" x-on:click="open = false">{{ __('Cancel') }}</x-ui.button>
            <x-ui.button type="submit" form="machine-work-form" icon="check" loading="saveWork">{{ __('Save') }}</x-ui.button>
        </x-slot:footer>
    </x-ui.modal>

    <x-ui.modal wire:model="showCost" :title="__('Add oil or maintenance')" :description="__('Only what the kiln paid. Oil the driver bought with their own money is not entered.')">
        @if ($showCost)
            <form id="machine-cost-form" wire:submit="saveCost" class="grid gap-4 sm:grid-cols-2">
                <x-ui.field :label="__('Machine')" for="mcost-machine" error="costForm.machine_id" required>
                    <x-ui.select id="mcost-machine" wire:model.live="costForm.machine_id" :placeholder="__('Choose a machine')" :options="$this->machineOptions" />
                </x-ui.field>
                <x-ui.field :label="__('Taken from driver')" for="mcost-driver" error="costForm.worker_id" required>
                    <x-ui.select id="mcost-driver" wire:model="costForm.worker_id" :placeholder="__('Choose a driver')" :options="$this->driverOptions" />
                </x-ui.field>
                <x-ui.field :label="__('Date')" for="mcost-date" error="costForm.cost_date" required>
                    <x-ui.input id="mcost-date" type="date" wire:model="costForm.cost_date" dir="ltr" max="{{ now()->format('Y-m-d') }}" />
                </x-ui.field>
                <x-ui.field :label="__('Type')" for="mcost-kind" error="costForm.kind" required>
                    <x-ui.select id="mcost-kind" wire:model="costForm.kind" :options="MachineCost::kinds()" />
                </x-ui.field>
                <x-ui.field :label="__('Amount')" for="mcost-amount" error="costForm.amount" required>
                    <x-ui.input id="mcost-amount" wire:model="costForm.amount" inputmode="decimal" dir="ltr" class="tabular" :suffix="__('Rs')" autocomplete="off" />
                </x-ui.field>
                <x-ui.field :label="__('Paid how')" for="mcost-paid-from" error="costForm.paid_from" required>
                    <x-ui.select id="mcost-paid-from" wire:model.live="costForm.paid_from" :options="[RecordMachineCost::FROM_ACCOUNT => __('Paid from an account'), RecordMachineCost::ON_CREDIT => __('On credit from a supplier')]" />
                </x-ui.field>
                @if ($costForm['paid_from'] === RecordMachineCost::ON_CREDIT)
                    <x-ui.field :label="__('Supplier')" for="mcost-supplier" error="costForm.supplier_id" required class="sm:col-span-2">
                        <x-ui.select id="mcost-supplier" wire:model="costForm.supplier_id" :placeholder="__('Choose a supplier')" :options="$supplierOptions" />
                    </x-ui.field>
                @else
                    <x-ui.field :label="__('Account')" for="mcost-account" error="costForm.account_id" required class="sm:col-span-2">
                        <x-ui.select id="mcost-account" wire:model="costForm.account_id" :placeholder="__('Choose an account')" :options="$accountOptions" />
                    </x-ui.field>
                @endif
                <x-ui.field :label="__('Note')" for="mcost-description" error="costForm.description" :hint="__('Optional')" class="sm:col-span-2">
                    <x-ui.input id="mcost-description" wire:model="costForm.description" />
                </x-ui.field>
            </form>
        @endif
        <x-slot:footer>
            <x-ui.button variant="secondary" x-on:click="open = false">{{ __('Cancel') }}</x-ui.button>
            <x-ui.button type="submit" form="machine-cost-form" icon="check" loading="saveCost">{{ __('Save') }}</x-ui.button>
        </x-slot:footer>
    </x-ui.modal>

    <x-ui.modal wire:model="showMachine" :title="$editingMachine ? __('Edit machine') : __('Add machine')">
        @if ($showMachine)
            <form id="machine-form" wire:submit="saveMachine" class="grid gap-4 sm:grid-cols-2">
                <x-ui.field :label="__('Name')" for="machine-name" error="machineForm.name" required>
                    <x-ui.input id="machine-name" wire:model="machineForm.name" dir="ltr" />
                </x-ui.field>
                <x-ui.field :label="__('Name (Urdu)')" for="machine-name-ur" error="machineForm.name_ur" :hint="__('Optional')">
                    <x-ui.input id="machine-name-ur" wire:model="machineForm.name_ur" dir="rtl" lang="ur" />
                </x-ui.field>
                <x-ui.field :label="__('Rent')" for="machine-rate" error="machineForm.rate" required :hint="$editingMachine ? __('A new rent applies to new entries only.') : null">
                    <x-ui.input id="machine-rate" wire:model="machineForm.rate" inputmode="decimal" dir="ltr" class="tabular" :suffix="__('Rs')" autocomplete="off" />
                </x-ui.field>
                <x-ui.field :label="__('Rent counted')" for="machine-basis" error="machineForm.rent_basis" required>
                    <x-ui.select id="machine-basis" wire:model="machineForm.rent_basis" :options="RentBasis::options()" />
                </x-ui.field>
                <x-ui.field :label="__('Driver')" for="machine-driver" error="machineForm.worker_id" required :hint="__('Add the driver in Workers first.')" class="sm:col-span-2">
                    <x-ui.select id="machine-driver" wire:model="machineForm.worker_id" :placeholder="__('Choose a driver')" :options="$this->driverOptions" />
                </x-ui.field>
                <label class="flex items-center gap-2 text-sm text-stone-700 sm:col-span-2"><input type="checkbox" wire:model="machineForm.is_active" class="size-4 accent-brand-600"> {{ __('In use') }}</label>
            </form>
        @endif
        <x-slot:footer>
            <x-ui.button variant="secondary" x-on:click="open = false">{{ __('Cancel') }}</x-ui.button>
            <x-ui.button type="submit" form="machine-form" icon="check" loading="saveMachine">{{ __('Save') }}</x-ui.button>
        </x-slot:footer>
    </x-ui.modal>
</div>
