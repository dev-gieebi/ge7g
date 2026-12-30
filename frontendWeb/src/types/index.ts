export type Role = "LG_ADMIN" | "CAISSIER" | "DG_ADMIN" | "SUPERADMIN" | "CDG_ADMIN" | "CHAUFFEUR" | "CLIENT";

export interface User {
  id: number;
  name: string;
  email: string;
  code: string;
  role: Role;
  permissions: string[];
  is_admin?: boolean;
  phone?: string | null;
  /** Compte CLIENT : ville d'accès, `null` = toutes les villes. */
  zone_id?: number | null;
  zone?: { id: number; name: string } | null;
}

export interface Paginated<T> {
  data: T[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    /** Totaux de la période filtrée (mouvements de stock). */
    totals?: {
      entries: { quantity: number; amount: number };
      exits: { quantity: number; amount: number };
    };
    /** Compteur des commandes boutique en attente (liste /commandes). */
    en_attente?: number;
  };
}

export interface ListParams {
  page?: number;
  per_page?: number;
  search?: string;
  sort?: string;
  dir?: "asc" | "desc";
  [key: string]: string | number | boolean | undefined;
}

export type Status = "ACTIF" | "INACTIF";

export interface Client {
  id: number;
  company_name: string;
  contact_name: string;
  phone: string;
  email: string;
  address: string;
  zone_id: number | null;
  zone?: Zone;
  client_type: "PARTICULIER" | "ENTREPRISE";
  status: Status;
  chantiers_count?: number;
  orders_count?: number;
  created_at: string;
}

export interface Chantier {
  id: number;
  client_id: number;
  client?: Client;
  name: string;
  address: string;
  zone_id: number | null;
  zone?: Zone;
  latitude: number | null;
  longitude: number | null;
  manager_name: string | null;
  manager_phone: string | null;
  status: Status;
  created_at: string;
}

export interface Zone {
  id: number;
  name: string;
  code: string;
  status?: Status;
}

export interface Category {
  id: number;
  name: string;
  slug: string;
  parent_id: number | null;
  products_count?: number;
}

export interface Unit {
  id: number;
  name: string;
  symbol: string;
  decimals: number;
}

export interface ProductType {
  id: number;
  name: string;
  code: string;
  products_count?: number;
  status: Status;
}

export interface Product {
  id: number;
  reference: string;
  name: string;
  category_id: number;
  category?: Category;
  type: string | null;
  unit_id: number;
  unit?: Unit;
  sale_price: number;
  purchase_price?: number;
  margin?: number;
  margin_percent?: number;
  stock_quantity: number;
  reserved_quantity: number;
  available_quantity: number;
  min_stock: number;
  image_url: string | null;
  /** Vitrine boutique en ligne. */
  visible_boutique?: boolean;
  description_publique?: string | null;
  mis_en_avant?: boolean;
  /** Date d'archivage (produit supprimé après usage), sinon null. */
  deleted_at?: string | null;
}

export interface Price {
  id: number;
  product_id: number;
  product?: Product;
  zone_id: number | null;
  zone?: Zone;
  /** Prix pratiqué par le concurrent sur la zone. */
  competitor_price: number;
  /** Prix de vente G-E7G. */
  amount: number;
  /** Prix usine hors taxes. */
  factory_price: number;
  /** Ce prix est destiné au point de vente (caisse). */
  for_pos?: boolean;
}

export interface Supplier {
  id: number;
  name: string;
  contact_name: string;
  phone: string;
  email: string;
  address: string;
  purchases_count?: number;
  status: Status;
}

export type PurchaseStatus = "BROUILLON" | "COMMANDE" | "RECU_PARTIEL" | "RECU" | "ANNULE";

export interface PurchaseItem {
  id: number;
  product_id: number;
  product?: Product;
  quantity: number;
  received_quantity: number;
  unit_price: number;
}

export interface Purchase {
  id: number;
  number: string;
  supplier_id: number;
  supplier?: Supplier;
  date: string;
  status: PurchaseStatus;
  total: number;
  items?: PurchaseItem[];
}

export type StockMovementType =
  | "ENTREE"
  | "SORTIE"
  | "AJUSTEMENT"
  | "RESERVATION"
  | "LIVRAISON"
  | "TRANSFERT"
  | "VENTE";

export interface StockMovement {
  id: number;
  product_id: number;
  product?: Product;
  type: StockMovementType;
  quantity: number;
  balance_after: number;
  reference_type: string | null;
  reference_id: number | null;
  reference_number: string | null;
  note: string | null;
  user?: Pick<User, "id" | "name">;
  /** Fournisseur (achat) ou client (vente) du document d'origine. */
  party_name?: string | null;
  unit_price?: number | null;
  amount?: number | null;
  /** N° de facture pour les sorties liées à une vente. */
  invoice_number?: string | null;
  /** N° de BL : bon de commande pour les entrées, vente pour les livraisons. */
  bl_number?: string | null;
  /** Totaux du mois du mouvement pour ce produit (colonnes Entrées/Sorties Mois). */
  month_entries_quantity?: number;
  month_entries_amount?: number;
  month_exits_quantity?: number;
  month_exits_amount?: number;
  created_at: string;
}

export type OrderStatus =
  | "BROUILLON"
  | "EN_ATTENTE"
  | "VALIDEE"
  | "EN_PREPARATION"
  | "PRETE"
  | "EN_LIVRAISON"
  | "LIVREE"
  | "PARTIELLEMENT_LIVREE"
  | "RECEPTION_CONFIRMEE"
  | "CLOTUREE"
  | "REFUSEE"
  | "ANNULEE";

export interface OrderItem {
  id: number;
  product_id: number;
  product?: Product;
  quantity: number;
  delivered_quantity: number;
  unit_price: number;
  total: number;
}

export interface Order {
  id: number;
  number: string;
  client_id: number;
  client?: Client;
  chantier_id: number;
  chantier?: Chantier;
  status: OrderStatus;
  subtotal: number;
  tax_amount: number;
  total: number;
  note: string | null;
  requested_date: string | null;
  items?: OrderItem[];
  mission?: Mission | null;
  created_at: string;
}

export interface Driver {
  id: number;
  user_id: number | null;
  name: string;
  phone: string;
  license_number: string | null;
  status: "DISPONIBLE" | "EN_MISSION" | "INDISPONIBLE";
  /** Code de connexion à 8 chiffres du compte plateforme lié. */
  code?: string | null;
}

export interface Vehicle {
  id: number;
  plate: string;
  model: string;
  capacity: string | null;
  status: "DISPONIBLE" | "EN_MISSION" | "MAINTENANCE";
}

export type MissionStatus =
  | "AFFECTEE"
  | "DEPART"
  | "EN_LIVRAISON"
  | "ARRIVEE"
  | "LIVREE"
  | "TERMINEE"
  | "ANNULEE";

export interface MissionLocation {
  id: number;
  latitude: number;
  longitude: number;
  speed: number | null;
  recorded_at: string;
}

export interface Mission {
  id: number;
  number: string;
  order_id: number;
  order?: Order;
  driver_id: number;
  driver?: Driver;
  vehicle_id: number | null;
  vehicle?: Vehicle;
  scheduled_at: string;
  started_at: string | null;
  arrived_at: string | null;
  completed_at: string | null;
  status: MissionStatus;
  last_location?: MissionLocation | null;
  locations?: MissionLocation[];
}

export interface Signature {
  id: number;
  type: "CLIENT";
  signer_name: string;
  image_url: string;
  signed_at: string;
}

export interface DeliveryItem {
  id: number;
  product_id: number;
  product?: Product;
  planned_quantity: number;
  delivered_quantity: number;
}

export interface Delivery {
  id: number;
  mission_id: number;
  mission?: Mission;
  order_id: number;
  order?: Order;
  chantier_id: number;
  chantier?: Chantier;
  delivered_at: string;
  latitude: number | null;
  longitude: number | null;
  is_partial: boolean;
  status: "LIVREE" | "RECEPTION_CONFIRMEE";
  items?: DeliveryItem[];
  signatures?: Signature[];
}

export interface SiteStock {
  chantier_id: number;
  chantier?: Chantier;
  product_id: number;
  product?: Product;
  delivered: number;
  consumed: number;
  remaining: number;
}

export interface Consumption {
  id: number;
  chantier_id: number;
  chantier?: Chantier;
  product_id: number;
  product?: Product;
  quantity: number;
  date: string;
  comment: string | null;
  user?: Pick<User, "id" | "name">;
}

export type TaxType = "AUCUNE" | "TVA" | "CSS" | "TPS";

export interface Tax {
  id: number;
  name: string;
  type: TaxType;
  rate: number;
  is_default: boolean;
  status?: Status;
}

export type PaymentMethod = "ESPECES" | "CARTE" | "CHEQUE" | "VIREMENT" | "MOBILE_MONEY" | "AUTRE" | "LIVRAISON";

export interface Payment {
  id: number;
  amount: number;
  method: PaymentMethod;
  reference: string | null;
  paid_at: string;
}

export type InvoiceStatus = "BROUILLON" | "EMISE" | "PAYEE" | "PARTIELLEMENT_PAYEE" | "ANNULEE";

export interface InvoiceItem {
  id: number;
  product_id: number;
  product?: Product;
  description: string;
  quantity: number;
  unit_price: number;
  total: number;
}

export interface Invoice {
  id: number;
  number: string;
  type: "FACTURE" | "AVOIR" | "TICKET";
  client_id: number | null;
  client?: Client | null;
  chantier_id: number | null;
  chantier?: Chantier | null;
  order_id: number | null;
  pos_sale_id: number | null;
  date: string;
  subtotal: number;
  tax_type: TaxType;
  tax_rate: number;
  tax_amount: number;
  total: number;
  paid_amount: number;
  status: InvoiceStatus;
  items?: InvoiceItem[];
  payments?: Payment[];
}

export interface PosProduct {
  id: number;
  reference: string;
  name: string;
  type: string | null;
  category?: Pick<Category, "id" | "name">;
  unit?: Pick<Unit, "id" | "name" | "symbol">;
  sale_price: number;
  available_quantity: number;
  image_url: string | null;
}

export interface PosSale {
  /** Clé opaque de l'adresse (URL) à la place de l'identifiant. */
  cle?: string;
  id: number;
  number: string;
  cashier?: Pick<User, "id" | "name">;
  zone_id?: number | null;
  zone?: Pick<Zone, "id" | "name"> | null;
  customer_name: string | null;
  customer_phone: string | null;
  customer_address: string | null;
  subtotal: number;
  discount_rate: number;
  tax_type: TaxType;
  tax_rate: number;
  tax_amount: number;
  tax_details?: { type: string; name: string; rate: number; amount: number }[] | null;
  total: number;
  /** Frais annexes (manutention, livraison…) ajoutés au document imprimé. */
  extras?: { label: string; amount: number }[] | null;
  payment_method: PaymentMethod;
  status: "PAYEE" | "ANNULEE" | "EMISE";
  /** Origine de la vente : caisse ou commande de la boutique en ligne. */
  source?: "caisse" | "boutique_en_ligne";
  annulee?: boolean;
  /** Vente soldée (enregistrée) : le tampon « Soldé » reste sur la facture. */
  soldee_le?: string | null;
  /** Avance reçue : imprimée sous le TOTAL TTC avec le reste à payer. */
  avance?: number | null;
  delivery_status?: "LIVREE" | "PARTIELLEMENT_LIVREE" | "A_LIVRER";
  invoice?: Invoice | null;
  items?: { id: number; product_id?: number; product?: PosProduct; quantity: number; delivered_quantity: number; remaining_quantity: number; unit_price: number; total: number }[];
  /** Envois (un par chauffeur) : chacun a son bon de livraison et sa liste de colisage. */
  envois?: PosSaleEnvoi[];
  created_at: string;
}

export interface PosSaleEnvoi {
  id: number;
  /** N° d'ordre de l'envoi dans la vente (1, 2, 3…). */
  rang: number;
  chauffeur: string | null;
  immatriculation: string | null;
  vehicule: string | null;
  lignes: { id: number; pos_sale_item_id: number; quantity: number }[];
}

export type QuoteStatus = "BROUILLON" | "ENVOYE" | "VALIDE" | "ANNULE";

export interface QuoteItem {
  id: number;
  product?: PosProduct;
  quantity: number;
  /** Quantité déjà basculée en facture (vente). */
  quantite_facturee?: number;
  /** Quantité encore à facturer. */
  quantite_restante?: number;
  unit_price: number;
  total: number;
}

export interface Quote {
  /** Clé opaque de l'adresse (URL) à la place de l'identifiant. */
  cle?: string;
  id: number;
  number: string;
  creator?: Pick<User, "id" | "name">;
  zone_id?: number | null;
  zone?: Pick<Zone, "id" | "name"> | null;
  customer_name: string;
  customer_phone: string | null;
  customer_address: string | null;
  subtotal: number;
  discount_rate: number;
  tax_type: string;
  tax_rate: number;
  tax_amount: number;
  tax_details?: { type: string; name: string; rate: number; amount: number }[] | null;
  total: number;
  /** Frais annexes (manutention, livraison…) ajoutés au document imprimé. */
  extras?: { label: string; amount: number }[] | null;
  status: QuoteStatus;
  valid_until: string | null;
  notes: string | null;
  items?: QuoteItem[];
  /** Ventes (factures) issues de cette proforma. */
  ventes?: PosSale[];
  created_at: string;
}

export interface SalesReport {
  from: string | null;
  to: string | null;
  sales_count: number;
  total: number;
  subtotal: number;
  delivered_value: number;
  remaining_value: number;
  by_customer: { customer: string; sales_count: number; total: number }[];
  by_product: { product_id: number; name: string; type: string | null; unit: string | null; quantity: number; delivered_quantity: number; total: number }[];
  by_cashier: { cashier: string; sales_count: number; total: number }[];
  reliquats: { sale_id: number; number: string; customer: string; product: string; unit: string | null; ordered: number; delivered: number; remaining: number; remaining_value: number }[];
  kpis: {
    sales_count: number;
    total: number;
    avg_basket: number;
    customers_count: number;
    delivered_value: number;
    remaining_value: number;
    delivery_rate: number;
    quotes_count: number;
    quotes_validated: number;
  };
}

/** Ligne « État du stock » du tableau de bord pilotage. */
export interface EtatStockLigne {
  product_id: number;
  reference: string;
  designation: string;
  unit: string | null;
  stock_initial: number;
  entrees: number;
  sorties: number;
  stock_theorique: number;
  stock_minimum: number;
  alerte: "OK" | "À RÉAPPROVISIONNER" | "STOCK NÉGATIF";
  cout_unitaire: number;
  /** Absente (null) pour l'approvisionneur : Direction et Super admin uniquement. */
  valeur_stock: number | null;
  /** Prix de vente caisse (barème POS, sinon prix de base). */
  prix_vente: number;
  /** Barème boutique par ville (« Toutes villes » si zone nulle). */
  prix_zones: { zone: string; amount: number }[];
  /** Quantité comptée au dernier inventaire validé (null : jamais compté). */
  stock_physique: number | null;
  physical_stock_at: string | null;
  /** Dernier comptage + mouvements survenus depuis (null : jamais compté). */
  stock_reel: number | null;
  /** Stock réel − stock théorique (null : jamais compté). */
  ecart: number | null;
}

export type InventaireStatut = "BROUILLON" | "VALIDE";

/** Inventaire physique (liste). */
export interface Inventaire {
  id: number;
  numero: string;
  statut: InventaireStatut;
  notes: string | null;
  user: Pick<User, "id" | "name"> | null;
  valide_par: Pick<User, "id" | "name"> | null;
  valide_le: string | null;
  /** Dernière réouverture après validation (n'affiche alors que ses articles). */
  rouvert_le?: string | null;
  /** Première validation, gardée après réouverture (valide_le = dernière mise à jour). */
  premiere_validation_le?: string | null;
  premiere_validation_par?: Pick<User, "id" | "name"> | null;
  created_at: string;
  updated_at: string;
  lignes_count?: number;
  ecarts_count?: number;
}

/** Article compté : en brouillon, `stock_theorique` est le stock actuel ; validé, celui figé au comptage. */
export interface InventaireLigne {
  product_id: number;
  reference: string;
  designation: string;
  unit: string | null;
  stock_compte: number;
  stock_theorique: number;
  ecart: number;
}

export interface InventaireDetail extends Inventaire {
  lignes: InventaireLigne[];
}

export interface PilotageReport {
  indicateurs: {
    ca_facture: number;
    valeur_stock: number;
    achats: number;
    marge_livree: number;
    restant_a_livrer: number;
    articles_alerte: number;
    ecarts_physiques: number;
  };
  /** Période de l'état du stock (dates incluses, null : sans borne). */
  periode?: { from: string | null; to: string | null };
  etat_stock: EtatStockLigne[];
}

export interface Notification {
  id: string;
  type: string;
  title: string;
  message: string;
  link: string | null;
  read_at: string | null;
  created_at: string;
}

export interface AuditLog {
  id: number;
  user?: Pick<User, "id" | "name">;
  action: string;
  subject_type: string;
  subject_id: number;
  subject_label: string | null;
  ip: string | null;
  old_values: Record<string, unknown> | null;
  new_values: Record<string, unknown> | null;
  created_at: string;
}

export interface SalesSeriesPoint {
  label: string;
  revenue: number;
  orders: number;
}

export interface DashboardStats {
  revenue: number;
  revenue_trend: number;
  orders_count: number;
  pending_orders: number;
  deliveries_in_progress: number;
  deliveries_completed: number;
  low_stock: number;
  out_of_stock: number;
  products_count: number;
  products_sold_today: number;
  online_sales: number;
  pos_sales: number | null;
  purchases: number;
  expenses: number;
  alerts: { level: "warning" | "danger" | "info"; message: string; link?: string }[];
  recent_activity: AuditLog[];
  sales_series: SalesSeriesPoint[];
  top_products: { name: string; value: number }[];
}

export interface LogisticsStats {
  /** Commandes validées/en préparation sans chauffeur. */
  a_affecter: number;
  en_livraison: number;
  livrees_jour: number;
  livrees_total: number;
  chauffeurs: number;
  chauffeurs_en_mission: number;
}

/* ===== Boutique en ligne ===== */

export type StatutCommande =
  | "en_attente"
  | "validee"
  | "refusee"
  | "en_preparation"
  | "en_livraison"
  | "livree"
  | "echec_livraison"
  | "annulee";

/** Ligne de la liste back-office des commandes boutique. */
export interface CommandeListItem {
  /** Clé opaque de l'adresse (URL) à la place de l'identifiant. */
  cle?: string;
  id: number;
  numero: string;
  statut: StatutCommande;
  statut_libelle: string;
  client: string;
  telephone: string;
  quartier: string;
  ville: string;
  total: number;
  chauffeur: string | null;
  /** Commande passée depuis un compte CLIENT. */
  espace_client?: boolean;
  remise_statut?: "demandee" | "accordee" | "refusee" | null;
  annotations?: number;
  /** Lignes de produits demandés hors catalogue, à référencer avant validation. */
  a_referencer?: number;
  cree_le: string;
}

export interface CommandeLigne {
  id: number;
  /** `null` : produit demandé par le client hors catalogue, à référencer. */
  produit_id: number | null;
  designation: string;
  precision?: string | null;
  prix_unitaire: number;
  quantite: number;
  /** Livraisons partielles : quantité déjà livrée (sortie du stock) et reste à livrer. */
  quantite_livree: number;
  reste: number;
  total_ligne: number;
  unite: string | null;
  stock_disponible: number;
}

export interface CommandeHistoriqueItem {
  ancien_statut: StatutCommande | null;
  nouveau_statut: StatutCommande;
  nouveau_statut_libelle: string;
  user: string;
  commentaire: string | null;
  created_at: string;
}

export interface BonLivraisonCommande {
  id: number;
  numero: string;
  livre_le: string | null;
  montant_total: number;
  lignes: { designation: string; quantite: number; prix_unitaire: number; total_ligne: number }[];
}

export interface CommandeDetail {
  /** Clé opaque de l'adresse (URL) à la place de l'identifiant. */
  cle?: string;
  id: number;
  numero: string;
  statut: StatutCommande;
  statut_libelle: string;
  motif: string | null;
  cree_le: string;
  client: { nom: string; telephone: string };
  adresse: { ville: string; quartier: string; point_repere: string };
  note: string | null;
  total: number;
  /** Montant des lignes avant remise. */
  sous_total: number;
  remise: {
    statut: "demandee" | "accordee" | "refusee" | null;
    taux_demande: number | null;
    motif: string | null;
    taux: number;
    montant: number;
  };
  /** Bon de livraison généré automatiquement à la confirmation de la livraison. */
  bon_livraison?: { id: number; numero: string; livre_le: string | null } | null;
  /** Un bon de livraison par envoi (livraisons partielles), avec les quantités envoyées. */
  bons_livraison?: BonLivraisonCommande[];
  /** Compte CLIENT ayant passé la commande (espace client). */
  compte_client?: { id: number; nom: string; code: string } | null;
  annotations?: { id: number; auteur: "client" | "equipe"; nom: string; contenu: string; created_at: string }[];
  /** Frais annexes (manutention, livraison…) ajoutés au document imprimé. */
  extras?: { label: string; amount: number }[];
  lignes: CommandeLigne[];
  valideur: string | null;
  validee_le: string | null;
  chauffeur: { id: number; nom: string } | null;
  facture: {
    id: number;
    numero: string;
    statut_paiement: "non_payee" | "partiellement_payee" | "payee" | "annulee";
    montant_total: number;
    encaisse: number;
    /** Facture soldée : définitif, le tampon « Soldé » reste sur la facture. */
    soldee_le?: string | null;
    avoir: { numero: string; montant: number } | null;
  } | null;
  livraison: {
    depart_le: string | null;
    livree_le: string | null;
    receptionnaire: string | null;
    signature: string | null;
    latitude: number | null;
    longitude: number | null;
    position_le: string | null;
  } | null;
  historique: CommandeHistoriqueItem[];
}

export interface CommandeStats {
  en_attente: number;
  commandes_jour: number;
  ca_boutique_jour: number | null;
  ca_boutique_mois: number | null;
  taux_livrees: number;
  /** Pilotage logistique. */
  a_affecter: number;
  en_livraison: number;
  livrees_jour: number;
  livrees_total: number;
  chauffeurs: number;
  chauffeurs_en_mission: number;
}
