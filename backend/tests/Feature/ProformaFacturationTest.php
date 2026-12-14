<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PosSale;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Proforma validée basculée en facture : vente, sortie de stock, facturation en plusieurs fois. */
class ProformaFacturationTest extends TestCase
{
    use RefreshDatabase;

    private function produit(string $nom, float $stock): Product
    {
        return Product::create([
            'reference' => 'FAC-'.fake()->unique()->numberBetween(100, 999),
            'name' => $nom,
            'category_id' => Category::firstOrCreate(['slug' => 'tests'], ['name' => 'Tests'])->id,
            'unit_id' => Unit::firstOrCreate(['symbol' => 'pc'], ['name' => 'Pièce'])->id,
            'sale_price' => 1000,
            'stock_quantity' => $stock,
            'reserved_quantity' => 0,
            'min_stock' => 0,
        ]);
    }

    /** @return array{0: int, 1: array<int, int>} id de la proforma, lignes indexées par produit */
    private function proformaValidee(User $admin, array $quantites): array
    {
        $proforma = $this->actingAs($admin, 'api')->postJson('/api/quotes', [
            'zone_id' => Zone::firstOrCreate(['code' => 'LBV'], ['name' => 'Libreville'])->id,
            'customer_name' => 'Client',
            'customer_phone' => '+24107000000',
            'customer_address' => 'Glass',
            'extras' => [['label' => 'TRANSPORT', 'amount' => 5000]],
            'items' => collect($quantites)->map(fn ($q, $id) => ['product_id' => $id, 'quantity' => $q])->values()->all(),
        ])->assertCreated()->json('data');

        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$proforma['id']}/status", ['status' => 'VALIDE'])->assertOk();

        return [$proforma['id'], collect($proforma['items'])->pluck('id', 'product_id')->all()];
    }

    public function test_proforma_facturee_en_plusieurs_fois_et_stock_deduit(): void
    {
        $admin = User::factory()->create(['role' => 'LG_ADMIN']);
        $ciment = $this->produit('Ciment', 50);
        $fer = $this->produit('Fer', 20);
        [$id, $lignes] = $this->proformaValidee($admin, [$ciment->id => 30, $fer->id => 10]);

        // 1re facture : le ciment seulement.
        $vente = $this->actingAs($admin, 'api')->postJson("/api/quotes/{$id}/facturer", [
            'payment_method' => 'ESPECES',
            'lignes' => [['quote_item_id' => $lignes[$ciment->id], 'quantity' => 30]],
        ])->assertCreated()
            ->assertJsonPath('data.quote_id', $id)
            ->assertJsonPath('data.customer_name', 'Client')
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.total', fn ($t) => (float) $t === 30000.0)
            ->assertJsonCount(1, 'data.extras')
            ->json('data');

        $this->assertEquals(20, (float) $ciment->fresh()->stock_quantity);
        $this->assertDatabaseHas('stock_movements', ['product_id' => $ciment->id, 'type' => 'VENTE', 'quantity' => -30, 'reference_id' => $vente['id']]);

        // Le ciment est entièrement facturé : il ne reste que le fer.
        $items = collect($this->actingAs($admin, 'api')->getJson("/api/quotes/{$id}")->assertOk()->assertJsonCount(1, 'data.ventes')->json('data.items'));
        $this->assertEquals(0, $items->firstWhere('product_id', $ciment->id)['quantite_restante']);
        $this->assertEquals(10, $items->firstWhere('product_id', $fer->id)['quantite_restante']);

        // Refacturer le ciment est refusé.
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$id}/facturer", [
            'payment_method' => 'ESPECES',
            'lignes' => [['quote_item_id' => $lignes[$ciment->id], 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.quantity');

        // 2e facture : le fer ; les frais annexes ne sont pas recopiés une 2e fois.
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$id}/facturer", [
            'payment_method' => 'VIREMENT',
            'lignes' => [['quote_item_id' => $lignes[$fer->id], 'quantity' => 10]],
        ])->assertCreated()->assertJsonCount(0, 'data.extras');

        $this->assertEquals(10, (float) $fer->fresh()->stock_quantity);
        $this->assertSame(2, PosSale::where('quote_id', $id)->count());
    }

    public function test_stock_insuffisant_signale_clairement_et_rien_n_est_vendu(): void
    {
        $admin = User::factory()->create(['role' => 'DG_ADMIN']);
        $ciment = $this->produit('Ciment', 12);
        $fer = $this->produit('Fer', 0);
        [$id, $lignes] = $this->proformaValidee($admin, [$ciment->id => 30, $fer->id => 5]);

        $erreurs = $this->actingAs($admin, 'api')->postJson("/api/quotes/{$id}/facturer", [
            'payment_method' => 'ESPECES',
            'lignes' => [
                ['quote_item_id' => $lignes[$ciment->id], 'quantity' => 30],
                ['quote_item_id' => $lignes[$fer->id], 'quantity' => 5],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('stock')->json('errors.stock');

        $this->assertCount(2, $erreurs);
        $this->assertStringContainsString('disponible 12', $erreurs[0]);
        $this->assertStringContainsString('rupture de stock', $erreurs[1]);

        $this->assertEquals(12, (float) $ciment->fresh()->stock_quantity);
        $this->assertSame(0, PosSale::count());
    }

    public function test_seule_une_proforma_validee_se_facture(): void
    {
        $admin = User::factory()->create(['role' => 'LG_ADMIN']);
        $cdg = User::factory()->create(['role' => 'CDG_ADMIN']);
        $ciment = $this->produit('Ciment', 50);

        $brouillon = $this->actingAs($admin, 'api')->postJson('/api/quotes', [
            'zone_id' => Zone::create(['name' => 'Libreville', 'code' => 'LBV'])->id,
            'customer_name' => 'Client',
            'items' => [['product_id' => $ciment->id, 'quantity' => 5]],
        ])->json('data');
        $ligne = ['quote_item_id' => $brouillon['items'][0]['id'], 'quantity' => 5];

        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$brouillon['id']}/facturer", ['payment_method' => 'ESPECES', 'lignes' => [$ligne]])
            ->assertUnprocessable();

        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$brouillon['id']}/status", ['status' => 'VALIDE'])->assertOk();
        $this->actingAs($cdg, 'api')->postJson("/api/quotes/{$brouillon['id']}/facturer", ['payment_method' => 'ESPECES', 'lignes' => [$ligne]])
            ->assertForbidden();

        $this->assertEquals(50, (float) $ciment->fresh()->stock_quantity);
    }
}
