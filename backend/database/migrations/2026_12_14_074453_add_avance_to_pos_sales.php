<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Avance reçue sur une facture : imprimée sous le TOTAL TTC avec le reste
     * à payer (TOTAL TTC frais annexes compris − avance).
     */
    public function up(): void
    {
        Schema::table('pos_sales', function (Blueprint $table) {
            $table->decimal('avance', 15, 2)->nullable()->after('amount_received');
        });
    }

    public function down(): void
    {
        Schema::table('pos_sales', function (Blueprint $table) {
            $table->dropColumn('avance');
        });
    }
};
