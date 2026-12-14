import { Link, useNavigate, useParams } from "react-router-dom";
import { useCallback, useEffect, useState } from "react";
import { ArrowLeft, BadgeCheck, Package, Plus, Printer, Trash2, Truck, X } from "lucide-react";
import type { PosSale, PosSaleEnvoi } from "@/types";
import { useAction, useOne } from "@/lib/hooks";
import { useAuth } from "@/lib/auth";
import { useConfirmer } from "@/lib/confirmation";
import { hasRole } from "@/lib/rbac";
import { AjoutProduitsModal, type LigneAjout } from "@/features/shared/AjoutProduitsModal";
import { money, qty, numeroDocument } from "@/lib/format";
import { Badge, Button, Card, ErrorState, Input, Loading, Modal, NumberField, PageHeader, StatusBadge } from "@/components/ui";
import { PrintableDocument } from "@/features/invoices/PrintableDocument";
import { Facture, type Transport } from "./Facture";

export function PosSaleDetailPage() {
  const { id } = useParams();
  const { user } = useAuth();
  const confirmer = useConfirmer();
  const sale = useOne<PosSale>("pos-sale", id ? `/pos/sales/${id}` : null);
  const navigate = useNavigate();
  // Le ticket papier caisse est réservé au caissier ; l'agent voit la facture A4.
  const isCashier = user?.role === "CAISSIER";
  const mode = isCashier ? "ticket" : "invoice";
  // Remise : rôles de facturation. Saisie des livraisons : rôles opérationnels + CDG_ADMIN.
  const canDiscount = hasRole(user, "LG_ADMIN", "DG_ADMIN", "CDG_ADMIN");
  const canDeliver = hasRole(user, "LG_ADMIN", "DG_ADMIN", "CDG_ADMIN");
  // Ajout de produits à la vente : agent logistique, Direction, Super admin.
  const canAddItems = hasRole(user, "LG_ADMIN", "DG_ADMIN");
  // Bon de livraison et liste de colisage : agent logistique, Direction, Super admin.
  const canPrintAnnexes = hasRole(user, "LG_ADMIN", "DG_ADMIN");
  const [ajout, setAjout] = useState(false);
  const [deliverQty, setDeliverQty] = useState<Record<number, number>>({});
  const [discountRate, setDiscountRate] = useState<number | null>(null);
  // Frais annexes (manutention, livraison…) : chargés depuis la vente, modifiables puis enregistrés.
  const [extras, setExtras] = useState<{ label: string; amount: number }[]>([]);

  useEffect(() => {
    if (sale.data?.extras) {
      setExtras(sale.data.extras);
    }
  }, [sale.data?.id, sale.data?.extras]);

  const deliver = useAction<{ item_id: number; quantity: number }, PosSale>(
    () => `/pos/sales/${id}/deliver`,
    { keys: ["pos-sale", "pos-sales", "stock-movements", "products", "dashboard"], success: "Livraison enregistrée", body: (v) => ({ items: [{ id: v.item_id, quantity: v.quantity }] }) },
  );

  const applyDiscount = useAction<{ discount_rate: number }, PosSale>(
    () => `/pos/sales/${id}/discount`,
    { keys: ["pos-sale", "pos-sales", "dashboard"], success: "Remise appliquée", body: (v) => v },
  );

  // Avance reçue (null = valeur enregistrée sur la vente).
  const [avance, setAvance] = useState<number | null>(null);
  const saveAvance = useAction<{ avance: number }, PosSale>(
    () => `/pos/sales/${id}/avance`,
    { keys: ["pos-sale", "pos-sales"], success: "Avance enregistrée", body: (v) => v },
  );

  const saveExtras = useAction<{ extras: { label: string; amount: number }[] }, PosSale>(
    () => `/pos/sales/${id}/extras`,
    { keys: ["pos-sale", "pos-sales"], success: "Frais annexes enregistrés", body: (v) => v },
  );

  // Bon de livraison / liste de colisage : le document s'affiche le temps de
  // l'impression, puis la facture revient (sans quitter la page). Avec un
  // envoi : seulement les articles de ce chauffeur.
  const [annexe, setAnnexe] = useState<"BL" | "LC" | null>(null);
  const [envoiImprime, setEnvoiImprime] = useState<PosSaleEnvoi | null>(null);
  const imprimerEnvoi = (envoi: PosSaleEnvoi, type: "BL" | "LC") => {
    setEnvoiImprime(envoi);
    setAnnexe(type);
  };
  // Envoi en cours de saisie (nouveau ou modifié) : quantités par ligne de vente.
  const [envoiEdit, setEnvoiEdit] = useState<{ id?: number; transport: Transport; quantites: Record<number, string> } | null>(null);
  const enregistrerEnvoi = useAction<{ id?: number; body: unknown }, PosSale>(
    (v) => (v.id ? `/pos/sales/${id}/envois/${v.id}` : `/pos/sales/${id}/envois`),
    { keys: ["pos-sale"], success: "Envoi enregistré", body: (v) => v.body },
  );
  const supprimerEnvoi = useAction<number, void>(
    (envoiId) => `/pos/sales/${id}/envois/${envoiId}`,
    { method: "delete", keys: ["pos-sale"], success: "Envoi supprimé" },
  );
  // Liste de colisage : chauffeur et véhicule saisis avant l'impression.
  const [saisieTransport, setSaisieTransport] = useState(false);
  const [transport, setTransport] = useState<Transport>({ chauffeur: "", immatriculation: "", vehicule: "" });
  useEffect(() => {
    if (!annexe) return;
    const onAfter = () => {
      setAnnexe(null);
      setEnvoiImprime(null);
    };
    window.addEventListener("afterprint", onAfter);
    window.print();
    return () => window.removeEventListener("afterprint", onAfter);
  }, [annexe]);

  const handlePrint = useCallback(() => {
    const onAfter = () => {
      window.removeEventListener("afterprint", onAfter);
      navigate("/admin/caisse");
    };
    window.addEventListener("afterprint", onAfter);
    window.print();
  }, [navigate]);

  const ajouterProduits = useAction<{ items: LigneAjout[] }, PosSale>(
    () => `/pos/sales/${id}/items`,
    { keys: ["pos-sale", "pos-sales", "pos-products", "products", "stock-movements"], success: "Produits ajoutés à la vente", body: (v) => v },
  );

  // Produit vendu par erreur : retiré de la facture, la quantité livrée revient en stock.
  const retirerProduit = useAction<number, void>(
    (itemId) => `/pos/sales/${id}/items/${itemId}`,
    { method: "delete", keys: ["pos-sale", "pos-sales", "pos-products", "products", "stock-movements", "dashboard"], success: "Produit retiré de la facture, stock remis à jour" },
  );

  // Soldé enregistré : reste sur la facture ; retiré seulement par un clic explicite.
  const solder = useAction<{ soldee: boolean }, PosSale>(
    () => `/pos/sales/${id}/solde`,
    { keys: ["pos-sale", "pos-sales", "dashboard"], success: "Statut « Soldé » mis à jour", body: (v) => v },
  );

  if (sale.isLoading) return <Loading />;
  if (!sale.data) return <ErrorState message="Vente introuvable" />;
  const s = sale.data;
  const solde = !!s.soldee_le;
  const envois = s.envois ?? [];
  // Quantité d'un article déjà confiée aux envois (sauf celui en cours de modification).
  const reparti = (itemId: number, saufEnvoi?: number) =>
    envois.filter((e) => e.id !== saufEnvoi).flatMap((e) => e.lignes).filter((l) => l.pos_sale_item_id === itemId).reduce((t, l) => t + Number(l.quantity), 0);
  const resteARepartir = (itemId: number, saufEnvoi?: number) =>
    Math.max(0, Number((s.items ?? []).find((it) => it.id === itemId)?.quantity ?? 0) - reparti(itemId, saufEnvoi));
  const toutReparti = (s.items ?? []).every((it) => resteARepartir(it.id) <= 0);
  const nouvelEnvoi = () =>
    setEnvoiEdit({
      transport: { chauffeur: "", immatriculation: "", vehicule: "" },
      quantites: Object.fromEntries((s.items ?? []).map((it) => [it.id, resteARepartir(it.id) > 0 ? String(resteARepartir(it.id)) : ""])),
    });
  const modifierEnvoi = (e: PosSaleEnvoi) =>
    setEnvoiEdit({
      id: e.id,
      transport: { chauffeur: e.chauffeur ?? "", immatriculation: e.immatriculation ?? "", vehicule: e.vehicule ?? "" },
      quantites: Object.fromEntries(e.lignes.map((l) => [l.pos_sale_item_id, String(Number(l.quantity))])),
    });
  const validerEnvoi = () => {
    if (!envoiEdit) return;
    const lignes = Object.entries(envoiEdit.quantites)
      .map(([itemId, q]) => ({ pos_sale_item_id: Number(itemId), quantity: Number(q.replace(",", ".")) }))
      .filter((l) => l.quantity > 0);
    enregistrerEnvoi
      .mutateAsync({ id: envoiEdit.id, body: { ...envoiEdit.transport, lignes } })
      .then(() => setEnvoiEdit(null))
      .catch(() => {});
  };
  // Vente réduite aux articles d'un envoi, pour imprimer ses documents.
  const venteEnvoi = (e: PosSaleEnvoi): PosSale => ({
    ...s,
    items: e.lignes.flatMap((l) => {
      const it = (s.items ?? []).find((x) => x.id === l.pos_sale_item_id);
      return it ? [{ ...it, quantity: Number(l.quantity) }] : [];
    }),
  });
  const libelleEnvoi = (e: PosSaleEnvoi) => [e.chauffeur, e.immatriculation, e.vehicule].filter(Boolean).join(" · ") || "Chauffeur non renseigné";

  const doc = {
    kind: (mode === "ticket" ? "TICKET" : "FACTURE") as "TICKET" | "FACTURE",
    number: mode === "invoice" && s.invoice ? s.invoice.number : s.number,
    date: s.created_at,
    customer: s.customer_name,
    cashier: user?.name ?? s.cashier?.name,
    lines: (s.items ?? []).map((it) => ({ label: it.product?.name ?? "", detail: it.product?.type, quantity: it.quantity, unit: it.product?.unit?.symbol, unit_price: it.unit_price, total: it.total })),
    subtotal: s.subtotal,
    tax_type: s.tax_type,
    tax_rate: s.tax_rate,
    tax_amount: s.tax_amount,
    total: s.total,
    paid_amount: s.total,
    payment_method: s.payment_method,
  };

  return (
    <>
      <div className="no-print">
        <PageHeader
          breadcrumb={
            <Link to={isCashier ? "/caisse" : "/caisse/ventes"} className="inline-flex items-center gap-1 hover:underline">
              <ArrowLeft size={12} /> {isCashier ? "Caisse" : "Ventes"}
            </Link>
          }
          title={numeroDocument(s.number)}
          subtitle={<span className="inline-flex items-center gap-2"><StatusBadge status={s.status} /><StatusBadge status={s.delivery_status} />{s.zone ? <Badge tone="purple">{s.zone.name}</Badge> : null}</span>}
          action={
            <>
              {!isCashier && (
                <>
                  {/* Facture soldée : plus d'ajout de produits. */}
                  {canAddItems && !s.annulee && !solde && s.source !== "boutique_en_ligne" && (
                    <Button variant="secondary" onClick={() => setAjout(true)}><Plus size={15} /> Ajouter des produits</Button>
                  )}
                  <Button
                    variant={solde ? "secondary" : "purple"}
                    loading={solder.isPending}
                    title={solde ? "Cliquer pour retirer le tampon « Soldé »" : "Marquer la vente comme soldée"}
                    onClick={async () => {
                      if (!solde) solder.mutate({ soldee: true });
                      else if (await confirmer({ titre: "Retirer le tampon ?", message: "Retirer le tampon « Soldé » de cette facture ?", bouton: "Retirer" })) solder.mutate({ soldee: false });
                    }}
                  >
                    <BadgeCheck size={15} /> {solde ? "Soldée" : "Soldé"}
                  </Button>
                </>
              )}
              {canPrintAnnexes && (
                <>
                  <Button variant="green" onClick={() => setAnnexe("BL")}><Truck size={15} /> Bon de livraison</Button>
                  <Button variant="blue" onClick={() => setSaisieTransport(true)}><Package size={15} /> Liste de colisage</Button>
                </>
              )}
              <Button onClick={handlePrint}><Printer size={15} /> Imprimer</Button>
            </>
          }
        />
      </div>
      {/* Produits de la facture : retrait d'un produit vendu par erreur (mêmes droits que l'ajout). */}
      {!isCashier && canAddItems && !s.annulee && !solde && s.source !== "boutique_en_ligne" && (s.items ?? []).length > 0 && (
        <Card className="no-print mx-auto mb-6 max-w-2xl">
          <h3 className="font-extrabold">Produits de la facture</h3>
          <p className="text-xs text-ge7-black/50">Un produit vendu par erreur peut être retiré : la quantité déjà livrée revient en stock et le total est recalculé.</p>
          <ul className="mt-3 divide-y divide-ge7-black/5">
            {(s.items ?? []).map((it) => {
              const unit = it.product?.unit?.symbol;
              return (
                <li key={it.id} className="flex items-center gap-3 py-2 text-sm">
                  <span className="min-w-0 flex-1 truncate font-semibold">{it.product?.name}{it.product?.type ? ` · ${it.product.type}` : ""}</span>
                  <span className="shrink-0 text-xs text-ge7-black/60">{qty(Number(it.quantity), unit)} × {money(it.unit_price)}</span>
                  <span className="w-28 shrink-0 text-right font-bold">{money(it.total)}</span>
                  <Button
                    size="sm"
                    variant="ghost"
                    title="Retirer ce produit de la facture"
                    loading={retirerProduit.isPending && retirerProduit.variables === it.id}
                    onClick={async () => {
                      if ((s.items ?? []).length <= 1) {
                        await confirmer({ titre: "Impossible de retirer", message: "C'est le dernier produit de la facture : il ne peut pas être retiré.", seulementOk: true });
                        return;
                      }
                      const livre = Number(it.delivered_quantity);
                      const ok = await confirmer({
                        titre: "Retirer le produit ?",
                        message: <>Voulez-vous vraiment retirer <b>« {it.product?.name} »</b> de la facture ?{livre > 0 ? <> {qty(livre, unit)} seront remis en stock.</> : null} Le total sera recalculé.</>,
                        bouton: "Retirer",
                      });
                      if (ok) retirerProduit.mutate(it.id);
                    }}
                  >
                    <Trash2 size={14} className="text-rose-600" />
                  </Button>
                </li>
              );
            })}
          </ul>
        </Card>
      )}
      {canDeliver && (s.items ?? []).length > 0 && s.delivery_status !== "LIVREE" && (
        <Card className="no-print mx-auto mb-6 max-w-2xl">
          <h3 className="flex items-center gap-2 font-extrabold"><Truck size={16} className="text-ge7-bronze" /> Livraison <StatusBadge status={s.delivery_status} /></h3>
          <div className="mt-3 space-y-2">
            {(s.items ?? []).map((it) => {
              const remaining = Number(it.remaining_quantity);
              const unit = it.product?.unit?.symbol;
              return (
                <div key={it.id} className="flex flex-wrap items-center gap-3 rounded-2xl bg-ge7-cream px-3 py-2 text-sm">
                  <span className="min-w-0 flex-1 truncate font-semibold">{it.product?.name}{it.product?.type ? ` · ${it.product.type}` : ""}</span>
                  <span className="text-xs text-ge7-black/60">commandée {qty(Number(it.quantity), unit)} · livrée {qty(Number(it.delivered_quantity), unit)}{remaining > 0 ? ` · reste ${qty(remaining, unit)}` : ""}</span>
                  {remaining > 0 && (
                    <span className="flex items-center gap-1.5">
                      <input
                        type="number"
                        min={0}
                        step="any"
                        value={deliverQty[it.id] ?? remaining}
                        onChange={(e) => setDeliverQty((d) => ({ ...d, [it.id]: Number(e.target.value) }))}
                        className="w-20 rounded-lg border border-ge7-black/10 px-2 py-1 text-center text-sm"
                      />
                      <Button
                        size="sm"
                        loading={deliver.isPending}
                        onClick={() =>
                          deliver
                            .mutateAsync({ item_id: it.id, quantity: Math.min(Math.max(deliverQty[it.id] ?? remaining, 0), remaining) })
                            .then(() => setDeliverQty((d) => { const n = { ...d }; delete n[it.id]; return n; }))
                            .catch(() => {})
                        }
                      >
                        Livrer
                      </Button>
                    </span>
                  )}
                </div>
              );
            })}
          </div>
        </Card>
      )}
      {/* Envois : une vente peut partir avec plusieurs chauffeurs, chacun avec sa part des articles. */}
      {canPrintAnnexes && !s.annulee && (s.items ?? []).length > 0 && (
        <Card className="no-print mx-auto mb-6 max-w-2xl">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <h3 className="flex items-center gap-2 font-extrabold"><Truck size={16} className="text-ge7-bronze" /> Envois par chauffeur</h3>
              <p className="text-xs text-ge7-black/50">Chaque chauffeur a son bon de livraison et sa liste de colisage, avec seulement les articles qu'il transporte.</p>
            </div>
            <Button size="sm" variant="secondary" disabled={toutReparti} title={toutReparti ? "Tous les articles sont déjà répartis" : undefined} onClick={nouvelEnvoi}>
              <Plus size={14} /> Nouvel envoi
            </Button>
          </div>
          {envois.length === 0 ? (
            <p className="mt-3 text-sm text-ge7-black/50">Aucun envoi. Les boutons « Bon de livraison » et « Liste de colisage » en haut impriment toute la vente.</p>
          ) : (
            <ul className="mt-3 space-y-2">
              {envois.map((e) => (
                <li key={e.id} className="rounded-2xl bg-ge7-cream px-3 py-2 text-sm">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-extrabold">Envoi {e.rang}</span>
                    <span className="min-w-0 flex-1 truncate text-ge7-black/70">{libelleEnvoi(e)}</span>
                    <Button size="sm" variant="green" onClick={() => imprimerEnvoi(e, "BL")}><Truck size={14} /> BL</Button>
                    <Button size="sm" variant="blue" onClick={() => imprimerEnvoi(e, "LC")}><Package size={14} /> Colisage</Button>
                    <Button size="sm" variant="ghost" onClick={() => modifierEnvoi(e)}>Modifier</Button>
                    <Button
                      size="sm"
                      variant="ghost"
                      title="Supprimer l'envoi"
                      loading={supprimerEnvoi.isPending && supprimerEnvoi.variables === e.id}
                      onClick={async () => {
                        if (await confirmer({ titre: "Supprimer l'envoi ?", message: <>Supprimer l'envoi {e.rang} ({libelleEnvoi(e)}) ? Ses articles redeviennent à répartir.</>, bouton: "Supprimer" })) supprimerEnvoi.mutate(e.id);
                      }}
                    >
                      <Trash2 size={14} className="text-rose-600" />
                    </Button>
                  </div>
                  <p className="mt-1 text-xs text-ge7-black/60">
                    {e.lignes.map((l) => {
                      const it = (s.items ?? []).find((x) => x.id === l.pos_sale_item_id);
                      return `${qty(Number(l.quantity), it?.product?.unit?.symbol)} ${it?.product?.name ?? ""}`;
                    }).join(" · ")}
                  </p>
                </li>
              ))}
            </ul>
          )}
          {envois.length > 0 && !toutReparti && (
            <p className="mt-3 text-xs font-semibold text-amber-700">
              Reste à répartir : {(s.items ?? []).filter((it) => resteARepartir(it.id) > 0).map((it) => `${qty(resteARepartir(it.id), it.product?.unit?.symbol)} ${it.product?.name ?? ""}`).join(" · ")}
            </p>
          )}
        </Card>
      )}
      {/* Facture soldée : la remise est figée. */}
      {!isCashier && canDiscount && !solde && !s.annulee && (
        <div className="no-print mx-auto mb-4 flex max-w-3xl items-center justify-end gap-2 text-sm">
          <label className="font-semibold">Remise %</label>
          <NumberField
            min={0}
            max={100}
            step="any"
            value={discountRate ?? Number(s.discount_rate ?? 0)}
            onValue={setDiscountRate}
            valide={(n) => n >= 0 && n <= 100}
            className="w-24 rounded-lg border border-ge7-black/10 px-2 py-1.5 text-center"
          />
          <Button
            size="sm"
            variant="purple"
            loading={applyDiscount.isPending}
            onClick={() => applyDiscount.mutateAsync({ discount_rate: discountRate ?? Number(s.discount_rate ?? 0) }).then(() => setDiscountRate(null)).catch(() => {})}
          >
            Appliquer
          </Button>
        </div>
      )}
      {/* Avance reçue : imprimée sur la facture avec le reste à payer (0 pour l'effacer). */}
      {!isCashier && canDiscount && !solde && !s.annulee && (
        <div className="no-print mx-auto mb-4 flex max-w-3xl items-center justify-end gap-2 text-sm">
          <label className="font-semibold">Avance reçue (FCFA)</label>
          <NumberField
            min={0}
            step="any"
            value={avance ?? Number(s.avance ?? 0)}
            onValue={setAvance}
            valide={(n) => n >= 0}
            className="w-32 rounded-lg border border-ge7-black/10 px-2 py-1.5 text-right"
          />
          <Button
            size="sm"
            variant="purple"
            loading={saveAvance.isPending}
            onClick={() => saveAvance.mutateAsync({ avance: avance ?? Number(s.avance ?? 0) }).then(() => setAvance(null)).catch(() => {})}
          >
            Enregistrer
          </Button>
        </div>
      )}
      {!isCashier && !solde && (
        <Card className="no-print mx-auto mb-4 max-w-3xl" padded>
          <h3 className="text-sm font-extrabold text-ge7-black/80">Frais annexes</h3>
          <p className="mt-0.5 text-xs text-ge7-black/50">Manutention, coût de livraison… chaque ligne s'ajoute au TOTAL TTC du document.</p>
          {extras.map((x, i) => (
            <div key={i} className="mt-2 flex items-center gap-2">
              <input
                type="text"
                placeholder="Libellé (ex. Manutention)"
                value={x.label}
                onChange={(e) => setExtras((xs) => xs.map((it, j) => (j === i ? { ...it, label: e.target.value } : it)))}
                className="min-w-0 flex-1 rounded-lg border border-ge7-black/10 px-2 py-1.5 text-sm"
              />
              <input
                type="number"
                min={0}
                step="any"
                placeholder="Montant"
                value={x.amount || ""}
                onChange={(e) => setExtras((xs) => xs.map((it, j) => (j === i ? { ...it, amount: Number(e.target.value) } : it)))}
                className="w-32 rounded-lg border border-ge7-black/10 px-2 py-1.5 text-right text-sm"
              />
              <button onClick={() => setExtras((xs) => xs.filter((_, j) => j !== i))} className="rounded-lg p-1.5 text-ge7-black/40 hover:bg-red-50 hover:text-red-600" title="Retirer">
                <X size={15} />
              </button>
            </div>
          ))}
          <div className="mt-2 flex items-center gap-2">
            <Button size="sm" variant="secondary" onClick={() => setExtras((xs) => [...xs, { label: "", amount: 0 }])}>
              <Plus size={14} /> Ajouter un frais
            </Button>
            <Button
              size="sm"
              variant="purple"
              loading={saveExtras.isPending}
              onClick={() =>
                saveExtras.mutateAsync({
                  extras: extras.filter((x) => x.label.trim() !== "" && x.amount > 0),
                }).catch(() => {})
              }
            >
              Enregistrer
            </Button>
          </div>
        </Card>
      )}
      {isCashier ? (
        <PrintableDocument compact doc={doc} />
      ) : annexe ? (
        envoiImprime ? (
          // Envoi d'un chauffeur : ses articles seulement, n° suffixé du rang (BN-…/2).
          <Facture
            sale={venteEnvoi(envoiImprime)}
            docTitle={annexe === "BL" ? "BON DE LIVRAISON" : "LISTE DE COLISAGE"}
            numero={`${numeroDocument(s.number).replace(/^[A-Z]+/, annexe === "BL" ? "BN" : "LC")}/${envoiImprime.rang}`}
            quantitesSeules
            transport={{ chauffeur: envoiImprime.chauffeur ?? "", immatriculation: envoiImprime.immatriculation ?? "", vehicule: envoiImprime.vehicule ?? "" }}
          />
        ) : (
          <Facture
            sale={s}
            docTitle={annexe === "BL" ? "BON DE LIVRAISON" : "LISTE DE COLISAGE"}
            numero={numeroDocument(s.number).replace(/^[A-Z]+/, annexe === "BL" ? "BN" : "LC")}
            quantitesSeules
            transport={annexe === "LC" ? transport : undefined}
          />
        )
      ) : (
        <Facture sale={s} docTitle="FACTURE" solde={solde} extras={extras} />
      )}
      <div className="no-print mt-6 text-center"><Link to="/admin/caisse"><Button variant="purple">Nouvelle vente</Button></Link></div>
      {saisieTransport && (
        <Modal
          title="Liste de colisage"
          subtitle="Transport de la marchandise"
          onClose={() => setSaisieTransport(false)}
          footer={
            <>
              <Button variant="secondary" onClick={() => setSaisieTransport(false)}>Annuler</Button>
              <Button variant="blue" onClick={() => { setSaisieTransport(false); setAnnexe("LC"); }}><Printer size={15} /> Imprimer</Button>
            </>
          }
        >
          <div className="space-y-3">
            <Input label="Nom du chauffeur" value={transport.chauffeur} onChange={(e) => setTransport((t) => ({ ...t, chauffeur: e.target.value }))} autoFocus />
            <Input label="Immatriculation du véhicule" value={transport.immatriculation} onChange={(e) => setTransport((t) => ({ ...t, immatriculation: e.target.value.toUpperCase() }))} />
            <Input label="Type de véhicule" placeholder="Ex. Camion benne, Pick-up…" value={transport.vehicule} onChange={(e) => setTransport((t) => ({ ...t, vehicule: e.target.value }))} />
          </div>
        </Modal>
      )}
      {envoiEdit && (
        <Modal
          title={envoiEdit.id ? "Modifier l'envoi" : "Nouvel envoi"}
          subtitle="Chauffeur, véhicule et articles qu'il transporte"
          onClose={() => setEnvoiEdit(null)}
          footer={
            <>
              <Button variant="secondary" onClick={() => setEnvoiEdit(null)}>Annuler</Button>
              <Button loading={enregistrerEnvoi.isPending} onClick={validerEnvoi}>Enregistrer</Button>
            </>
          }
        >
          <div className="space-y-3">
            <Input label="Nom du chauffeur" value={envoiEdit.transport.chauffeur} onChange={(e) => setEnvoiEdit({ ...envoiEdit, transport: { ...envoiEdit.transport, chauffeur: e.target.value } })} autoFocus />
            <div className="grid gap-3 sm:grid-cols-2">
              <Input label="Immatriculation du véhicule" value={envoiEdit.transport.immatriculation} onChange={(e) => setEnvoiEdit({ ...envoiEdit, transport: { ...envoiEdit.transport, immatriculation: e.target.value.toUpperCase() } })} />
              <Input label="Type de véhicule" placeholder="Ex. Camion benne, Pick-up…" value={envoiEdit.transport.vehicule} onChange={(e) => setEnvoiEdit({ ...envoiEdit, transport: { ...envoiEdit.transport, vehicule: e.target.value } })} />
            </div>
            <div>
              <p className="text-sm font-bold">Articles transportés</p>
              <p className="text-xs text-ge7-black/50">Laissez vide ou 0 les articles que ce chauffeur ne prend pas.</p>
              <ul className="mt-2 divide-y divide-ge7-black/5">
                {(s.items ?? []).map((it) => {
                  const max = resteARepartir(it.id, envoiEdit.id);
                  const unit = it.product?.unit?.symbol;
                  return (
                    <li key={it.id} className="flex items-center gap-3 py-2 text-sm">
                      <span className="min-w-0 flex-1">
                        <span className="block truncate font-semibold">{it.product?.name}</span>
                        <span className="text-xs text-ge7-black/50">vendu {qty(Number(it.quantity), unit)} · disponible pour cet envoi {qty(max, unit)}</span>
                      </span>
                      <input
                        type="number"
                        min={0}
                        max={max}
                        step="any"
                        disabled={max <= 0 && !envoiEdit.quantites[it.id]}
                        aria-label={`Quantité de ${it.product?.name ?? "l'article"}`}
                        value={envoiEdit.quantites[it.id] ?? ""}
                        onChange={(e) => setEnvoiEdit({ ...envoiEdit, quantites: { ...envoiEdit.quantites, [it.id]: e.target.value } })}
                        className="w-24 rounded-lg border border-ge7-black/10 px-2 py-1 text-center text-sm disabled:bg-ge7-black/5"
                      />
                    </li>
                  );
                })}
              </ul>
            </div>
          </div>
        </Modal>
      )}
      {ajout && (
        <AjoutProduitsModal
          titre={`Ajouter des produits à la vente ${numeroDocument(s.number)}`}
          zoneId={s.zone_id}
          montrerStock
          enCours={ajouterProduits.isPending}
          onClose={() => setAjout(false)}
          onValider={(items) => ajouterProduits.mutateAsync({ items }).then(() => setAjout(false)).catch(() => {})}
        />
      )}
    </>
  );
}
