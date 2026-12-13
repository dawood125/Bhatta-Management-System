<?php

namespace App\Support\Kiln;

use App\Accounting\ChartOfAccounts;
use App\Enums\LabourActivity;
use App\Enums\MaterialKind;
use App\Enums\PayBasis;
use App\Enums\ProductKind;
use App\Enums\StageKind;
use App\Models\ExpenseCategory;
use App\Models\Kiln;
use App\Models\LabourCategory;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionStage;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;

/**
 * Starting master data for a new kiln. Everything here is editable by the kiln afterwards.
 * Safe to run more than once: existing rows are never changed or duplicated.
 *
 * Grade names and Urdu spellings are provisional until the owner confirms them (Q-16).
 */
class KilnDefaults
{
    /** @var list<array{code: string, name: string, name_ur: string, symbol: string, decimals: int, system: bool}> */
    public const UNITS = [
        ['code' => 'brick', 'name' => 'Brick', 'name_ur' => 'اینٹ', 'symbol' => 'pcs', 'decimals' => 0, 'system' => true],
        ['code' => 'ton', 'name' => 'Ton', 'name_ur' => 'ٹن', 'symbol' => 't', 'decimals' => 3, 'system' => false],
        ['code' => 'kg', 'name' => 'Kilogram', 'name_ur' => 'کلوگرام', 'symbol' => 'kg', 'decimals' => 2, 'system' => false],
        ['code' => 'maund', 'name' => 'Maund', 'name_ur' => 'من', 'symbol' => 'maund', 'decimals' => 2, 'system' => false],
        ['code' => 'cft', 'name' => 'Cubic foot', 'name_ur' => 'مکعب فٹ', 'symbol' => 'cft', 'decimals' => 2, 'system' => false],
        ['code' => 'trolley', 'name' => 'Trolley', 'name_ur' => 'ٹرالی', 'symbol' => 'trolley', 'decimals' => 2, 'system' => false],
        ['code' => 'bag', 'name' => 'Bag', 'name_ur' => 'بوری', 'symbol' => 'bag', 'decimals' => 0, 'system' => false],
        ['code' => 'litre', 'name' => 'Litre', 'name_ur' => 'لیٹر', 'symbol' => 'L', 'decimals' => 2, 'system' => false],
        ['code' => 'piece', 'name' => 'Piece', 'name_ur' => 'عدد', 'symbol' => 'pcs', 'decimals' => 0, 'system' => false],
    ];

    /** @var list<array{code: string, name: string, name_ur: string, kind: ProductKind, unit: string, saleable: bool, nakaasi_wage: bool}> */
    public const PRODUCTS = [
        ['code' => 'awal', 'name' => 'Awal', 'name_ur' => 'اوّل', 'kind' => ProductKind::FiredGrade, 'unit' => 'brick', 'saleable' => true, 'nakaasi_wage' => true],
        ['code' => 'doom', 'name' => 'Doom', 'name_ur' => 'دوم', 'kind' => ProductKind::FiredGrade, 'unit' => 'brick', 'saleable' => true, 'nakaasi_wage' => true],
        ['code' => 'khingar', 'name' => 'Khingar', 'name_ur' => 'کھنگر', 'kind' => ProductKind::FiredGrade, 'unit' => 'brick', 'saleable' => true, 'nakaasi_wage' => true],
        ['code' => 'tile', 'name' => 'Tile', 'name_ur' => 'ٹائل', 'kind' => ProductKind::FiredGrade, 'unit' => 'brick', 'saleable' => true, 'nakaasi_wage' => true],
        ['code' => 'tooty', 'name' => 'Tooty (broken)', 'name_ur' => 'ٹوٹا', 'kind' => ProductKind::ByProduct, 'unit' => 'brick', 'saleable' => true, 'nakaasi_wage' => false],
        ['code' => 'rora', 'name' => 'Rora', 'name_ur' => 'روڑا', 'kind' => ProductKind::ByProduct, 'unit' => 'trolley', 'saleable' => true, 'nakaasi_wage' => false],
        ['code' => 'kachi', 'name' => 'Kachi (raw brick)', 'name_ur' => 'کچی اینٹ', 'kind' => ProductKind::RawBrick, 'unit' => 'brick', 'saleable' => false, 'nakaasi_wage' => false],
    ];

    /** @var list<array{name: string, name_ur: string, subs: list<array{0: string, 1: string}>}> */
    public const EXPENSE_CATEGORIES = [
        ['name' => 'Fuel and vehicles', 'name_ur' => 'ایندھن اور گاڑیاں', 'subs' => [['Diesel', 'ڈیزل'], ['Petrol', 'پٹرول'], ['Vehicle repair', 'گاڑی کی مرمت']]],
        ['name' => 'Repairs and maintenance', 'name_ur' => 'مرمت و دیکھ بھال', 'subs' => [['Kiln repair', 'بھٹے کی مرمت'], ['Machinery repair', 'مشینری کی مرمت']]],
        ['name' => 'Utility bills', 'name_ur' => 'یوٹیلیٹی بل', 'subs' => [['Electricity', 'بجلی'], ['Phone and internet', 'فون اور انٹرنیٹ']]],
        ['name' => 'Food and mess', 'name_ur' => 'کھانا اور میس', 'subs' => [['Tea and food', 'چائے اور کھانا']]],
        ['name' => 'Office', 'name_ur' => 'دفتر', 'subs' => [['Stationery', 'اسٹیشنری']]],
        ['name' => 'Government fees and taxes', 'name_ur' => 'سرکاری فیس اور ٹیکس', 'subs' => [['Licence and fees', 'لائسنس اور فیس']]],
        ['name' => 'Miscellaneous', 'name_ur' => 'متفرق', 'subs' => []],
    ];

    /**
     * Soil and Kassu are bought by the trolley (client, 2026-11-24); Tuka and waste by the trolley
     * and Bora by the bag stay provisional (Q-12). All editable per kiln.
     *
     * @var list<array{code: string, name: string, name_ur: string, kind: MaterialKind, unit: string}>
     */
    public const MATERIALS = [
        ['code' => 'soil', 'name' => 'Soil (Matti)', 'name_ur' => 'مٹی', 'kind' => MaterialKind::RawMaterial, 'unit' => 'trolley'],
        ['code' => 'kassu', 'name' => 'Kassu', 'name_ur' => 'کسو', 'kind' => MaterialKind::RawMaterial, 'unit' => 'trolley'],
        ['code' => 'coal', 'name' => 'Coal (Kola)', 'name_ur' => 'کوئلہ', 'kind' => MaterialKind::Fuel, 'unit' => 'ton'],
        ['code' => 'bora', 'name' => 'Bora', 'name_ur' => 'بورا', 'kind' => MaterialKind::Fuel, 'unit' => 'bag'],
        ['code' => 'tuka', 'name' => 'Tuka', 'name_ur' => 'ٹکا', 'kind' => MaterialKind::Fuel, 'unit' => 'trolley'],
        ['code' => 'waste', 'name' => 'Waste fuel', 'name_ur' => 'ویسٹ (فضلہ)', 'kind' => MaterialKind::Fuel, 'unit' => 'trolley'],
    ];

    /**
     * How the kiln's labour is usually paid, as the owner described it. Local terms are kept as
     * spoken and stay provisional until confirmed (Q-21). No rates: each kiln enters its own rate
     * card, with the date it applies from.
     *
     * @var list<array{code: string, name: string, name_ur: string, basis: PayBasis, activity: LabourActivity|null}>
     */
    public const LABOUR_CATEGORIES = [
        ['code' => 'pathai', 'name' => 'Pathai', 'name_ur' => 'پتھائی', 'basis' => PayBasis::PerThousand, 'activity' => LabourActivity::Pathai],
        ['code' => 'kamyaar', 'name' => 'Kamyaar', 'name_ur' => 'کمیار', 'basis' => PayBasis::PerThousand, 'activity' => LabourActivity::Loading],
        ['code' => 'nakaasi', 'name' => 'Nakaasi', 'name_ur' => 'نکاسی', 'basis' => PayBasis::PerThousand, 'activity' => LabourActivity::Nakaasi],
        ['code' => 'barai', 'name' => 'Barai', 'name_ur' => 'بارائی', 'basis' => PayBasis::PerMonth, 'activity' => null],
        ['code' => 'mistri', 'name' => 'Mistri (firing team)', 'name_ur' => 'مستری (جلائی ٹیم)', 'basis' => PayBasis::LumpSum, 'activity' => null],
        ['code' => 'daily', 'name' => 'Daily labour', 'name_ur' => 'دیہاڑی دار', 'basis' => PayBasis::PerDay, 'activity' => null],
        ['code' => 'machine_operator', 'name' => 'Machine operator', 'name_ur' => 'مشین آپریٹر', 'basis' => PayBasis::PerDay, 'activity' => null],
        ['code' => 'driver_monthly', 'name' => 'Driver (monthly)', 'name_ur' => 'ڈرائیور (ماہانہ)', 'basis' => PayBasis::PerMonth, 'activity' => null],
        ['code' => 'driver_daily', 'name' => 'Driver (daily)', 'name_ur' => 'ڈرائیور (دیہاڑی)', 'basis' => PayBasis::PerDay, 'activity' => null],
    ];

    public function __construct(
        private readonly CurrentKiln $currentKiln,
        private readonly ChartOfAccounts $chartOfAccounts,
    ) {}

    public function seed(Kiln $kiln): void
    {
        $this->currentKiln->run($kiln, function (): void {
            DB::transaction(function (): void {
                $this->seedUnits();
                $this->seedProducts();
                $this->seedStages();
                $this->seedExpenseCategories();
                $this->seedMaterials();
                $this->seedLabourCategories();
                $this->chartOfAccounts->seedSystemAccounts();
            });
        });
    }

    /** A material is skipped when the kiln already has it, or one with the same name. */
    private function seedMaterials(): void
    {
        $units = Unit::query()->whereNotNull('code')->pluck('id', 'code');

        foreach (self::MATERIALS as $order => $material) {
            $exists = Material::query()
                ->where(fn ($q) => $q->where('code', $material['code'])->orWhere('name', $material['name'])->orWhere('name_ur', $material['name_ur']))
                ->exists();

            if ($exists || ! isset($units[$material['unit']])) {
                continue;
            }

            Material::query()->create([
                'code' => $material['code'],
                'name' => $material['name'],
                'name_ur' => $material['name_ur'],
                'kind' => $material['kind'],
                'unit_id' => $units[$material['unit']],
                'is_active' => true,
                'sort_order' => ($order + 1) * 10,
            ]);
        }
    }

    /** A category is skipped when the kiln already has it, or one with the same name. */
    private function seedLabourCategories(): void
    {
        foreach (self::LABOUR_CATEGORIES as $order => $category) {
            $exists = LabourCategory::query()
                ->where(fn ($q) => $q->where('code', $category['code'])->orWhere('name', $category['name'])->orWhere('name_ur', $category['name_ur']))
                ->exists();

            if ($exists) {
                continue;
            }

            LabourCategory::query()->create([
                'code' => $category['code'],
                'name' => $category['name'],
                'name_ur' => $category['name_ur'],
                'basis' => $category['basis'],
                'activity' => $category['activity'],
                'is_active' => true,
                'sort_order' => ($order + 1) * 10,
            ]);
        }
    }

    private function seedUnits(): void
    {
        foreach (self::UNITS as $order => $unit) {
            Unit::query()->firstOrCreate(['code' => $unit['code']], [
                'name' => $unit['name'],
                'name_ur' => $unit['name_ur'],
                'symbol' => $unit['symbol'],
                'decimals' => $unit['decimals'],
                'is_system' => $unit['system'],
                'is_active' => true,
                'sort_order' => ($order + 1) * 10,
            ]);
        }
    }

    private function seedProducts(): void
    {
        $units = Unit::query()->whereNotNull('code')->pluck('id', 'code');

        foreach (self::PRODUCTS as $order => $product) {
            Product::query()->firstOrCreate(['code' => $product['code']], [
                'name' => $product['name'],
                'name_ur' => $product['name_ur'],
                'kind' => $product['kind'],
                'unit_id' => $units[$product['unit']],
                'is_saleable' => $product['saleable'],
                'pays_nakaasi_wage' => $product['nakaasi_wage'],
                'is_active' => true,
                'sort_order' => ($order + 1) * 10,
            ]);
        }
    }

    private function seedStages(): void
    {
        foreach (StageKind::cases() as $kind) {
            ProductionStage::query()->firstOrCreate(['kind' => $kind], [
                'name' => $kind->defaultName(),
                'name_ur' => $kind->defaultNameUrdu(),
                'sort_order' => $kind->order(),
            ]);
        }
    }

    private function seedExpenseCategories(): void
    {
        foreach (self::EXPENSE_CATEGORIES as $order => $category) {
            $model = ExpenseCategory::query()->firstOrCreate(['name' => $category['name']], [
                'name_ur' => $category['name_ur'],
                'is_active' => true,
                'sort_order' => ($order + 1) * 10,
            ]);

            foreach ($category['subs'] as [$name, $nameUr]) {
                $model->subCategories()->firstOrCreate(['name' => $name], [
                    'name_ur' => $nameUr,
                    'is_active' => true,
                ]);
            }
        }
    }
}
