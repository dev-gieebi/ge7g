<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Proforma basculée en facture : une proforma validée devient une ou
     * plusieurs ventes (articles choisis). On suit la quantité déjà facturée
     * de chaque ligne et la proforma d'origine de chaque vente.
     */
    public function up(): void
    {
        Schema::table('quote_items', function (Blueprint $table) {
            $table->decimal('quantite_facturee', 15, 4)->default(0)->after('quantity');
        });

        Schema::table('pos_sales', function (Blueprint $table) {
            $table->foreignId('quote_id')->nullable()->after('zone_id')->constrained('quotes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pos_sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quote_id');
        });

        Schema::table('quote_items', function (Blueprint $table) {
            $table->dropColumn('quantite_facturee');
        });
    }
};
