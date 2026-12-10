<?php

namespace App\Http\Controllers;

use App\Models\PosSale;
use App\Models\PosSaleEnvoi;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Envois d'une vente : la marchandise peut partir avec plusieurs chauffeurs,
 * chacun transportant une partie des articles. Chaque envoi a son bon de
 * livraison et sa liste de colisage. Un article n'est jamais réparti au-delà
 * de la quantité vendue. Les envois ne touchent pas au stock (la sortie de
 * stock reste enregistrée par la livraison de la vente).
 * Agent logistique, Direction et Super admin.
 */
class PosEnvoiController extends Controller
{
    private const ROLES = ['LG_ADMIN', 'DG_ADMIN', 'SUPERADMIN'];

    private function authorizeUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        if (! in_array($user->role, self::ROLES, true)) {
            abort(403, 'Accès réservé.');
        }

        return $user;
    }

    public function store(Request $request, PosSale $sale): JsonResponse
    {
        $user = $this->authorizeUser($request);
        $this->exigerModifiable($sale);
        $data = $this->valider($request, $sale);

        DB::transaction(function () use ($sale, $data, $user) {
            $envoi = $sale->envois()->create([
                'rang' => (int) $sale->envois()->max('rang') + 1,
                'chauffeur' => $data['chauffeur'] ?? null,
                'immatriculation' => $data['immatriculation'] ?? null,
                'vehicule' => $data['vehicule'] ?? null,
                'user_id' => $user->id,
            ]);
            $this->enregistrerLignes($envoi, $data['lignes']);
        });

        return response()->json(['data' => $this->vente($sale)], 201);
    }

    public function update(Request $request, PosSale $sale, PosSaleEnvoi $envoi): JsonResponse
    {
        $this->authorizeUser($request);
        abort_unless((int) $envoi->pos_sale_id === (int) $sale->id, 404);
        $this->exigerModifiable($sale);
        $data = $this->valider($request, $sale, $envoi);

        DB::transaction(function () use ($envoi, $data) {
            $envoi->update([
                'chauffeur' => $data['chauffeur'] ?? null,
                'immatriculation' => $data['immatriculation'] ?? null,
                'vehicule' => $data['vehicule'] ?? null,
            ]);
            $envoi->lignes()->delete();
            $this->enregistrerLignes($envoi, $data['lignes']);
        });

        return response()->json(['data' => $this->vente($sale)]);
    }

    public function destroy(Request $request, PosSale $sale, PosSaleEnvoi $envoi): JsonResponse
    {
        $this->authorizeUser($request);
        abort_unless((int) $envoi->pos_sale_id === (int) $sale->id, 404);
        $this->exigerModifiable($sale);

        $envoi->delete();

        return response()->json(['data' => $this->vente($sale)]);
    }

    private function exigerModifiable(PosSale $sale): void
    {
        if ($sale->annulee) {
            abort(422, 'Une vente annulée ne peut plus être modifiée.');
        }
    }

    /**
     * Lignes de l'envoi : articles de cette vente, quantité > 0 et jamais
     * plus que ce qui reste à répartir (quantité vendue − autres envois).
     *
     * @return array{chauffeur?: string|null, immatriculation?: string|null, vehicule?: string|null, lignes: list<array{pos_sale_item_id: int, quantity: numeric}>}
     */
    private function valider(Request $request, PosSale $sale, ?PosSaleEnvoi $envoi = null): array
    {
        $data = $request->validate([
            'chauffeur' => 'nullable|string|max:150',
            'immatriculation' => 'nullable|string|max:30',
            'vehicule' => 'nullable|string|max:100',
            'lignes' => 'required|array|min:1',
            'lignes.*.pos_sale_item_id' => 'required|integer|distinct',
            'lignes.*.quantity' => 'required|numeric|gt:0',
        ], [
            'lignes.required' => 'Choisissez au moins un article pour cet envoi.',
            'lignes.min' => 'Choisissez au moins un article pour cet envoi.',
            'lignes.*.quantity.gt' => 'La quantité doit être supérieure à 0.',
        ]);

        $items = $sale->items()->with('product')->get()->keyBy('id');
        $dejaReparti = DB::table('pos_sale_envoi_lignes')
            ->join('pos_sale_envois', 'pos_sale_envois.id', '=', 'pos_sale_envoi_lignes.pos_sale_envoi_id')
            ->where('pos_sale_envois.pos_sale_id', $sale->id)
            ->when($envoi, fn ($q) => $q->where('pos_sale_envois.id', '!=', $envoi->id))
            ->groupBy('pos_sale_envoi_lignes.pos_sale_item_id')
            ->selectRaw('pos_sale_envoi_lignes.pos_sale_item_id as item_id, SUM(pos_sale_envoi_lignes.quantity) as total')
            ->pluck('total', 'item_id');

        foreach ($data['lignes'] as $i => $ligne) {
            $item = $items->get((int) $ligne['pos_sale_item_id']);
            if (! $item) {
                throw ValidationException::withMessages(["lignes.{$i}.pos_sale_item_id" => 'Cet article ne fait pas partie de la vente.']);
            }

            $reste = round((float) $item->quantity - (float) ($dejaReparti->get($item->id) ?? 0), 4);
            if ((float) $ligne['quantity'] > $reste) {
                $nom = $item->product->name ?? 'cet article';
                throw ValidationException::withMessages([
                    "lignes.{$i}.quantity" => "Quantité trop élevée pour « {$nom} » : il reste ".rtrim(rtrim(number_format($reste, 4, ',', ''), '0'), ',').' à répartir.',
                ]);
            }
        }

        return $data;
    }

    /** @param  list<array{pos_sale_item_id: int, quantity: numeric}>  $lignes */
    private function enregistrerLignes(PosSaleEnvoi $envoi, array $lignes): void
    {
        foreach ($lignes as $ligne) {
            $envoi->lignes()->create([
                'pos_sale_item_id' => (int) $ligne['pos_sale_item_id'],
                'quantity' => $ligne['quantity'],
            ]);
        }
    }

    private function vente(PosSale $sale): PosSale
    {
        return $sale->refresh()->load(['cashier', 'zone', 'items.product.unit', 'extras', 'envois.lignes']);
    }
}
