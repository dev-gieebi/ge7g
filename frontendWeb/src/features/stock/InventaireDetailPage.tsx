import { useEffect, useMemo, useRef, useState } from "react";
import { useNavigate, useParams } from "react-router-dom";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { ArrowLeft, CheckCircle2, CloudOff, Loader2, RotateCcw, Trash2 } from "lucide-react";
import { hasRole } from "@/lib/rbac";
import { api, del, post, put, toApiError } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { useOne } from "@/lib/hooks";
import { useToast } from "@/lib/toast";
import { useConfirmer } from "@/lib/confirmation";
import { datetime, qty } from "@/lib/format";
import { effacerSecours, ecrireSecours, lireSecours } from "@/lib/inventaireSecours";
import type { InventaireDetail, PilotageReport } from "@/types";
import { Button, Card, ErrorState, Loading, ModuleTabs, PageHeader, SearchInput, Select, Textarea } from "@/components/ui";
import { APPRO_TABS } from "@/app/moduleTabs";
import { EcartValeur } from "./EtatStockTable";
import { datesValidation, StatutInventaire } from "./InventairesPage";

type Filtre = "" | "comptes" | "non_comptes" | "ecarts";

interface LigneSaisie {
  product_id: number;
  reference: string;
  designation: string;
  unit: string | null;
  stock_theorique: number;
}

interface Saisie {
  comptes: Record<number, string>;
  notes: string;
}

/** État de l'enregistrement automatique sur le serveur. */
type EtatSynchro = { type: "ok"; le: Date | null } | { type: "en_cours" } | { type: "hors_ligne" } | { type: "erreur"; message: string };

const cell = "border border-ge7-black/15 px-2 py-1.5";
const num = `${cell} text-right whitespace-nowrap`;
/** Pause après la dernière frappe avant l'envoi automatique au serveur. */
const DELAI_AUTO = 1500;
/** Nouvel essai tant que la saisie n'a pas pu être envoyée (coupure réseau). */
const DELAI_RELANCE = 20000;

/** Quantité saisie valide (vide = article non compté). */
const lire = (v: string | undefined): number | null => {
  if (v === undefined || v.trim() === "") return null;
  const n = Number(v.replace(",", "."));
  return Number.isFinite(n) && n >= 0 ? n : null;
};

const corps = (s: Saisie) => ({
  notes: s.notes.trim() || null,
  lignes: Object.entries(s.comptes)
    .map(([pid, v]) => ({ product_id: Number(pid), stock_compte: lire(v) }))
    .filter((l): l is { product_id: number; stock_compte: number } => l.stock_compte !== null),
});

/**
 * Saisie d'un inventaire : tous les articles sont listés avec leur stock
 * théorique ; on tape la quantité comptée (vide = non compté). Le brouillon
 * s'enregistre tout seul sur le serveur à chaque saisie, avec une copie de
 * secours sur l'ordinateur en cas de coupure : on peut quitter la page,
 * éteindre l'ordinateur ou perdre la connexion, puis reprendre plus tard.
 * La validation fige les écarts.
 */
export function InventaireDetailPage() {
  const { id } = useParams();
  const nouveau = id === undefined;
  const cible = nouveau ? "nouveau" : String(id);
  const navigate = useNavigate();
  const qc = useQueryClient();
  const notify = useToast();
  const confirmer = useConfirmer();
  const { user } = useAuth();

  const detail = useOne<InventaireDetail>("inventaire", nouveau ? null : `/inventaires/${id}`);
  const pilotage = useQuery({
    queryKey: ["report-pilotage"],
    queryFn: async () => (await api.get<{ data: PilotageReport }>("/reports/pilotage")).data.data,
  });

  const [comptes, setComptes] = useState<Record<number, string>>({});
  const [notes, setNotes] = useState("");
  const [modifie, setModifie] = useState(false);
  const [busy, setBusy] = useState(false);
  const [search, setSearch] = useState("");
  const [filtre, setFiltre] = useState<Filtre>("");
  const [synchro, setSynchro] = useState<EtatSynchro>({ type: "ok", le: null });
  const initialise = useRef<string | null>(null);
  // Id serveur de l'inventaire (créé au premier enregistrement automatique).
  const idServeur = useRef<number | null>(nouveau ? null : Number(id));
  const saisie = useRef<Saisie>({ comptes, notes });
  saisie.current = { comptes, notes };
  const enCours = useRef(false);
  const monte = useRef(true);

  const valide = detail.data?.statut === "VALIDE";
  // Inventaire validé puis rouvert : seuls ses propres articles sont affichés.
  const rouvert = !valide && !!detail.data?.rouvert_le;
  const [articlesInventaire, setArticlesInventaire] = useState<Set<number>>(new Set());
  // Valeurs à jour pour l'envoi fait au départ de la page (fermeture du composant).
  const modifieRef = useRef(modifie);
  modifieRef.current = modifie;
  const valideRef = useRef(valide);
  valideRef.current = valide;

  /** Reprend la copie de secours non envoyée (coupure, ordinateur éteint…). */
  const reprendreSecours = () => {
    const s = user ? lireSecours(user.id, cible) : null;
    if (!s) return false;
    setComptes(s.comptes);
    setNotes(s.notes);
    setModifie(true);
    return true;
  };

  // Chargement : brouillon du serveur, puis la copie de secours plus récente s'il y en a une.
  useEffect(() => {
    if (nouveau) {
      if (initialise.current !== "nouveau") {
        initialise.current = "nouveau";
        if (reprendreSecours()) notify("Saisie non enregistrée reprise depuis cet ordinateur");
      }
      return;
    }
    if (detail.data && initialise.current !== String(detail.data.id)) {
      initialise.current = String(detail.data.id);
      idServeur.current = detail.data.id;
      setComptes(Object.fromEntries(detail.data.lignes.map((l) => [l.product_id, String(l.stock_compte)])));
      // Liste figée au chargement : un article vidé reste affiché pour être recompté.
      setArticlesInventaire(new Set(detail.data.lignes.map((l) => l.product_id)));
      setNotes(detail.data.notes ?? "");
      setModifie(false);
      if (detail.data.statut === "BROUILLON") {
        if (reprendreSecours()) notify("Saisie non enregistrée reprise depuis cet ordinateur");
      } else if (user) {
        effacerSecours(user.id, String(detail.data.id));
      }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [detail.data, nouveau]);

  // Articles déjà inventoriés : la case « stock réel » est pré-remplie avec leur
  // dernier stock réel ; on le modifie si le comptage diffère (appliqué à la validation).
  const prerempli = useRef(false);
  const [dejaInventories, setDejaInventories] = useState<Set<number>>(new Set());
  useEffect(() => {
    // Inventaire rouvert : pas d'autres articles ajoutés.
    if (prerempli.current || valide || rouvert || !pilotage.data || initialise.current === null) return;
    prerempli.current = true;
    const anciens = pilotage.data.etat_stock.filter((p) => p.stock_reel !== null);
    setDejaInventories(new Set(anciens.map((p) => p.product_id)));
    setComptes((c) => ({ ...Object.fromEntries(anciens.map((p) => [p.product_id, String(p.stock_reel)])), ...c }));
  }, [pilotage.data, valide, rouvert, detail.data, nouveau]);

  /**
   * Envoie la saisie au serveur (création au premier envoi). Sans réseau :
   * la copie de secours reste et un nouvel essai est fait plus tard.
   * Rien à envoyer sans modification, sauf demande explicite (`force`).
   */
  const synchroniser = async (force = false): Promise<boolean> => {
    if (enCours.current || valideRef.current || !user) return false;
    if (!force && !modifieRef.current) return true;
    enCours.current = true;
    if (monte.current) setSynchro({ type: "en_cours" });
    const envoye = JSON.stringify(saisie.current);
    try {
      const etaitNouveau = idServeur.current === null;
      if (etaitNouveau) {
        const cree = await post<InventaireDetail>("/inventaires", corps(saisie.current));
        idServeur.current = cree.id;
      } else {
        await put<InventaireDetail>(`/inventaires/${idServeur.current}`, corps(saisie.current));
      }
      const aJour = JSON.stringify(saisie.current) === envoye;
      // Frappes pendant l'envoi : nouvel envoi juste après.
      if (!aJour) setTimeout(() => void synchroniser(), DELAI_AUTO);
      const idCible = String(idServeur.current);
      if (aJour) {
        effacerSecours(user.id, idCible);
      } else {
        // Frappes pendant l'envoi : gardées en secours pour le prochain envoi.
        ecrireSecours(user.id, idCible, saisie.current);
      }
      if (etaitNouveau) effacerSecours(user.id, "nouveau");
      void qc.invalidateQueries({ queryKey: ["inventaires"] });
      if (monte.current) {
        if (aJour) setModifie(false);
        setSynchro({ type: "ok", le: new Date() });
        if (etaitNouveau) navigate(`/admin/inventaires/${idServeur.current}`, { replace: true });
      }
      return true;
    } catch (e) {
      const err = toApiError(e);
      if (monte.current) setSynchro(err.status ? { type: "erreur", message: err.message } : { type: "hors_ligne" });
      return false;
    } finally {
      enCours.current = false;
    }
  };

  // Chaque saisie : copie de secours immédiate, envoi au serveur après une courte pause.
  useEffect(() => {
    if (!modifie || valide || !user) return;
    ecrireSecours(user.id, idServeur.current === null ? "nouveau" : String(idServeur.current), { comptes, notes });
    const t = setTimeout(() => void synchroniser(), DELAI_AUTO);
    return () => clearTimeout(t);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [comptes, notes, modifie, valide]);

  // Saisie pas encore envoyée (coupure) : nouvel essai régulier et au retour du réseau.
  useEffect(() => {
    if (!modifie || valide) return;
    const relance = () => void synchroniser();
    const t = setInterval(relance, DELAI_RELANCE);
    window.addEventListener("online", relance);
    return () => {
      clearInterval(t);
      window.removeEventListener("online", relance);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [modifie, valide]);

  // Départ de la page (autre activité) : dernier envoi ; la copie de secours couvre l'échec.
  useEffect(() => {
    monte.current = true;
    return () => {
      monte.current = false;
      void synchroniser();
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Brouillon : tous les articles (stock actuel). Validé : lignes figées.
  const lignes: (LigneSaisie & { compte: number | null; ecart: number | null })[] = useMemo(() => {
    if (valide && detail.data) {
      return detail.data.lignes.map((l) => ({ ...l, compte: l.stock_compte, ecart: l.ecart }));
    }
    const produits = pilotage.data?.etat_stock ?? [];
    return (rouvert ? produits.filter((p) => articlesInventaire.has(p.product_id)) : produits).map((p) => {
      const compte = lire(comptes[p.product_id]);
      return {
        product_id: p.product_id,
        reference: p.reference,
        designation: p.designation,
        unit: p.unit,
        stock_theorique: p.stock_theorique,
        compte,
        ecart: compte === null ? null : Math.round((compte - p.stock_theorique) * 100) / 100,
      };
    });
  }, [valide, rouvert, articlesInventaire, detail.data, pilotage.data, comptes]);

  const visibles = useMemo(() => {
    const s = search.trim().toLowerCase();
    return lignes.filter((l) => {
      if (s && !l.reference.toLowerCase().includes(s) && !l.designation.toLowerCase().includes(s)) return false;
      if (filtre === "comptes") return l.compte !== null;
      if (filtre === "non_comptes") return l.compte === null;
      if (filtre === "ecarts") return l.ecart !== null && l.ecart !== 0;
      return true;
    });
  }, [lignes, search, filtre]);

  const nbComptes = lignes.filter((l) => l.compte !== null).length;
  const nbEcarts = lignes.filter((l) => l.ecart !== null && l.ecart !== 0).length;
  const invalides = Object.entries(comptes).filter(([, v]) => v.trim() !== "" && lire(v) === null).length;

  const rafraichir = () => {
    void qc.invalidateQueries({ queryKey: ["inventaires"] });
    void qc.invalidateQueries({ queryKey: ["inventaire"] });
    void qc.invalidateQueries({ queryKey: ["report-pilotage"] });
  };

  const valider = async () => {
    const ok = await confirmer({
      titre: "Valider l'inventaire ?",
      message: (
        <>
          <p>{nbComptes} article(s) compté(s), dont <strong>{nbEcarts}</strong> avec un écart.</p>
          <p className="mt-2">Le stock de chaque article sera remplacé par la quantité comptée (en plus comme en moins). Chaque correction est enregistrée dans les mouvements de stock avec votre nom. L'inventaire ne pourra plus être modifié.</p>
        </>
      ),
      bouton: "Valider",
      danger: false,
    });
    if (!ok) return;
    setBusy(true);
    try {
      // Dernière saisie envoyée avant la validation.
      if (idServeur.current === null) {
        const cree = await post<InventaireDetail>("/inventaires", corps(saisie.current));
        idServeur.current = cree.id;
      } else {
        await put<InventaireDetail>(`/inventaires/${idServeur.current}`, corps(saisie.current));
      }
      await post(`/inventaires/${idServeur.current}/valider`);
      modifieRef.current = false;
      valideRef.current = true;
      if (user) {
        effacerSecours(user.id, "nouveau");
        effacerSecours(user.id, String(idServeur.current));
      }
      setModifie(false);
      rafraichir();
      notify("Inventaire validé");
      if (nouveau) navigate(`/admin/inventaires/${idServeur.current}`, { replace: true });
    } catch (e) {
      notify(toApiError(e).message, "error");
    } finally {
      setBusy(false);
    }
  };

  // Réouverture d'un inventaire validé : Direction et Super admin.
  const peutRouvrir = hasRole(user, "DG_ADMIN");
  const rouvrir = async () => {
    const ok = await confirmer({
      titre: "Rouvrir l'inventaire ?",
      message: (
        <>
          <p>L'inventaire repasse en brouillon pour corriger les comptages. Le stock ne change pas tout de suite.</p>
          <p className="mt-2">À la nouvelle validation, chaque article reprendra la quantité comptée et la différence sera tracée. La réouverture est enregistrée dans le journal d'audit.</p>
        </>
      ),
      bouton: "Rouvrir",
      danger: false,
    });
    if (!ok) return;
    setBusy(true);
    try {
      await post(`/inventaires/${idServeur.current}/rouvrir`);
      // Rechargement : les comptages repassent en saisie.
      initialise.current = null;
      valideRef.current = false;
      modifieRef.current = false;
      rafraichir();
      notify("Inventaire rouvert en brouillon");
    } catch (e) {
      notify(toApiError(e).message, "error");
    } finally {
      setBusy(false);
    }
  };

  const supprimer = async () => {
    const ok = await confirmer({ titre: "Supprimer ce brouillon ?", message: "Les comptages saisis seront perdus.", bouton: "Supprimer" });
    if (!ok) return;
    setBusy(true);
    try {
      await del(`/inventaires/${idServeur.current}`);
      modifieRef.current = false;
      valideRef.current = true;
      if (user) effacerSecours(user.id, String(idServeur.current));
      setModifie(false);
      rafraichir();
      notify("Brouillon supprimé");
      navigate("/admin/inventaires");
    } catch (e) {
      notify(toApiError(e).message, "error");
      setBusy(false);
    }
  };

  if ((!nouveau && detail.isLoading) || (!valide && pilotage.isLoading)) return <Loading />;
  if (!nouveau && (detail.error || !detail.data)) {
    return <ErrorState message={toApiError(detail.error).message} onRetry={() => void detail.refetch()} />;
  }
  if (!valide && (pilotage.error || !pilotage.data)) {
    return <ErrorState message={toApiError(pilotage.error).message} onRetry={() => void pilotage.refetch()} />;
  }

  const inv = detail.data;

  return (
    <>
      <ModuleTabs tabs={APPRO_TABS} />
      <PageHeader
        breadcrumb={
          <button onClick={() => navigate("/admin/inventaires")} className="inline-flex items-center gap-1 hover:underline">
            <ArrowLeft size={12} /> Inventaires
          </button>
        }
        title={
          <span className="inline-flex flex-wrap items-center gap-3">
            {inv ? inv.numero : "Nouvel inventaire"}
            {inv && <StatutInventaire statut={inv.statut} />}
          </span>
        }
        subtitle={
          inv
            ? [
                `Créé le ${datetime(inv.created_at)}${inv.user ? ` par ${inv.user.name}` : ""}`,
                datesValidation(inv).validation && `validé le ${datesValidation(inv).validation}`,
                datesValidation(inv).miseAJour && `mis à jour le ${datesValidation(inv).miseAJour}`,
                rouvert && inv.rouvert_le && `rouvert le ${datetime(inv.rouvert_le)} (seuls les articles de cet inventaire sont affichés)`,
              ].filter(Boolean).join(" · ")
            : "Saisissez la quantité comptée pour chaque article. Les articles déjà inventoriés sont pré-remplis avec leur dernier stock réel : modifiez la valeur si le comptage diffère. Laissez vide un article non compté."
        }
        action={
          valide ? (
            peutRouvrir && (
              <Button variant="secondary" loading={busy} onClick={() => void rouvrir()}>
                <RotateCcw size={15} /> Rouvrir l'inventaire
              </Button>
            )
          ) : (
            <>
              {inv && (
                <Button variant="ghost" disabled={busy} onClick={() => void supprimer()}>
                  <Trash2 size={15} /> Supprimer
                </Button>
              )}
              <Button variant="green" loading={busy} disabled={nbComptes === 0 || invalides > 0} onClick={() => void valider()}>
                <CheckCircle2 size={15} /> Valider l'inventaire
              </Button>
            </>
          )
        }
      />

      <div className="mb-4 grid gap-3 sm:grid-cols-3">
        <div className="rounded-2xl border border-ge7-black/10 bg-white px-4 py-3">
          <p className="text-xs font-bold uppercase tracking-wide text-ge7-black/60">Articles comptés</p>
          <p className="mt-1 text-lg font-extrabold">{nbComptes}{!valide && <span className="text-sm font-semibold text-ge7-black/50"> / {lignes.length}</span>}</p>
        </div>
        <div className="rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3">
          <p className="text-xs font-bold uppercase tracking-wide text-rose-700">Articles avec écart</p>
          <p className="mt-1 text-lg font-extrabold text-rose-800">{nbEcarts}</p>
        </div>
        {!valide ? (
          <Textarea
            rows={2}
            value={notes}
            onChange={(e) => { setNotes(e.target.value); setModifie(true); }}
            placeholder="Notes (zone comptée, équipe…)"
          />
        ) : inv?.notes ? (
          <div className="rounded-2xl border border-ge7-black/10 bg-white px-4 py-3 text-sm text-ge7-black/70">{inv.notes}</div>
        ) : null}
      </div>

      {!valide && <IndicateurSynchro synchro={synchro} modifie={modifie} />}

      <Card padded={false}>
        <div className="grid gap-3 px-5 pt-4 sm:grid-cols-3">
          <SearchInput value={search} onChange={setSearch} placeholder="Code, désignation…" className="sm:col-span-2" />
          <Select value={filtre} onChange={(e) => setFiltre(e.target.value as Filtre)}>
            <option value="">Tous les articles</option>
            <option value="comptes">Comptés</option>
            {!valide && <option value="non_comptes">Non comptés</option>}
            <option value="ecarts">Avec écart</option>
          </Select>
        </div>
        <div className="mt-4 overflow-x-auto px-5 pb-5">
          <table className="w-full min-w-[760px] border-collapse text-xs">
            <thead>
              <tr className="bg-ge7-black/[0.06]">
                {["Code article", "Désignation", "Unité", valide ? "Stock théorique (au comptage)" : "Stock théorique", "Stock réel (compté)", "Écart"].map((h) => (
                  <th key={h} className="whitespace-nowrap border border-ge7-black/40 px-2 py-1.5 text-center text-[11px] font-bold uppercase">{h}</th>
                ))}
              </tr>
            </thead>
            <tbody>
              {visibles.map((l) => {
                const valeur = comptes[l.product_id] ?? "";
                const erreur = valeur.trim() !== "" && lire(valeur) === null;
                return (
                  <tr key={l.product_id} className={`transition hover:bg-ge7-gold-soft/40 ${l.ecart ? "bg-rose-50/60" : "odd:bg-ge7-cream/40"}`}>
                    <td className={`${cell} font-mono font-bold whitespace-nowrap`}>{l.reference}</td>
                    <td className={cell}><span className="font-semibold">{l.designation}</span></td>
                    <td className={`${cell} text-center`}>{l.unit ?? ""}</td>
                    <td className={`${num} font-bold`}>{qty(l.stock_theorique)}</td>
                    <td className={`${cell} w-36`}>
                      {valide ? (
                        <div className="text-right font-bold">{qty(l.compte)}</div>
                      ) : (
                        <input
                          type="text"
                          inputMode="decimal"
                          value={valeur}
                          placeholder="Non compté"
                          aria-label={`Quantité comptée : ${l.designation}`}
                          onChange={(e) => {
                            const v = e.target.value;
                            setComptes((c) => ({ ...c, [l.product_id]: v }));
                            setModifie(true);
                          }}
                          title={dejaInventories.has(l.product_id) ? "Pré-rempli avec le dernier stock réel inventorié" : undefined}
                          className={`ge7-input !py-1 text-right ${erreur ? "border-rose-400" : ""}`}
                        />
                      )}
                    </td>
                    <td className={num}><EcartValeur ecart={l.ecart} /></td>
                  </tr>
                );
              })}
              {visibles.length === 0 && (
                <tr><td colSpan={6} className="border border-ge7-black/15 py-8 text-center text-ge7-black/50">Aucun article ne correspond.</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </Card>
    </>
  );
}

/** Où en est l'enregistrement du brouillon. */
function IndicateurSynchro({ synchro, modifie }: { synchro: EtatSynchro; modifie: boolean }) {
  if (synchro.type === "en_cours") {
    return <p className="mb-3 inline-flex items-center gap-1.5 text-xs font-semibold text-ge7-black/60"><Loader2 size={13} className="animate-spin" /> Enregistrement du brouillon…</p>;
  }
  if (synchro.type === "hors_ligne") {
    return (
      <p className="mb-3 inline-flex items-center gap-1.5 text-xs font-semibold text-amber-700">
        <CloudOff size={13} /> Pas de connexion : la saisie est gardée sur cet ordinateur et sera envoyée dès le retour de la connexion.
      </p>
    );
  }
  if (synchro.type === "erreur") {
    return <p className="mb-3 text-xs font-semibold text-rose-700">Brouillon non enregistré sur le serveur : {synchro.message} La saisie reste gardée sur cet ordinateur.</p>;
  }
  if (modifie) return <p className="mb-3 text-xs font-semibold text-ge7-black/50">Enregistrement automatique en attente…</p>;
  return synchro.le ? (
    <p className="mb-3 inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-700">
      <CheckCircle2 size={13} /> Brouillon enregistré automatiquement à {synchro.le.toLocaleTimeString("fr-FR", { hour: "2-digit", minute: "2-digit" })}. Vous pouvez quitter la page et reprendre plus tard.
    </p>
  ) : (
    <p className="mb-3 text-xs font-semibold text-ge7-black/50">Le brouillon s'enregistre automatiquement à chaque saisie.</p>
  );
}
