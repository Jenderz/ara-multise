import React, { useEffect, useState } from 'react';
import { X, Printer, MessageCircle, Image as ImageIcon, Loader2, Download } from 'lucide-react';
import { api } from '../../services/api';
import { useStore } from '../../context/StoreContext';
import { useNotification } from '../../context/NotificationContext';
import { CREDIT_ENTRY_LABELS, CreditAccount, CreditLedgerEntry, fmtBs, fmtUsd } from './types';

interface CreditReceiptModalProps {
  isOpen: boolean;
  onClose: () => void;
  mode: 'receipt' | 'statement';
  receiptCode?: string;
  customerPhone?: string;
  customerName?: string;
}

export const CreditReceiptModal: React.FC<CreditReceiptModalProps> = ({
  isOpen,
  onClose,
  mode,
  receiptCode,
  customerPhone,
  customerName,
}) => {
  const { settings, activeExchangeRate } = useStore();
  const { addNotification } = useNotification();

  const [paperSize, setPaperSize] = useState<'58mm' | '80mm'>('80mm');
  const [loading, setLoading] = useState(false);
  const [entries, setEntries] = useState<CreditLedgerEntry[]>([]);
  const [accounts, setAccounts] = useState<CreditAccount[]>([]);
  const [customerInfo, setCustomerInfo] = useState<any>(null);
  const [remDebtUsd, setRemDebtUsd] = useState(0);
  const [pngUrl, setPngUrl] = useState<string | null>(null);
  const [genPng, setGenPng] = useState(false);
  const [sendingWa, setSendingWa] = useState(false);

  useEffect(() => {
    if (!isOpen) return;
    setPngUrl(null);
    const load = async () => {
      setLoading(true);
      try {
        if (mode === 'receipt' && receiptCode) {
          const res = await api.creditsGetReceipt(receiptCode);
          setEntries(res.entries || []);
          setCustomerInfo(res.customer || null);
          setRemDebtUsd(Number(res.remaining_debt_usd || 0));
          setAccounts([]);
        } else if (customerPhone) {
          const res = await api.creditsGetCustomerLedger(customerPhone);
          setAccounts(res.accounts || []);
          setEntries((res.ledger || []).slice(0, 15));
          setCustomerInfo(res.customer || null);
          setRemDebtUsd(Number(res.balance_usd || 0));
        }
      } catch (e: any) {
        addNotification({ title: 'Error', body: e?.message || 'No se pudo cargar el comprobante.', type: 'warning' });
      } finally {
        setLoading(false);
      }
    };
    load();
  }, [isOpen, mode, receiptCode, customerPhone]);

  if (!isOpen) return null;

  const targetPhone = customerInfo?.phone || customerPhone || entries[0]?.customer_phone || '';
  const targetName = customerInfo?.name || customerName || 'Cliente';
  const totalPaidReceipt = entries
    .filter(e => ['payment', 'down_payment', 'overpayment_credit', 'early_discount'].includes(e.entry_type))
    .reduce((s, e) => s + Number(e.amount_usd || 0), 0);

  const handlePrint = () => {
    window.print();
  };

  const handleGeneratePng = async () => {
    const target = mode === 'receipt' ? (receiptCode || '') : (targetPhone || '');
    if (!target) return;
    setGenPng(true);
    try {
      const res = await api.creditsGeneratePng(mode, target);
      if (res?.base64 || res?.url) {
        setPngUrl(res.base64 || res.url);
        addNotification({ title: 'PNG Listo', body: 'Comprobante visual generado correctamente.', type: 'success' });
      }
    } catch (e: any) {
      addNotification({ title: 'Error PNG', body: e?.message || 'No se pudo generar el PNG.', type: 'warning' });
    } finally {
      setGenPng(false);
    }
  };

  const handleWhatsApp = async () => {
    if (!targetPhone) return;
    setSendingWa(true);
    try {
      const crmEnabled = settings?.plugin_crm_enabled === true || (settings?.plugin_crm_enabled as any) === 'true';
      const res = await api.creditsSendReminder({
        customer_phone: targetPhone,
        send_via_crm: crmEnabled,
      });
      if (res?.crm_queued) {
        addNotification({ title: 'Enviado por CRM WhatsApp', body: `Comprobante enviado a ${targetName}.`, type: 'success' });
      } else {
        const cleanDigits = String(res?.wa_phone || targetPhone).replace(/\D+/g, '');
        const text = res?.message || `Hola ${targetName}, tu saldo pendiente en ${settings?.storeName || 'tienda'} es ${fmtUsd(remDebtUsd)}.`;
        window.open(`https://wa.me/${cleanDigits}?text=${encodeURIComponent(text)}`, '_blank', 'noopener,noreferrer');
      }
    } catch (e: any) {
      addNotification({ title: 'Error WhatsApp', body: e?.message || 'No se pudo enviar.', type: 'warning' });
    } finally {
      setSendingWa(false);
    }
  };

  const ticketCss = paperSize === '58mm' ? '58mm' : '80mm';

  return (
    <div className="fixed inset-0 z-[130] bg-black/70 backdrop-blur-sm flex items-center justify-center p-3 sm:p-4 animate-fade-in">
      <style>{`
        @media print {
          body * { visibility: hidden !important; }
          #ara-credit-ticket-print, #ara-credit-ticket-print * { visibility: visible !important; }
          #ara-credit-ticket-print {
            position: fixed !important; left: 0 !important; top: 0 !important;
            width: ${ticketCss} !important; margin: 0 !important; padding: 4mm !important;
            background: white !important; color: black !important; box-shadow: none !important;
          }
        }
      `}</style>

      <div className="bg-white dark:bg-[#1C1C1E] w-full max-w-lg rounded-2xl shadow-2xl border border-gray-200 dark:border-white/10 overflow-hidden flex flex-col max-h-[92vh]">
        <div className="px-4 py-3 border-b border-gray-100 dark:border-white/10 flex items-center justify-between">
          <div className="flex items-center gap-2">
            <h3 className="text-sm font-bold text-gray-900 dark:text-white">
              {mode === 'receipt' ? `Recibo ${receiptCode || ''}` : `Estado de Cuenta · ${targetName}`}
            </h3>
            <div className="flex bg-gray-100 dark:bg-white/10 rounded-lg p-0.5 text-[10px] font-bold">
              <button onClick={() => setPaperSize('58mm')} className={`px-2 py-0.5 rounded ${paperSize === '58mm' ? 'bg-white dark:bg-zinc-800 shadow text-gray-900 dark:text-white' : 'text-gray-500'}`}>58mm</button>
              <button onClick={() => setPaperSize('80mm')} className={`px-2 py-0.5 rounded ${paperSize === '80mm' ? 'bg-white dark:bg-zinc-800 shadow text-gray-900 dark:text-white' : 'text-gray-500'}`}>80mm</button>
            </div>
          </div>
          <button onClick={onClose} className="p-1.5 rounded-full hover:bg-gray-100 dark:hover:bg-white/10 text-gray-500">
            <X size={18} />
          </button>
        </div>

        <div className="p-4 overflow-y-auto flex-1 bg-gray-100 dark:bg-black/30 flex flex-col items-center gap-4">
          {loading ? (
            <div className="py-12 flex items-center gap-2 text-sm text-gray-500"><Loader2 size={18} className="animate-spin" /> Cargando comprobante...</div>
          ) : (
            <div
              id="ara-credit-ticket-print"
              style={{ width: paperSize === '58mm' ? '260px' : '320px' }}
              className="bg-white text-black p-5 rounded-xl shadow-md font-mono text-xs space-y-2.5 leading-relaxed"
            >
              <div className="text-center border-b border-dashed border-gray-300 pb-2">
                <div className="font-black text-sm uppercase">{settings?.storeName || 'TIENDA'}</div>
                <div className="text-[10px] text-gray-500">{mode === 'receipt' ? 'RECIBO DE ABONO / CRÉDITO' : 'ESTADO DE CUENTA'}</div>
                {receiptCode && <div className="font-bold text-xs mt-1">{receiptCode}</div>}
                <div className="text-[10px] text-gray-500">{new Date().toLocaleString('es-VE')}</div>
              </div>

              <div className="border-b border-dashed border-gray-300 pb-2 text-[11px] space-y-0.5">
                <div><strong>Cliente:</strong> {targetName}</div>
                {targetPhone && <div><strong>Tel:</strong> {targetPhone}</div>}
                {customerInfo?.cedula && <div><strong>CI/RIF:</strong> {customerInfo.cedula}</div>}
              </div>

              {mode === 'receipt' ? (
                <div className="space-y-1.5 border-b border-dashed border-gray-300 pb-2">
                  {entries.map(e => (
                    <div key={e.id} className="space-y-0.5">
                      <div className="flex justify-between font-bold">
                        <span>{CREDIT_ENTRY_LABELS[e.entry_type] || e.entry_type}</span>
                        <span>{fmtUsd(e.amount_usd)}</span>
                      </div>
                      <div className="text-[10px] text-gray-600 flex justify-between">
                        <span>{e.payment_method || '-'} {e.reference_code ? `Ref:${e.reference_code}` : ''}</span>
                        {e.currency_paid === 'VES' && Number(e.amount_native) > 0 && <span>Bs {Number(e.amount_native).toLocaleString('es-VE', { minimumFractionDigits: 2 })}</span>}
                      </div>
                    </div>
                  ))}
                  <div className="flex justify-between font-black text-sm pt-1 border-t border-gray-200">
                    <span>TOTAL ABONADO:</span>
                    <span>{fmtUsd(totalPaidReceipt)}</span>
                  </div>
                </div>
              ) : (
                <div className="space-y-1.5 border-b border-dashed border-gray-300 pb-2">
                  <div className="font-bold text-[10px] uppercase text-gray-500">Cuentas Activas</div>
                  {accounts.filter(a => ['active', 'partial', 'overdue'].includes(a.status)).map(a => (
                    <div key={a.id} className="flex justify-between text-[11px]">
                      <span>{a.code} ({new Date(Number(a.issued_at)).toLocaleDateString('es-VE')})</span>
                      <strong>{fmtUsd(a.balance_usd)}</strong>
                    </div>
                  ))}
                </div>
              )}

              <div className="text-center pt-1">
                <div className="text-[10px] text-gray-500">SALDO PENDIENTE ACTUAL</div>
                <div className="text-lg font-black">{fmtUsd(remDebtUsd)}</div>
                {activeExchangeRate > 0 && remDebtUsd > 0 && (
                  <div className="text-[10px] text-gray-600">{fmtBs(remDebtUsd, activeExchangeRate)}</div>
                )}
                {Number(customerInfo?.walletBalanceUsd || 0) > 0.009 && (
                  <div className="text-[11px] font-bold text-indigo-700 mt-1">
                    Saldo a favor: {fmtUsd(customerInfo.walletBalanceUsd)}
                  </div>
                )}
              </div>

              <div className="text-center text-[9px] text-gray-500 pt-2 border-t border-dashed border-gray-300">
                {settings?.credits_config?.ticket_disclaimer || 'Gracias por su pago.'}
              </div>
            </div>
          )}

          {pngUrl && (
            <div className="w-full flex flex-col items-center gap-2 bg-white dark:bg-zinc-900 p-3 rounded-xl border border-gray-200 dark:border-white/10">
              <img src={pngUrl} alt="PNG Comprobante" className="max-h-60 rounded-lg border border-gray-200" />
              <a
                href={pngUrl}
                download={`${mode === 'receipt' ? (receiptCode || 'recibo') : 'estado_cuenta'}.png`}
                className="text-xs font-bold text-ios-blue flex items-center gap-1 hover:underline"
              >
                <Download size={13} /> Descargar imagen PNG
              </a>
            </div>
          )}
        </div>

        <div className="px-4 py-3 border-t border-gray-100 dark:border-white/10 flex flex-wrap justify-between gap-2">
          <button
            type="button"
            onClick={handleGeneratePng}
            disabled={genPng}
            className="px-3 py-2 rounded-xl text-xs font-bold bg-gray-100 hover:bg-gray-200 text-gray-700 dark:bg-white/10 dark:text-gray-200 flex items-center gap-1.5"
          >
            <ImageIcon size={14} /> {genPng ? 'Generando...' : 'Imagen PNG'}
          </button>
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={handleWhatsApp}
              disabled={sendingWa || !targetPhone}
              className="px-3.5 py-2 rounded-xl text-xs font-bold bg-gray-100 hover:bg-gray-200 dark:bg-white/10 text-gray-800 dark:text-white flex items-center gap-1.5 disabled:opacity-50"
            >
              <MessageCircle size={14} /> {sendingWa ? 'Enviando...' : 'WhatsApp'}
            </button>
            <button
              type="button"
              onClick={handlePrint}
              className="px-4 py-2 rounded-xl text-xs font-bold bg-ios-blue hover:brightness-110 text-white flex items-center gap-1.5"
            >
              <Printer size={14} /> Imprimir
            </button>
          </div>
        </div>
      </div>
    </div>
  );
};
