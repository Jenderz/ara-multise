import React, { useEffect, useMemo, useRef, useState } from 'react';
import { X, Plus, Trash2, CheckCircle2, ShieldAlert, Image as ImageIcon } from 'lucide-react';
import { api } from '../../services/api';
import { useStore } from '../../context/StoreContext';
import { useNotification } from '../../context/NotificationContext';
import {
  CreditAccount,
  CreditRatePolicy,
  VE_BANKS,
  buildIdempotencyKey,
  fmtBs,
  fmtUsd,
  hasCreditPerm,
  resolveRateByPolicy,
} from './types';

interface PaymentRow {
  method: string;
  currency: 'USD' | 'VES';
  rateMode: CreditRatePolicy;
  rateUsed: string;
  amountUsd: string;
  amountNative: string;
  bank: string;
  reference: string;
}

interface QuickPaymentModalProps {
  isOpen: boolean;
  onClose: () => void;
  customerPhone: string;
  customerName: string;
  openDebtUsd: number;
  accounts?: CreditAccount[];
  defaultCreditId?: string | null;
  defaultCaptureId?: string | null;
  defaultReceiptImageUrl?: string | null;
  defaultNote?: string;
  onSuccess?: (res: any) => void;
}

export const QuickPaymentModal: React.FC<QuickPaymentModalProps> = ({
  isOpen,
  onClose,
  customerPhone,
  customerName,
  openDebtUsd,
  accounts = [],
  defaultCreditId = null,
  defaultCaptureId = null,
  defaultReceiptImageUrl = null,
  defaultNote = '',
  onSuccess,
}) => {
  const { settings, exchangeRate, exchangeRateEuro, exchangeRateParalelo, activeExchangeRate, currentUser } = useStore();
  const { addNotification } = useNotification();

  const canManage = hasCreditPerm(currentUser, 'credits_manage');
  const activeMethods = useMemo(() => {
    const list = (settings?.paymentMethods || [])
      .filter((m: any) => m.isActive !== false)
      .map((m: any) => m.name as string);
    return list.length > 0 ? list : ['Pago Móvil', 'Efectivo Divisa', 'Zelle', 'Binance', 'Punto de Venta', 'Efectivo Bs'];
  }, [settings?.paymentMethods]);

  const ratesMap = useMemo(
    () => ({ bcv: exchangeRate, euro: exchangeRateEuro, paralelo: exchangeRateParalelo, active: activeExchangeRate }),
    [exchangeRate, exchangeRateEuro, exchangeRateParalelo, activeExchangeRate]
  );

  const defaultPolicy: CreditRatePolicy = (settings?.credits_config?.default_rate_policy || settings?.currencyRateMode || 'bcv') as CreditRatePolicy;

  const makeDefaultRow = (preFillUsd = ''): PaymentRow => {
    const rate = resolveRateByPolicy(defaultPolicy, ratesMap);
    const numUsd = parseFloat(preFillUsd) || 0;
    return {
      method: activeMethods[0] || 'Pago Móvil',
      currency: 'USD',
      rateMode: defaultPolicy,
      rateUsed: rate > 0 ? rate.toFixed(2) : '',
      amountUsd: preFillUsd,
      amountNative: numUsd > 0 && rate > 0 ? (numUsd * rate).toFixed(2) : '',
      bank: '',
      reference: '',
    };
  };

  const [targetCreditId, setTargetCreditId] = useState<string>(defaultCreditId || 'fifo');
  const [rows, setRows] = useState<PaymentRow[]>([makeDefaultRow()]);
  const [discountUsd, setDiscountUsd] = useState<string>('');
  const [notes, setNotes] = useState<string>(defaultNote || '');
  const [sendNotify, setSendNotify] = useState<boolean>(settings?.credits_config?.notify_on_payment !== false);
  const [allowDupRef, setAllowDupRef] = useState<boolean>(false);
  const [dupWarning, setDupWarning] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const idemKeyRef = useRef<string>(buildIdempotencyKey('pay'));

  const openAccounts = useMemo(
    () => (accounts || []).filter(a => ['active', 'partial', 'overdue'].includes(a.status) && Number(a.balance_usd) > 0.009),
    [accounts]
  );

  const targetDebt = useMemo(() => {
    if (targetCreditId !== 'fifo') {
      const found = openAccounts.find(a => a.id === targetCreditId);
      if (found) return Number(found.balance_usd || 0);
    }
    return Number(openDebtUsd || 0);
  }, [targetCreditId, openAccounts, openDebtUsd]);

  useEffect(() => {
    if (isOpen) {
      idemKeyRef.current = buildIdempotencyKey('pay');
      setTargetCreditId(defaultCreditId || 'fifo');
      const suggested = openDebtUsd > 0 ? openDebtUsd.toFixed(2) : '';
      setRows([makeDefaultRow(suggested)]);
      setDiscountUsd('');
      setNotes(defaultNote || '');
      setAllowDupRef(false);
      setDupWarning(null);
      setSendNotify(settings?.credits_config?.notify_on_payment !== false);
    }
  }, [isOpen, customerPhone, defaultCreditId]);

  if (!isOpen) return null;

  const updateRow = (idx: number, patch: Partial<PaymentRow>) => {
    setDupWarning(null);
    setRows(prev =>
      prev.map((r, i) => {
        if (i !== idx) return r;
        const next = { ...r, ...patch };
        const rateNum = parseFloat(next.rateUsed) || resolveRateByPolicy(next.rateMode, ratesMap);

        if (patch.rateMode && patch.rateUsed === undefined) {
          const newRate = resolveRateByPolicy(patch.rateMode, ratesMap);
          next.rateUsed = newRate > 0 ? newRate.toFixed(2) : next.rateUsed;
          if (next.currency === 'VES' && newRate > 0 && next.amountNative) {
            next.amountUsd = (parseFloat(next.amountNative) / newRate).toFixed(2);
          } else if (newRate > 0 && next.amountUsd) {
            next.amountNative = (parseFloat(next.amountUsd) * newRate).toFixed(2);
          }
        } else if (patch.currency) {
          if (patch.currency === 'VES') {
            next.method = activeMethods.find(m => /móvil|pago movil|bs|punto/i.test(m)) || next.method;
            if (rateNum > 0 && next.amountUsd) {
              next.amountNative = (parseFloat(next.amountUsd) * rateNum).toFixed(2);
            }
          } else {
            next.method = activeMethods.find(m => /divisa|zelle|binance|efectivo/i.test(m)) || next.method;
          }
        }

        if (patch.amountUsd !== undefined) {
          const usd = parseFloat(patch.amountUsd);
          if (!Number.isNaN(usd) && rateNum > 0) {
            next.amountNative = (usd * rateNum).toFixed(2);
          } else if (patch.amountUsd === '') {
            next.amountNative = '';
          }
        } else if (patch.amountNative !== undefined) {
          const bs = parseFloat(patch.amountNative);
          if (!Number.isNaN(bs) && rateNum > 0) {
            next.amountUsd = (bs / rateNum).toFixed(2);
          } else if (patch.amountNative === '') {
            next.amountUsd = '';
          }
        } else if (patch.rateUsed !== undefined) {
          const rVal = parseFloat(patch.rateUsed);
          if (rVal > 0) {
            if (next.currency === 'VES' && next.amountNative) {
              next.amountUsd = (parseFloat(next.amountNative) / rVal).toFixed(2);
            } else if (next.amountUsd) {
              next.amountNative = (parseFloat(next.amountUsd) * rVal).toFixed(2);
            }
          }
        }
        return next;
      })
    );
  };

  const totalCashUsd = rows.reduce((sum, r) => sum + (parseFloat(r.amountUsd) || 0), 0);
  const discNum = canManage ? Math.max(0, parseFloat(discountUsd) || 0) : 0;
  const totalApplied = totalCashUsd + discNum;
  const remainingAfter = Math.max(0, targetDebt - totalApplied);
  const walletExcess = Math.max(0, totalApplied - targetDebt);

  const handleSetPct = (pct: number) => {
    const targetAmt = targetDebt * pct;
    setRows([makeDefaultRow(targetAmt > 0 ? targetAmt.toFixed(2) : '')]);
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (totalApplied <= 0.009) {
      addNotification({ title: 'Monto requerido', body: 'Ingresa un abono mayor a $0.00.', type: 'warning' });
      return;
    }

    const paymentsPayload = rows
      .map(r => {
        const usd = Number((parseFloat(r.amountUsd) || 0).toFixed(2));
        const rateNum = Number((parseFloat(r.rateUsed) || resolveRateByPolicy(r.rateMode, ratesMap)).toFixed(4));
        const nativeVal =
          r.currency === 'VES'
            ? Number((parseFloat(r.amountNative) || usd * rateNum).toFixed(2))
            : usd;
        if (usd <= 0.009) return null;
        return {
          method: r.method,
          bank: r.bank,
          currency: r.currency,
          amount_usd: usd,
          amount_native: nativeVal,
          rate_used: rateNum,
          rate_mode: r.rateMode,
          reference: r.reference.trim(),
        };
      })
      .filter(Boolean);

    if (paymentsPayload.length === 0 && discNum <= 0.009) {
      addNotification({ title: 'Sin líneas de cobro', body: 'Completa el monto de al menos un método de pago.', type: 'warning' });
      return;
    }

    setSubmitting(true);
    setDupWarning(null);
    try {
      const res = await api.creditsRecordPayment({
        customer_phone: customerPhone,
        credit_id: targetCreditId !== 'fifo' ? targetCreditId : '',
        payments: paymentsPayload,
        discount_usd: discNum,
        notes: notes.trim(),
        receipt_image_url: defaultReceiptImageUrl || '',
        capture_id: defaultCaptureId || '',
        send_wa_notify: sendNotify,
        allow_duplicate_ref: allowDupRef,
        excess_policy: 'wallet',
        idempotency_key: idemKeyRef.current,
      });

      const isPaidOff = Boolean(res?.paid_off || Number(res?.remaining_debt_usd ?? 1) <= 0.009);
      addNotification({
        title: isPaidOff ? 'Cuenta saldada' : 'Abono registrado',
        body: `Recibo ${res?.receipt_code || ''} · ${fmtUsd(totalCashUsd)}${res?.excess_wallet_usd > 0 ? ` (+${fmtUsd(res.excess_wallet_usd)} a saldo a favor)` : ''}`,
        type: 'success',
      });
      window.dispatchEvent(new CustomEvent('ara:credits_updated'));
      onSuccess?.(res);
      onClose();
    } catch (err: any) {
      const msg = err?.message || 'No se pudo registrar el abono.';
      if (msg.toLowerCase().includes('referencia bancaria') || err?.ref_duplicate) {
        setDupWarning(msg);
      }
      addNotification({ title: 'Error al registrar abono', body: msg, type: 'warning' });
    } finally {
      setSubmitting(false);
    }
  };

  const refRate = resolveRateByPolicy(defaultPolicy, ratesMap);

  return (
    <div className="fixed inset-0 z-[120] bg-black/50 backdrop-blur-sm flex items-center justify-center p-3 sm:p-4 animate-fade-in">
      <div className="bg-white dark:bg-zinc-900 w-full max-w-xl rounded-3xl shadow-2xl border border-gray-200/80 dark:border-white/10 overflow-hidden flex flex-col max-h-[92vh]">
        <div className="px-6 py-4 border-b border-gray-100 dark:border-white/5 flex items-center justify-between">
          <div>
            <h3 className="text-base font-bold text-gray-900 dark:text-white">Registrar abono</h3>
            <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5 tabular-nums">
              {customerName || customerPhone} · Pendiente: <strong className="text-gray-900 dark:text-white">{fmtUsd(openDebtUsd)}</strong>
              {refRate > 0 ? ` (${fmtBs(openDebtUsd, refRate)})` : ''}
            </p>
          </div>
          <button type="button" onClick={onClose} className="p-1.5 rounded-full hover:bg-gray-100 dark:hover:bg-white/10 text-gray-400 hover:text-gray-700 dark:hover:text-white transition-colors">
            <X size={18} />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-5 sm:p-6 overflow-y-auto space-y-4">
          {defaultReceiptImageUrl && (
            <div className="flex items-center gap-3 p-3 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200/70 dark:border-white/10">
              <img src={defaultReceiptImageUrl} alt="Comprobante" className="w-12 h-12 rounded-xl object-cover border border-gray-200 dark:border-white/10" />
              <div className="text-xs text-gray-600 dark:text-gray-300">
                <p className="font-semibold text-gray-900 dark:text-white flex items-center gap-1.5"><ImageIcon size={13} className="text-ios-blue" /> Comprobante adjunto desde WhatsApp</p>
                <p className="text-[11px] text-gray-500 mt-0.5">Se aprobará y vinculará automáticamente a este recibo.</p>
              </div>
            </div>
          )}

          {openAccounts.length > 0 && (
            <div>
              <label className="block text-[11px] font-semibold text-gray-500 mb-1">Destino del abono</label>
              <select
                value={targetCreditId}
                onChange={e => setTargetCreditId(e.target.value)}
                className="w-full px-3 py-2.5 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs font-semibold text-gray-800 dark:text-white outline-none focus:border-ios-blue"
              >
                <option value="fifo">Más antigua primero — FIFO ({fmtUsd(openDebtUsd)} total)</option>
                {openAccounts.map(acc => (
                  <option key={acc.id} value={acc.id}>
                    {acc.code} · Pendiente: {fmtUsd(acc.balance_usd)} {acc.due_at ? `(Vence ${new Date(Number(acc.due_at)).toLocaleDateString('es-VE')})` : ''}
                  </option>
                ))}
              </select>
            </div>
          )}

          <div className="flex items-center gap-1.5 flex-wrap">
            {[
              { label: '25%', pct: 0.25 },
              { label: '50%', pct: 0.5 },
              { label: 'Saldo total', pct: 1 },
            ].map(btn => (
              <button
                key={btn.label}
                type="button"
                onClick={() => handleSetPct(btn.pct)}
                className="px-3 py-1 rounded-lg text-xs font-semibold bg-gray-100 hover:bg-gray-200 text-gray-700 dark:bg-white/10 dark:text-gray-200 dark:hover:bg-white/15 transition-colors"
              >
                {btn.label}
              </button>
            ))}
          </div>

          <div className="space-y-3">
            {rows.map((r, idx) => (
              <div key={idx} className="p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200/70 dark:border-white/10 space-y-2.5">
                <div className="flex items-center justify-between gap-2">
                  <span className="text-[11px] font-semibold text-gray-500">
                    {rows.length > 1 ? `Pago ${idx + 1}` : 'Detalle del pago'}
                  </span>
                  <div className="flex items-center gap-1">
                    <div className="bg-gray-200/70 dark:bg-black/30 p-0.5 rounded-lg flex text-[11px] font-semibold">
                      <button
                        type="button"
                        onClick={() => updateRow(idx, { currency: 'USD' })}
                        className={`px-2.5 py-0.5 rounded-md transition-all ${r.currency === 'USD' ? 'bg-white dark:bg-zinc-800 text-gray-900 dark:text-white shadow-xs' : 'text-gray-500'}`}
                      >
                        USD
                      </button>
                      <button
                        type="button"
                        onClick={() => updateRow(idx, { currency: 'VES' })}
                        className={`px-2.5 py-0.5 rounded-md transition-all ${r.currency === 'VES' ? 'bg-white dark:bg-zinc-800 text-gray-900 dark:text-white shadow-xs' : 'text-gray-500'}`}
                      >
                        Bs
                      </button>
                    </div>
                    {rows.length > 1 && (
                      <button type="button" onClick={() => setRows(prev => prev.filter((_, j) => j !== idx))} className="text-gray-400 hover:text-rose-500 p-1 rounded-md">
                        <Trash2 size={14} />
                      </button>
                    )}
                  </div>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-3 gap-2">
                  <select
                    value={r.method}
                    onChange={e => updateRow(idx, { method: e.target.value })}
                    className="px-2.5 py-2 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-medium text-gray-800 dark:text-white outline-none"
                  >
                    {activeMethods.map(m => <option key={m} value={m}>{m}</option>)}
                  </select>

                  <select
                    value={r.rateMode}
                    onChange={e => updateRow(idx, { rateMode: e.target.value as CreditRatePolicy })}
                    className="px-2.5 py-2 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-medium text-gray-800 dark:text-white outline-none"
                  >
                    <option value="bcv">BCV ({exchangeRate > 0 ? exchangeRate.toFixed(2) : '-'})</option>
                    <option value="euro_bcv">Euro BCV ({exchangeRateEuro > 0 ? exchangeRateEuro.toFixed(2) : '-'})</option>
                    <option value="paralelo">Binance ({exchangeRateParalelo > 0 ? exchangeRateParalelo.toFixed(2) : '-'})</option>
                  </select>

                  <input
                    type="number"
                    step="0.01"
                    value={r.rateUsed}
                    onChange={e => updateRow(idx, { rateUsed: e.target.value })}
                    placeholder="Tasa Bs/$"
                    className="px-2.5 py-2 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-mono text-gray-800 dark:text-white outline-none"
                  />
                </div>

                <div className="grid grid-cols-2 gap-2">
                  <div>
                    <label className="block text-[10px] font-semibold text-gray-500 mb-1">Monto USD</label>
                    <input
                      type="number"
                      step="0.01"
                      min="0"
                      value={r.amountUsd}
                      onChange={e => updateRow(idx, { amountUsd: e.target.value })}
                      placeholder="0.00"
                      className="w-full px-3 py-2 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-sm font-bold tabular-nums text-gray-900 dark:text-white outline-none focus:border-ios-blue"
                    />
                  </div>
                  <div>
                    <label className="block text-[10px] font-semibold text-gray-500 mb-1">Equivalente Bs</label>
                    <input
                      type="number"
                      step="0.01"
                      min="0"
                      value={r.amountNative}
                      onChange={e => updateRow(idx, { amountNative: e.target.value })}
                      placeholder="0.00"
                      className="w-full px-3 py-2 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-sm font-bold tabular-nums text-gray-900 dark:text-white outline-none focus:border-ios-blue"
                    />
                  </div>
                </div>

                <div className="grid grid-cols-2 gap-2">
                  <select
                    value={r.bank}
                    onChange={e => updateRow(idx, { bank: e.target.value })}
                    className="px-2.5 py-2 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs text-gray-700 dark:text-gray-200 outline-none"
                  >
                    <option value="">Banco (opcional)</option>
                    {VE_BANKS.map(b => <option key={b} value={b}>{b}</option>)}
                  </select>
                  <input
                    type="text"
                    value={r.reference}
                    onChange={e => updateRow(idx, { reference: e.target.value })}
                    placeholder="Referencia"
                    className="px-2.5 py-2 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-mono text-gray-800 dark:text-white outline-none"
                  />
                </div>
              </div>
            ))}

            <button
              type="button"
              onClick={() => setRows(prev => [...prev, makeDefaultRow('')])}
              className="text-xs font-semibold text-ios-blue flex items-center gap-1 hover:underline"
            >
              <Plus size={14} /> Añadir otro método (pago mixto)
            </button>
          </div>

          {dupWarning && (
            <div className="p-3 rounded-2xl bg-rose-50 dark:bg-rose-950/30 border border-rose-200 dark:border-rose-900/50 text-xs text-rose-700 dark:text-rose-300 space-y-2">
              <div className="flex items-start gap-2 font-medium">
                <ShieldAlert size={16} className="shrink-0 mt-0.5" />
                <span>{dupWarning}</span>
              </div>
              {canManage && (
                <label className="flex items-center gap-2 font-semibold cursor-pointer select-none">
                  <input type="checkbox" checked={allowDupRef} onChange={e => setAllowDupRef(e.target.checked)} className="rounded" />
                  <span>Autorizar referencia repetida</span>
                </label>
              )}
            </div>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            {canManage && (
              <div>
                <label className="block text-[11px] font-semibold text-gray-500 mb-1">Descuento pronto pago ($)</label>
                <input
                  type="number"
                  step="0.01"
                  min="0"
                  value={discountUsd}
                  onChange={e => setDiscountUsd(e.target.value)}
                  placeholder="0.00"
                  className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-sm outline-none dark:text-white"
                />
              </div>
            )}
            <div className={canManage ? '' : 'sm:col-span-2'}>
              <label className="block text-[11px] font-semibold text-gray-500 mb-1">Nota (opcional)</label>
              <input
                type="text"
                value={notes}
                onChange={e => setNotes(e.target.value)}
                placeholder="Observación del cobro"
                className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-sm outline-none dark:text-white"
              />
            </div>
          </div>

          <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200/70 dark:border-white/10 flex flex-wrap items-center justify-between gap-2 text-xs tabular-nums">
            <div>
              <span className="text-gray-500">A acreditar:</span>{' '}
              <strong className="text-sm font-bold text-gray-900 dark:text-white">{fmtUsd(totalApplied)}</strong>
            </div>
            <div>
              {walletExcess > 0.009 ? (
                <span className="font-semibold text-ios-blue">
                  Saldo cubierto · +{fmtUsd(walletExcess)} a saldo a favor
                </span>
              ) : (
                <span className="text-gray-500">
                  Pendiente tras abono:{' '}
                  <strong className={remainingAfter <= 0.009 ? 'text-emerald-600' : 'text-gray-900 dark:text-white'}>
                    {fmtUsd(remainingAfter)}
                  </strong>
                </span>
              )}
            </div>
          </div>

          <label className="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300 cursor-pointer select-none">
            <input type="checkbox" checked={sendNotify} onChange={e => setSendNotify(e.target.checked)} className="rounded text-ios-blue" />
            <span>Enviar recibo por WhatsApp automáticamente</span>
          </label>

          <div className="flex justify-end gap-2 pt-3 border-t border-gray-100 dark:border-white/5">
            <button type="button" onClick={onClose} className="px-4 py-2 rounded-xl text-xs font-semibold text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10">
              Cancelar
            </button>
            <button
              type="submit"
              disabled={submitting || totalApplied <= 0.009}
              className="px-5 py-2.5 rounded-xl text-xs font-bold bg-emerald-600 hover:bg-emerald-700 text-white disabled:opacity-50 flex items-center gap-1.5 transition-colors"
            >
              <CheckCircle2 size={15} /> {submitting ? 'Registrando...' : 'Confirmar abono'}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
};
