<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Price;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Suppression des catégories, unités, produits et fournisseurs : Super admin uniquement, jamais un élément encore utilisé. */
class SuppressionReferentielTest extends TestCase
{
    use RefreshDatabase;

    private function produit(Category $categorie, Unit $unite): Product
    {
        return Product::create([
            'reference' => 'TEST-'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Produit test',
            'category_id' => $categorie->id,
            'unit_id' => $unite->id,
            'sale_price' => 1000,
            'stock_quantity' => 10,
            'reserved_quantity' => 0,
            'min_stock' => 0,
        ]);
    }

    public function test_seul_le_super_admin_peut_supprimer(): void
    {
        $admin = User::factory()->create(['role' => 'DG_ADMIN']);
        $categorie = Category::create(['name' => 'Ciment', 'slug' => 'ciment']);
        $unite = Unit::create(['name' => 'Sac', 'symbol' => 'sac']);
        $fournisseur = Supplier::create(['name' => 'Fournisseur']);
        $produit = $this->produit($categorie, $unite);

        $this->actingAs($admin, 'api')->deleteJson("/api/products/{$produit->id}")->assertForbidden();
        $this->actingAs($admin, 'api')->deleteJson("/api/categories/{$categorie->id}")->assertForbidden();
        $this->actingAs($admin, 'api')->deleteJson("/api/units/{$unite->id}")->assertForbidden();
        $this->actingAs($admin, 'api')->deleteJson("/api/suppliers/{$fournisseur->id}")->assertForbidden();
    }

    public function test_categorie_et_unite_liees_a_un_produit_ne_sont_pas_supprimees(): void
    {
        $superAdmin = User::factory()->create(['role' => 'SUPERADMIN']);
        $categorie = Category::create(['name' => 'Ciment', 'slug' => 'ciment']);
        $unite = Unit::create(['name' => 'Sac', 'symbol' => 'sac']);
        $produit = $this->produit($categorie, $unite);

        $this->actingAs($superAdmin, 'api')->deleteJson("/api/categories/{$categorie->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('category');
        $this->actingAs($superAdmin, 'api')->deleteJson("/api/units/{$unite->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('unit');

        // Produit archivé : il porte encore la catégorie et l'unité.
        $produit->delete();
        $this->actingAs($superAdmin, 'api')->deleteJson("/api/categories/{$categorie->id}")->assertUnprocessable();

        $produit->forceDelete();

        $this->actingAs($superAdmin, 'api')->deleteJson("/api/categories/{$categorie->id}")->assertNoContent();
        $this->actingAs($superAdmin, 'api')->deleteJson("/api/units/{$unite->id}")->assertNoContent();
        $this->assertSoftDeleted($categorie);
        $this->assertSoftDeleted($unite);
    }

    public function test_produit_utilise_et_en_stock_est_archive(): void
    {
        $superAdmin = User::factory()->create(['role' => 'SUPERADMIN']);
        $produit = $this->produit(Category::create(['name' => 'Fer', 'slug' => 'fer']), Unit::create(['name' => 'Pièce', 'symbol' => 'pc']));
        $zone = Zone::create(['name' => 'Libreville', 'code' => 'LBV']);
        $devis = [
            'zone_id' => $zone->id,
            'customer_name' => 'Client',
            'items' => [['product_id' => $produit->id, 'quantity' => 1]],
        ];

        $quoteId = $this->actingAs($superAdmin, 'api')->postJson('/api/quotes', $devis)->assertCreated()->json('data.id');

        // 10 en stock et déjà sur une proforma : archivé, pas effacé.
        $this->actingAs($superAdmin, 'api')->deleteJson("/api/products/{$produit->id}")->assertNoContent();
        $this->assertSoftDeleted($produit);

        // Absent du catalogue et des nouvelles saisies…
        $this->actingAs($superAdmin, 'api')->getJson('/api/products')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($superAdmin, 'api')->postJson('/api/quotes', $devis)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.product_id');

        // … mais toujours visible sur la proforma existante.
        $this->actingAs($superAdmin, 'api')->getJson("/api/quotes/{$quoteId}")
            ->assertOk()
            ->assertJsonPath('data.items.0.product.reference', $produit->reference);
    }

    public function test_produit_archive_restaure_par_le_super_admin(): void
    {
        $directeur = User::factory()->create(['role' => 'DG_ADMIN']);
        $superAdmin = User::factory()->create(['role' => 'SUPERADMIN']);
        $produit = $this->produit(Category::create(['name' => 'Fer', 'slug' => 'fer']), Unit::create(['name' => 'Pièce', 'symbol' => 'pc']));
        $produit->delete();

        $this->actingAs($directeur, 'api')->getJson('/api/products?archives=1')->assertForbidden();
        $this->actingAs($superAdmin, 'api')->getJson('/api/products?archives=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $produit->id);

        $this->actingAs($directeur, 'api')->postJson("/api/products/{$produit->id}/restaurer")->assertForbidden();

        // Un produit actif du même nom bloque la restauration.
        $doublon = $this->produit($produit->category, $produit->unit);
        $this->actingAs($superAdmin, 'api')->postJson("/api/products/{$produit->id}/restaurer")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
        $doublon->forceDelete();

        $this->actingAs($superAdmin, 'api')->postJson("/api/products/{$produit->id}/restaurer")->assertOk();
        $this->assertNotSoftDeleted($produit);
        $this->assertEquals(10, (float) $produit->refresh()->stock_quantity);
        $this->actingAs($superAdmin, 'api')->postJson("/api/products/{$produit->id}/restaurer")->assertUnprocessable();
    }

    public function test_seul_le_super_admin_peut_supprimer_un_bareme_de_prix(): void
    {
        $directeur = User::factory()->create(['role' => 'DG_ADMIN']);
        $superAdmin = User::factory()->create(['role' => 'SUPERADMIN']);
        $produit = $this->produit(Category::create(['name' => 'Fer', 'slug' => 'fer']), Unit::create(['name' => 'Pièce', 'symbol' => 'pc']));
        $prix = Price::create(['product_id' => $produit->id, 'amount' => 1000]);

        $this->actingAs($directeur, 'api')->deleteJson("/api/prices/{$prix->id}")->assertForbidden();
        $this->assertNotSoftDeleted($prix);

        $this->actingAs($superAdmin, 'api')->deleteJson("/api/prices/{$prix->id}")->assertNoContent();
        $this->assertSoftDeleted($prix);
    }

    public function test_produit_sans_historique_est_supprime_avec_ses_prix(): void
    {
        $superAdmin = User::factory()->create(['role' => 'SUPERADMIN']);
        $produit = $this->produit(Category::create(['name' => 'Fer', 'slug' => 'fer']), Unit::create(['name' => 'Pièce', 'symbol' => 'pc']));
        Price::create(['product_id' => $produit->id, 'amount' => 1000, 'for_pos' => true]);

        $this->actingAs($superAdmin, 'api')->deleteJson("/api/products/{$produit->id}")->assertNoContent();

        $this->assertModelMissing($produit);
        $this->assertSame(0, Price::withTrashed()->where('product_id', $produit->id)->count());
    }
}
