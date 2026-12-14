import { useState } from "react";
import { useNavigate } from "react-router-dom";
import { AlertTriangle, Receipt } from "lucide-react";
import type { PosSale, Quote } from "@/types";
import { fieldErrors, useAction } from "@/lib/hooks";
import { money, qty } from "@/lib/format";
import { Button, Modal } from "@/components/ui";

/**
 * Proforma validée basculée en facture : on choisit les articles (et
 * quantités) à vendre maintenant. Seuls les articles pas encore facturés
 * sont proposés ; la vente sort aussitôt du stock.
 */
export function FacturerProformaModal({ quote, onClose }: { quote: Quote; onClose: () => void }) {
  const navigate = useNavigate();
  const restants = (quote.items ?? []).filter((it) => Number(it.quantite_restante ?? it.quantity) > 0);
  const [choix, setChoix] = useState<Record<number, { coche: boolean; quantite: string }>>(() =>
    Object.fromEntries(restants.map((it) => [it.id, { coche: true, quantite: String(Number(it.quantite_restante ?? it.quantity)) }])),
  );
  const facturer = useAction<{ lignes: { quote_item_id: number; quantity: number }[] }, PosSale>(
    () => `/quotes/${quote.cle ?? quote.id}/facturer`,
    { keys: ["quote", "quotes", "pos-sales", "products", "stock-movements", "dashboard"], success: "Proforma basculée en facture", body: (v) => v },
  );
  const erreurs = fieldErrors(facturer.error);
  const erreursStock = erreurs.stock ?? [];

  const lignes = restants
    .filter((it) => choix[it.id]?.coche)
    .map((it) => ({ quote_item_id: it.id, quantity: Number((choix[it.id]?.quantite ?? "").replace(",", ".")) }))
    .filter((l) => l.quantity > 0);
  const total = lignes.reduce((t, l) => t + l.quantity * Number(restants.find((it) => it.id === l.quote_item_id)?.unit_price ?? 0), 0);

  const valider = () =>
    facturer
      .mutateAsync({ lignes })
      .then((vente) => navigate(`/admin/caisse/ventes/${vente.cle ?? vente.id}`))
      .catch(() => {});

  return (
    <Modal
      title="Basculer en facture"
      subtitle="Les articles choisis deviennent une vente et sortent du stock."
      onClose={onClose}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>Annuler</Button>
          <Button variant="green" loading={facturer.isPending} disabled={lignes.length === 0} onClick={valider}>
            <Receipt size={15} /> Facturer {money(total)} HT
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {erreursStock.length > 0 && (
          <div className="rounded-2xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
            <p className="flex items-center gap-2 font-bold"><AlertTriangle size={15} /> Stock insuffisant : rien n'a été vendu</p>
            <ul className="mt-1 list-disc pl-5">{erreursStock.map((m) => <li key={m}>{m}</li>)}</ul>
          </div>
        )}
        <ul className="divide-y divide-ge7-black/5">
          {restants.map((it) => {
            const c = choix[it.id];
            const reste = Number(it.quantite_restante ?? it.quantity);
            const dispo = Number(it.product?.available_quantity ?? 0);
            const demande = Number((c?.quantite ?? "").replace(",", "."));
            const manque = c?.coche && demande > dispo;
            const unit = it.product?.unit?.symbol;
            return (
              <li key={it.id} className="flex items-center gap-3 py-2 text-sm">
                <input
                  type="checkbox"
                  className="size-4 rounded border-ge7-black/20"
                  checked={!!c?.coche}
                  onChange={(e) => setChoix((x) => ({ ...x, [it.id]: { ...x[it.id], coche: e.target.checked } }))}
                  aria-label={`Facturer ${it.product?.name ?? "l'article"}`}
                />
                <span className="min-w-0 flex-1">
                  <span className="block truncate font-semibold">{it.product?.name}{it.product?.type ? ` · ${it.product.type}` : ""}</span>
                  <span className="text-xs text-ge7-black/50">
                    reste à facturer {qty(reste, unit)} · {money(it.unit_price)} / {unit}
                    {" · "}
                    <span className={manque ? "font-bold text-rose-600" : dispo <= 0 ? "font-bold text-rose-600" : ""}>
                      {dispo <= 0 ? "rupture de stock" : `stock dispo ${qty(dispo, unit)}`}
                    </span>
                  </span>
                </span>
                <input
                  type="number"
                  min={0}
                  max={reste}
                  step="any"
                  disabled={!c?.coche}
                  value={c?.quantite ?? ""}
                  onChange={(e) => setChoix((x) => ({ ...x, [it.id]: { ...x[it.id], quantite: e.target.value } }))}
                  aria-label={`Quantité de ${it.product?.name ?? "l'article"}`}
                  className={`w-24 rounded-lg border px-2 py-1 text-center text-sm disabled:bg-ge7-black/5 ${manque ? "border-rose-400 text-rose-700" : "border-ge7-black/10"}`}
                />
              </li>
            );
          })}
        </ul>
      </div>
    </Modal>
  );
}
