import { useState, type FormEvent } from "react";
import { ModuleTabs } from "@/components/ui";
import { CATALOGUE_TABS } from "@/app/moduleTabs";
import { ArchiveRestore, Plus, Trash2 } from "lucide-react";
import { useQueryClient } from "@tanstack/react-query";
import { post, toApiError } from "@/lib/api";
import { useToast } from "@/lib/toast";
import type { Category, Product, Unit } from "@/types";
import { fieldErrors, useCrud, useListState, usePaginated } from "@/lib/hooks";
import { useAuth } from "@/lib/auth";
import { useConfirmer } from "@/lib/confirmation";
import { useCategories, useUnits } from "@/features/shared/refData";
import { datetime, qty } from "@/lib/format";
import {
  Badge,
  Button,
  CardGrid,
  FormGrid,
  Input,
  Modal,
  PageHeader,
  SearchInput,
  Select,
} from "@/components/ui";

type ProductForm = Partial<Omit<Product, "id" | "category" | "unit">>;

const empty: ProductForm = {
  reference: "",
  name: "",
  category_id: undefined,
  type: "",
  unit_id: undefined,
  sale_price: 0,
  purchase_price: 0,
  min_stock: 0,
  image_url: null,
};

export function stockTone(p: Pick<Product, "available_quantity" | "min_stock">) {
  if (p.available_quantity <= 0) return { tone: "red" as const, label: "Rupture" };
  if (p.available_quantity <= p.min_stock) return { tone: "amber" as const, label: "Stock faible" };
  return { tone: "green" as const, label: "Disponible" };
}

export function ProductsPage() {
  const list = useListState({ per_page: 20 });
  const { data, isLoading, errorMessage } = usePaginated<Product>("products", "/products", list.params);
  const crud = useCrud<Product, ProductForm>("products", "/products");
  const { user } = useAuth();
  const estSuperAdmin = user?.role === "SUPERADMIN";
  const confirmer = useConfirmer();
  const { data: categories } = useCategories();
  const { data: units } = useUnits();
  const [editing, setEditing] = useState<ProductForm | null>(null);
  const [editId, setEditId] = useState<number | null>(null);
  // Vue des produits archivés (Super admin) : restauration possible.
  const archives = list.filters.archives === "1";
  const qc = useQueryClient();
  const notify = useToast();
  const [restauration, setRestauration] = useState<number | null>(null);

  const restaurer = async (p: Product) => {
    const ok = await confirmer({
      titre: "Restaurer le produit ?",
      message: (
        <>
          <p>Le produit <b>« {p.name} »</b> reviendra dans le catalogue, la caisse, les proformas et l'état du stock, avec son stock ({qty(p.stock_quantity, p.unit?.symbol)}) et ses prix.</p>
        </>
      ),
      bouton: "Restaurer",
      danger: false,
    });
    if (!ok) return;
    setRestauration(p.id);
    try {
      await post(`/products/${p.id}/restaurer`);
      // Le produit revient partout (catalogue, caisse, état du stock…).
      void qc.invalidateQueries();
      notify(`Produit « ${p.name} » restauré`);
    } catch (e) {
      notify(toApiError(e).message, "error");
    } finally {
      setRestauration(null);
    }
  };

  const open = (p?: Product) => {
    setEditId(p?.id ?? null);
    setEditing(p ? { ...p } : { ...empty });
  };
  const close = () => {
    setEditing(null);
    setEditId(null);
  };
  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (!editing) return;
    const action = editId ? crud.update.mutateAsync({ id: editId, body: editing }) : crud.create.mutateAsync(editing);
    action.then(close).catch(() => {});
  };
  const errors = fieldErrors(crud.create.error ?? crud.update.error);

  return (
    <>
      <ModuleTabs tabs={CATALOGUE_TABS} />
      <PageHeader
        title="Produits"
        subtitle="Catalogue, références, unités, prix et niveaux de stock."
        breadcrumb="Catalogue"
        action={
          <Button onClick={() => open()}>
            <Plus size={16} /> Nouveau produit
          </Button>
        }
      />
      <div className={`mb-4 grid gap-3 ${estSuperAdmin ? "sm:grid-cols-5" : "sm:grid-cols-4"}`}>
        <SearchInput value={list.search} onChange={list.setSearch} placeholder="Nom, référence, type…" className="sm:col-span-2" />
        <Select value={String(list.filters.category_id ?? "")} onChange={(e) => list.setFilter("category_id", e.target.value)}>
          <option value="">Toutes les catégories</option>
          {categories?.map((c: Category) => (
            <option key={c.id} value={c.id}>{c.name}</option>
          ))}
        </Select>
        <Select value={String(list.filters.alert ?? "")} onChange={(e) => list.setFilter("alert", e.target.value)}>
          <option value="">Tous les états</option>
          <option value="low">Stock faible</option>
          <option value="out">Rupture</option>
        </Select>
        {estSuperAdmin && (
          <Select value={archives ? "1" : ""} onChange={(e) => list.setFilter("archives", e.target.value)}>
            <option value="">Produits actifs</option>
            <option value="1">Produits archivés</option>
          </Select>
        )}
      </div>
      <CardGrid
        data={data}
        isLoading={isLoading}
        error={errorMessage}
        rowKey={(p) => p.id}
        page={list.page}
        onPageChange={list.setPage}
        onCardClick={archives ? undefined : open}
        emptyTitle={archives ? "Aucun produit archivé" : "Aucun produit"}
        carte={(p) => {
          const s = stockTone(p);
          if (archives) {
            return {
              image: p.image_url,
              initiale: p.name,
              badge: <Badge tone="amber">Archivé</Badge>,
              titre: p.name,
              sousTitre: <span className="font-mono">{p.reference}</span>,
              details: [
                { label: "Stock", valeur: qty(p.stock_quantity, p.unit?.symbol) },
                { label: "Archivé le", valeur: p.deleted_at ? datetime(p.deleted_at) : "" },
              ],
              pied: p.category?.name ? <Badge>{p.category.name}</Badge> : undefined,
              actions: (
                <Button size="sm" variant="secondary" loading={restauration === p.id} onClick={() => void restaurer(p)}>
                  <ArchiveRestore size={14} /> Restaurer
                </Button>
              ),
            };
          }
          return {
            image: p.image_url,
            initiale: p.name,
            badge: <Badge tone={s.tone}>{s.label}</Badge>,
            titre: p.name,
            sousTitre: <span className="font-mono">{p.reference}</span>,
            details: [
              { label: "Stock dispo", valeur: qty(p.available_quantity, p.unit?.symbol) },
              { label: "Stock minimum", valeur: qty(p.min_stock, p.unit?.symbol) },
            ],
            pied: p.category?.name ? <Badge>{p.category.name}</Badge> : undefined,
            // Suppression : Super admin uniquement, même avec du stock ; un produit déjà utilisé est archivé (historique gardé).
            actions: estSuperAdmin ? (
              <Button
                size="sm"
                variant="ghost"
                title="Supprimer"
                onClick={async () => {
                  if (await confirmer({ titre: "Supprimer le produit ?", message: (
                    <>
                      <p>Voulez-vous vraiment supprimer le produit <b>« {p.name} »</b> ?</p>
                      {Number(p.stock_quantity) > 0 && <p className="mt-2 font-semibold text-rose-700">Il reste {qty(p.stock_quantity, p.unit?.symbol)} en stock : ce stock ne sera plus suivi.</p>}
                      <p className="mt-2">Il disparaîtra du catalogue, de la caisse, des proformas et de l'état du stock. Les factures, achats et mouvements passés le garderont.</p>
                    </>
                  ), bouton: "Supprimer" })) crud.remove.mutate(p.id);
                }}
              >
                <Trash2 size={14} className="text-rose-600" />
              </Button>
            ) : undefined,
          };
        }}
      />

      {editing && (
        <Modal
          title={editId ? "Modifier le produit" : "Nouveau produit"}
          size="lg"
          onClose={close}
          footer={
            <>
              <Button variant="secondary" onClick={close}>Annuler</Button>
              <Button type="submit" form="product-form" loading={crud.create.isPending || crud.update.isPending}>Enregistrer</Button>
            </>
          }
        >
          <form id="product-form" onSubmit={submit}>
            <FormGrid cols={3}>
              <div>
                <span className="mb-1.5 block text-sm font-semibold text-ge7-black/80">Référence</span>
                <div className="rounded-xl border border-ge7-black/10 bg-ge7-black/[0.03] px-3 py-2.5">
                  {editId && editing.reference ? (
                    <span className="font-mono text-xs font-bold">{editing.reference}</span>
                  ) : (
                    <span className="text-xs text-ge7-black/50">Générée automatiquement selon la catégorie (ex. CARB-0001)</span>
                  )}
                </div>
              </div>
              <Input label="Désignation" required value={editing.name ?? ""} onChange={(e) => setEditing({ ...editing, name: e.target.value.toUpperCase() })} error={errors.name} className="sm:col-span-2" />
              <Select label="Catégorie" required value={String(editing.category_id ?? "")} onChange={(e) => setEditing({ ...editing, category_id: e.target.value ? Number(e.target.value) : undefined })} error={errors.category_id}>
                <option value="">Choisir une catégorie</option>
                {categories?.map((c: Category) => (
                  <option key={c.id} value={c.id}>{c.name}</option>
                ))}
              </Select>
              <Select label="Unité" required value={String(editing.unit_id ?? "")} onChange={(e) => setEditing({ ...editing, unit_id: e.target.value ? Number(e.target.value) : undefined })} error={errors.unit_id}>
                <option value="">Choisir une unité</option>
                {units?.map((u: Unit) => (
                  <option key={u.id} value={u.id}>{u.name} ({u.symbol})</option>
                ))}
              </Select>
              <Input label="Stock minimum" type="number" min={0} value={editing.min_stock ?? 0} onChange={(e) => setEditing({ ...editing, min_stock: Number(e.target.value) })} error={errors.min_stock} />
              <div className="sm:col-span-2">
                <span className="mb-1.5 block text-sm font-semibold text-ge7-black/80">Image</span>
                <label className="flex cursor-pointer items-center gap-3 rounded-xl border border-dashed border-ge7-black/20 bg-white px-3 py-2.5 transition hover:border-ge7-gold">
                  {editing.image_url ? (
                    <img src={editing.image_url} alt="" className="size-10 rounded-lg object-cover" />
                  ) : (
                    <span className="grid size-10 place-items-center rounded-lg bg-ge7-gold-soft text-xs font-bold text-ge7-bronze">IMG</span>
                  )}
                  <span className="text-sm text-ge7-black/60">{editing.image_url ? "Changer l'image" : "Choisir une image…"}</span>
                  <input
                    type="file"
                    accept="image/*"
                    className="hidden"
                    onChange={(e) => {
                      const file = e.target.files?.[0];
                      if (!file) return;
                      const reader = new FileReader();
                      reader.onload = () => setEditing({ ...editing, image_url: String(reader.result) });
                      reader.readAsDataURL(file);
                    }}
                  />
                </label>
              </div>
            </FormGrid>
            {/* Boutique en ligne : un nouveau produit y est publié automatiquement ;
                les réglages des produits existants ne sont pas modifiés. */}
            {!editId && (
              <p className="mt-4 rounded-xl bg-ge7-purple-soft px-4 py-3 text-xs text-ge7-purple">
                Les prix se gèrent dans l'onglet <strong>Prix / Barème</strong> et le stock via les <strong>réceptions d'achats</strong>.
              </p>
            )}
          </form>
        </Modal>
      )}
    </>
  );
}
