<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Envois d'une vente : une vente peut partir en plusieurs camions, chaque
     * chauffeur transportant une partie des articles. Chaque envoi imprime
     * son propre bon de livraison et sa propre liste de colisage.
     */
    public function up(): void
    {
        Schema::create('pos_sale_envois', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_sale_id')->constrained('pos_sales')->cascadeOnDelete();
            $table->unsignedSmallInteger('rang');
            $table->string('chauffeur', 150)->nullable();
            $table->string('immatriculation', 30)->nullable();
            $table->string('vehicule', 100)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['pos_sale_id', 'rang']);
        });

        Schema::create('pos_sale_envoi_lignes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_sale_envoi_id')->constrained('pos_sale_envois')->cascadeOnDelete();
            $table->foreignId('pos_sale_item_id')->constrained('pos_sale_items')->cascadeOnDelete();
            $table->decimal('quantity', 15, 4);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_sale_envoi_lignes');
        Schema::dropIfExists('pos_sale_envois');
    }
};
