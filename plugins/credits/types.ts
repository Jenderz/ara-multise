import type { StoreSettings, CreditRatePolicy, CreditAccountStatus, CreditAccount, CreditInstallment, CreditLedgerEntry, CreditCustomerRow, CreditPlanInput, CreditsConfig, CreditsOverviewSummary } from '../../types';

export type {
  CreditRatePolicy,
  CreditAccountStatus,
  CreditAccount,
  CreditInstallment,
  CreditLedgerEntry,
  CreditCustomerRow,
  CreditPlanInput,
  CreditsConfig,
  CreditsOverviewSummary,
};

export const isCreditsPluginEnabled = (settings?: Partial<StoreSettings> | null): boolean => {
  const val: any = settings?.plugin_credits_enabled;
  return val === true || val === 'true' || val === 1 || val === '1';
};

export const VE_BANKS: string[] = [
  'Banesco',
  'Banco de Venezuela (BDV)',
  'Mercantil',
  'BBVA Provincial',
  'BNC (Nacional de Crédito)',
  'Bancamiga',
  'Banplus',
  'Banco Plaza',
  'Exterior',
  'Banesco Panamá',
  'Facebank',
  'Zelle',
  'Binance Pay / USDT',
  'Efectivo / Caja',
  'Otro',
];

export const RATE_POLICY_LABELS: Record<CreditRatePolicy, string> = {
  bcv: 'BCV ($)',
  euro_bcv: 'Euro BCV (€)',
  paralelo: 'Binance P2P',
};

export const CREDIT_STATUS_META: Record<CreditAccountStatus, { label: string; badgeClass: string }> = {
  active: { label: 'Vigente', badgeClass: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300' },
  partial: { label: 'Abonada', badgeClass: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300' },
  overdue: { label: 'Vencida', badgeClass: 'bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300' },
  paid: { label: 'Saldada', badgeClass: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' },
  cancelled: { label: 'Anulada', badgeClass: 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400' },
};

export const CREDIT_ENTRY_LABELS: Record<string, string> = {
  origination: 'Venta fiada',
  opening_balance: 'Saldo de cuaderno',
  down_payment: 'Inicial en caja',
  payment: 'Abono',
  early_discount: 'Descuento pronto pago',
  order_adjustment: 'Ajuste de pedido',
  credit_note: 'Nota de crédito',
  overpayment_credit: 'Saldo a favor',
  wallet_redemption: 'Uso saldo a favor',
  reversal: 'Reverso contable',
};

export const resolveRateByPolicy = (
  policy: CreditRatePolicy | string | undefined,
  rates: { bcv?: number; euro?: number; paralelo?: number; active?: number }
): number => {
  if (policy === 'euro_bcv' && Number(rates.euro) > 0) return Number(rates.euro);
  if (policy === 'paralelo' && Number(rates.paralelo) > 0) return Number(rates.paralelo);
  if (Number(rates.bcv) > 0) return Number(rates.bcv);
  return Number(rates.active || rates.paralelo || rates.euro || 0);
};

export const fmtUsd = (val: number | string | undefined | null): string => {
  const n = Number(val || 0);
  return `$${n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
};

export const fmtBs = (usdVal: number, rate: number): string => {
  if (!rate || rate <= 0) return '';
  const bs = usdVal * rate;
  return `Bs ${bs.toLocaleString('es-VE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
};

export const hasCreditPerm = (user: any, perm: 'credits_view' | 'credits_issue' | 'credits_collect' | 'credits_manage'): boolean => {
  if (!user) return false;
  if (user.role === 'admin' || user.role === 'master') return true;
  const perms: string[] = Array.isArray(user.permissions) ? user.permissions : [];
  if (perms.includes('all')) return true;
  if (perms.includes('credits_manage')) return true;
  if (perm === 'credits_view') {
    return perms.some(p => ['credits_view', 'credits_issue', 'credits_collect', 'credits_manage'].includes(p));
  }
  return perms.includes(perm);
};

export const buildIdempotencyKey = (prefix: string): string => {
  return `${prefix}_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
};
