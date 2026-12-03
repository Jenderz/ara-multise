import React, { useEffect, useMemo, useState } from 'react';
import { X, Calendar, ShieldAlert, CheckCircle2 } from 'lucide-react';
import { Customer, CreditPlanInput, CreditRatePolicy } from '../../types';
import { useStore } from '../../context/StoreContext';
import { useNotification } from '../../context/NotificationContext';
import { RATE_POLICY_LABELS, VE_BANKS, buildIdempotencyKey, fmtBs, fmtUsd, hasCreditPerm, resolveRateByPolicy } from './types';

interface CreditCheckoutModalProps {
  isOpen: boolean;
  onClose: () => void;
  totalUsd: number;
  customerName: string;
  customerPhone: string;
  customerCedula?: string;
  selectedCustomer: Customer | null;
  walletAppliedUsd?: number;
  onConfirmFiado: (creditPlan: CreditPlanInput, cedulaOverride?: string) => Promise<void>;
}

export const CreditCheckoutModal: React.FC<CreditCheckoutModalProps> = ({
  isOpen,
  onClose,
  totalUsd,
  customerName,
  customerPhone,
  customerCedula = '',
  selectedCustomer,
  walletAppliedUsd = 0,
  onConfirmFiado,
}) => {
  const { settings, exchangeRate, exchangeRateEuro, exchangeRateParalelo, activeExchangeRate, currentUser } = useStore();
  const { addNotification } = useNotification();

  const cfg = settings?.credits_config;
  const canManage = hasCreditPerm(currentUser, 'credits_manage');
  const ratesMap = useMemo(
    () => ({ bcv: exchangeRate, euro: exchangeRateEuro, paralelo: exchangeRateParalelo, active: activeExchangeRate }),
    [exchangeRate, exchangeRateEuro, exchangeRateParalelo, activeExchangeRate]
  );

  const activeMethods = useMemo(() => {
    const list = (settings?.paymentMethods || [])
      .filter((m: any) => m.isActive !== false)
      .map((m: any) => m.name as string);
    return list.length > 0 ? list : ['Efectivo Divisa', 'Pago Móvil', 'Zelle', 'Binance', 'Punto de Venta'];
  }, [settings?.paymentMethods]);

  const [creditType, setCreditType] = useState<'open_account' | 'installments' | 'layaway'>('open_account');
  const [ratePolicy, setRatePolicy] = useState<CreditRatePolicy>((cfg?.default_rate_policy || settings?.currencyRateMode || 'bcv') as CreditRatePolicy);
  const [hasDownPayment, setHasDownPayment] = useState(false);
  const [downCurrency, setDownCurrency] = useState<'USD' | 'VES'>('USD');
  const [downUsd, setDownUsd] = useState('');
  const [downBs, setDownBs] = useState('');
  const [downMethod, setDownMethod] = useState(activeMethods[0] || 'Efectivo Divisa');
  const [downBank, setDownBank] = useState('');
  const [downRef, setDownRef] = useState('');

  const [termDays, setTermDays] = useState<number>(cfg?.default_term_days || 15);
  const [dueDateStr, setDueDateStr] = useState<string>('');
  const [installmentCount, setInstallmentCount] = useState<number>(2);
  const [installmentFreqDays, setInstallmentFreqDays] = useState<number>(15);

  const [autoRemind, setAutoRemind] = useState<boolean>(
    Boolean(selectedCustomer?.creditAutoRemind ?? cfg?.default_auto_remind)
  );
  const [overrideLimit, setOverrideLimit] = useState(false);
  const [cedulaLocal, setCedulaLocal] = useState(customerCedula || selectedCustomer?.cedula || '');
  const [notes, setNotes] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [idemKey, setIdemKey] = useState(() => buildIdempotencyKey('poscrd'));

  const effRate = resolveRateByPolicy(ratePolicy, ratesMap);
  const maxAfterWallet = Math.max(0, Number((totalUsd - walletAppliedUsd).toFixed(2)));
  const downNumUsd = hasDownPayment ? Math.min(maxAfterWallet, Math.max(0, parseFloat(downUsd) || 0)) : 0;
  const financedUsd = Math.max(0, Number((maxAfterWallet - downNumUsd).toFixed(2)));

  const generatedInstallments = useMemo(() => {
    if (creditType !== 'installments' || financedUsd <= 0) return [];
    const cnt = Math.max(2, Math.min(12, installmentCount));
    const base = Math.floor((financedUsd / cnt) * 100) / 100;
    let accum = 0;
    const list = [];
    for (let i = 1; i <= cnt; i++) {
      const amt = i === cnt ? Number((financedUsd - accum).toFixed(2)) : base;
      accum = Number((accum + amt).toFixed(2));
      const due = Date.now() + i * installmentFreqDays * 86400000;
      list.push({ installmentNo: i, dueDate: due, amountUsd: amt });
    }
    return list;
  }, [creditType, financedUsd, installmentCount, installmentFreqDays]);

  useEffect(() => {
    if (isOpen) {
      const defDays = cfg?.default_term_days || 15;
      const d = new Date(Date.now() + defDays * 86400000);
      setDueDateStr(d.toISOString().split('T')[0]);
      setTermDays(defDays);
      setCreditType('open_account');
      setRatePolicy((cfg?.default_rate_policy || settings?.currencyRateMode || 'bcv') as CreditRatePolicy);
      setHasDownPayment(false);
      setDownCurrency('USD');
      setDownUsd('');
      setDownBs('');
      setDownMethod(activeMethods[0] || 'Efectivo Divisa');
      setDownBank('');
      setDownRef('');
      setInstallmentCount(2);
      setInstallmentFreqDays(15);
      setAutoRemind(Boolean(selectedCustomer?.creditAutoRemind ?? cfg?.default_auto_remind));
      setOverrideLimit(false);
      setCedulaLocal(customerCedula || selectedCustomer?.cedula || '');
      setNotes('');
      setIdemKey(buildIdempotencyKey('poscrd'));
    }
  }, [isOpen]);

  if (!isOpen) return null;

  const currentDebt = Number(selectedCustomer?.creditBalanceUsd || 0);
  const creditLimit = selectedCustomer?.creditLimit ?? null;
  const isBlocked = Boolean(selectedCustomer?.creditBlocked);
  const isOverLimit = creditLimit !== null && creditLimit > 0 && currentDebt + financedUsd > creditLimit + 0.01;
  const blockedOrOver = (isBlocked || isOverLimit) && !(canManage && overrideLimit);
  const needsCedula = Boolean(cfg?.require_cedula) && !cedulaLocal.trim();

  const setQuickTerm = (days: number) => {
    setTermDays(days);
    const d = new Date(Date.now() + days * 86400000);
    setDueDateStr(d.toISOString().split('T')[0]);
  };

  const handleDownUsdChange = (val: string) => {
    setDownUsd(val);
    const n = parseFloat(val);
    if (!Number.isNaN(n) && effRate > 0) setDownBs((n * effRate).toFixed(2));
    else if (val === '') setDownBs('');
  };

  const handleDownBsChange = (val: string) => {
    setDownBs(val);
    const n = parseFloat(val);
    if (!Number.isNaN(n) && effRate > 0) setDownUsd((n / effRate).toFixed(2));
    else if (val === '') setDownUsd('');
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!customerPhone || customerPhone.replace(/\D+/g, '').length < 7) {
      addNotification({ title: 'Teléfono requerido', body: 'Selecciona o ingresa un cliente con número de teléfono.', type: 'warning' });
      return;
    }
    if (needsCedula) {
      addNotification({ title: 'Cédula / RIF requerida', body: 'Ingresa la cédula del cliente antes de registrar el crédito.', type: 'warning' });
      return;
    }
    if (financedUsd <= 0.009) {
      addNotification({ title: 'Saldo cubierto', body: 'La inicial cubre el 100%. Procesa la venta desde Cobrar.', type: 'warning' });
      return;
    }
    if (blockedOrOver) {
      addNotification({ title: 'Operación restringida', body: isBlocked ? 'Cliente bloqueado para fiados.' : 'Excede el límite asignado.', type: 'warning' });
      return;
    }

    const dueTs = creditType === 'installments'
      ? generatedInstallments[generatedInstallments.length - 1]?.dueDate || null
      : dueDateStr
      ? new Date(`${dueDateStr}T23:59:59`).getTime()
      : null;

    const plan: CreditPlanInput = {
      creditType,
      ratePolicy,
      originationRate: effRate,
      downPaymentUsd: downNumUsd,
      downPaymentMethod: hasDownPayment ? downMethod : undefined,
      downPaymentBank: hasDownPayment ? downBank : undefined,
      downPaymentCurrency: downCurrency,
      downPaymentNative: downCurrency === 'VES' ? parseFloat(downBs) || downNumUsd * effRate : downNumUsd,
      downPaymentRate: effRate,
      downPaymentRef: hasDownPayment ? downRef.trim() : undefined,
      dueAt: dueTs,
      autoRemind,
      overrideLimit: canManage && overrideLimit,
      walletUsedUsd: walletAppliedUsd,
      notes: notes.trim(),
      installments: creditType === 'installments' ? generatedInstallments : undefined,
      ...({ idempotencyKey: idemKey } as any),
    };

    setSubmitting(true);
    try {
      await onConfirmFiado(plan, cedulaLocal.trim() || undefined);
      onClose();
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 z-[100001] bg-black/55 backdrop-blur-sm flex items-center justify-center p-3 sm:p-4 animate-fade-in">
      <div className="bg-white dark:bg-zinc-900 w-full max-w-lg rounded-3xl shadow-2xl border border-gray-200/80 dark:border-white/10 overflow-hidden flex flex-col max-h-[92vh]">
        <div className="px-6 py-4 border-b border-gray-100 dark:border-white/5 flex items-center justify-between">
          <div>
            <h3 className="text-base font-bold text-gray-900 dark:text-white">Anotar fiado</h3>
            <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5 tabular-nums">
              {customerName || 'Cliente'} · {customerPhone}
              {currentDebt > 0 ? ` · Saldo previo ${fmtUsd(currentDebt)}` : ''}
            </p>
          </div>
          <button type="button" onClick={onClose} className="p-1.5 rounded-full hover:bg-gray-100 dark:hover:bg-white/10 text-gray-400 hover:text-gray-700 dark:hover:text-white">
            <X size={18} />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-5 sm:p-6 overflow-y-auto space-y-4">
          {(isBlocked || isOverLimit) && (
            <div className="p-3 rounded-2xl bg-rose-50 dark:bg-rose-950/30 border border-rose-200 dark:border-rose-900/50 text-xs text-rose-700 dark:text-rose-300 space-y-1.5">
              <div className="flex items-start gap-2 font-semibold">
                <ShieldAlert size={16} className="shrink-0 mt-0.5" />
                <span>
                  {isBlocked
                    ? 'Cliente bloqueado para nuevos fiados.'
                    : `Excede el límite (${fmtUsd(creditLimit)}). Saldo actual ${fmtUsd(currentDebt)} + nuevo ${fmtUsd(financedUsd)}.`}
                </span>
              </div>
              {canManage && (
                <label className="flex items-center gap-2 font-semibold cursor-pointer select-none pt-1">
                  <input type="checkbox" checked={overrideLimit} onChange={e => setOverrideLimit(e.target.checked)} className="rounded" />
                  <span>Autorizar excepción como supervisor</span>
                </label>
              )}
            </div>
          )}

          {(cfg?.require_cedula || !cedulaLocal) && (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5 items-center bg-gray-50 dark:bg-white/5 p-3 rounded-2xl border border-gray-200/60 dark:border-white/10">
              <div className="text-xs">
                <p className="font-semibold text-gray-700 dark:text-gray-200">Cédula / RIF {cfg?.require_cedula ? '*' : '(opcional)'}</p>
              </div>
              <input
                type="text"
                value={cedulaLocal}
                onChange={e => setCedulaLocal(e.target.value)}
                placeholder="V-12345678"
                className="px-3 py-1.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-mono font-semibold dark:text-white outline-none focus:border-ios-blue"
              />
            </div>
          )}

          <div>
            <label className="block text-[11px] font-semibold text-gray-500 mb-1.5">Modalidad</label>
            <div className="bg-gray-100 dark:bg-white/10 p-1 rounded-xl grid grid-cols-3 gap-1">
              {[
                { id: 'open_account', label: 'Cuenta abierta' },
                { id: 'installments', label: 'En cuotas' },
                { id: 'layaway', label: 'Apartado' },
              ].map(m => (
                <button
                  key={m.id}
                  type="button"
                  onClick={() => setCreditType(m.id as any)}
                  className={`py-2 rounded-lg text-xs font-semibold transition-all ${
                    creditType === m.id
                      ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-xs'
                      : 'text-gray-500 dark:text-gray-400 hover:text-gray-800'
                  }`}
                >
                  {m.label}
                </button>
              ))}
            </div>
          </div>

          <div>
            <label className="block text-[11px] font-semibold text-gray-500 mb-1.5">Tasa de referencia</label>
            <div className="grid grid-cols-3 gap-2">
              {(['bcv', 'euro_bcv', 'paralelo'] as CreditRatePolicy[]).map(rp => {
                const rVal = resolveRateByPolicy(rp, ratesMap);
                return (
                  <button
                    key={rp}
                    type="button"
                    onClick={() => setRatePolicy(rp)}
                    className={`px-2.5 py-2 rounded-xl border text-xs font-semibold flex flex-col items-center transition-colors ${
                      ratePolicy === rp
                        ? 'bg-ios-blue/5 border-ios-blue text-ios-blue'
                        : 'bg-white dark:bg-white/5 border-gray-200 dark:border-white/10 text-gray-600 dark:text-gray-400'
                    }`}
                  >
                    <span>{RATE_POLICY_LABELS[rp]}</span>
                    <span className="text-[10px] font-mono opacity-80">{rVal > 0 ? `Bs ${rVal.toFixed(2)}` : '-'}</span>
                  </button>
                );
              })}
            </div>
          </div>

          {creditType === 'installments' ? (
            <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200/70 dark:border-white/10 space-y-2.5">
              <div className="grid grid-cols-2 gap-2">
                <div>
                  <label className="block text-[10px] font-semibold text-gray-500 mb-1">Cuotas</label>
                  <select
                    value={installmentCount}
                    onChange={e => setInstallmentCount(Number(e.target.value))}
                    className="w-full px-2.5 py-1.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-semibold dark:text-white outline-none"
                  >
                    {[2, 3, 4, 6, 8, 12].map(n => <option key={n} value={n}>{n} cuotas</option>)}
                  </select>
                </div>
                <div>
                  <label className="block text-[10px] font-semibold text-gray-500 mb-1">Frecuencia</label>
                  <select
                    value={installmentFreqDays}
                    onChange={e => setInstallmentFreqDays(Number(e.target.value))}
                    className="w-full px-2.5 py-1.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-semibold dark:text-white outline-none"
                  >
                    <option value={7}>Cada 7 días</option>
                    <option value={15}>Quincenal</option>
                    <option value={30}>Mensual</option>
                  </select>
                </div>
              </div>
              <div className="max-h-24 overflow-y-auto space-y-1 text-[11px] pt-1 tabular-nums">
                {generatedInstallments.map(ins => (
                  <div key={ins.installmentNo} className="flex justify-between text-gray-600 dark:text-gray-300">
                    <span>Cuota {ins.installmentNo} · {new Date(ins.dueDate).toLocaleDateString('es-VE')}</span>
                    <strong className="font-mono">{fmtUsd(ins.amountUsd)}</strong>
                  </div>
                ))}
              </div>
            </div>
          ) : (
            <div>
              <label className="block text-[11px] font-semibold text-gray-500 mb-1.5">Fecha acordada</label>
              <div className="flex items-center gap-1.5 flex-wrap">
                {[0, 7, 15, 30].map(d => (
                  <button
                    key={d}
                    type="button"
                    onClick={() => setQuickTerm(d)}
                    className={`px-2.5 py-1.5 rounded-xl text-xs font-semibold border transition-colors ${
                      termDays === d
                        ? 'bg-gray-900 text-white border-gray-900 dark:bg-white dark:text-black'
                        : 'bg-gray-50 dark:bg-white/5 text-gray-600 dark:text-gray-300 border-gray-200 dark:border-white/10'
                    }`}
                  >
                    {d === 0 ? 'Hoy' : `${d}d`}
                  </button>
                ))}
                <div className="relative flex-1 min-w-[130px]">
                  <Calendar size={13} className="absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400" />
                  <input
                    type="date"
                    value={dueDateStr}
                    onChange={e => { setDueDateStr(e.target.value); setTermDays(-1); }}
                    className="w-full pl-8 pr-2.5 py-1.5 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs font-semibold dark:text-white outline-none"
                  />
                </div>
              </div>
            </div>
          )}

          <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200/70 dark:border-white/10 space-y-2.5">
            <label className="flex items-center justify-between cursor-pointer select-none">
              <span className="text-xs font-semibold text-gray-800 dark:text-white">Registrar inicial en caja</span>
              <input
                type="checkbox"
                checked={hasDownPayment}
                onChange={e => setHasDownPayment(e.target.checked)}
                className="rounded text-ios-blue"
              />
            </label>

            {hasDownPayment && (
              <div className="space-y-2 pt-2 border-t border-gray-200/70 dark:border-white/10">
                <div className="grid grid-cols-2 gap-2">
                  <div>
                    <label className="block text-[10px] font-semibold text-gray-500 mb-0.5">Inicial USD</label>
                    <input
                      type="number"
                      step="0.01"
                      min="0"
                      max={maxAfterWallet}
                      value={downUsd}
                      onChange={e => { setDownCurrency('USD'); handleDownUsdChange(e.target.value); }}
                      placeholder="0.00"
                      className="w-full px-2.5 py-1.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-bold tabular-nums dark:text-white outline-none"
                    />
                  </div>
                  <div>
                    <label className="block text-[10px] font-semibold text-gray-500 mb-0.5">Equivalente Bs</label>
                    <input
                      type="number"
                      step="0.01"
                      min="0"
                      value={downBs}
                      onChange={e => { setDownCurrency('VES'); handleDownBsChange(e.target.value); }}
                      placeholder="0.00"
                      className="w-full px-2.5 py-1.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-xs font-bold tabular-nums dark:text-white outline-none"
                    />
                  </div>
                </div>
                <div className="grid grid-cols-3 gap-2">
                  <select
                    value={downMethod}
                    onChange={e => setDownMethod(e.target.value)}
                    className="px-2 py-1.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-[11px] font-medium dark:text-white outline-none"
                  >
                    {activeMethods.map(m => <option key={m} value={m}>{m}</option>)}
                  </select>
                  <select
                    value={downBank}
                    onChange={e => setDownBank(e.target.value)}
                    className="px-2 py-1.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-[11px] dark:text-white outline-none"
                  >
                    <option value="">Banco</option>
                    {VE_BANKS.map(b => <option key={b} value={b}>{b}</option>)}
                  </select>
                  <input
                    type="text"
                    value={downRef}
                    onChange={e => setDownRef(e.target.value)}
                    placeholder="Referencia"
                    className="px-2 py-1.5 rounded-xl bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 text-[11px] font-mono dark:text-white outline-none"
                  />
                </div>
              </div>
            )}
          </div>

          <input
            type="text"
            value={notes}
            onChange={e => setNotes(e.target.value)}
            placeholder="Nota (opcional)"
            className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs outline-none dark:text-white"
          />

          <label className="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300 cursor-pointer select-none">
            <input type="checkbox" checked={autoRemind} onChange={e => setAutoRemind(e.target.checked)} className="rounded text-ios-blue" />
            <span>Recordatorios automáticos por WhatsApp</span>
          </label>

          <div className="p-4 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200/70 dark:border-white/10 flex items-center justify-between tabular-nums">
            <div className="text-xs text-gray-500 space-y-0.5">
              <div>Total: <strong className="text-gray-900 dark:text-white">{fmtUsd(totalUsd)}</strong></div>
              {walletAppliedUsd > 0 && <div className="text-ios-blue">Saldo a favor: -{fmtUsd(walletAppliedUsd)}</div>}
              {downNumUsd > 0 && <div className="text-emerald-600">Inicial hoy: -{fmtUsd(downNumUsd)}</div>}
            </div>
            <div className="text-right">
              <div className="text-[10px] font-semibold uppercase text-gray-400">Saldo pendiente</div>
              <div className="text-2xl font-black text-gray-900 dark:text-white leading-tight">{fmtUsd(financedUsd)}</div>
              {effRate > 0 && <div className="text-[11px] font-mono text-gray-500">{fmtBs(financedUsd, effRate)}</div>}
            </div>
          </div>

          <div className="flex justify-end gap-2 pt-2 border-t border-gray-100 dark:border-white/5">
            <button type="button" onClick={onClose} className="px-4 py-2 rounded-xl text-xs font-semibold text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10">
              Cancelar
            </button>
            <button
              type="submit"
              disabled={submitting || blockedOrOver || needsCedula || financedUsd <= 0.009}
              className="px-5 py-2.5 rounded-xl text-xs font-bold bg-ios-blue hover:brightness-110 text-white disabled:opacity-50 flex items-center gap-1.5 transition-all"
            >
              <CheckCircle2 size={15} /> {submitting ? 'Guardando...' : `Confirmar fiado (${fmtUsd(financedUsd)})`}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
};
