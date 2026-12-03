import React, { useCallback, useEffect, useMemo, useState } from 'react';
import * as XLSX from 'xlsx';
import {
  BookOpen, Search, Plus, DollarSign, MessageCircle, Printer, AlertTriangle,
  Wallet, RefreshCw, ShieldAlert, CheckCircle2, XCircle, RotateCcw, Calendar,
  Download, Settings as SettingsIcon, FileSpreadsheet, UserCheck, Lock, Unlock,
  Image as ImageIcon, ChevronRight, ArrowLeft, Bell, ShoppingBag
} from 'lucide-react';
import { api } from '../../services/api';
import { useStore } from '../../context/StoreContext';
import { useNotification } from '../../context/NotificationContext';
import { Card } from '../UIComponents';
import {
  CREDIT_ENTRY_LABELS,
  CREDIT_STATUS_META,
  CreditAccount,
  CreditCustomerRow,
  CreditLedgerEntry,
  CreditRatePolicy,
  CreditsConfig,
  ManualCreditModal,
  QuickPaymentModal,
  CreditReceiptModal,
  RATE_POLICY_LABELS,
  fmtBs,
  fmtUsd,
  hasCreditPerm,
  resolveRateByPolicy,
} from '../../plugins/credits';

type CreditsTab = 'libreta' | 'captures' | 'arqueo' | 'config';

export const CreditsModule: React.FC<{ onOpenPos?: () => void }> = ({ onOpenPos }) => {
  const {
    settings, updateSettings, currentUser, currentBranch, branches,
    exchangeRate, exchangeRateEuro, exchangeRateParalelo, activeExchangeRate,
    refreshStoreData,
  } = useStore();
  const { addNotification } = useNotification();

  const canIssue = hasCreditPerm(currentUser, 'credits_issue');
  const canCollect = hasCreditPerm(currentUser, 'credits_collect');
  const canManage = hasCreditPerm(currentUser, 'credits_manage');

  const [tab, setTab] = useState<CreditsTab>('libreta');
  const [filter, setFilter] = useState<'debtors' | 'overdue' | 'wallet' | 'blocked' | 'paid' | 'all'>('debtors');
  const [search, setSearch] = useState('');
  const [loading, setLoading] = useState(true);
  const [kpis, setKpis] = useState<any>({});
  const [rows, setRows] = useState<CreditCustomerRow[]>([]);
  const [serverRates, setServerRates] = useState<any>(null);
  const [creditConfig, setCreditConfig] = useState<CreditsConfig | null>(settings?.credits_config || null);

  // Captures pendientes CRM
  const [captures, setCaptures] = useState<any[]>([]);
  const [zoomImage, setZoomImage] = useState<string | null>(null);

  // Arqueo de cobros
  const todayStr = new Date().toISOString().split('T')[0];
  const monthAgoStr = new Date(Date.now() - 30 * 86400000).toISOString().split('T')[0];
  const [colStartDate, setColStartDate] = useState(monthAgoStr);
  const [colEndDate, setColEndDate] = useState(todayStr);
  const [colMethod, setColMethod] = useState('all');
  const [colData, setColData] = useState<{ entries: CreditLedgerEntry[]; netTotalUsd: number; totalCashVes: number; byMethod: Record<string, number> } | null>(null);
  const [loadingCol, setLoadingCol] = useState(false);

  // Modales principales
  const [showManualModal, setShowManualModal] = useState(false);
  const [payModalState, setPayModalState] = useState<{
    open: boolean;
    phone: string;
    name: string;
    debt: number;
    accounts?: CreditAccount[];
    creditId?: string | null;
    captureId?: string | null;
    receiptImageUrl?: string | null;
  }>({ open: false, phone: '', name: '', debt: 0 });
  const [receiptModalState, setReceiptModalState] = useState<{
    open: boolean;
    mode: 'receipt' | 'statement';
    receiptCode?: string;
    customerPhone?: string;
    customerName?: string;
  }>({ open: false, mode: 'receipt' });

  // Drawer detalle del cliente (Libreta completa)
  const [selectedRow, setSelectedRow] = useState<CreditCustomerRow | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [detailAccounts, setDetailAccounts] = useState<CreditAccount[]>([]);
  const [detailLedger, setDetailLedger] = useState<CreditLedgerEntry[]>([]);
  const [detailCustomer, setDetailCustomer] = useState<any>(null);
  const [detailDebtUsd, setDetailDebtUsd] = useState(0);
  const [drawerSubTab, setDrawerSubTab] = useState<'accounts' | 'ledger' | 'profile'>('accounts');

  // Estado perfil / wallet en drawer
  const [profLimit, setProfLimit] = useState('');
  const [profBlocked, setProfBlocked] = useState(false);
  const [profAutoRemind, setProfAutoRemind] = useState(false);
  const [profApplyAllOpen, setProfApplyAllOpen] = useState(true);
  const [profNotes, setProfNotes] = useState('');
  const [savingProfile, setSavingProfile] = useState(false);
  const [walletTopupAmt, setWalletTopupAmt] = useState('');
  const [walletTopupNote, setWalletTopupNote] = useState('');
  const [savingWallet, setSavingWallet] = useState(false);

  // Config tab local
  const [cfgDraft, setCfgDraft] = useState<CreditsConfig | null>(null);
  const [savingCfg, setSavingCfg] = useState(false);

  const ratesMap = useMemo(
    () => ({
      bcv: exchangeRate || Number(serverRates?.bcv || 0),
      euro: exchangeRateEuro || Number(serverRates?.euro || 0),
      paralelo: exchangeRateParalelo || Number(serverRates?.paralelo || 0),
      active: activeExchangeRate || Number(serverRates?.bcv || 0),
    }),
    [exchangeRate, exchangeRateEuro, exchangeRateParalelo, activeExchangeRate, serverRates]
  );

  const loadSummary = useCallback(async () => {
    setLoading(true);
    try {
      const res = await api.creditsGetSummary(filter, search, currentBranch?.id);
      if (res?.ok) {
        setKpis(res.kpis || {});
        setRows(res.customers || []);
        if (res.rates) setServerRates(res.rates);
        if (res.config) {
          setCreditConfig(res.config);
          setCfgDraft(prev => prev || res.config);
        }
      }
    } catch (e: any) {
      addNotification({ title: 'Error cargando libreta', body: e?.message || 'Error de conexión', type: 'warning' });
    } finally {
      setLoading(false);
    }
  }, [filter, search, currentBranch?.id]);

  const loadCaptures = useCallback(async () => {
    if (!canCollect) return;
    try {
      const res = await api.creditsGetPendingCaptures();
      if (res?.ok) setCaptures(res.captures || []);
    } catch {
    }
  }, [canCollect]);

  const loadCollections = useCallback(async () => {
    setLoadingCol(true);
    try {
      const res = await api.creditsGetCollections(colStartDate, colEndDate, currentBranch?.id, colMethod);
      if (res?.ok) {
        setColData({
          entries: res.entries || [],
          netTotalUsd: Number(res.netTotalUsd || 0),
          totalCashVes: Number(res.totalCashVes || 0),
          byMethod: res.byMethod || {},
        });
      }
    } catch (e: any) {
      addNotification({ title: 'Error cargando arqueo', body: e?.message || 'No se pudo cargar', type: 'warning' });
    } finally {
      setLoadingCol(false);
    }
  }, [colStartDate, colEndDate, currentBranch?.id, colMethod]);

  const loadCustomerDetail = useCallback(async (phone: string) => {
    setDetailLoading(true);
    try {
      const res = await api.creditsGetCustomerLedger(phone);
      if (res?.ok) {
        setDetailAccounts(res.accounts || []);
        setDetailLedger(res.ledger || []);
        setDetailCustomer(res.customer || null);
        setDetailDebtUsd(Number(res.balance_usd || 0));
        setProfLimit(res.customer?.creditLimit !== null && res.customer?.creditLimit !== undefined ? String(res.customer.creditLimit) : '');
        setProfBlocked(Boolean(res.customer?.creditBlocked));
        setProfAutoRemind(Boolean(res.customer?.creditAutoRemind));
        setProfNotes(res.customer?.creditNotes || '');
      }
    } catch (e: any) {
      addNotification({ title: 'Error', body: e?.message || 'No se pudo abrir la libreta del cliente.', type: 'warning' });
    } finally {
      setDetailLoading(false);
    }
  }, []);

  useEffect(() => {
    loadSummary();
  }, [loadSummary]);

  useEffect(() => {
    if (tab === 'captures') loadCaptures();
    if (tab === 'arqueo') loadCollections();
  }, [tab, loadCaptures, loadCollections]);

  useEffect(() => {
    const handler = () => {
      loadSummary();
      if (tab === 'captures') loadCaptures();
      if (tab === 'arqueo') loadCollections();
      if (selectedRow) loadCustomerDetail(selectedRow.customerPhone);
    };
    window.addEventListener('ara:credits_updated', handler);
    return () => window.removeEventListener('ara:credits_updated', handler);
  }, [loadSummary, loadCaptures, loadCollections, selectedRow, tab, loadCustomerDetail]);

  const openCustomerDrawer = (r: CreditCustomerRow) => {
    setSelectedRow(r);
    setDrawerSubTab('accounts');
    loadCustomerDetail(r.customerPhone);
  };

  const handleQuickRemind = async (phone: string, name: string, debtUsd: number) => {
    try {
      const crmOn = settings?.plugin_crm_enabled === true || (settings?.plugin_crm_enabled as any) === 'true';
      const res = await api.creditsSendReminder({ customer_phone: phone, send_via_crm: crmOn });
      if (res?.crm_queued) {
        addNotification({ title: 'Recordatorio enviado por CRM', body: `Se programó aviso para ${name} por WhatsApp.`, type: 'success' });
      } else {
        const cleanDigits = String(res?.wa_phone || phone).replace(/\D+/g, '');
        const msg = res?.message || `Hola ${name}, tienes un saldo pendiente en ${settings?.storeName || 'nuestra tienda'} de ${fmtUsd(debtUsd)}.`;
        window.open(`https://wa.me/${cleanDigits}?text=${encodeURIComponent(msg)}`, '_blank', 'noopener,noreferrer');
      }
    } catch (e: any) {
      addNotification({ title: 'Error al recordar', body: e?.message || 'No se pudo generar el aviso.', type: 'warning' });
    }
  };

  const handleToggleAccountRemind = async (acc: CreditAccount) => {
    try {
      const next = !acc.auto_remind;
      await api.creditsToggleAccountRemind(acc.id, next);
      setDetailAccounts(prev => prev.map(a => a.id === acc.id ? { ...a, auto_remind: next ? 1 : 0 } : a));
      addNotification({ title: 'Preferencia guardada', body: next ? 'Recordatorios automáticos activados en esta cuenta.' : 'Recordatorios pausados en esta cuenta.', type: 'info' });
    } catch (e: any) {
      addNotification({ title: 'Error', body: e?.message || 'No se pudo actualizar.', type: 'warning' });
    }
  };

  const handleReverseEntry = async (entry: CreditLedgerEntry) => {
    if (!canManage) return;
    const label = entry.receipt_code || entry.id;
    const reason = window.prompt(`Motivo para reversar ${label} (${fmtUsd(entry.amount_usd)}):`);
    if (!reason || reason.trim().length < 4) {
      if (reason !== null) addNotification({ title: 'Motivo requerido', body: 'Indica al menos 4 caracteres.', type: 'warning' });
      return;
    }
    try {
      const payload = entry.receipt_code
        ? { receipt_code: entry.receipt_code, reason: reason.trim() }
        : { entry_id: entry.id, reason: reason.trim() };
      await api.creditsReverseEntry(payload);
      addNotification({ title: 'Reverso aplicado', body: 'El saldo fue recalculado con registro en historial.', type: 'success' });
      window.dispatchEvent(new CustomEvent('ara:credits_updated'));
    } catch (e: any) {
      addNotification({ title: 'No se pudo reversar', body: e?.message || 'Error', type: 'warning' });
    }
  };

  const handleSaveProfile = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!selectedRow || !canManage) return;
    setSavingProfile(true);
    try {
      await api.creditsSaveProfile({
        customer_phone: selectedRow.customerPhone,
        customer_name: selectedRow.customerName,
        credit_limit: profLimit.trim() !== '' ? parseFloat(profLimit) : null,
        credit_blocked: profBlocked,
        credit_auto_remind: profAutoRemind,
        apply_remind_to_open: profApplyAllOpen,
        credit_notes: profNotes.trim(),
      });
      addNotification({ title: 'Perfil Crediticio Guardado', body: `Límites de ${selectedRow.customerName} actualizados.`, type: 'success' });
      window.dispatchEvent(new CustomEvent('ara:credits_updated'));
    } catch (e: any) {
      addNotification({ title: 'Error', body: e?.message || 'No se pudo guardar.', type: 'warning' });
    } finally {
      setSavingProfile(false);
    }
  };

  const handleAddWalletTopup = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!selectedRow) return;
    const amt = parseFloat(walletTopupAmt) || 0;
    if (amt <= 0.009) return;
    setSavingWallet(true);
    try {
      await api.creditsAddWallet({
        customer_phone: selectedRow.customerPhone,
        customer_name: selectedRow.customerName,
        amount_usd: amt,
        notes: walletTopupNote.trim() || 'Saldo a favor acreditado manualmente',
      });
      setWalletTopupAmt('');
      setWalletTopupNote('');
      addNotification({ title: 'Saldo a Favor Acreditado', body: `+${fmtUsd(amt)} sumado al monedero del cliente.`, type: 'success' });
      window.dispatchEvent(new CustomEvent('ara:credits_updated'));
    } catch (e: any) {
      addNotification({ title: 'Error', body: e?.message || 'No se pudo acreditar.', type: 'warning' });
    } finally {
      setSavingWallet(false);
    }
  };

  const handleRejectCapture = async (cap: any) => {
    try {
      await api.crmReviewCapture({
        capture_id: cap.id,
        decision: 'rejected_by_human',
        conversation_id: cap.conversation_id,
      });
      addNotification({ title: 'Capture descartado', body: 'Se marcó como rechazado en el CRM.', type: 'info' });
      loadCaptures();
      loadSummary();
    } catch (e: any) {
      addNotification({ title: 'Error', body: e?.message || 'No se pudo rechazar.', type: 'warning' });
    }
  };

  const handleSaveConfig = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!cfgDraft || !canManage) return;
    setSavingCfg(true);
    try {
      const res = await api.creditsSaveConfig(cfgDraft);
      if (res?.ok && res.config) {
        setCreditConfig(res.config);
        setCfgDraft(res.config);
        await updateSettings({ credits_config: res.config } as any);
        addNotification({ title: 'Configuración Guardada', body: 'Reglas de Cuentas por Cobrar actualizadas.', type: 'success' });
      }
    } catch (e: any) {
      addNotification({ title: 'Error', body: e?.message || 'No se pudo guardar.', type: 'warning' });
    } finally {
      setSavingCfg(false);
    }
  };

  const handleExportArqueoExcel = () => {
    if (!colData?.entries?.length) return;
    const rowsExport = colData.entries.map(e => ({
      Fecha: new Date(Number(e.created_at)).toLocaleString('es-VE'),
      Recibo: e.receipt_code || '',
      Cuenta: e.credit_code || '',
      Cliente: e.customer_name || e.customer_phone,
      Telefono: e.customer_phone,
      Tipo: CREDIT_ENTRY_LABELS[e.entry_type] || e.entry_type,
      Metodo: e.payment_method || '',
      Banco: e.bank_name || '',
      Referencia: e.reference_code || '',
      Moneda: e.currency_paid,
      Monto_USD: Number(e.amount_usd || 0),
      Monto_Nativo: Number(e.amount_native || 0),
      Tasa: Number(e.exchange_rate_used || 0),
      Cajero: e.created_by_name,
      Notas: e.notes || '',
      Reversado: e.is_reversed ? 'SI' : 'NO',
    }));
    const ws = XLSX.utils.json_to_sheet(rowsExport);
    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, 'Arqueo_Creditos');
    XLSX.writeFile(wb, `Arqueo_Cobros_${colStartDate}_a_${colEndDate}.xlsx`);
  };

  const mainRate = resolveRateByPolicy(creditConfig?.default_rate_policy || 'bcv', ratesMap);

  return (
    <div className="space-y-5 animate-fade-in">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-black text-ios-text dark:text-white tracking-tight">
            Cuentas por Cobrar
          </h1>
          <div className="flex flex-wrap items-center gap-x-3 gap-y-1 mt-1 text-xs text-gray-500 dark:text-gray-400">
            <span>Control de fiados, cuotas y abonos</span>
            {ratesMap.bcv > 0 && <span className="font-mono font-semibold text-gray-600 dark:text-gray-300">BCV Bs {ratesMap.bcv.toFixed(2)}</span>}
            {ratesMap.euro > 0 && <span className="font-mono font-semibold text-gray-600 dark:text-gray-300">EUR Bs {ratesMap.euro.toFixed(2)}</span>}
            {ratesMap.paralelo > 0 && <span className="font-mono font-semibold text-gray-600 dark:text-gray-300">P2P Bs {ratesMap.paralelo.toFixed(2)}</span>}
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() => { loadSummary(); refreshStoreData(); }}
            className="p-2.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-white/5 transition-all"
            title="Actualizar"
          >
            <RefreshCw size={16} className={loading ? 'animate-spin' : ''} />
          </button>
          {canIssue && (
            <>
              <button
                type="button"
                onClick={() => setShowManualModal(true)}
                title="Registrar deuda anterior o cargo sin descontar inventario"
                className="px-3.5 py-2.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-white/5 text-xs font-bold flex items-center gap-1.5 transition-all"
              >
                <Plus size={15} /> Saldo manual
              </button>
              {onOpenPos && (
                <button
                  type="button"
                  onClick={onOpenPos}
                  className="px-4 py-2.5 rounded-xl bg-ios-blue hover:brightness-110 text-white text-sm font-bold shadow-sm flex items-center gap-1.5 transition-all active:scale-95"
                >
                  <ShoppingBag size={15} /> Fiar en POS
                </button>
              )}
            </>
          )}
        </div>
      </div>

      {/* KPIs */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div className="bg-white dark:bg-zinc-900 rounded-2xl p-4 border border-gray-100 dark:border-white/5 shadow-sm">
          <div className="text-[11px] font-bold uppercase tracking-wider text-gray-400">Por cobrar</div>
          <div className="text-2xl font-black text-gray-900 dark:text-white mt-1 tabular-nums">{fmtUsd(kpis.totalReceivableUsd)}</div>
          <div className="text-[11px] text-gray-500 mt-0.5 tabular-nums">
            {mainRate > 0 ? `${fmtBs(kpis.totalReceivableUsd || 0, mainRate)} · ` : ''}{kpis.openAccountsCount || 0} abiertas
          </div>
        </div>

        <div className="bg-white dark:bg-zinc-900 rounded-2xl p-4 border border-gray-100 dark:border-white/5 shadow-sm">
          <div className="text-[11px] font-bold uppercase tracking-wider text-gray-400">Vencido</div>
          <div className={`text-2xl font-black mt-1 tabular-nums ${(kpis.totalOverdueUsd || 0) > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-900 dark:text-white'}`}>
            {fmtUsd(kpis.totalOverdueUsd)}
          </div>
          <div className="text-[11px] text-gray-500 mt-0.5">
            {kpis.overdueAccountsCount || 0} vencidas · {kpis.dueTodayOrPastCount || 0} para hoy
          </div>
        </div>

        <div className="bg-white dark:bg-zinc-900 rounded-2xl p-4 border border-gray-100 dark:border-white/5 shadow-sm">
          <div className="text-[11px] font-bold uppercase tracking-wider text-gray-400">Cobrado hoy</div>
          <div className="text-2xl font-black text-emerald-600 dark:text-emerald-400 mt-1 tabular-nums">{fmtUsd(kpis.collectedTodayUsd)}</div>
          <div className="text-[11px] text-gray-500 mt-0.5 tabular-nums">
            Mes: <span className="font-semibold text-gray-700 dark:text-gray-300">{fmtUsd(kpis.collectedMonthUsd)}</span>
          </div>
        </div>

        <div className="bg-white dark:bg-zinc-900 rounded-2xl p-4 border border-gray-100 dark:border-white/5 shadow-sm">
          <div className="text-[11px] font-bold uppercase tracking-wider text-gray-400">Saldo a favor</div>
          <div className="text-2xl font-black text-gray-900 dark:text-white mt-1 tabular-nums">{fmtUsd(kpis.totalWalletUsd)}</div>
          <div className="text-[11px] text-gray-500 mt-0.5">
            {(kpis.pendingCapturesCount || 0) > 0 ? (
              <button onClick={() => setTab('captures')} className="text-ios-blue font-semibold hover:underline">
                {kpis.pendingCapturesCount} comprobante(s) por revisar
              </button>
            ) : 'Sin comprobantes pendientes'}
          </div>
        </div>
      </div>

      {/* Navigation Tabs (iOS Segmented Control) */}
      <div className="inline-flex flex-wrap items-center gap-1 bg-gray-100 dark:bg-white/10 p-1 rounded-xl">
        {[
          { id: 'libreta', label: 'Clientes', icon: BookOpen },
          { id: 'captures', label: `Comprobantes${(kpis.pendingCapturesCount || 0) > 0 ? ` (${kpis.pendingCapturesCount})` : ''}`, icon: ImageIcon, show: canCollect },
          { id: 'arqueo', label: 'Arqueo', icon: FileSpreadsheet },
          { id: 'config', label: 'Ajustes', icon: SettingsIcon, show: canManage },
        ]
          .filter(t => t.show !== false)
          .map(t => {
            const Icon = t.icon;
            const active = tab === t.id;
            return (
              <button
                key={t.id}
                onClick={() => setTab(t.id as CreditsTab)}
                className={`px-3.5 py-2 rounded-lg text-xs font-bold flex items-center gap-1.5 transition-all ${
                  active
                    ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-sm'
                    : 'text-gray-600 dark:text-gray-300 hover:text-gray-900 dark:hover:text-white'
                }`}
              >
                <Icon size={14} /> {t.label}
              </button>
            );
          })}
      </div>

      {/* TAB 1: CLIENTES */}
      {tab === 'libreta' && (
        <div className="space-y-4">
          <div className="flex flex-col md:flex-row gap-3 justify-between">
            <div className="relative flex-1 max-w-md">
              <Search size={15} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400" />
              <input
                type="text"
                value={search}
                onChange={e => setSearch(e.target.value)}
                placeholder="Buscar por nombre, teléfono o cédula..."
                className="w-full pl-9 pr-4 py-2 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-sm dark:text-white outline-none focus:border-ios-blue transition-colors"
              />
            </div>

            <div className="flex flex-wrap gap-1.5">
              {[
                { id: 'debtors', label: 'Con deuda' },
                { id: 'overdue', label: 'Vencidos' },
                { id: 'wallet', label: 'A favor' },
                { id: 'blocked', label: 'Bloqueados' },
                { id: 'paid', label: 'Saldados' },
                { id: 'all', label: 'Todos' },
              ].map(f => (
                <button
                  key={f.id}
                  onClick={() => setFilter(f.id as any)}
                  className={`px-3 py-1.5 rounded-lg text-xs font-bold transition-all ${
                    filter === f.id
                      ? 'bg-zinc-900 text-white dark:bg-white dark:text-black'
                      : 'bg-white dark:bg-zinc-900 text-gray-600 dark:text-gray-300 border border-gray-200 dark:border-white/10 hover:bg-gray-50 dark:hover:bg-white/5'
                  }`}
                >
                  {f.label}
                </button>
              ))}
            </div>
          </div>

          <Card className="overflow-hidden border border-gray-100 dark:border-white/5">
            {loading ? (
              <div className="p-10 text-center text-sm text-gray-400">Cargando clientes...</div>
            ) : rows.length === 0 ? (
              <div className="p-12 text-center space-y-1.5">
                <p className="text-sm font-bold text-gray-700 dark:text-gray-200">Sin registros en esta vista</p>
                <p className="text-xs text-gray-400">Registra una venta fiada desde el POS o anota un saldo manual anterior.</p>
              </div>
            ) : (
              <div className="divide-y divide-gray-100 dark:divide-white/5">
                {rows.map(r => {
                  const rowRate = resolveRateByPolicy(r.ratePolicy, ratesMap);
                  return (
                    <div
                      key={r.phoneCanon10}
                      onClick={() => openCustomerDrawer(r)}
                      className="p-3.5 sm:px-4 hover:bg-gray-50/80 dark:hover:bg-white/[0.03] transition-colors flex flex-col sm:flex-row sm:items-center justify-between gap-3 cursor-pointer"
                    >
                      <div className="flex items-center gap-3 min-w-0">
                        <div className="relative w-10 h-10 rounded-full bg-gray-100 dark:bg-white/10 text-gray-700 dark:text-gray-200 flex items-center justify-center font-bold text-sm shrink-0">
                          {r.customerName.charAt(0).toUpperCase()}
                          {r.overdueCount > 0 && (
                            <span className="absolute -top-0.5 -right-0.5 w-2.5 h-2.5 rounded-full bg-rose-500 ring-2 ring-white dark:ring-zinc-900" />
                          )}
                        </div>
                        <div className="min-w-0">
                          <div className="flex items-center gap-2 flex-wrap">
                            <span className="font-bold text-sm text-gray-900 dark:text-white truncate">{r.customerName}</span>
                            {r.creditBlocked && <span className="px-1.5 py-0.5 rounded bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300 text-[10px] font-bold">Bloqueado</span>}
                            {r.overdueCount > 0 && <span className="px-1.5 py-0.5 rounded bg-rose-50 text-rose-600 dark:bg-rose-900/30 dark:text-rose-300 text-[10px] font-bold">{r.overdueCount} vencida(s)</span>}
                            {r.walletBalanceUsd > 0.009 && (
                              <span className="px-1.5 py-0.5 rounded bg-blue-50 text-ios-blue dark:bg-blue-900/30 dark:text-blue-300 text-[10px] font-bold tabular-nums">
                                A favor {fmtUsd(r.walletBalanceUsd)}
                              </span>
                            )}
                          </div>
                          <div className="text-xs text-gray-500 font-mono flex items-center gap-2 flex-wrap mt-0.5">
                            <span>{r.customerPhone}</span>
                            {r.customerCedula && <span>· {r.customerCedula}</span>}
                            {r.nextDueAt && r.balanceUsd > 0.009 && (
                              <span className="text-[11px] font-sans text-gray-400">
                                · Vence {new Date(r.nextDueAt).toLocaleDateString('es-VE')}
                              </span>
                            )}
                          </div>
                        </div>
                      </div>

                      <div className="flex items-center justify-between sm:justify-end gap-3 shrink-0" onClick={e => e.stopPropagation()}>
                        <div className="text-left sm:text-right tabular-nums">
                          <div className={`text-base font-black leading-none ${r.overdueUsd > 0 ? 'text-rose-600 dark:text-rose-400' : r.balanceUsd > 0 ? 'text-gray-900 dark:text-white' : 'text-emerald-600 dark:text-emerald-400'}`}>
                            {fmtUsd(r.balanceUsd)}
                          </div>
                          {rowRate > 0 && r.balanceUsd > 0.009 && (
                            <div className="text-[11px] text-gray-400 font-mono mt-0.5">{fmtBs(r.balanceUsd, rowRate)}</div>
                          )}
                        </div>

                        <div className="flex items-center gap-1.5">
                          {canCollect && r.balanceUsd > 0.009 && (
                            <>
                              <button
                                onClick={() => setPayModalState({ open: true, phone: r.customerPhone, name: r.customerName, debt: r.balanceUsd })}
                                className="px-3 py-1.5 rounded-lg bg-ios-blue hover:brightness-110 text-white text-xs font-bold flex items-center gap-1 transition-all"
                              >
                                Abonar
                              </button>
                              <button
                                onClick={() => handleQuickRemind(r.customerPhone, r.customerName, r.balanceUsd)}
                                className="p-2 rounded-lg bg-gray-100 hover:bg-gray-200 dark:bg-white/10 dark:hover:bg-white/15 text-gray-600 dark:text-gray-300 transition-colors"
                                title="Recordar por WhatsApp"
                              >
                                <MessageCircle size={14} />
                              </button>
                            </>
                          )}
                          <button
                            onClick={() => openCustomerDrawer(r)}
                            className="p-2 rounded-lg text-gray-400 hover:text-gray-700 dark:hover:text-white hover:bg-gray-100 dark:hover:bg-white/10 transition-colors"
                            title="Ver detalle"
                          >
                            <ChevronRight size={15} />
                          </button>
                        </div>
                      </div>
                    </div>
                  );
                })}
              </div>
            )}
          </Card>
        </div>
      )}

      {/* TAB 2: COMPROBANTES WHATSAPP */}
      {tab === 'captures' && canCollect && (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
          {captures.length === 0 ? (
            <Card className="col-span-full p-10 text-center text-sm text-gray-400">
              No hay comprobantes pendientes por revisar.
            </Card>
          ) : captures.map(cap => (
            <Card key={cap.id} className="p-4 space-y-3 border border-gray-100 dark:border-white/5">
              <div className="flex items-start gap-3">
                <img
                  src={cap.image_path}
                  alt="Comprobante de pago"
                  onClick={() => setZoomImage(cap.image_path)}
                  className="w-20 h-24 rounded-xl object-cover border border-gray-200 dark:border-white/10 cursor-zoom-in shrink-0"
                />
                <div className="min-w-0 flex-1 space-y-1">
                  <div className="font-bold text-sm text-gray-900 dark:text-white truncate">{cap.customer_name || cap.customer_phone}</div>
                  <div className="text-xs font-mono text-gray-500">{cap.customer_phone}</div>
                  <div className="text-xs tabular-nums">
                    Saldo: <strong className="text-rose-600 dark:text-rose-400">{fmtUsd(cap.customer_debt_usd || 0)}</strong>
                  </div>
                  {cap.customer_note && <p className="text-[11px] text-gray-500 line-clamp-2">&ldquo;{cap.customer_note}&rdquo;</p>}
                  <div className="text-[10px] text-gray-400">{new Date(Number(cap.created_at)).toLocaleString('es-VE')}</div>
                </div>
              </div>
              <div className="flex gap-2 pt-2 border-t border-gray-100 dark:border-white/5">
                <button
                  onClick={() => setPayModalState({
                    open: true,
                    phone: cap.customer_phone,
                    name: cap.customer_name || cap.customer_phone,
                    debt: Number(cap.customer_debt_usd || 0),
                    creditId: cap.credit_id || null,
                    captureId: cap.id,
                    receiptImageUrl: cap.image_path,
                  })}
                  className="flex-1 py-2 rounded-lg bg-ios-blue hover:brightness-110 text-white text-xs font-bold flex items-center justify-center gap-1"
                >
                  <CheckCircle2 size={14} /> Registrar abono
                </button>
                <button
                  onClick={() => handleRejectCapture(cap)}
                  className="px-3 py-2 rounded-lg bg-gray-100 hover:bg-gray-200 dark:bg-white/10 text-gray-600 dark:text-gray-300 text-xs font-bold flex items-center gap-1"
                >
                  <XCircle size={14} /> Descartar
                </button>
              </div>
            </Card>
          ))}
        </div>
      )}

      {/* TAB 3: ARQUEO DE COBROS */}
      {tab === 'arqueo' && (
        <div className="space-y-4">
          <Card className="p-4 flex flex-wrap items-end gap-3 border border-gray-100 dark:border-white/5">
            <div>
              <label className="block text-[10px] font-bold uppercase text-gray-400 mb-1">Desde</label>
              <input type="date" value={colStartDate} onChange={e => setColStartDate(e.target.value)} className="px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs font-bold dark:text-white" />
            </div>
            <div>
              <label className="block text-[10px] font-bold uppercase text-gray-400 mb-1">Hasta</label>
              <input type="date" value={colEndDate} onChange={e => setColEndDate(e.target.value)} className="px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs font-bold dark:text-white" />
            </div>
            <div>
              <label className="block text-[10px] font-bold uppercase text-gray-400 mb-1">Método</label>
              <input type="text" value={colMethod === 'all' ? '' : colMethod} onChange={e => setColMethod(e.target.value || 'all')} placeholder="Todos (ej: Pago Móvil)" className="px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white" />
            </div>
            <button onClick={loadCollections} className="px-4 py-2 rounded-xl bg-zinc-900 dark:bg-white text-white dark:text-black text-xs font-bold">
              {loadingCol ? 'Consultando...' : 'Filtrar'}
            </button>
            <button onClick={handleExportArqueoExcel} disabled={!colData?.entries?.length} className="px-4 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 dark:bg-white/10 text-gray-700 dark:text-gray-200 text-xs font-bold flex items-center gap-1.5 disabled:opacity-40 ml-auto">
              <Download size={14} /> Exportar Excel
            </button>
          </Card>

          {colData && (
            <>
              <div className="flex flex-wrap gap-2">
                <span className="px-3 py-1.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-bold text-gray-900 dark:text-white tabular-nums">
                  Cobrado neto: <span className="text-emerald-600 dark:text-emerald-400">{fmtUsd(colData.netTotalUsd)}</span>
                </span>
                {colData.totalCashVes > 0 && (
                  <span className="px-3 py-1.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-bold text-gray-700 dark:text-gray-200 tabular-nums">
                    En Bs: Bs {colData.totalCashVes.toLocaleString('es-VE', { minimumFractionDigits: 2 })}
                  </span>
                )}
                {(Object.entries(colData.byMethod || {}) as Array<[string, number]>).map(([pm, val]) => (
                  <span key={pm} className="px-3 py-1.5 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200/70 dark:border-white/10 text-xs font-semibold text-gray-600 dark:text-gray-300 tabular-nums">
                    {pm}: {fmtUsd(Number(val))}
                  </span>
                ))}
              </div>

              <Card className="overflow-x-auto border border-gray-100 dark:border-white/5">
                <table className="w-full text-left text-xs">
                  <thead className="bg-gray-50 dark:bg-white/5 text-[10px] uppercase text-gray-500">
                    <tr>
                      <th className="p-3">Fecha</th>
                      <th className="p-3">Recibo / Cuenta</th>
                      <th className="p-3">Cliente</th>
                      <th className="p-3">Tipo</th>
                      <th className="p-3">Método / Ref</th>
                      <th className="p-3 text-right">Monto</th>
                      <th className="p-3">Usuario</th>
                      <th className="p-3 text-right">Acciones</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-gray-100 dark:divide-white/5">
                    {colData.entries.map(e => (
                      <tr key={e.id} className={e.is_reversed ? 'opacity-50 line-through' : ''}>
                        <td className="p-3 whitespace-nowrap text-gray-500">{new Date(Number(e.created_at)).toLocaleString('es-VE')}</td>
                        <td className="p-3 font-mono font-bold text-gray-800 dark:text-white">
                          {e.receipt_code || '-'}
                          {e.credit_code && <span className="block text-[10px] text-gray-400 font-normal">{e.credit_code}</span>}
                        </td>
                        <td className="p-3 font-semibold text-gray-800 dark:text-white">{e.customer_name || e.customer_phone}</td>
                        <td className="p-3 text-gray-600 dark:text-gray-300">{CREDIT_ENTRY_LABELS[e.entry_type] || e.entry_type}</td>
                        <td className="p-3">
                          <span>{e.payment_method || '-'}</span>
                          {e.reference_code && <span className="block text-[10px] font-mono text-gray-400">Ref: {e.reference_code}</span>}
                        </td>
                        <td className={`p-3 text-right font-bold tabular-nums ${e.entry_type === 'reversal' ? 'text-rose-600' : 'text-emerald-600 dark:text-emerald-400'}`}>
                          {e.entry_type === 'reversal' ? '-' : ''}{fmtUsd(e.amount_usd)}
                          {e.currency_paid === 'VES' && Number(e.amount_native) > 0 && (
                            <span className="block text-[10px] font-mono text-gray-400 font-normal">Bs {Number(e.amount_native).toLocaleString('es-VE', { minimumFractionDigits: 2 })}</span>
                          )}
                        </td>
                        <td className="p-3 text-gray-500">{e.created_by_name}</td>
                        <td className="p-3 text-right">
                          <div className="flex justify-end gap-1">
                            {e.receipt_code && (
                              <button
                                onClick={() => setReceiptModalState({ open: true, mode: 'receipt', receiptCode: e.receipt_code || '' })}
                                className="p-1.5 rounded-lg bg-gray-100 dark:bg-white/10 text-gray-600 dark:text-gray-300 hover:bg-gray-200 dark:hover:bg-white/20"
                                title="Ver o imprimir recibo"
                              >
                                <Printer size={13} />
                              </button>
                            )}
                            {canManage && !e.is_reversed && e.entry_type !== 'reversal' && (
                              <button
                                onClick={() => handleReverseEntry(e)}
                                className="p-1.5 rounded-lg bg-rose-50 dark:bg-rose-900/20 text-rose-600 hover:bg-rose-100"
                                title="Reversar recibo"
                              >
                                <RotateCcw size={13} />
                              </button>
                            )}
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </Card>
            </>
          )}
        </div>
      )}

      {/* TAB 4: AJUSTES */}
      {tab === 'config' && canManage && cfgDraft && (
        <Card className="p-5 max-w-2xl border border-gray-100 dark:border-white/5">
          <form onSubmit={handleSaveConfig} className="space-y-4">
            <h3 className="font-bold text-base text-gray-900 dark:text-white">
              Reglas y notificaciones
            </h3>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label className="block text-xs font-bold text-gray-500 mb-1">Tasa predeterminada</label>
                <select
                  value={cfgDraft.default_rate_policy}
                  onChange={e => setCfgDraft({ ...cfgDraft, default_rate_policy: e.target.value as CreditRatePolicy })}
                  className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-sm dark:text-white"
                >
                  <option value="bcv">Dólar BCV ($)</option>
                  <option value="euro_bcv">Euro BCV (€)</option>
                  <option value="paralelo">Binance P2P</option>
                </select>
              </div>
              <div>
                <label className="block text-xs font-bold text-gray-500 mb-1">Plazo sugerido (días)</label>
                <input
                  type="number"
                  min={1}
                  max={365}
                  value={cfgDraft.default_term_days}
                  onChange={e => setCfgDraft({ ...cfgDraft, default_term_days: Number(e.target.value) || 15 })}
                  className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-sm dark:text-white"
                />
              </div>
              <div>
                <label className="block text-xs font-bold text-gray-500 mb-1">Aviso antes del vencimiento (días)</label>
                <input
                  type="number"
                  min={0}
                  max={15}
                  value={cfgDraft.remind_pre_days}
                  onChange={e => setCfgDraft({ ...cfgDraft, remind_pre_days: Number(e.target.value) || 0 })}
                  className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-sm dark:text-white"
                />
              </div>
              <div>
                <label className="block text-xs font-bold text-gray-500 mb-1">Frecuencia en vencidos (cada N días)</label>
                <input
                  type="number"
                  min={1}
                  max={30}
                  value={cfgDraft.remind_overdue_interval_days}
                  onChange={e => setCfgDraft({ ...cfgDraft, remind_overdue_interval_days: Number(e.target.value) || 3 })}
                  className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-sm dark:text-white"
                />
              </div>
            </div>

            <div className="space-y-2.5 pt-1 text-xs">
              {[
                { key: 'require_cedula', label: 'Exigir cédula o RIF al registrar un fiado' },
                { key: 'default_auto_remind', label: 'Activar recordatorios automáticos en cuentas nuevas' },
                { key: 'auto_dunning_enabled', label: 'Envío automático diario por WhatsApp CRM (9:00 a 19:00)' },
                { key: 'notify_on_credit_created', label: 'Enviar comprobante por WhatsApp al crear un fiado' },
                { key: 'notify_on_payment', label: 'Enviar recibo por WhatsApp al registrar cada abono' },
              ].map(chk => (
                <label key={chk.key} className="flex items-center gap-2.5 cursor-pointer select-none text-gray-700 dark:text-gray-200">
                  <input
                    type="checkbox"
                    checked={Boolean((cfgDraft as any)[chk.key])}
                    onChange={e => setCfgDraft({ ...cfgDraft, [chk.key]: e.target.checked })}
                    className="rounded accent-ios-blue"
                  />
                  <span>{chk.label}</span>
                </label>
              ))}
            </div>

            <div>
              <label className="block text-xs font-bold text-gray-500 mb-1">Nota al pie de recibos</label>
              <input
                type="text"
                value={cfgDraft.ticket_disclaimer}
                onChange={e => setCfgDraft({ ...cfgDraft, ticket_disclaimer: e.target.value })}
                className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white"
              />
            </div>

            <div className="pt-2 flex justify-end">
              <button
                type="submit"
                disabled={savingCfg}
                className="px-5 py-2.5 rounded-xl bg-ios-blue hover:brightness-110 text-white text-sm font-bold shadow-sm transition-all"
              >
                {savingCfg ? 'Guardando...' : 'Guardar cambios'}
              </button>
            </div>
          </form>
        </Card>
      )}

      {/* SLIDE-OVER DRAWER: DETALLE DEL CLIENTE */}
      {selectedRow && (
        <div className="fixed inset-0 z-[105] bg-black/50 backdrop-blur-xs flex justify-end animate-fade-in" onClick={() => setSelectedRow(null)}>
          <div className="bg-white dark:bg-zinc-900 w-full max-w-2xl h-full shadow-2xl flex flex-col overflow-hidden border-l border-gray-100 dark:border-white/10" onClick={e => e.stopPropagation()}>
            <div className="px-5 py-4 border-b border-gray-100 dark:border-white/10 flex items-center justify-between">
              <div className="flex items-center gap-3 min-w-0">
                <button onClick={() => setSelectedRow(null)} className="p-1.5 rounded-lg hover:bg-gray-100 dark:hover:bg-white/10 text-gray-600 dark:text-gray-300">
                  <ArrowLeft size={18} />
                </button>
                <div className="min-w-0">
                  <h2 className="text-base font-black text-gray-900 dark:text-white truncate">{selectedRow.customerName}</h2>
                  <p className="text-xs font-mono text-gray-500">{selectedRow.customerPhone}</p>
                </div>
              </div>
              <div className="text-right tabular-nums">
                <div className="text-[10px] font-bold uppercase text-gray-400">Saldo pendiente</div>
                <div className={`text-xl font-black ${detailDebtUsd > 0.009 ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400'}`}>{fmtUsd(detailDebtUsd)}</div>
              </div>
            </div>

            {/* Acciones rápidas */}
            <div className="px-5 py-3 border-b border-gray-100 dark:border-white/10 flex flex-wrap gap-2">
              {canCollect && detailDebtUsd > 0.009 && (
                <button
                  onClick={() => setPayModalState({
                    open: true,
                    phone: selectedRow.customerPhone,
                    name: selectedRow.customerName,
                    debt: detailDebtUsd,
                    accounts: detailAccounts,
                  })}
                  className="px-3.5 py-2 rounded-xl bg-ios-blue hover:brightness-110 text-white text-xs font-bold flex items-center gap-1.5"
                >
                  <DollarSign size={14} /> Registrar abono
                </button>
              )}
              {detailDebtUsd > 0.009 && (
                <button
                  onClick={() => handleQuickRemind(selectedRow.customerPhone, selectedRow.customerName, detailDebtUsd)}
                  className="px-3.5 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 dark:bg-white/10 text-gray-800 dark:text-white text-xs font-bold flex items-center gap-1.5"
                >
                  <MessageCircle size={14} /> Recordar
                </button>
              )}
              <button
                onClick={() => setReceiptModalState({ open: true, mode: 'statement', customerPhone: selectedRow.customerPhone, customerName: selectedRow.customerName })}
                className="px-3.5 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 dark:bg-white/10 text-gray-800 dark:text-white text-xs font-bold flex items-center gap-1.5"
              >
                <Printer size={14} /> Estado de cuenta
              </button>
            </div>

            {/* Sub-tabs */}
            <div className="px-5 pt-2 border-b border-gray-100 dark:border-white/10 flex gap-4 text-xs font-bold">
              {[
                { id: 'accounts', label: `Cuentas (${detailAccounts.length})` },
                { id: 'ledger', label: `Movimientos (${detailLedger.length})` },
                { id: 'profile', label: 'Cupo y saldo a favor' },
              ].map(st => (
                <button
                  key={st.id}
                  onClick={() => setDrawerSubTab(st.id as any)}
                  className={`pb-2.5 border-b-2 transition-colors ${drawerSubTab === st.id ? 'border-ios-blue text-ios-blue' : 'border-transparent text-gray-500 hover:text-gray-700 dark:hover:text-gray-300'}`}
                >
                  {st.label}
                </button>
              ))}
            </div>

            <div className="p-5 overflow-y-auto flex-1 space-y-3">
              {detailLoading ? (
                <div className="py-10 text-center text-sm text-gray-400">Cargando movimientos...</div>
              ) : drawerSubTab === 'accounts' ? (
                detailAccounts.length === 0 ? (
                  <div className="py-10 text-center text-sm text-gray-400">Sin cuentas registradas.</div>
                ) : detailAccounts.map(acc => {
                  const meta = CREDIT_STATUS_META[acc.status] || CREDIT_STATUS_META.active;
                  return (
                    <div key={acc.id} className="p-3.5 rounded-2xl border border-gray-100 dark:border-white/10 space-y-2.5 bg-gray-50/70 dark:bg-white/[0.02]">
                      <div className="flex items-start justify-between gap-2">
                        <div>
                          <div className="flex items-center gap-2">
                            <span className="font-mono font-bold text-sm text-gray-900 dark:text-white">{acc.code}</span>
                            <span className={`px-2 py-0.5 rounded-full text-[10px] font-bold ${meta.badgeClass}`}>{meta.label}</span>
                            <span className="text-[10px] px-1.5 py-0.5 rounded bg-gray-200/70 dark:bg-white/10 font-semibold text-gray-600 dark:text-gray-300">{RATE_POLICY_LABELS[acc.rate_policy]}</span>
                          </div>
                          <div className="text-[11px] text-gray-500 mt-0.5">
                            Emitido {new Date(Number(acc.issued_at)).toLocaleDateString('es-VE')}
                            {acc.due_at ? ` · Vence ${new Date(Number(acc.due_at)).toLocaleDateString('es-VE')}` : ''}
                            {acc.order_id ? ` · Orden #${acc.order_id.slice(0, 8)}` : ''}
                          </div>
                        </div>
                        <div className="text-right tabular-nums">
                          <div className="text-base font-black text-gray-900 dark:text-white">{fmtUsd(acc.balance_usd)}</div>
                          <div className="text-[10px] text-gray-400">de {fmtUsd(acc.principal_usd)}</div>
                        </div>
                      </div>

                      {acc.installments && acc.installments.length > 0 && (
                        <div className="space-y-1 pt-2 border-t border-gray-200/60 dark:border-white/10">
                          {acc.installments.map(ins => (
                            <div key={ins.id} className="flex justify-between items-center text-[11px]">
                              <span className="text-gray-600 dark:text-gray-300">
                                Cuota {ins.installment_no} ({new Date(Number(ins.due_date)).toLocaleDateString('es-VE')})
                              </span>
                              <span className={`font-mono font-bold tabular-nums ${ins.status === 'paid' ? 'text-emerald-600' : ins.status === 'overdue' ? 'text-rose-600' : 'text-gray-700 dark:text-gray-200'}`}>
                                {fmtUsd(ins.paid_usd)} / {fmtUsd(ins.amount_due_usd)}
                              </span>
                            </div>
                          ))}
                        </div>
                      )}

                      {acc.notes && <p className="text-[11px] text-gray-500">{acc.notes}</p>}

                      {['active', 'partial', 'overdue'].includes(acc.status) && (
                        <div className="flex items-center justify-between pt-2 border-t border-gray-200/60 dark:border-white/10">
                          <button
                            onClick={() => handleToggleAccountRemind(acc)}
                            className={`text-[11px] font-semibold flex items-center gap-1 ${acc.auto_remind ? 'text-ios-blue' : 'text-gray-400'}`}
                          >
                            <Bell size={12} /> {acc.auto_remind ? 'Recordatorios activos' : 'Recordatorios pausados'}
                          </button>
                          {canCollect && (
                            <button
                              onClick={() => setPayModalState({
                                open: true,
                                phone: selectedRow.customerPhone,
                                name: selectedRow.customerName,
                                debt: Number(acc.balance_usd),
                                accounts: detailAccounts,
                                creditId: acc.id,
                              })}
                              className="px-3 py-1 rounded-lg bg-ios-blue text-white text-[11px] font-bold"
                            >
                              Abonar a {acc.code}
                            </button>
                          )}
                        </div>
                      )}
                    </div>
                  );
                })
              ) : drawerSubTab === 'ledger' ? (
                <div className="space-y-2">
                  {detailLedger.map(le => (
                    <div key={le.id} className={`p-3 rounded-xl border border-gray-100 dark:border-white/10 flex items-center justify-between gap-2 text-xs ${le.is_reversed ? 'opacity-50 line-through' : ''}`}>
                      <div>
                        <div className="font-bold text-gray-800 dark:text-white flex items-center gap-1.5">
                          <span>{CREDIT_ENTRY_LABELS[le.entry_type] || le.entry_type}</span>
                          {le.receipt_code && <span className="font-mono text-[10px] px-1.5 py-0.5 rounded bg-gray-100 dark:bg-white/10 text-gray-600 dark:text-gray-300">{le.receipt_code}</span>}
                        </div>
                        <div className="text-[11px] text-gray-500">
                          {new Date(Number(le.created_at)).toLocaleString('es-VE')}{le.payment_method ? ` · ${le.payment_method}` : ''}{le.reference_code ? ` · Ref ${le.reference_code}` : ''} · {le.created_by_name}
                        </div>
                        {le.notes && <div className="text-[10px] text-gray-400 mt-0.5">{le.notes}</div>}
                      </div>
                      <div className="flex items-center gap-2 shrink-0">
                        <div className="text-right tabular-nums">
                          <div className={`font-black ${le.direction === 'debit' ? 'text-gray-900 dark:text-white' : le.direction === 'wallet_in' ? 'text-ios-blue' : 'text-emerald-600 dark:text-emerald-400'}`}>
                            {le.direction === 'debit' ? '+' : '-'}{fmtUsd(le.amount_usd)}
                          </div>
                          {le.currency_paid === 'VES' && Number(le.amount_native) > 0 && (
                            <div className="text-[10px] text-gray-400 font-mono">Bs {Number(le.amount_native).toLocaleString('es-VE', { minimumFractionDigits: 2 })}</div>
                          )}
                        </div>
                        {le.receipt_code && (
                          <button
                            onClick={() => setReceiptModalState({ open: true, mode: 'receipt', receiptCode: le.receipt_code || '' })}
                            className="p-1.5 rounded-lg bg-gray-100 dark:bg-white/10 text-gray-600 dark:text-gray-300"
                            title="Ver recibo"
                          >
                            <Printer size={13} />
                          </button>
                        )}
                        {canManage && !le.is_reversed && ['payment', 'down_payment', 'early_discount', 'overpayment_credit'].includes(le.entry_type) && (
                          <button
                            onClick={() => handleReverseEntry(le)}
                            className="p-1.5 rounded-lg bg-rose-50 dark:bg-rose-900/20 text-rose-600"
                            title="Reversar recibo"
                          >
                            <RotateCcw size={13} />
                          </button>
                        )}
                      </div>
                    </div>
                  ))}
                </div>
              ) : (
                <div className="space-y-4">
                  {/* Saldo a Favor */}
                  <form onSubmit={handleAddWalletTopup} className="p-4 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/10 space-y-2.5">
                    <div className="flex justify-between items-center">
                      <span className="text-xs font-bold text-gray-700 dark:text-gray-200 flex items-center gap-1.5">
                        <Wallet size={14} className="text-ios-blue" /> Saldo a favor
                      </span>
                      <strong className="text-base font-black text-ios-blue tabular-nums">
                        {fmtUsd(detailCustomer?.walletBalanceUsd ?? selectedRow.walletBalanceUsd)}
                      </strong>
                    </div>
                    {canCollect && (
                      <div className="flex gap-2">
                        <input
                          type="number"
                          step="0.01"
                          min="0.01"
                          value={walletTopupAmt}
                          onChange={e => setWalletTopupAmt(e.target.value)}
                          placeholder="$ Monto"
                          className="w-24 px-2.5 py-1.5 rounded-lg bg-white dark:bg-black/30 border border-gray-200 dark:border-white/10 text-xs font-bold dark:text-white"
                        />
                        <input
                          type="text"
                          value={walletTopupNote}
                          onChange={e => setWalletTopupNote(e.target.value)}
                          placeholder="Motivo (ej: Vuelto billete $20)"
                          className="flex-1 px-2.5 py-1.5 rounded-lg bg-white dark:bg-black/30 border border-gray-200 dark:border-white/10 text-xs dark:text-white"
                        />
                        <button type="submit" disabled={savingWallet} className="px-3 py-1.5 rounded-lg bg-ios-blue text-white text-xs font-bold">
                          Acreditar
                        </button>
                      </div>
                    )}
                  </form>

                  {/* Reglas del cliente */}
                  {canManage && (
                    <form onSubmit={handleSaveProfile} className="p-4 rounded-2xl border border-gray-100 dark:border-white/10 space-y-3">
                      <h4 className="text-xs font-bold uppercase text-gray-400">Cupo y restricciones</h4>
                      <div>
                        <label className="block text-xs font-semibold text-gray-600 dark:text-gray-300 mb-1">Cupo máximo opcional ($ USD — vacío = sin límite)</label>
                        <input
                          type="number"
                          step="1"
                          min="0"
                          value={profLimit}
                          onChange={e => setProfLimit(e.target.value)}
                          placeholder="Sin límite"
                          className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-sm dark:text-white"
                        />
                      </div>
                      <label className="flex items-center gap-2 text-xs font-semibold text-rose-600 dark:text-rose-400 cursor-pointer">
                        <input type="checkbox" checked={profBlocked} onChange={e => setProfBlocked(e.target.checked)} className="rounded accent-rose-600" />
                        <span>{profBlocked ? <Lock size={13} className="inline mr-1" /> : <Unlock size={13} className="inline mr-1" />} Bloquear nuevos fiados</span>
                      </label>
                      <label className="flex items-center gap-2 text-xs text-gray-700 dark:text-gray-200 cursor-pointer">
                        <input type="checkbox" checked={profAutoRemind} onChange={e => setProfAutoRemind(e.target.checked)} className="rounded accent-ios-blue" />
                        <span>Recordatorios automáticos por WhatsApp</span>
                      </label>
                      <label className="flex items-center gap-2 text-xs text-gray-500 cursor-pointer pl-5">
                        <input type="checkbox" checked={profApplyAllOpen} onChange={e => setProfApplyAllOpen(e.target.checked)} className="rounded accent-ios-blue" />
                        <span>Aplicar también a cuentas abiertas</span>
                      </label>
                      <textarea
                        rows={2}
                        value={profNotes}
                        onChange={e => setProfNotes(e.target.value)}
                        placeholder="Notas internas o acuerdos de pago..."
                        className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white"
                      />
                      <button type="submit" disabled={savingProfile} className="w-full py-2.5 rounded-xl bg-ios-blue hover:brightness-110 text-white text-xs font-bold transition-all">
                        {savingProfile ? 'Guardando...' : 'Guardar cambios'}
                      </button>
                    </form>
                  )}
                </div>
              )}
            </div>
          </div>
        </div>
      )}

      {/* Zoom imagen capture */}
      {zoomImage && (
        <div className="fixed inset-0 z-[150] bg-black/85 flex items-center justify-center p-4" onClick={() => setZoomImage(null)}>
          <img src={zoomImage} alt="Capture ampliado" className="max-w-full max-h-[90vh] rounded-2xl shadow-2xl" />
        </div>
      )}

      <ManualCreditModal
        isOpen={showManualModal}
        onClose={() => setShowManualModal(false)}
        onSuccess={() => loadSummary()}
      />

      <QuickPaymentModal
        isOpen={payModalState.open}
        onClose={() => setPayModalState({ open: false, phone: '', name: '', debt: 0 })}
        customerPhone={payModalState.phone}
        customerName={payModalState.name}
        openDebtUsd={payModalState.debt}
        accounts={payModalState.accounts}
        defaultCreditId={payModalState.creditId}
        defaultCaptureId={payModalState.captureId}
        defaultReceiptImageUrl={payModalState.receiptImageUrl}
        onSuccess={res => {
          loadSummary();
          if (tab === 'captures') loadCaptures();
          if (res?.receipt_code) {
            setReceiptModalState({ open: true, mode: 'receipt', receiptCode: res.receipt_code });
          }
        }}
      />

      <CreditReceiptModal
        isOpen={receiptModalState.open}
        onClose={() => setReceiptModalState({ open: false, mode: 'receipt' })}
        mode={receiptModalState.mode}
        receiptCode={receiptModalState.receiptCode}
        customerPhone={receiptModalState.customerPhone}
        customerName={receiptModalState.customerName}
      />
    </div>
  );
};
