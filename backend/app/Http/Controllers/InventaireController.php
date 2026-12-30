<?php

namespace App\Http\Controllers;

use App\Models\Inventaire;
use App\Models\InventaireLigne;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\NumerotationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Inventaires physiques du magasin : on saisit les quantités comptées
 * (brouillon modifiable), puis la validation fige, pour chaque article, le
 * stock théorique du moment et l'écart constaté. Le dernier comptage validé
 * alimente « Stock réel » et « Écart » dans l'état du stock.
 * Direction, Super admin et approvisionneur.
 */
class InventaireController extends Controller
{
    private const MANAGE_ROLES = [...DashboardController::FINANCE_ROLES, 'CDG_ADMIN'];

    public function __construct(private NumerotationService $numerotation) {}

    private function authorizeUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        if (! in_array($user->role, self::MANAGE_ROLES, true)) {
            abort(403, 'Accès réservé.');
        }

        return $user;
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeUser($request);

        $query = Inventaire::query()
            ->with(['user:id,name', 'validePar:id,name', 'premiereValidationPar:id,name'])
            ->withCount([
                'lignes',
                'lignes as ecarts_count' => fn ($q) => $q->whereNotNull('ecart')->where('ecart', '!=', 0),
            ])
            ->latest('id');

        if ($statut = $request->input('statut')) {
            $query->where('statut', $statut);
        }

        if ($search = $request->input('search')) {
            $query->where(fn ($q) => $q->where('numero', 'like', "%{$search}%")->orWhere('notes', 'like', "%{$search}%"));
        }

        $paginator = $query->paginate((int) $request->input('per_page', 20));

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function show(Request $request, Inventaire $inventaire): JsonResponse
    {
        $this->authorizeUser($request);

        return response()->json(['data' => $this->detail($inventaire)]);
    }

    /** Nouvel inventaire en brouillon, avec les premiers comptages éventuels. */
    public function store(Request $request): JsonResponse
    {
        $user = $this->authorizeUser($request);
        $data = $this->validateLignes($request);

        $inventaire = DB::transaction(function () use ($data, $user) {
            $inventaire = Inventaire::create([
                'numero' => $this->numerotation->next('INV'),
                'statut' => Inventaire::BROUILLON,
                'notes' => $data['notes'] ?? null,
                'user_id' => $user->id,
            ]);
            $this->remplacerLignes($inventaire, $data['lignes']);

            return $inventaire;
        });

        return response()->json(['data' => $this->detail($inventaire)], 201);
    }

    /** Mise à jour des comptages d'un inventaire encore en brouillon. */
    public function update(Request $request, Inventaire $inventaire): JsonResponse
    {
        $this->authorizeUser($request);
        $this->exigerBrouillon($inventaire);
        $data = $this->validateLignes($request);

        DB::transaction(function () use ($inventaire, $data) {
            $inventaire->update(['notes' => $data['notes'] ?? null]);
            $this->remplacerLignes($inventaire, $data['lignes']);
        });

        return response()->json(['data' => $this->detail($inventaire)]);
    }

    /**
     * Validation : fige le stock théorique et l'écart de chaque ligne, et
     * enregistre le comptage sur l'article (stock réel de l'état du stock).
     * Le stock de chaque article prend la quantité comptée (10 compté 11 → 11,
     * 10 compté 7 → 7), tracé par un mouvement d'ajustement (qui, quand,
     * ancien → nouveau). Rien ne change en base tant que l'inventaire est en brouillon.
     */
    public function valider(Request $request, Inventaire $inventaire): JsonResponse
    {
        $user = $this->authorizeUser($request);
        $this->exigerBrouillon($inventaire);

        if (! $inventaire->lignes()->exists()) {
            abort(422, 'Saisissez au moins un comptage avant de valider l\'inventaire.');
        }

        DB::transaction(function () use ($inventaire, $user) {
            $lignes = $inventaire->lignes()->get();
            $produits = Product::withTrashed()->whereKey($lignes->pluck('product_id'))->lockForUpdate()->get()->keyBy('id');
            $maintenant = now();

            foreach ($lignes as $ligne) {
                $produit = $produits->get($ligne->product_id);
                $theorique = round((float) $produit->stock_quantity, 4);
                $compte = round((float) $ligne->stock_compte, 4);
                $ecart = round($compte - $theorique, 4);

                $ligne->update(['stock_theorique' => $theorique, 'ecart' => $ecart]);
                $produit->update(['physical_stock' => $compte, 'physical_stock_at' => $maintenant]);

                if ($ecart != 0) {
                    $this->ajusterStock($produit, $compte, $ecart, $inventaire, $user, $maintenant);
                }
            }

            // Revalidation après réouverture : même inventaire, la première
            // validation est gardée et celle-ci devient la date de mise à jour.
            $inventaire->update([
                'statut' => Inventaire::VALIDE,
                'valide_par' => $user->id,
                'valide_le' => $maintenant,
                'premiere_validation_le' => $inventaire->premiere_validation_le ?? $maintenant,
                'premiere_validation_par' => $inventaire->premiere_validation_par ?? $user->id,
            ]);
        });

        return response()->json(['data' => $this->detail($inventaire->refresh())]);
    }

    /**
     * Inventaire validé rouvert en brouillon pour corriger des comptages
     * (Direction et Super admin). Le stock n'est pas touché à la réouverture :
     * à la nouvelle validation, chaque article reprend la quantité comptée et
     * la différence est tracée par un nouvel ajustement. La réouverture
     * elle-même est tracée dans le journal d'audit.
     */
    public function rouvrir(Request $request, Inventaire $inventaire): JsonResponse
    {
        $user = $this->authorizeUser($request);
        if (! in_array($user->role, DashboardController::FINANCE_ROLES, true)) {
            abort(403, 'Réouverture réservée à la Direction et au Super admin.');
        }
        if ($inventaire->estBrouillon()) {
            abort(422, 'Cet inventaire est déjà en brouillon.');
        }

        $inventaire->update([
            'statut' => Inventaire::BROUILLON,
            'valide_par' => null,
            'valide_le' => null,
            'rouvert_le' => now(),
        ]);

        return response()->json(['data' => $this->detail($inventaire->refresh())]);
    }

    public function destroy(Request $request, Inventaire $inventaire): JsonResponse
    {
        $this->authorizeUser($request);
        $this->exigerBrouillon($inventaire);

        $inventaire->delete();

        return response()->json(null, 204);
    }

    /**
     * Stock mis à la quantité comptée, tracé par un mouvement d'ajustement
     * (+ en entrée, − en sortie dans l'état du stock).
     */
    private function ajusterStock(Product $produit, float $compte, float $ecart, Inventaire $inventaire, User $user, Carbon $date): void
    {
        $ancien = (float) $produit->stock_quantity;
        $produit->update(['stock_quantity' => $compte]);

        $mouvement = new StockMovement([
            'product_id' => $produit->id,
            'type' => 'AJUSTEMENT',
            'quantity' => $ecart,
            'balance_after' => $compte,
            'reference_type' => 'Inventaire',
            'reference_id' => $inventaire->id,
            'reference_number' => $inventaire->numero,
            'note' => 'Inventaire '.$inventaire->numero.' : stock '.$this->nombre($ancien).' → '.$this->nombre($compte),
            'user_id' => $user->id,
        ]);
        // Même horodatage que la validation : le mouvement n'est pas recompté
        // après le comptage dans le stock réel.
        $mouvement->created_at = $date;
        $mouvement->updated_at = $date;
        $mouvement->save();
    }

    private function exigerBrouillon(Inventaire $inventaire): void
    {
        if (! $inventaire->estBrouillon()) {
            abort(422, 'Cet inventaire est validé : il ne peut plus être modifié.');
        }
    }

    /**
     * @return array{notes?: string|null, lignes: list<array{product_id: int, stock_compte: numeric}>}
     */
    private function validateLignes(Request $request): array
    {
        return $request->validate([
            'notes' => 'nullable|string|max:2000',
            'lignes' => 'present|array',
            'lignes.*.product_id' => 'required|integer|distinct|exists:products,id',
            'lignes.*.stock_compte' => 'required|numeric|min:0',
        ], [
            'lignes.*.stock_compte.min' => 'La quantité comptée ne peut pas être négative.',
        ]);
    }

    /**
     * Synchronise les comptages : seules les lignes ajoutées, modifiées ou
     * retirées sont touchées, pour que le journal d'audit trace précisément
     * chaque changement (qui, quand, ancienne → nouvelle quantité).
     *
     * @param  list<array{product_id: int, stock_compte: numeric}>  $lignes
     */
    private function remplacerLignes(Inventaire $inventaire, array $lignes): void
    {
        $existantes = $inventaire->lignes()->get()->keyBy('product_id');
        $recues = collect($lignes)->keyBy(fn (array $l) => (int) $l['product_id']);

        foreach ($existantes as $productId => $ligne) {
            if (! $recues->has($productId)) {
                $ligne->delete();
            }
        }

        foreach ($recues as $productId => $l) {
            $compte = round((float) $l['stock_compte'], 4);
            $ligne = $existantes->get($productId);

            if (! $ligne) {
                InventaireLigne::create([
                    'inventaire_id' => $inventaire->id,
                    'product_id' => $productId,
                    'stock_compte' => $compte,
                ]);
            } elseif (round((float) $ligne->stock_compte, 4) !== $compte) {
                $ligne->update(['stock_compte' => $compte]);
            }
        }
    }

    private function nombre(float $n): string
    {
        return rtrim(rtrim(number_format($n, 4, ',', ' '), '0'), ',');
    }

    /**
     * Inventaire et ses lignes : en brouillon, le stock théorique affiché est
     * le stock actuel de l'article ; une fois validé, celui figé au comptage.
     *
     * @return array<string, mixed>
     */
    private function detail(Inventaire $inventaire): array
    {
        $inventaire->load(['user:id,name', 'validePar:id,name', 'premiereValidationPar:id,name', 'lignes.product.unit']);

        $lignes = $inventaire->lignes
            ->map(function (InventaireLigne $l) use ($inventaire) {
                $p = $l->product;
                $compte = round((float) $l->stock_compte, 2);
                $theorique = $inventaire->estBrouillon()
                    ? round((float) $p->stock_quantity, 2)
                    : round((float) $l->stock_theorique, 2);

                return [
                    'product_id' => $l->product_id,
                    'reference' => $p->reference,
                    'designation' => $p->name.($p->type ? ' · '.$p->type : ''),
                    'unit' => $p->unit?->symbol,
                    'stock_compte' => $compte,
                    'stock_theorique' => $theorique,
                    'ecart' => round($compte - $theorique, 2),
                ];
            })
            ->sortBy('reference')
            ->values();

        return [
            'id' => $inventaire->id,
            'numero' => $inventaire->numero,
            'statut' => $inventaire->statut,
            'notes' => $inventaire->notes,
            'user' => $inventaire->user,
            'valide_par' => $inventaire->validePar,
            'valide_le' => $inventaire->valide_le?->toIso8601String(),
            'rouvert_le' => $inventaire->rouvert_le?->toIso8601String(),
            'premiere_validation_le' => $inventaire->premiere_validation_le?->toIso8601String(),
            'premiere_validation_par' => $inventaire->premiereValidationPar,
            'created_at' => $inventaire->created_at?->toIso8601String(),
            'updated_at' => $inventaire->updated_at?->toIso8601String(),
            'lignes' => $lignes,
        ];
    }
}
