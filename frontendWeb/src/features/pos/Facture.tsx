import { Mail, MapPin, Phone } from "lucide-react";
import type { PosSale } from "@/types";
import { datetime, money, moneyInWords, numeroDocument, qty } from "@/lib/format";
import { GE7_COMPANY, cfaNumber } from "@/features/shared/companyInfo";

/**
 * Document A4 du modèle papier (achat caisse et commande en ligne) :
 * facture ou bon de livraison selon `docTitle`. `originLabel` distingue la
 * provenance, ex. « Commande en ligne : CMD-… ».
 */
export type Transport = { chauffeur: string; immatriculation: string; vehicule: string };

export function Facture({ sale, originLabel, docTitle = "FACTURE", solde = false, extras = [], numero, quantitesSeules = false, transport }: { sale: PosSale; originLabel?: string; docTitle?: string; solde?: boolean; extras?: { label: string; amount: number }[]; numero?: string; quantitesSeules?: boolean; transport?: Transport }) {
  const s = sale;
  // Transforme le N° de vente « VNT-2026-00012 » en N° de facture « FAC-00012-2026 ».
  const parts = s.number.split("-");
  // Le n° de facture suit la pièce comptable ; un autre document (bon de
  // livraison, bon de commande) porte le n° de la pièce d'origine, sauf `numero` imposé.
  const number = numero ?? (docTitle === "FACTURE" ? (s.invoice?.number ?? (parts.length === 3 ? `FAC-${parts[2]}-${parts[1]}` : s.number)) : numeroDocument(s.number));
  const ratePct = (Number(s.tax_rate) * 100).toFixed(2).replace(/\.?0+$/, "");
  const discountRate = Number(s.discount_rate ?? 0);
  const discountAmount = Math.round(Number(s.subtotal) * discountRate / 100);
  const netSubtotal = Number(s.subtotal) - discountAmount;
  const fmtRate = (r: number) => r.toFixed(2).replace(/\.?0+$/, "");
  const taxRows =
    s.tax_details && s.tax_details.length > 0
      ? s.tax_details
          .filter((t) => t.type !== "AUCUNE" && Number(t.amount) !== 0)
          .map((t) => ({ label: `${t.type} ${fmtRate(Number(t.rate))} %`, amount: Number(t.amount) }))
      : s.tax_type === "AUCUNE" || Number(s.tax_amount) === 0
        ? []
        : [{ label: `${s.tax_type} ${ratePct} %`, amount: Number(s.tax_amount) }];
  // Frais annexes saisis à l'impression (manutention, livraison…) : ils
  // s'ajoutent au TOTAL TTC et au montant en toutes lettres.
  const charges = extras.filter((x) => x.label.trim() !== "" && x.amount > 0);
  const grandTotal = Number(s.total) + charges.reduce((t, x) => t + x.amount, 0);
  // Avance reçue (facture non soldée) : imprimée avec le reste à payer.
  const avance = !solde && docTitle === "FACTURE" ? Number(s.avance ?? 0) : 0;
  const resteAPayer = Math.max(0, grandTotal - avance);

  return (
    <div className="font-times mx-auto max-w-3xl bg-white px-4 py-2 text-[13px] leading-relaxed text-ge7-black shadow-soft print:max-w-none print:shadow-none">

      <div className="flex items-stretch border-b-2 border-ge7-black/60 bg-white print:fixed print:inset-x-0 print:top-0">
        <div className="flex w-52 flex-col items-center justify-center border-r border-ge7-black/60 py-2 pr-4">
          <img src="/logo-ge7g.png" alt="G-E7G" className="h-26 w-26 object-contain" />
        </div>
        <div className="flex-1 py-2 pl-4 text-[16px] font-semibold leading-snug">
          {GE7_COMPANY.activities.map((a) => (
            <p key={a}>{a}</p>
          ))}
        </div>
      </div>
      <div className="px-6 print:pt-36">
        <h1 className="mt-6 text-center text-4xl font-bold tracking-wide text-[#065baf] underline underline-offset-4">
          {docTitle}
        </h1>
        {originLabel && (
          <p className="mt-1 text-center text-sm font-bold uppercase tracking-widest text-[#065baf]">{originLabel}</p>
        )}

        <div className="mt-8 flex items-start justify-between gap-6">
          <div className="space-y-1">
            <p>
              <span className="font-bold underline">Date</span> : {datetime(s.created_at)}
            </p>
            <p>
              <span className="font-bold underline">N° de {docTitle === "FACTURE" ? "facture" : docTitle.toLowerCase()}</span> : {number}
            </p>
          </div>
          {/* Liste de colisage : transport, en face de la date et du n°. */}
          {transport && (
            <div className="space-y-1">
              <p>
                <span className="font-bold underline">Chauffeur</span> : {transport.chauffeur}
              </p>
              <p>
                <span className="font-bold underline">Immatriculation</span> : {transport.immatriculation}
              </p>
              <p>
                <span className="font-bold underline">Type de véhicule</span> : {transport.vehicule}
              </p>
            </div>
          )}
        </div>

        <div className="mt-4 space-y-1 border border-ge7-black/70 px-2 py-2">
          <p>
            <span className="underline font-bold">Nom du client</span> : {s.customer_name ?? ""}
          </p>
          <p>
            <span className="underline font-bold">Téléphone</span> : {s.customer_phone ?? ""}
          </p>
          <p>
            <span className="underline font-bold">Adresse</span> : {s.customer_address ?? ""}
          </p>
        </div>

        <table className="mt-4 w-full border-collapse">
          <thead>
            <tr className="font-bold">
              <th className="border border-ge7-black/70 px-2 py-2 text-left">DESIGNATIONS</th>
              <th className="border border-ge7-black/70 px-2 py-2">Unités</th>
              <th className="border border-ge7-black/70 px-2 py-2">Quantités</th>
              {!quantitesSeules && (
                <>
                  <th className="border border-ge7-black/70 px-2 py-2">P.U(CFA)</th>
                  <th className="border border-ge7-black/70 px-2 py-2">Total (CFA)</th>
                </>
              )}
            </tr>
          </thead>
          <tbody>
            {(s.items ?? []).map((it) => (
              <tr key={it.id}>
                <td className="border border-ge7-black/70 px-1 py-1">
                  {it.product?.name}
                  {it.product?.type ? ` (${it.product.type})` : ""}
                </td>
                <td className="border border-ge7-black/70 px-1 py-1 text-center">{it.product?.unit?.symbol ?? ""}</td>
                <td className="border border-ge7-black/70 px-1 py-1 text-center">{qty(it.quantity)}</td>
                {!quantitesSeules && (
                  <>
                    <td className="border border-ge7-black/70 px-1 py-1 text-right">{cfaNumber.format(Number(it.unit_price))}</td>
                    <td className="border border-ge7-black/70 px-1 py-1 text-right">{cfaNumber.format(Number(it.total))}</td>
                  </>
                )}
              </tr>
            ))}
          </tbody>
        </table>

        {/* Bon de livraison / liste de colisage : ni prix, ni totaux, ni tampon « Soldé ». */}
        {!quantitesSeules && (
        <>
        <div className="mt-3 flex justify-end">
          <div className="w-max min-w-64 space-y-1 whitespace-nowrap text-[12px]">
            <div className="border border-ge7-black/80 p-1">
              <div className="flex justify-between gap-10">
                <span className="text-[#065baf]/70 font-bold">{discountAmount > 0 ? "Sous-total HT" : taxRows.length > 0 ? "TOTAL HT" : "Sous-total HT"}</span>
                <span className="font-bold">{money(s.subtotal)}</span>
              </div>
              {discountAmount > 0 && (
                <>
                  <div className="flex justify-between gap-10">
                    <span className="text-[#065baf]/70 font-bold">REMISE {fmtRate(discountRate)} %</span>
                    <span className="font-bold">-{money(discountAmount)}</span>
                  </div>
                  <div className="flex justify-between gap-10">
                    <span className="text-[#065baf]/70 font-bold">TOTAL HT</span>
                    <span className="font-bold">{money(netSubtotal)}</span>
                  </div>
                </>
              )}
              {taxRows.map((t, i) => (
                <div key={i} className="flex justify-between gap-10">
                  <span className="text-[#065baf]/70 font-bold">{t.label}</span>
                  <span className="font-bold">{money(t.amount)}</span>
                </div>
              ))}
              {charges.map((x, i) => (
                <div key={i} className="flex justify-between gap-10">
                  <span className="text-[#065baf]/70 font-bold">{x.label.toUpperCase()}</span>
                  <span className="font-bold">{money(x.amount)}</span>
                </div>
              ))}
            </div>
            <div className="flex justify-between border border-ge7-black/80 pl-1 pr-1 font-extrabold">
              <span>TOTAL TTC</span>
              <span className="font-bold">{money(grandTotal)}</span>
            </div>
            {avance > 0 && (
              <div className="border border-ge7-black/80 p-1">
                <div className="flex justify-between gap-10">
                  <span className="text-[#065baf]/70 font-bold">AVANCE REÇUE</span>
                  <span className="font-bold">{money(avance)}</span>
                </div>
                <div className="flex justify-between gap-10 font-extrabold text-red-700">
                  <span>RESTE À PAYER</span>
                  <span>{money(resteAPayer)}</span>
                </div>
              </div>
            )}
          </div>
        </div>

        <p className="mt-2">
          <span className="font-bold italic underline">{docTitle === "FACTURE" ? "Arrêtée la présente facture" : "Arrêté le présent document"} au montant de :</span>{" "}
          <strong>{moneyInWords(grandTotal)}</strong>
        </p>
        {avance > 0 && (
          <p className="mt-1">
            <span className="font-bold italic underline">Avance reçue :</span> <strong>{moneyInWords(avance)}</strong>
            {" · "}
            <span className="font-bold italic underline">Reste à payer :</span> <strong>{moneyInWords(resteAPayer)}</strong>
          </p>
        )}

        {solde && (
          <div className="mt-8 flex justify-center">
            <span className="-rotate-12 rounded border-4 border-double border-red-600 px-10 py-2 text-4xl font-extrabold uppercase tracking-[0.35em] text-red-600">
              Soldé
            </span>
          </div>
        )}
        </>
        )}

        <div className="mt-6 text-center">
          <p className="font-semibold underline">{GE7_COMPANY.signatoryTitle}</p>
          <img src="/signature.png" alt="" className="mx-auto -my-2 h-24 object-contain" />
          <p className="font-semibold underline">{GE7_COMPANY.signatoryName}</p>
        </div>
      </div>
      <footer className="mt-70 border-t border-ge7-black/60 bg-white pt-2 text-center text-[10px] print:fixed print:inset-x-0 print:bottom-0">
        <p className="flex flex-wrap items-center justify-center gap-x-4">
          <span className="text-[#065baf] font-bold inline-flex items-center gap-1">
            <Phone size={10} /> {GE7_COMPANY.phones}
          </span>
          <span className="text-[#065baf] font-bold inline-flex items-center gap-1">
            <Mail size={10} /> {GE7_COMPANY.email}
          </span>
          <span className="text-[#065baf] font-bold inline-flex items-center gap-1">
            <MapPin size={10} /> {GE7_COMPANY.address}
          </span>
        </p>
        <p className="text-[#065baf] mt-0.5 font-bold">{GE7_COMPANY.bank}</p>
        <p className="text-[#065baf] font-bold">Site Web : {GE7_COMPANY.website}</p>
      </footer>
    </div>
  );
}
