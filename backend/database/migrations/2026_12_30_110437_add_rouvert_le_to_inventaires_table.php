<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Date de la dernière réouverture d'un inventaire validé : un inventaire
     * rouvert ne montre que ses propres articles.
     */
    public function up(): void
    {
        Schema::table('inventaires', function (Blueprint $table) {
            $table->timestamp('rouvert_le')->nullable()->after('valide_le');
        });
    }

    public function down(): void
    {
        Schema::table('inventaires', function (Blueprint $table) {
            $table->dropColumn('rouvert_le');
        });
    }
};
