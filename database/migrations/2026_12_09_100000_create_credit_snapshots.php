<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Součet kreditů zákazníků a členů k poslednímu dni měsíce (statistiky).
 * Plní stats:credit-snapshot 1. dne v 00:01 — po posledním načtení z banky
 * (23:55) a před srážkou poplatků (00:03).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('snapshot_date')->unique();
            $table->decimal('customers_credit', 14, 2);
            $table->unsignedInteger('customers_count');
            $table->decimal('members_credit', 14, 2);
            $table->unsignedInteger('members_count');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_snapshots');
    }
};
