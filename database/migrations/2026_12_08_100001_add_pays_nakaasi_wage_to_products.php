<?php

use App\Enums\ProductKind;
use App\Models\Unit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Client, 2026-12-08:
 * - Broken bricks (Tooty) unloaded at Nakaasi are counted into saleable stock, but Nakaasi
 *   workers are not paid per 1,000 bricks for them. Making this configurable per product lets
 *   each kiln choose which grades earn Nakaasi wages (fired grades yes; by-products and raw no).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('pays_nakaasi_wage')->default(true)->after('is_saleable');
        });

        $brickUnitIds = DB::table('units')->where('code', Unit::BRICK)->pluck('id');

        DB::table('products')
            ->where(function ($query) use ($brickUnitIds): void {
                $query->where('kind', '!=', ProductKind::FiredGrade->value)
                    ->orWhereNotIn('unit_id', $brickUnitIds);
            })
            ->update(['pays_nakaasi_wage' => false]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('pays_nakaasi_wage');
        });
    }
};
