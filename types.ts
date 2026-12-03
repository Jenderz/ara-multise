
export interface SystemConfig {
  seoTitle: string;
  seoDescription: string;
  enableAbandonedCart: boolean;
  enableOrderUpdates: boolean;
  priceDisplayMode: 'usd' | 'ves' | 'both';
  currencyRateMode: 'bcv' | 'paralelo' | 'euro_bcv';
  adminPassword?: string;
  sellerPassword?: string;
  masterPassword?: string;
  paymentMethods?: PaymentMethod[];
  users?: UserAccount[];
  salesAdvisors?: SalesAdvisor[];
  logs?: ActivityLog[];
  planTier?: 'single' | 'multi';
  pushTemplates?: any;
  /** Configuración de Plugins del Sistema (Activables vía Base de Datos) */
  plugin_jewelry_enabled?: boolean;
  plugin_crm_enabled?: boolean;
  plugin_credits_enabled?: boolean;
  credits_config?: CreditsConfig;
  crm_auto_checkout?: boolean;
  jewelry_metal_rates?: Record<string, number>;
  jewelry_show_breakdown?: boolean;
}

export interface AnnouncementBarConfig {
  announcementBarEnabled?: boolean;
  announcementType?: 'bar' | 'popup';
  announcementTitle?: string;
  announcementBarText?: string;
  announcementCouponCode?: string;
  announcementButtonText?: string;
  announcementBarBgColor?: string;
  announcementBarTextColor?: string;
  announcementBarLink?: string;
  announcementBarDismissible?: boolean;
  announcementPopupDelay?: number;
  announcementPopupImage?: string;
}

export interface StoreSettings extends GeneralConfig, ThemeConfig, HeroConfig, PromoConfig, GiftBannerConfig, SystemConfig, AnnouncementBarConfig { }

// ... resto del archivo igual (VariantOption, ProductVariant, etc.)
export interface VariantOption {
  name: string;
  values: string[];
  type: 'text' | 'color';
  colorValues?: Record<string, string>;
}

export interface ProductVariant {
  id: string;
  sku: string;
  /**
   * Clave de combinación única derivada de `selections`.
   * Ej: "Talla:S|Color:Rojo"  →  usada para hacer merge sin depender del id.
   */
  combinationKey?: string;
  selections: Record<string, string>;
  price: number;
  salePrice?: number;
  /**
   * Stock de la sede activa (vista local).
   * Al guardar, este valor se escribe SÓLO en la entrada correspondiente de branchStock.
   */
  stock: number;
  /**
   * Inventario distribuido por sede.
   * Clave: branchId (number)  →  Valor: unidades en esa sede.
   * Ejemplo: { 1: 5, 2: 10 }
   * Al actualizar una sede, sólo se modifica su entrada; las demás permanecen intactas.
   */
  branchStock?: Record<number, number>;
  image?: string;
  /** Código de barras EAN-13 de esta variante específica */
  barcodeEan?: string;
  /** Peso en gramos para joyería (opcional por variante/talla) */
  weightGram?: number;
  availableStock?: number;
  isAvailable?: boolean;
}

export interface Product {
  id: string;
  code: string;
  title: string;
  description: string;
  cost: number;
  price: number;
  salePrice?: number;
  discountPrice?: number;
  stock: number;
  globalStock?: number;
  availableStock?: number;
  isAvailable?: boolean;
  /**
   * Stock por sede del producto padre (vista multisede).
   * Ejemplo: { 1: 5, 2: 10 }
   */
  branchStock?: Record<number, number>;
  expectedStock?: number;
  minStock?: number;
  trackStock?: boolean;
  images: string[];
  /** Categoría primaria del producto (referencia para EAN-13, exportación, etc.) */
  category: string;
  /**
   * Categorías adicionales en las que aparece este producto.
   * Permite que un producto unisex, por ejemplo, aparezca en múltiples secciones
   * de la tienda sin duplicar el registro.
   */
  extraCategories?: string[];
  isVisible: boolean;
  isFeatured: boolean;
  variantOptions: VariantOption[];
  variants: ProductVariant[];
  createdAt: number;
  /** Código de barras EAN-13 generado automáticamente (categoría + código producto) */
  barcodeEan?: string;

  // --- PLUGIN JOYERÍA (Venta por peso) ---
  pricingType?: 'fixed' | 'by_weight';
  metalType?: 'gold_24k' | 'gold_18k' | 'gold_14k' | 'gold_10k' | 'silver_925' | string;
  weightGram?: number;
  makingCost?: number;
  makingCostType?: 'fixed' | 'per_gram';
}


export interface Branch {
  id: number;
  name: string;
  address?: string;
  isActive: boolean;
}

export interface PaymentMethod {
  id: string;
  name: string;
  type: 'fiat' | 'crypto' | 'bank' | 'other';
  isActive: boolean;
}

export interface StockMovement {
  id: string;
  productId: string;
  branchId?: number;
  userId: string;
  userName: string;
  type: 'entry' | 'exit' | 'sale' | 'adjustment' | 'return' | 'transfer_in' | 'transfer_out';
  amount: number;
  stockAfter: number;
  reference: string;
  date: number;
  variant_details?: string;
  variant_id?: string;
  parent_id?: string;
  product_title?: string;
  product_code?: string;
}

export interface StagnantProduct {
  id: string;
  code: string;
  title: string;
  category: string;
  cost: number;
  price: number;
  salePrice: number;
  images: string[];
  createdAt: number;
  stock: number;
  capitalRetenido: number;
  unidadesVendidas: number;
  ultimaVenta: number | null;
  diasSinVenta: number;
}

export interface StagnantStockResponse {
  data: StagnantProduct[];
  summary: {
    totalRetainedCapital: number;
    totalUnitsStagnant: number;
    totalProductsCount: number;
    daysPeriod: number;
    branchId: number;
  };
}

export interface Category {
  id: string;
  name: string;
  image?: string;
}

export interface CartItem {
  cartId: string;
  productId: string;
  productTitle: string;
  variantSku?: string;
  variantId?: string;
  price: number;
  originalPrice?: number;
  itemDiscountValue?: number;
  itemDiscountType?: 'percent' | 'fixed';
  image: string;
  selectedOptions: Record<string, string>;
  quantity: number;
  maxStock?: number;
  trackStock?: boolean;
}

export interface Order {
  id: string;
  branchId?: number;
  customerName: string;
  customerPhone: string;
  customerAddress: string;
  items: CartItem[];
  subtotal?: number;
  discount?: number;
  total: number;
  status: 'pending' | 'completed' | 'cancelled';
  date: number;
  paymentMethod: string;
  sellerId?: string;
  sellerName?: string;
  sellerCommission?: number;
  commissionRate?: number;
  advisorId?: string;
  advisorName?: string;
  advisorCommission?: number;
  advisorRate?: number;
  deliveryMethod?: 'delivery' | 'pickup' | 'pos';
  pickupBranchId?: number;
  stockDeducted?: boolean;
  couponCode?: string;
  paymentStatus?: 'paid' | 'credit_unpaid' | 'credit_partial' | 'credit_paid';
  creditAccountId?: string;
  cashPaidUsd?: number;
  creditAmountUsd?: number;
}

export interface Customer {
  phone: string;
  name: string;
  cedula?: string;
  email?: string;
  address: string;
  notes?: string;
  category?: 'regular' | 'vip' | 'wholesale';
  totalSpent: number;
  orderCount: number;
  lastOrderDate: number;
  orderIds: string[];
  createdAt?: number;
  creditLimit?: number | null;
  creditBlocked?: boolean;
  walletBalanceUsd?: number;
  creditAutoRemind?: boolean;
  creditNotes?: string;
  creditBalanceUsd?: number;
  creditOverdueCount?: number;
}

export interface Coupon {
  code: string;
  discountType: 'percentage' | 'fixed';
  value: number;
  active: boolean;
}

export interface UserAccount {
  id: string;
  name: string;
  username: string;
  password: string;
  role: 'admin' | 'seller';
  branchId?: number;
  assignedBranchId?: number;
  permissions?: string[];
  active: boolean;
  createdAt: number;
  commissionRate?: number;
}

export interface SalesAdvisor {
  id: string;
  name: string;
  phone?: string;
  branchId?: number;
  commissionRate?: number;
  active: boolean;
  createdAt: number;
}

export interface ActivityLog {
  id: string;
  userId: string;
  userName: string;
  userRole: string;
  action: 'login' | 'sale' | 'create_product' | 'update_product' | 'delete_product' | 'create_user' | 'update_settings' | 'other';
  details: string;
  timestamp: number;
}

export interface GeneralConfig {
  storeName: string;
  logoUrl: string;
  appIconUrl?: string;
  whatsappNumber: string;
  aboutUsText?: string;
  footerDescription?: string;
  contactEmail?: string;
  contactAddress?: string;
  contactGoogleMaps?: string;
  socialInstagram?: string;
  socialFacebook?: string;
  socialTwitter?: string;
  socialTiktok?: string;
  hideStoreName?: boolean;
  hideOutOfStock?: boolean;
  additionalAddresses?: { id: string, address: string, mapUrl: string }[];
  /** Mostrar botón flotante de WhatsApp en todas las páginas públicas */
  showWhatsappFloat?: boolean;
  /** Mensaje predeterminado al abrir el chat flotante de WhatsApp */
  whatsappFloatMessage?: string;
  /** Horario de atención visible en el footer */
  businessHours?: string;
  /** Ocultar el logo y nombre de la tienda en el footer */
  hideFooterBrand?: boolean;
  /** Permitir ventas sin stock / stock negativo en POS */
  allowNegativeStock?: boolean;
}

export interface ThemeConfig {
  primaryColor: string;
  navbarColor: string;
  navbarTextColor: string;
  darkMode: boolean;
  forceGlobalDarkMode?: boolean;
  fontFamily?: string;
}

export interface HeroSlide {
  id: string;
  image: string;
  mobileImage?: string;
  title: string;
  subtitle: string;
  buttonText?: string;
  link?: string;
  align: 'left' | 'center' | 'right';
  badgeText?: string;
  hideText?: boolean;
  hideButton?: boolean;
  glassEffect?: boolean;
}

export interface HeroConfig {
  homeHeroTitle?: string;
  homeHeroSubtitle?: string;
  homeHeroImage?: string;
  homeHeroAlign?: 'left' | 'center' | 'right';
  heroSlides?: HeroSlide[];
  homeHeroHeight?: 'compact' | 'medium' | 'full';
  homeHeroOverlayOpacity?: number;
  homeHeroGlassEffect?: boolean;
  homeFeature1Title?: string;
  homeFeature1Text?: string;
  homeFeature1Icon?: string;
  homeFeature2Title?: string;
  homeFeature2Text?: string;
  homeFeature2Icon?: string;
  homeFeature3Title?: string;
  homeFeature3Text?: string;
  homeFeature3Icon?: string;
  /** Modo solo imagen: oculta texto y botones en TODOS los slides del hero */
  heroSliderOnlyImages?: boolean;
  /** Visibilidad de secciones en la Home */
  showBestSellers?: boolean;
  showNewArrivals?: boolean;
  showSaleSection?: boolean;
  showCategoriesSection?: boolean;
  showFeaturesSection?: boolean;
}

export interface PromoConfig {
  homeBannerTitle?: string;
  homeBannerText?: string;
  homeBannerImage?: string;
  homeBannerButtonText?: string;
  homeBannerBadgeText?: string;
  homeBannerLink?: string;
}

export interface GiftBannerConfig {
  giftBannerTitle?: string;
  giftBannerDescription?: string;
  giftBannerImage?: string;
  giftBannerButtonText?: string;
  giftBannerWhatsApp?: string;
}

export type UserRole = 'admin' | 'seller' | null;

export interface StoreContextType {
  loading: boolean;
  isOffline: boolean;

  branches: Branch[];
  currentBranch: Branch | null;
  switchBranch: (branchId: number) => Promise<void>;
  saveBranch: (branch: Partial<Branch>) => Promise<void>;
  deleteBranch: (id: number) => Promise<void>;

  products: Product[];
  categories: Category[];
  cart: CartItem[];
  orders: Order[];
  customers: Customer[];
  settings: StoreSettings;
  coupons: Coupon[];
  wishlist: string[];
  userRole: UserRole;
  currentUser: UserAccount | null;
  exchangeRate: number;
  exchangeRateParalelo: number;
  exchangeRateEuro: number;
  activeExchangeRate: number;
  activeCurrencySymbol: string;
  login: (username: string, password: string) => Promise<boolean>;
  logout: () => void;
  addProduct: (product: Product) => Promise<any>;
  updateProduct: (product: Product) => Promise<any>;
  updateMultipleProducts: (products: Product[], onProgress?: (percent: number) => void) => Promise<void>;
  bulkUpdatePrices: (updates: Array<{ id: string | number; price: number; salePrice?: number; variants?: any[] }>) => Promise<void>;
  deleteProduct: (id: string) => Promise<void>;
  addCategory: (category: Category) => Promise<void>;
  updateCategory: (category: Category) => Promise<void>;
  deleteCategory: (id: string) => Promise<void>;
  addToCart: (product: Product, selectedOptions: Record<string, string>, quantity: number) => void;
  removeFromCart: (cartId: string) => void;
  updateCartQuantity: (cartId: string, delta: number) => void;
  clearCart: () => void;
  createOrder: (customerName: string, customerPhone: string, customerAddress: string, items?: CartItem[], total?: number, paymentMethod?: string, status?: 'pending' | 'completed' | 'cancelled', discount?: number, deliveryMethod?: 'delivery' | 'pickup' | 'pos', pickupBranchId?: number, sellerId?: string, sellerName?: string, sellerCommission?: number, commissionRate?: number, couponCode?: string, advisorId?: string, advisorName?: string, advisorCommission?: number, advisorRate?: number, customerCedula?: string, creditOptions?: { creditPlan?: CreditPlanInput; walletUsedUsd?: number }) => Promise<string>;
  updateOrder: (order: Order) => Promise<void>;
  deleteOrder: (id: string) => Promise<void>;
  updateCustomer: (customer: Customer) => Promise<void>;
  deleteCustomer: (phone: string) => Promise<void>;
  updateSettings: (newSettings: Partial<StoreSettings>) => Promise<void>;
  localDarkMode: boolean;
  toggleLocalDarkMode: () => void;
  resetStore: (options: string[], onProgress?: (msg: string) => void) => Promise<void>;
  addCoupon: (coupon: Coupon) => Promise<void>;
  toggleCoupon: (code: string) => Promise<void>;
  deleteCoupon: (code: string) => Promise<void>;
  toggleWishlist: (productId: string) => void;
  setWishlist: (wishlist: string[]) => void;
  clearWishlist: () => void;
  isCartOpen: boolean;
  setIsCartOpen: (isOpen: boolean) => void;
  isSearchOpen: boolean;
  setIsSearchOpen: (isOpen: boolean) => void;

  addUser: (user: UserAccount) => Promise<void>;
  updateUser: (user: UserAccount) => Promise<void>;
  deleteUser: (id: string) => void;
  logs: ActivityLog[];
  clearLogs: () => void;

  getProductHistory: (productId: string) => Promise<StockMovement[]>;
  adjustStock: (productId: string, type: 'entry' | 'exit' | 'adjustment' | 'sale', amount: number, reference: string, targetBranchId?: number) => Promise<void>;
  transferStock: (productId: string, toBranchId: number, amount: number, variantSku?: string, variantName?: string) => Promise<void>;
  getStockBreakdown: (productId: string) => Promise<{ branchId: number, branchName: string, stock: number }[]>;

  creditsSummary?: CreditsOverviewSummary | null;
  refreshStoreData: () => Promise<void>;
}

export interface AppNotification {
  id: string;
  title: string;
  body: string;
  image?: string;
  type: 'info' | 'success' | 'warning' | 'promo';
  timestamp: number;
}

export interface NotificationContextType {
  notifications: AppNotification[];
  addNotification: (notification: Omit<AppNotification, 'id' | 'timestamp'>) => void;
  removeNotification: (id: string) => void;
  permission: NotificationPermission;
  requestPermission: () => Promise<void>;
  subscribeToPush: (forceRenew?: boolean) => Promise<PushSubscription | null>;
  deferredPrompt: any;
  isIOS: boolean;
  isStandalone: boolean;
  installApp: () => void;
  showInstallModal: boolean;
  setShowInstallModal: (show: boolean) => void;
}

// ==========================================
// MÓDULO CRM WHATSAPP + AGENTE IA (v15)
// ==========================================

export type CrmTier = 'off' | 'whatsapp' | 'ai';
export type CrmMode = 'off' | 'notify' | 'copilot' | 'auto';

export interface CrmHybridSchedule {
  enabled: boolean;
  work_days: number[];
  start: string;
  end: string;
  work_mode: CrmMode;
  off_mode: CrmMode;
}

export interface CrmSettings {
  crm_tier: CrmTier;
  mode: CrmMode;
  effective_mode: CrmMode;
  wa_engine: 'baileys' | 'cloud_api';
  evolution_instance: string;
  evolution_status: string;
  proxy_label: string;
  ai_custom_instructions: string;
  ai_monthly_msg_limit: number;
  ai_monthly_msg_used: number;
  ai_trial_msgs_left: number;
  ai_cycle_reset_at: number;
  human_takeover_minutes: number;
  hybrid_schedule_json: string;
  owner_whatsapp: string;
  notify_order_pending: boolean;
  notify_order_completed: boolean;
  notify_order_cancelled: boolean;
  notify_pos_receipt: boolean;
  notify_stock_arrival: boolean;
  notify_owner_daily: boolean;
  campaigns_enabled: boolean;
  campaign_daily_limit: number;
}

export type CrmNotifyTemplateKey =
  | 'order_pending'
  | 'order_pending_remind'
  | 'order_completed_pickup'
  | 'order_completed_delivery'
  | 'order_completed_pos'
  | 'order_cancelled'
  | 'post_purchase'
  | 'waitlist_restock'
  | 'welcome_work'
  | 'welcome_offhours'
  | 'owner_dispatch'
  | 'owner_new_order'
  | 'capture_ack'
  | 'credit_originated'
  | 'credit_payment_receipt'
  | 'credit_paid_off'
  | 'credit_remind_pre'
  | 'credit_due_today'
  | 'credit_overdue';

export type CrmNotifyTemplates = Record<CrmNotifyTemplateKey, string>;

export type CrmRubricKey =
  | 'auto'
  | 'general'
  | 'ropa'
  | 'repuestos'
  | 'belleza'
  | 'joyeria'
  | 'tecnologia'
  | 'farmacia'
  | 'alimentos'
  | 'hogar';

export interface CrmNotifyConfig {
  payment_instructions: string;
  advisor_alias: string;
  chat_tone: 'warm' | 'direct' | 'formal';
  business_rubric?: CrmRubricKey;
  shipping_summary?: string;
  sticky_human_takeover: boolean;
  natural_splitting: boolean;
  skip_checkout_wa_redirect: boolean;
  new_order_owner_alert: boolean;
  send_receipt_png_completed: boolean;
  include_items_in_text: boolean;
  include_payment_in_pending: boolean;
  pending_reminder_enabled: boolean;
  pending_reminder_hours: number;
  post_purchase_enabled: boolean;
  post_purchase_hours: number;
  auto_welcome_enabled: boolean;
  welcome_cooldown_hours: number;
  low_stock_owner_alert: boolean;
  dispatch_owner_alert: boolean;
  quiet_hours_enabled: boolean;
  quiet_start: string;
  quiet_end: string;
  work_days: number[];
  work_start: string;
  work_end: string;
  templates: CrmNotifyTemplates;
}

export interface CrmStateResponse {
  ok: boolean;
  settings: CrmSettings;
  notify_config?: CrmNotifyConfig;
  notify_defaults?: CrmNotifyTemplates;
  unread_total: number;
  waiting_payment_count: number;
}

export interface CrmConversation {
  id: string;
  remote_jid: string;
  customer_phone: string;
  customer_name?: string | null;
  unread_count: number;
  status: 'bot' | 'human' | 'waiting_payment' | 'closed';
  silenced_until: number;
  assigned_user_id?: string | null;
  last_message?: string | null;
  last_message_at: number;
  last_customer_msg_at: number;
  ai_summary?: string | null;
  bot_draft?: string | null;
  crm_profile_json?: string | null;
  wa_optout: number;
  pending_captures?: number;
}

export interface CrmMessage {
  id: string;
  conversation_id: string;
  sender: 'customer' | 'bot' | 'agent';
  sender_user_id?: string | null;
  type: 'text' | 'image' | 'audio' | 'document' | 'sticker' | 'location';
  content?: string | null;
  media_url?: string | null;
  related_order_id?: string | null;
  wa_message_id?: string | null;
  status: 'pending' | 'sent' | 'delivered' | 'read' | 'failed';
  created_at: number;
}

export interface CrmOrderCapture {
  id: string;
  conversation_id: string;
  order_id?: string | null;
  credit_id?: string | null;
  image_path: string;
  customer_note?: string | null;
  extracted_meta_json?: string | null;
  review_status: 'pending_review' | 'approved_by_human' | 'rejected_by_human';
  reviewed_by?: string | null;
  created_at: number;
}

export interface CrmWaitlistItem {
  id: string;
  product_id: string;
  variant_id?: string | null;
  customer_phone: string;
  notified: number;
  notified_at?: number | null;
  created_at: number;
  product_title?: string | null;
  product_code?: string | null;
}

export interface CrmMissedSearch {
  query_text: string;
  reason: 'not_found' | 'out_of_stock';
  total: number;
  last_at: number;
}

export interface CrmCampaign {
  id: string;
  name: string;
  segment_type: string;
  segment_filter?: string | null;
  message_template: string;
  media_url?: string | null;
  coupon_code?: string | null;
  status: 'draft' | 'running' | 'paused' | 'completed' | 'cancelled';
  total_targets: number;
  sent_count: number;
  failed_count: number;
  replied_count: number;
  attributed_orders?: number;
  attributed_revenue?: number;
  created_by?: string | null;
  created_at: number;
}

export interface CrmCampaignPreview {
  ok: boolean;
  total_matched: number;
  warm_contacts: number;
  cold_contacts: number;
  excluded_optout: number;
  sample: Array<{ phone: string; name: string; warm: boolean }>;
}

// --- PLUGIN CUENTAS POR COBRAR / FIADOS VE ---
export type CreditRatePolicy = 'bcv' | 'euro_bcv' | 'paralelo';
export type CreditAccountStatus = 'active' | 'partial' | 'overdue' | 'paid' | 'cancelled';

export interface CreditsConfig {
  default_rate_policy: CreditRatePolicy;
  default_term_days: number;
  default_auto_remind: boolean;
  auto_dunning_enabled: boolean;
  notify_on_credit_created: boolean;
  notify_on_payment: boolean;
  remind_pre_days: number;
  remind_overdue_interval_days: number;
  allow_over_limit_admin: boolean;
  require_cedula: boolean;
  ticket_disclaimer: string;
}

export interface CreditPlanInput {
  downPaymentUsd?: number;
  downPaymentMethod?: string;
  downPaymentBank?: string;
  downPaymentCurrency?: 'USD' | 'VES';
  downPaymentNative?: number;
  downPaymentRate?: number;
  downPaymentRef?: string;
  creditType?: 'open_account' | 'installments' | 'layaway';
  ratePolicy?: CreditRatePolicy;
  originationRate?: number;
  dueAt?: number | null;
  autoRemind?: boolean;
  overrideLimit?: boolean;
  walletUsedUsd?: number;
  cashOnly?: boolean;
  notes?: string;
  installments?: Array<{ installmentNo?: number; dueDate: number; amountUsd: number }>;
}

export interface CreditInstallment {
  id: string;
  credit_id: string;
  installment_no: number;
  due_date: number;
  amount_due_usd: number;
  paid_usd: number;
  status: 'pending' | 'partial' | 'paid' | 'overdue';
  paid_at?: number | null;
}

export interface CreditAccount {
  id: string;
  code: string;
  order_id?: string | null;
  branch_id: number;
  customer_phone: string;
  phone_canon10: string;
  customer_name: string;
  credit_type: 'open_account' | 'installments' | 'layaway';
  currency_anchor: 'usd' | 'eur' | 'ves_fixed';
  rate_policy: CreditRatePolicy;
  origination_rate: number;
  principal_usd: number;
  down_payment_usd: number;
  financed_amount_usd: number;
  total_paid_usd: number;
  discount_usd: number;
  balance_usd: number;
  status: CreditAccountStatus;
  issued_at: number;
  due_at?: number | null;
  paid_at?: number | null;
  last_payment_at?: number | null;
  auto_remind: number;
  seller_id?: string | null;
  seller_name?: string | null;
  notes?: string | null;
  installments?: CreditInstallment[];
}

export interface CreditLedgerEntry {
  id: string;
  receipt_code?: string | null;
  credit_id?: string | null;
  customer_phone: string;
  phone_canon10: string;
  branch_id: number;
  entry_type: 'origination' | 'down_payment' | 'payment' | 'early_discount' | 'order_adjustment' | 'credit_note' | 'overpayment_credit' | 'wallet_redemption' | 'opening_balance' | 'reversal';
  direction: 'debit' | 'credit' | 'wallet_in' | 'wallet_out';
  amount_usd: number;
  balance_after_usd: number;
  wallet_after_usd: number;
  payment_method?: string | null;
  bank_name?: string | null;
  currency_paid: string;
  amount_native: number;
  exchange_rate_used: number;
  rate_mode?: string | null;
  reference_code?: string | null;
  receipt_image_url?: string | null;
  reversed_entry_id?: string | null;
  batch_group_id?: string | null;
  idempotency_key?: string | null;
  is_reversed?: boolean;
  customer_name?: string;
  credit_code?: string | null;
  created_by_id: string;
  created_by_name: string;
  notes?: string | null;
  created_at: number;
}

export interface CreditCustomerRow {
  phoneCanon10: string;
  customerPhone: string;
  customerName: string;
  customerCedula?: string;
  balanceUsd: number;
  overdueUsd: number;
  walletBalanceUsd: number;
  openCount: number;
  overdueCount: number;
  totalAccounts: number;
  nextDueAt?: number | null;
  lastActivityAt: number;
  ratePolicy: CreditRatePolicy;
  creditLimit?: number | null;
  creditBlocked: boolean;
  autoRemind: boolean;
  creditNotes?: string;
}

export interface CreditsOverviewSummary {
  openDebtUsd: number;
  overdueCount: number;
  pendingCapturesCount: number;
  config?: CreditsConfig;
}
