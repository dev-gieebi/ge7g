<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Inventaire;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Inventaires physiques : comptage en brouillon, validation des écarts et
 * remontée du stock réel / de l'écart dans l'état du stock.
 */
class InventaireTest extends TestCase
{
    use RefreshDatabase;

    private function produit(float $stock): Product
    {
        $categorie = Category::firstOrCreate(['slug' => 'tests'], ['name' => 'Tests']);
        $unite = Unit::firstOrCreate(['symbol' => 'pc'], ['name' => 'Pièce']);

        return Product::create([
            'reference' => 'INV-'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Produit test',
            'category_id' => $categorie->id,
            'unit_id' => $unite->id,
            'sale_price' => 10000,
            'purchase_price' => 6000,
            'stock_quantity' => $stock,
            'reserved_quantity' => 0,
            'min_stock' => 0,
        ]);
    }

    private function ligneEtat(User $user, Product $produit): array
    {
        return collect($this->actingAs($user, 'api')->getJson('/api/reports/pilotage')->assertOk()->json('data.etat_stock'))
            ->firstWhere('product_id', $produit->id);
    }

    public function test_brouillon_puis_validation_fige_les_ecarts(): void
    {
        $cdg = User::factory()->create(['role' => 'CDG_ADMIN']);
        $manquant = $this->produit(50);
        $surplus = $this->produit(10);

        $id = $this->actingAs($cdg, 'api')->postJson('/api/inventaires', [
            'notes' => 'Inventaire de fin de mois',
            'lignes' => [['product_id' => $manquant->id, 'stock_compte' => 45]],
        ])->assertCreated()
            ->assertJsonPath('data.statut', 'BROUILLON')
            ->assertJsonPath('data.numero', 'INV-00001-'.now()->format('Y'))
            ->json('data.id');

        // Le brouillon n'affecte pas encore l'état du stock.
        $this->assertNull($this->ligneEtat($cdg, $manquant)['stock_reel']);

        $this->actingAs($cdg, 'api')->putJson("/api/inventaires/{$id}", [
            'lignes' => [
                ['product_id' => $manquant->id, 'stock_compte' => 45],
                ['product_id' => $surplus->id, 'stock_compte' => 12],
            ],
        ])->assertOk()->assertJsonCount(2, 'data.lignes');

        $this->actingAs($cdg, 'api')->postJson("/api/inventaires/{$id}/valider")
            ->assertOk()
            ->assertJsonPath('data.statut', 'VALIDE');

        // Manque : le stock prend la quantité comptée, le manque passe en sortie.
        $ligne = $this->ligneEtat($cdg, $manquant);
        $this->assertEquals(45, (float) $manquant->refresh()->stock_quantity);
        $this->assertEquals(45, $ligne['stock_theorique']);
        $this->assertEquals(45, $ligne['stock_reel']);
        $this->assertEquals(0, $ligne['ecart']);
        $this->assertEquals(5, $ligne['sorties']);
        $this->assertEquals(0, $ligne['entrees']);

        // Surplus : ajouté au stock, l'écart est résorbé.
        $ligneSurplus = $this->ligneEtat($cdg, $surplus);
        $this->assertEquals(12, (float) $surplus->refresh()->stock_quantity);
        $this->assertEquals(12, $ligneSurplus['stock_theorique']);
        $this->assertEquals(12, $ligneSurplus['stock_reel']);
        $this->assertEquals(0, $ligneSurplus['ecart']);
        $this->assertEquals(2, $ligneSurplus['entrees']);

        // Validé : plus modifiable ni supprimable.
        $this->actingAs($cdg, 'api')->putJson("/api/inventaires/{$id}", ['lignes' => []])->assertStatus(422);
        $this->actingAs($cdg, 'api')->deleteJson("/api/inventaires/{$id}")->assertStatus(422);
    }

    public function test_surplus_inventaire_ajoute_au_stock_et_vendable(): void
    {
        $dg = User::factory()->create(['role' => 'DG_ADMIN']);
        $produit = $this->produit(0);

        $id = $this->actingAs($dg, 'api')->postJson('/api/inventaires', [
            'lignes' => [['product_id' => $produit->id, 'stock_compte' => 25]],
        ])->json('data.id');
        $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$id}/valider")
            ->assertOk()
            ->assertJsonPath('data.lignes.0.stock_theorique', 0)
            ->assertJsonPath('data.lignes.0.ecart', 25);

        $produit->refresh();
        $this->assertEquals(25, (float) $produit->stock_quantity);
        $this->assertEquals(25, (float) $produit->available_quantity);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $produit->id,
            'type' => 'AJUSTEMENT',
            'quantity' => 25,
            'reference_type' => 'Inventaire',
            'reference_id' => $id,
        ]);
    }

    public function test_manque_inventaire_remet_le_stock_a_la_quantite_comptee(): void
    {
        $dg = User::factory()->create(['role' => 'DG_ADMIN']);
        $produit = $this->produit(19);

        $id = $this->actingAs($dg, 'api')->postJson('/api/inventaires', [
            'lignes' => [['product_id' => $produit->id, 'stock_compte' => 17]],
        ])->json('data.id');
        $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$id}/valider")
            ->assertOk()
            ->assertJsonPath('data.lignes.0.ecart', -2);

        $this->assertEquals(17, (float) $produit->refresh()->stock_quantity);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $produit->id,
            'type' => 'AJUSTEMENT',
            'quantity' => -2,
            'balance_after' => 17,
            'user_id' => $dg->id,
            'reference_type' => 'Inventaire',
        ]);
        $this->assertEquals(0, $this->ligneEtat($dg, $produit)['ecart']);
    }

    public function test_modifications_du_brouillon_tracees_dans_le_journal(): void
    {
        $dg = User::factory()->create(['role' => 'DG_ADMIN']);
        $produit = $this->produit(10);

        $id = $this->actingAs($dg, 'api')->postJson('/api/inventaires', [
            'lignes' => [['product_id' => $produit->id, 'stock_compte' => 10]],
        ])->json('data.id');

        // Même valeur renvoyée (enregistrement automatique) : rien de nouveau dans le journal.
        $this->actingAs($dg, 'api')->putJson("/api/inventaires/{$id}", ['lignes' => [['product_id' => $produit->id, 'stock_compte' => 10]]])->assertOk();
        $this->assertSame(0, AuditLog::where('subject_type', 'InventaireLigne')->where('action', 'MODIFIE')->count());

        $this->actingAs($dg, 'api')->putJson("/api/inventaires/{$id}", ['lignes' => [['product_id' => $produit->id, 'stock_compte' => 11]]])->assertOk();

        $log = AuditLog::where('subject_type', 'InventaireLigne')->where('action', 'MODIFIE')->sole();
        $this->assertSame($dg->id, $log->user_id);
        $this->assertEquals(10, (float) $log->old_values['stock_compte']);
        $this->assertEquals(11, (float) $log->new_values['stock_compte']);

        // Brouillon : le stock n'a pas bougé ; il change à la validation.
        $this->assertEquals(10, (float) $produit->refresh()->stock_quantity);
        $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$id}/valider")->assertOk();
        $this->assertEquals(11, (float) $produit->refresh()->stock_quantity);
    }

    public function test_inventaire_valide_rouvert_puis_revalide(): void
    {
        $dg = User::factory()->create(['role' => 'DG_ADMIN']);
        $cdg = User::factory()->create(['role' => 'CDG_ADMIN']);
        $produit = $this->produit(10);

        $id = $this->actingAs($dg, 'api')->postJson('/api/inventaires', [
            'lignes' => [['product_id' => $produit->id, 'stock_compte' => 11]],
        ])->json('data.id');
        $premiere = $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$id}/valider")->assertOk()->json('data.premiere_validation_le');
        $this->assertNotNull($premiere);
        $this->assertEquals(11, (float) $produit->refresh()->stock_quantity);
        $this->travel(2)->hours();

        // L'approvisionneur ne rouvre pas ; la Direction oui.
        $this->actingAs($cdg, 'api')->postJson("/api/inventaires/{$id}/rouvrir")->assertForbidden();
        $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$id}/rouvrir")
            ->assertOk()
            ->assertJsonPath('data.statut', 'BROUILLON')
            ->assertJsonPath('data.valide_le', null)
            ->assertJsonPath('data.rouvert_le', fn ($v) => is_string($v) && $v !== '')
            ->assertJsonPath('data.premiere_validation_le', $premiere);
        $this->assertSame(1, AuditLog::where('subject_type', 'Inventaire')->where('subject_id', $id)->where('action', 'MODIFIE')
            ->get()->filter(fn ($l) => ($l->new_values['statut'] ?? null) === 'BROUILLON')->count());

        // Rouvert : le stock reste à 11 ; correction à 7 puis nouvelle validation.
        $this->assertEquals(11, (float) $produit->refresh()->stock_quantity);
        $this->actingAs($dg, 'api')->putJson("/api/inventaires/{$id}", ['lignes' => [['product_id' => $produit->id, 'stock_compte' => 7]]])->assertOk();
        $revalide = $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$id}/valider")->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.premiere_validation_le', $premiere);
        // Même inventaire (aucun autre créé) ; la date de mise à jour est la nouvelle validation.
        $this->assertSame(1, Inventaire::count());
        $this->assertNotEquals($premiere, $revalide->json('data.valide_le'));

        $this->assertEquals(7, (float) $produit->refresh()->stock_quantity);
        $this->assertDatabaseHas('stock_movements', ['product_id' => $produit->id, 'type' => 'AJUSTEMENT', 'quantity' => -4, 'balance_after' => 7]);

        $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$id}/rouvrir")->assertOk();
        $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$id}/rouvrir")->assertStatus(422);
    }

    public function test_les_mouvements_apres_comptage_suivent_le_stock_reel(): void
    {
        $dg = User::factory()->create(['role' => 'DG_ADMIN']);
        $produit = $this->produit(50);

        $inventaire = $this->actingAs($dg, 'api')->postJson('/api/inventaires', [
            'lignes' => [['product_id' => $produit->id, 'stock_compte' => 45]],
        ])->json('data.id');
        $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$inventaire}/valider")->assertOk();

        // Vente de 10 après le comptage.
        $this->travel(1)->minutes();
        $this->assertEquals(45, (float) $produit->refresh()->stock_quantity);
        $produit->update(['stock_quantity' => 35]);
        StockMovement::create([
            'product_id' => $produit->id, 'type' => 'VENTE', 'quantity' => -10,
            'balance_after' => 35, 'reference_type' => 'PosSale', 'reference_id' => 1,
        ]);

        $ligne = $this->ligneEtat($dg, $produit);
        $this->assertEquals(35, $ligne['stock_theorique']);
        $this->assertEquals(35, $ligne['stock_reel']);
        $this->assertEquals(0, $ligne['ecart']);
    }

    public function test_etat_du_stock_par_periode(): void
    {
        $dg = User::factory()->create(['role' => 'DG_ADMIN']);
        // Historique : 0 → +100 (01/03) → −30 (10/03) → inventaire 68 (15/03) → +20 (05/04) → −5 (10/04) = 85.
        $produit = $this->produit(85);
        $mouvement = function (string $jour, string $type, float $quantite) use ($produit) {
            $this->travelTo($jour);
            StockMovement::create([
                'product_id' => $produit->id, 'type' => $type, 'quantity' => $quantite,
                'balance_after' => 0, 'reference_type' => 'Test', 'reference_id' => 1,
            ]);
        };
        $mouvement('2026-03-01 10:00', 'ENTREE', 100);
        $mouvement('2026-03-10 10:00', 'VENTE', -30);

        $this->travelTo('2026-03-15 18:00');
        $produit->update(['stock_quantity' => 70]);
        $id = $this->actingAs($dg, 'api')->postJson('/api/inventaires', [
            'lignes' => [['product_id' => $produit->id, 'stock_compte' => 68]],
        ])->json('data.id');
        $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$id}/valider")->assertOk();

        $mouvement('2026-04-05 10:00', 'ENTREE', 20);
        $mouvement('2026-04-10 10:00', 'VENTE', -5);
        $produit->update(['stock_quantity' => 83]);
        $this->travelBack();

        $ligne = fn (array $periode) => collect(
            $this->actingAs($dg, 'api')->getJson('/api/reports/pilotage?'.http_build_query($periode))->assertOk()->json('data.etat_stock')
        )->firstWhere('product_id', $produit->id);

        // Mars : 0 + 100 − 30 = 70, inventaire du 15/03 : 68 → stock remis à 68 (manque de 2 en sortie).
        $mars = $ligne(['from' => '2026-03-01', 'to' => '2026-03-31']);
        $this->assertEquals([0, 100, 32, 68, 68, 0], [$mars['stock_initial'], $mars['entrees'], $mars['sorties'], $mars['stock_theorique'], $mars['stock_reel'], $mars['ecart']]);

        // Avril : 68 + 20 − 5 = 83.
        $avril = $ligne(['from' => '2026-04-01', 'to' => '2026-04-30']);
        $this->assertEquals([68, 20, 5, 83, 83, 0], [$avril['stock_initial'], $avril['entrees'], $avril['sorties'], $avril['stock_theorique'], $avril['stock_reel'], $avril['ecart']]);

        // Avant l'inventaire : pas encore de stock réel.
        $debutMars = $ligne(['to' => '2026-03-12']);
        $this->assertEquals(70, $debutMars['stock_theorique']);
        $this->assertNull($debutMars['stock_reel']);

        // Fin avant début : refusé.
        $this->actingAs($dg, 'api')->getJson('/api/reports/pilotage?from=2026-04-10&to=2026-04-01')->assertUnprocessable();
    }

    public function test_validation_exige_au_moins_un_comptage(): void
    {
        $dg = User::factory()->create(['role' => 'DG_ADMIN']);
        $id = $this->actingAs($dg, 'api')->postJson('/api/inventaires', ['lignes' => []])->assertCreated()->json('data.id');

        $this->actingAs($dg, 'api')->postJson("/api/inventaires/{$id}/valider")->assertStatus(422);
        $this->assertSame(Inventaire::BROUILLON, Inventaire::find($id)->statut);
    }

    public function test_quantite_negative_refusee(): void
    {
        $dg = User::factory()->create(['role' => 'DG_ADMIN']);
        $produit = $this->produit(5);

        $this->actingAs($dg, 'api')->postJson('/api/inventaires', [
            'lignes' => [['product_id' => $produit->id, 'stock_compte' => -1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('lignes.0.stock_compte');
    }

    public function test_inventaires_interdits_aux_autres_roles(): void
    {
        foreach (['LG_ADMIN', 'CAISSIER'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user, 'api')->getJson('/api/inventaires')->assertForbidden();
            $this->actingAs($user, 'api')->postJson('/api/inventaires', ['lignes' => []])->assertForbidden();
        }
    }
}
