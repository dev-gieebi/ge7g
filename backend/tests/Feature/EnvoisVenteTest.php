<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Envois d'une vente : plusieurs chauffeurs, chacun avec sa part des articles. */
class EnvoisVenteTest extends TestCase
{
    use RefreshDatabase;

    private function produit(string $nom): Product
    {
        $categorie = Category::firstOrCreate(['slug' => 'tests'], ['name' => 'Tests']);
        $unite = Unit::firstOrCreate(['symbol' => 'pc'], ['name' => 'Pièce']);

        return Product::create([
            'reference' => 'ENV-'.fake()->unique()->numberBetween(100, 999),
            'name' => $nom,
            'category_id' => $categorie->id,
            'unit_id' => $unite->id,
            'sale_price' => 1000,
            'stock_quantity' => 100,
            'reserved_quantity' => 0,
            'min_stock' => 0,
        ]);
    }

    /** @return array{0: int, 1: int, 2: int} id de la vente, ligne ciment (30), ligne fer (10) */
    private function vente(User $admin): array
    {
        $ciment = $this->produit('Ciment');
        $fer = $this->produit('Fer');

        $vente = $this->actingAs($admin, 'api')->postJson('/api/pos/sales', [
            'zone_id' => Zone::create(['name' => 'Libreville', 'code' => 'LBV'])->id,
            'customer_name' => 'Client',
            'customer_phone' => '+24107000000',
            'customer_address' => 'Glass',
            'payment_method' => 'AUTRE',
            'items' => [['product_id' => $ciment->id, 'quantity' => 30], ['product_id' => $fer->id, 'quantity' => 10]],
        ])->assertCreated()->json('data');

        $items = collect($vente['items']);

        return [
            $vente['id'],
            $items->firstWhere('product_id', $ciment->id)['id'],
            $items->firstWhere('product_id', $fer->id)['id'],
        ];
    }

    public function test_une_vente_repartie_entre_plusieurs_chauffeurs(): void
    {
        $admin = User::factory()->create(['role' => 'LG_ADMIN']);
        [$id, $ciment, $fer] = $this->vente($admin);

        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/envois", [
            'chauffeur' => 'Jean',
            'immatriculation' => 'AB-123-CD',
            'vehicule' => 'Camion benne',
            'lignes' => [['pos_sale_item_id' => $ciment, 'quantity' => 20]],
        ])->assertCreated()->assertJsonCount(1, 'data.envois');

        $envois = $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/envois", [
            'chauffeur' => 'Paul',
            'lignes' => [['pos_sale_item_id' => $ciment, 'quantity' => 10], ['pos_sale_item_id' => $fer, 'quantity' => 10]],
        ])->assertCreated()->json('data.envois');

        $this->assertSame([1, 2], array_column($envois, 'rang'));
        $this->assertSame(['Jean', 'Paul'], array_column($envois, 'chauffeur'));
        $this->assertCount(2, $envois[1]['lignes']);

        // Tout est réparti : un 3e envoi ne peut plus rien emporter de plus.
        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/envois", [
            'chauffeur' => 'Marc',
            'lignes' => [['pos_sale_item_id' => $ciment, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.quantity');

        // L'affichage de la vente renvoie les envois.
        $this->actingAs($admin, 'api')->getJson("/api/pos/sales/{$id}")->assertOk()->assertJsonCount(2, 'data.envois');
    }

    public function test_modification_et_suppression_d_un_envoi(): void
    {
        $admin = User::factory()->create(['role' => 'DG_ADMIN']);
        [$id, $ciment] = $this->vente($admin);

        $envoi = $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/envois", [
            'chauffeur' => 'Jean',
            'lignes' => [['pos_sale_item_id' => $ciment, 'quantity' => 30]],
        ])->json('data.envois.0.id');

        // Sa propre quantité ne compte pas contre lui à la modification.
        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/envois/{$envoi}", [
            'chauffeur' => 'Jean-Paul',
            'lignes' => [['pos_sale_item_id' => $ciment, 'quantity' => 25]],
        ])->assertOk()
            ->assertJsonPath('data.envois.0.chauffeur', 'Jean-Paul')
            ->assertJsonPath('data.envois.0.lignes.0.quantity', fn ($q) => (float) $q === 25.0);

        $this->actingAs($admin, 'api')->deleteJson("/api/pos/sales/{$id}/envois/{$envoi}")
            ->assertOk()->assertJsonCount(0, 'data.envois');
    }

    public function test_article_d_une_autre_vente_et_roles_refuses(): void
    {
        $admin = User::factory()->create(['role' => 'LG_ADMIN']);
        $caissiere = User::factory()->create(['role' => 'CAISSIER']);
        [$id, $ciment] = $this->vente($admin);

        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/envois", [
            'lignes' => [['pos_sale_item_id' => 999999, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.pos_sale_item_id');

        $this->actingAs($admin, 'api')->postJson("/api/pos/sales/{$id}/envois", ['lignes' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('lignes');

        $this->actingAs($caissiere, 'api')->postJson("/api/pos/sales/{$id}/envois", [
            'lignes' => [['pos_sale_item_id' => $ciment, 'quantity' => 1]],
        ])->assertForbidden();
    }
}
