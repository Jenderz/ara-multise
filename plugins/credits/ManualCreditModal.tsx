import React, { useEffect, useMemo, useState } from 'react';
import { X, Calendar, CheckCircle2 } from 'lucide-react';
import { api } from '../../services/api';
import { useStore } from '../../context/StoreContext';
import { useNotification } from '../../context/NotificationContext';
import { CreditRatePolicy, RATE_POLICY_LABELS, buildIdempotencyKey, fmtBs, fmtUsd, resolveRateByPolicy } from './types';

interface ManualCreditModalProps {
  isOpen: boolean;
  onClose: () => void;
  defaultPhone?: string;
  defaultName?: string;
  onSuccess?: (res: any) => void;
}

export const ManualCreditModal: React.FC<ManualCreditModalProps> = ({
  isOpen,
  onClose,
  defaultPhone = '',
  defaultName = '',
  onSuccess,
}) => {
  const { customers, settings, exchangeRate, exchangeRateEuro, exchangeRateParalelo, activeExchangeRate } = useStore();
  const { addNotification } = useNotification();

  const cfg = settings?.credits_config;
  const ratesMap = useMemo(
    () => ({ bcv: exchangeRate, euro: exchangeRateEuro, paralelo: exchangeRateParalelo, active: activeExchangeRate }),
    [exchangeRate, exchangeRateEuro, exchangeRateParalelo, activeExchangeRate]
  );

  const [phone, setPhone] = useState(defaultPhone || '+58');
  const [name, setName] = useState(defaultName || '');
  const [cedula, setCedula] = useState('');
  const [amountUsd, setAmountUsd] = useState('');
  const [downPaymentUsd, setDownPaymentUsd] = useState('');
  const [isOpeningBalance, setIsOpeningBalance] = useState(false);
  const [ratePolicy, setRatePolicy] = useState<CreditRatePolicy>((cfg?.default_rate_policy || 'bcv') as CreditRatePolicy);
  const [dueDateStr, setDueDateStr] = useState('');
  const [autoRemind, setAutoRemind] = useState(Boolean(cfg?.default_auto_remind));
  const [sendWaNotify, setSendWaNotify] = useState(Boolean(cfg?.notify_on_credit_created));
  const [notes, setNotes] = useState('');
  const [showDropdown, setShowDropdown] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [idemKey, setIdemKey] = useState(() => buildIdempotencyKey('man'));

  useEffect(() => {
    if (isOpen) {
      setIdemKey(buildIdempotencyKey('man'));
      setPhone(defaultPhone || '+58');
      setName(defaultName || '');
      setCedula('');
      setAmountUsd('');
      setDownPaymentUsd('');
      setIsOpeningBalance(false);
      setRatePolicy((cfg?.default_rate_policy || settings?.currencyRateMode || 'bcv') as CreditRatePolicy);
      const d = new Date(Date.now() + (cfg?.default_term_days || 15) * 86400000);
      setDueDateStr(d.toISOString().split('T')[0]);
      setAutoRemind(Boolean(cfg?.default_auto_remind));
      setSendWaNotify(Boolean(cfg?.notify_on_credit_created));
      setNotes('');
    }
  }, [isOpen, defaultPhone, defaultName]);

  const suggestions = useMemo(() => {
    const q = (name || phone).toLowerCase().replace('+58', '').trim();
    if (!q || q.length < 2) return [];
    return (customers || [])
      .filter(c => c.name.toLowerCase().includes(q) || c.phone.includes(q))
      .slice(0, 6);
  }, [customers, name, phone]);

  if (!isOpen) return null;

  const amt = parseFloat(amountUsd) || 0;
  const down = Math.max(0, parseFloat(downPaymentUsd) || 0);
  const net = Math.max(0, Number((amt - down).toFixed(2)));
  const effRate = resolveRateByPolicy(ratePolicy, ratesMap);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (phone.replace(/\D+/g, '').length < 7) {
      addNotification({ title: 'Teléfono requerido', body: 'Ingresa el número de teléfono del cliente.', type: 'warning' });
      return;
    }
    if (amt <= 0.009 || net <= 0.009) {
      addNotification({ title: 'Monto inválido', body: 'El saldo debe ser mayor a $0.00.', type: 'warning' });
      return;
    }

    setSubmitting(true);
    try {
      const dueMs = dueDateStr ? new Date(`${dueDateStr}T23:59:59`).getTime() : null;
      const res = await api.creditsCreateManual({
        customer_phone: phone.trim(),
        customer_name: name.trim() || 'Cliente',
        customer_cedula: cedula.trim(),
        amount_usd: amt,
        down_payment_usd: down,
        is_opening_balance: isOpeningBalance,
        rate_policy: ratePolicy,
        origination_rate: effRate,
        due_at: dueMs,
        auto_remind: autoRemind,
        send_wa_notify: sendWaNotify,
        notes: notes.trim() || (isOpeningBalance ? 'Saldo inicial' : 'Fiado manual'),
        idempotency_key: idemKey,
      });

      addNotification({
        title: 'Cuenta registrada',
        body: `${res?.account?.code || ''} · ${fmtUsd(net)}`,
        type: 'success',
      });
      window.dispatchEvent(new CustomEvent('ara:credits_updated'));
      onSuccess?.(res);
      onClose();
    } catch (err: any) {
      addNotification({ title: 'Error', body: err?.message || 'No se pudo registrar la cuenta.', type: 'warning' });
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 z-[120] bg-black/50 backdrop-blur-sm flex items-center justify-center p-3 sm:p-4 animate-fade-in">
      <div className="bg-white dark:bg-zinc-900 w-full max-w-md rounded-3xl shadow-2xl border border-gray-200/80 dark:border-white/10 overflow-hidden flex flex-col max-h-[92vh]">
        <div className="px-6 py-4 border-b border-gray-100 dark:border-white/5 flex items-center justify-between">
          <div>
            <h3 className="text-base font-bold text-gray-900 dark:text-white">Saldo o cargo manual</h3>
            <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">Solo registra deuda, no descuenta inventario. Para fiar productos usa el POS.</p>
          </div>
          <button type="button" onClick={onClose} className="p-1.5 rounded-full hover:bg-gray-100 dark:hover:bg-white/10 text-gray-400 hover:text-gray-700 dark:hover:text-white">
            <X size={18} />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-5 sm:p-6 overflow-y-auto space-y-3.5">
          <div className="grid grid-cols-2 gap-1 p-1 rounded-xl bg-gray-100 dark:bg-white/10">
            <button
              type="button"
              onClick={() => { setIsOpeningBalance(false); setSendWaNotify(Boolean(cfg?.notify_on_credit_created)); }}
              className={`py-1.5 rounded-lg text-xs font-semibold transition-all ${!isOpeningBalance ? 'bg-white dark:bg-zinc-800 shadow-xs text-ios-blue' : 'text-gray-500'}`}
            >
              Fiado directo
            </button>
            <button
              type="button"
              onClick={() => { setIsOpeningBalance(true); setSendWaNotify(false); }}
              className={`py-1.5 rounded-lg text-xs font-semibold transition-all ${isOpeningBalance ? 'bg-white dark:bg-zinc-800 shadow-xs text-ios-blue' : 'text-gray-500'}`}
            >
              Saldo inicial
            </button>
          </div>

          <div className="relative space-y-2.5">
            <div className="grid grid-cols-2 gap-2.5">
              <div>
                <label className="block text-[11px] font-semibold text-gray-500 mb-1">Nombre *</label>
                <input
                  type="text"
                  value={name}
                  onChange={e => { setName(e.target.value); setShowDropdown(true); }}
                  placeholder="Ej: José Pérez"
                  className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs font-medium dark:text-white outline-none focus:border-ios-blue"
                  required
                />
              </div>
              <div>
                <label className="block text-[11px] font-semibold text-gray-500 mb-1">Teléfono *</label>
                <input
                  type="text"
                  value={phone}
                  onChange={e => { setPhone(e.target.value); setShowDropdown(true); }}
                  placeholder="+584121234567"
                  className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs font-mono font-medium dark:text-white outline-none focus:border-ios-blue"
                  required
                />
              </div>
            </div>

            {showDropdown && suggestions.length > 0 && (
              <div className="absolute left-0 right-0 top-15 z-20 bg-white dark:bg-zinc-900 border border-gray-200 dark:border-white/10 rounded-xl shadow-xl overflow-hidden max-h-40 overflow-y-auto">
                {suggestions.map(c => (
                  <button
                    key={c.phone}
                    type="button"
                    onClick={() => {
                      setName(c.name);
                      setPhone(c.phone);
                      if (c.cedula) setCedula(c.cedula);
                      setAutoRemind(Boolean(c.creditAutoRemind ?? cfg?.default_auto_remind));
                      setShowDropdown(false);
                    }}
                    className="w-full px-3 py-2 text-left text-xs hover:bg-gray-50 dark:hover:bg-white/5 flex justify-between items-center border-b last:border-b-0 border-gray-100 dark:border-white/5"
                  >
                    <span className="font-semibold text-gray-800 dark:text-white">{c.name}</span>
                    <span className="font-mono text-gray-400">{c.phone}</span>
                  </button>
                ))}
              </div>
            )}
          </div>

          <div className="grid grid-cols-2 gap-2.5">
            <div>
              <label className="block text-[11px] font-semibold text-gray-500 mb-1">Monto USD *</label>
              <input
                type="number"
                step="0.01"
                min="0.01"
                value={amountUsd}
                onChange={e => setAmountUsd(e.target.value)}
                placeholder="0.00"
                className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-sm font-bold tabular-nums dark:text-white outline-none focus:border-ios-blue"
                required
              />
            </div>
            <div>
              <label className="block text-[11px] font-semibold text-gray-500 mb-1">Inicial ($)</label>
              <input
                type="number"
                step="0.01"
                min="0"
                value={downPaymentUsd}
                onChange={e => setDownPaymentUsd(e.target.value)}
                placeholder="0.00"
                className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-sm font-semibold tabular-nums dark:text-white outline-none"
              />
            </div>
          </div>

          <div className="grid grid-cols-2 gap-2.5">
            <div>
              <label className="block text-[11px] font-semibold text-gray-500 mb-1">Tasa</label>
              <select
                value={ratePolicy}
                onChange={e => setRatePolicy(e.target.value as CreditRatePolicy)}
                className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs font-semibold dark:text-white outline-none"
              >
                {(['bcv', 'euro_bcv', 'paralelo'] as CreditRatePolicy[]).map(rp => (
                  <option key={rp} value={rp}>{RATE_POLICY_LABELS[rp]}</option>
                ))}
              </select>
            </div>
            <div>
              <label className="block text-[11px] font-semibold text-gray-500 mb-1">Vencimiento</label>
              <div className="relative">
                <Calendar size={13} className="absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400" />
                <input
                  type="date"
                  value={dueDateStr}
                  onChange={e => setDueDateStr(e.target.value)}
                  className="w-full pl-8 pr-2 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs font-semibold dark:text-white outline-none"
                />
              </div>
            </div>
          </div>

          <input
            type="text"
            value={notes}
            onChange={e => setNotes(e.target.value)}
            placeholder={isOpeningBalance ? 'Ej: Saldo anterior de libreta' : 'Concepto o referencia'}
            className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs outline-none dark:text-white"
          />

          <div className="space-y-2 pt-0.5">
            <label className="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300 cursor-pointer select-none">
              <input type="checkbox" checked={autoRemind} onChange={e => setAutoRemind(e.target.checked)} className="rounded text-ios-blue" />
              <span>Recordatorios automáticos por WhatsApp</span>
            </label>
            <label className="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300 cursor-pointer select-none">
              <input type="checkbox" checked={sendWaNotify} onChange={e => setSendWaNotify(e.target.checked)} className="rounded text-ios-blue" />
              <span>Enviar comprobante por WhatsApp ahora</span>
            </label>
          </div>

          {net > 0 && (
            <div className="p-3 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200/70 dark:border-white/10 flex justify-between items-center text-xs tabular-nums">
              <span className="font-semibold text-gray-500">Saldo neto a anotar</span>
              <span className="text-right font-black text-gray-900 dark:text-white">
                {fmtUsd(net)} {effRate > 0 ? <span className="block text-[10px] font-mono text-gray-500">{fmtBs(net, effRate)}</span> : null}
              </span>
            </div>
          )}

          <div className="flex justify-end gap-2 pt-2 border-t border-gray-100 dark:border-white/5">
            <button type="button" onClick={onClose} className="px-4 py-2 rounded-xl text-xs font-semibold text-gray-600 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-white/10">
              Cancelar
            </button>
            <button
              type="submit"
              disabled={submitting || net <= 0.009}
              className="px-5 py-2.5 rounded-xl text-xs font-bold bg-ios-blue hover:brightness-110 text-white disabled:opacity-50 flex items-center gap-1.5"
            >
              <CheckCircle2 size={15} /> {submitting ? 'Guardando...' : 'Guardar cuenta'}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
};
