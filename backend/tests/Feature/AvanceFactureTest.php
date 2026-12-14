<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Avance reçue sur une facture : enregistrée, plafonnée au TOTAL TTC, figée une fois soldée. */
class AvanceFactureTest extends TestCase
{
    use RefreshDatabase;

    public function test_avance_enregistree_et_plafonnee(): void
    {
        $admin = User::factory()->create(['role' => 'LG_ADMIN']);
        $caissiere = User::factory()->create(['role' => 'CAISSIER']);
        $produit = Product::create([
            'reference' => 'AVC-100',
            'name' => 'Ciment',
            'category_id' => Category::create(['name' => 'Tests', 'slug' => 'tests'])->id,
            'unit_id' => Unit::create(['name' => 'Sac', 'symbol' => 'sac'])->id,
            'sale_price' => 10000,
            'stock_quantity' => 50,
            'reserved_quantity' => 0,
            'min_stock' => 0,
        ]);

        $id = $this->actingAs($admin, 'api')->postJson('/api/pos/sales', [
            'zone_id' => Zone::create(['name' => 'Libreville', 'code' => 'LBV'])->id,
            'customer_name' => 'Client',
            'customer_phone' => '+24107000000',
            'customer_address' => 'Glass',
            'payment_method' => 'AUTRE',
            'items' => [['product_id' => $produit->id, 'quantity' => 10]],
        ])->assertCreated()->json('data.id');

        // TOTAL TTC 100 000 + frais annexes 5 000 = 105 000.
        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/extras", ['extras' => [['label' => 'TRANSPORT', 'amount' => 5000]]])->assertOk();

        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/avance", ['avance' => 40000])
            ->assertOk()->assertJsonPath('data.avance', fn ($a) => (float) $a === 40000.0);
        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/avance", ['avance' => 105001])
            ->assertUnprocessable()->assertJsonValidationErrors('avance');
        $this->actingAs($caissiere, 'api')->postJson("/api/pos/sales/{$id}/avance", ['avance' => 1000])->assertForbidden();

        // 0 efface l'avance.
        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/avance", ['avance' => 0])
            ->assertOk()->assertJsonPath('data.avance', null);

        // Soldée : plus d'avance.
        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/solde", ['soldee' => true])->assertOk();
        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/avance", ['avance' => 1000])->assertStatus(422);
    }
}
