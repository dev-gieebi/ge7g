<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Noms de produits en majuscules : catalogue et désignations déjà copiées
 * dans les commandes, factures et bons de livraison (y compris produits hors catalogue).
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TABLES_LIGNES = ['commande_lignes', 'facture_lignes', 'bon_livraison_lignes'];

    public function up(): void
    {
        DB::table('products')->update(['name' => DB::raw('UPPER(name)')]);

        foreach (self::TABLES_LIGNES as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->update(['designation' => DB::raw('UPPER(designation)')]);
            }
        }
    }

    public function down(): void
    {
        // Irréversible : la casse d'origine n'est pas conservée.
    }
};
