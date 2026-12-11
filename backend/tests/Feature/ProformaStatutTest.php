<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Quote;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Proforma : d'abord validée, ensuite envoyée ; annulée, elle est figée. */
class ProformaStatutTest extends TestCase
{
    use RefreshDatabase;

    private function proforma(User $auteur): Quote
    {
        return Quote::create([
            'number' => 'DEV-2026-'.fake()->unique()->numberBetween(10000, 99999),
            'user_id' => $auteur->id,
            'customer_name' => 'Client test',
            'status' => 'BROUILLON',
        ]);
    }

    public function test_envoi_seulement_apres_validation(): void
    {
        $admin = User::factory()->create(['role' => 'LG_ADMIN']);
        $q = $this->proforma($admin);

        // Brouillon : impossible d'envoyer avant de valider.
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'ENVOYE'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'VALIDE'])->assertOk()->assertJsonPath('data.status', 'VALIDE');

        // Validée mais pas encore envoyée : frais annexes encore modifiables.
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/extras", [
            'extras' => [['label' => 'TRANSPORT ET MANUTENTION', 'amount' => 40000]],
        ])->assertOk()->assertJsonCount(1, 'data.extras');

        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'ENVOYE'])->assertOk()->assertJsonPath('data.status', 'ENVOYE');

        // Envoyée : plus de retour en arrière, plus d'annulation, frais annexes figés.
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'VALIDE'])->assertUnprocessable();
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'ANNULE'])->assertUnprocessable();
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/extras", ['extras' => []])->assertUnprocessable();
    }

    public function test_remise_appliquee_tant_que_la_proforma_n_est_pas_envoyee(): void
    {
        $admin = User::factory()->create(['role' => 'LG_ADMIN']);
        $q = $this->proforma($admin);
        $q->items()->create(['product_id' => $this->produit()->id, 'quantity' => 10, 'unit_price' => 10000, 'total' => 100000]);
        $q->update(['subtotal' => 100000, 'tax_type' => 'TVA', 'tax_details' => [['type' => 'TVA', 'name' => 'TVA', 'rate' => 18, 'amount' => 18000]], 'tax_amount' => 18000, 'total' => 118000]);

        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'VALIDE'])->assertOk();

        // 10 % de 100 000 = 10 000 ; TVA 18 % sur le HT net 90 000 = 16 200.
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/discount", ['discount_rate' => 10])
            ->assertOk()
            ->assertJsonPath('data.discount_rate', fn ($r) => (float) $r === 10.0)
            ->assertJsonPath('data.tax_amount', fn ($t) => (float) $t === 16200.0)
            ->assertJsonPath('data.total', fn ($t) => (float) $t === 106200.0);

        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/discount", ['discount_rate' => 120])->assertUnprocessable();

        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'ENVOYE'])->assertOk();
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/discount", ['discount_rate' => 5])->assertUnprocessable();
    }

    private function produit(): Product
    {
        return Product::create([
            'reference' => 'PRF-'.fake()->unique()->numberBetween(100, 999),
            'name' => 'Ciment',
            'category_id' => Category::firstOrCreate(['slug' => 'tests'], ['name' => 'Tests'])->id,
            'unit_id' => Unit::firstOrCreate(['symbol' => 'sac'], ['name' => 'Sac'])->id,
            'sale_price' => 10000,
            'stock_quantity' => 10,
            'reserved_quantity' => 0,
            'min_stock' => 0,
        ]);
    }

    public function test_proforma_validee_ne_s_annule_plus(): void
    {
        $admin = User::factory()->create(['role' => 'LG_ADMIN']);
        $q = $this->proforma($admin);

        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'VALIDE'])->assertOk();
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'ANNULE'])->assertUnprocessable();
    }

    public function test_proforma_annulee_ne_change_plus(): void
    {
        $admin = User::factory()->create(['role' => 'DG_ADMIN']);
        $q = $this->proforma($admin);

        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'ANNULE'])->assertOk();
        $this->actingAs($admin, 'api')->postJson("/api/quotes/{$q->id}/status", ['status' => 'VALIDE'])->assertUnprocessable();
    }
}
