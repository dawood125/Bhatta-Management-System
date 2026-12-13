<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The kiln's own machines (front blade, bucket trolley, tractor), used inside the kiln
 * (client, 2026-12-13). The driver is a worker of the kiln: besides his normal pay he earns the
 * machine's rent by the hour or the day, less the oil and maintenance the kiln paid for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('machines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kiln_id')->constrained()->restrictOnDelete();
            $table->string('name', 60);
            $table->string('name_ur', 60)->nullable();
            $table->string('rent_basis', 10)->comment('per_hour | per_day');
            $table->unsignedBigInteger('rate')->comment('Paisa per hour or day, for new entries');
            $table->foreignId('worker_id')->constrained()->restrictOnDelete()->comment('Its usual driver');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['kiln_id', 'name']);
        });

        Schema::create('machine_works', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kiln_id')->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('machine_id')->constrained()->restrictOnDelete();
            $table->foreignId('worker_id')->constrained()->restrictOnDelete();
            $table->date('work_date');
            $table->string('rent_basis', 10)->comment('As it was that day');
            $table->unsignedBigInteger('quantity')->comment('Thousandths of an hour or day');
            $table->unsignedBigInteger('rate')->comment('Paisa, as it was when entered');
            $table->unsignedBigInteger('amount')->comment('Paisa');
            $table->string('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['kiln_id', 'work_date']);
            $table->index(['kiln_id', 'worker_id', 'work_date']);
        });

        Schema::create('machine_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kiln_id')->constrained()->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('machine_id')->constrained()->restrictOnDelete();
            $table->foreignId('worker_id')->constrained()->restrictOnDelete()->comment('The driver it is taken from');
            $table->date('cost_date');
            $table->string('kind', 15)->comment('oil | maintenance | other');
            $table->foreignId('treasury_account_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('parties')->restrictOnDelete();
            $table->unsignedBigInteger('amount')->comment('Paisa');
            $table->string('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['kiln_id', 'cost_date']);
        });

        Schema::table('settlement_lines', function (Blueprint $table) {
            $table->bigInteger('machine_rent')->default(0)->after('earned')->comment('Paisa: the part of earned that is machine rent');
            $table->bigInteger('machine_costs')->default(0)->after('deductions')->comment('Paisa: the part of deductions that is machine oil and maintenance');
        });
    }

    public function down(): void
    {
        Schema::table('settlement_lines', function (Blueprint $table) {
            $table->dropColumn(['machine_rent', 'machine_costs']);
        });
        Schema::dropIfExists('machine_costs');
        Schema::dropIfExists('machine_works');
        Schema::dropIfExists('machines');
    }
};
