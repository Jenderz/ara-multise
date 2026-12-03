import React, { useMemo, useRef, useState } from 'react';
import {
    AlertTriangle,
    BarChart3,
    Bell,
    CheckCheck,
    CheckCircle2,
    CreditCard,
    ExternalLink,
    FileText,
    Loader2,
    MessageCircle,
    Moon,
    PackageCheck,
    RotateCcw,
    Send,
    ShieldCheck,
} from 'lucide-react';
import { CrmNotifyConfig, CrmNotifyTemplateKey, CrmNotifyTemplates } from '../../../types';
import { api } from '../../../services/api';
import { Card, Button, Badge } from '../../UIComponents';
import { useStore } from '../../../context/StoreContext';
import { isCreditsPluginEnabled } from '../../../plugins/credits';

export interface CrmBasicNotifyToggles {
    notify_order_pending: boolean;
    notify_order_completed: boolean;
    notify_order_cancelled: boolean;
    notify_pos_receipt: boolean;
    notify_stock_arrival: boolean;
    notify_owner_daily: boolean;
}

export const IOSSwitch: React.FC<{
    checked: boolean;
    disabled?: boolean;
    onChange: (next: boolean) => void;
    label?: string;
}> = ({ checked, disabled, onChange, label }) => (
    <button
        type="button"
        role="switch"
        aria-checked={checked}
        aria-label={label}
        disabled={disabled}
        onClick={() => !disabled && onChange(!checked)}
        className={`relative inline-flex h-7 w-12 shrink-0 rounded-full border-2 border-transparent transition-colors duration-300 ease-in-out focus:outline-none ${
            disabled ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer'
        } ${checked ? 'bg-ios-blue shadow-lg shadow-ios-blue/30' : 'bg-gray-200 dark:bg-white/10'}`}
    >
        <span
            className={`pointer-events-none inline-block h-6 w-6 transform rounded-full bg-white shadow-md ring-0 transition duration-300 ease-in-out ${
                checked ? 'translate-x-5' : 'translate-x-0'
            }`}
        />
    </button>
);

export const SettingSwitchRow: React.FC<{
    title: string;
    description: string;
    checked: boolean;
    disabled?: boolean;
    onChange: (next: boolean) => void;
    children?: React.ReactNode;
}> = ({ title, description, checked, disabled, onChange, children }) => (
    <div className="py-3.5 px-4 space-y-3">
        <div className="flex items-start justify-between gap-4">
            <div className="min-w-0">
                <p className="text-xs sm:text-[13px] font-semibold text-gray-900 dark:text-white leading-snug">
                    {title}
                </p>
                <p className="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5 leading-relaxed">
                    {description}
                </p>
            </div>
            <IOSSwitch checked={checked} disabled={disabled} onChange={onChange} label={title} />
        </div>
        {children}
    </div>
);

interface CRMNotifyStudioProps {
    toggles: CrmBasicNotifyToggles;
    onToggleChange: (key: keyof CrmBasicNotifyToggles, value: boolean) => void;
    notifyCfg: CrmNotifyConfig;
    notifyDefaults: CrmNotifyTemplates;
    onNotifyCfgChange: React.Dispatch<React.SetStateAction<CrmNotifyConfig>>;
    ownerWa: string;
    isAdmin: boolean;
    isConnected: boolean;
}

const DAYS_LIST = [
    { id: 1, label: 'Lun' },
    { id: 2, label: 'Mar' },
    { id: 3, label: 'Mié' },
    { id: 4, label: 'Jue' },
    { id: 5, label: 'Vie' },
    { id: 6, label: 'Sáb' },
    { id: 7, label: 'Dom' },
];

type TemplateMeta = {
    key: CrmNotifyTemplateKey;
    label: string;
    badge: string;
    desc: string;
    hasPng?: 'budget' | 'receipt';
    vars: string[];
};

const TEMPLATE_META: TemplateMeta[] = [
    {
        key: 'order_pending',
        label: 'Presupuesto Nuevo (Pendiente)',
        badge: 'Con PNG Ámbar',
        desc: 'Se envía junto a la imagen del presupuesto cuando se crea un pedido pendiente.',
        hasPng: 'budget',
        vars: ['{cliente}', '{tienda}', '{pedido}', '{items}', '{total}', '{total_bs_paren}', '{entrega}', '{bloque_pago}', '{sede}'],
    },
    {
        key: 'order_pending_remind',
        label: 'Recordatorio de Presupuesto',
        badge: 'Recuperación',
        desc: 'Se envía tras X horas si el pedido sigue pendiente y el cliente no ha enviado capture.',
        vars: ['{cliente}', '{tienda}', '{pedido}', '{total}', '{total_bs_paren}', '{bloque_pago}', '{items}'],
    },
    {
        key: 'order_completed_pickup',
        label: 'Pago Confirmado - Retiro en Sede',
        badge: 'Con PNG Verde',
        desc: 'Avisa al cliente que su pago fue verificado y puede retirar en sucursal.',
        hasPng: 'receipt',
        vars: ['{cliente}', '{tienda}', '{pedido}', '{items}', '{total}', '{total_bs_paren}', '{metodo_pago}', '{sede}', '{direccion_sede_paren}'],
    },
    {
        key: 'order_completed_delivery',
        label: 'Pago Confirmado - Delivery / Envío',
        badge: 'Con PNG Verde',
        desc: 'Confirma el pago y avisa que el pedido entró en preparación para envío.',
        hasPng: 'receipt',
        vars: ['{cliente}', '{tienda}', '{pedido}', '{items}', '{total}', '{total_bs_paren}', '{metodo_pago}', '{direccion_cliente}'],
    },
    {
        key: 'order_completed_pos',
        label: 'Ticket Digital Mostrador (POS)',
        badge: 'Con PNG Verde',
        desc: 'Comprobante automático para ventas presenciales en caja.',
        hasPng: 'receipt',
        vars: ['{cliente}', '{tienda}', '{pedido}', '{items}', '{total}', '{total_bs_paren}', '{metodo_pago}', '{sede}'],
    },
    {
        key: 'order_cancelled',
        label: 'Pedido Cancelado',
        badge: 'Texto',
        desc: 'Aviso amable cuando un pedido pasa a estado cancelado.',
        vars: ['{cliente}', '{tienda}', '{pedido}', '{total}'],
    },
    {
        key: 'post_purchase',
        label: 'Seguimiento Post-Compra',
        badge: 'Fidelización',
        desc: 'Mensaje cordial X horas después de completar el pedido para confirmar recepción.',
        vars: ['{cliente}', '{tienda}', '{pedido}', '{link_tienda}'],
    },
    {
        key: 'waitlist_restock',
        label: 'Lista de Espera (Reposición)',
        badge: 'Con enlace',
        desc: 'Avisa a clientes anotados cuando entra stock del producto agotado.',
        vars: ['{tienda}', '{producto}', '{precio}', '{precio_bs_paren}', '{link}'],
    },
    {
        key: 'welcome_work',
        label: 'Auto-Bienvenida (En Horario)',
        badge: 'En horario',
        desc: 'Saludo automático cuando un cliente escribe y la tienda atiende con mensajes automáticos.',
        vars: ['{cliente}', '{tienda}', '{link_tienda}', '{horario}'],
    },
    {
        key: 'welcome_offhours',
        label: 'Auto-Respuesta Fuera de Horario',
        badge: 'Fuera de horario',
        desc: 'Respuesta nocturna o de fin de semana con horario y catálogo online.',
        vars: ['{cliente}', '{tienda}', '{link_tienda}', '{horario}'],
    },
    {
        key: 'owner_dispatch',
        label: 'Alerta de Despacho al Dueño',
        badge: 'Interno',
        desc: 'Resumen listo para despachar enviado al WhatsApp del dueño o encargado.',
        vars: ['{pedido}', '{entrega}', '{cliente}', '{telefono}', '{sede_o_direccion}', '{metodo_pago}', '{total}', '{items}'],
    },
    {
        key: 'owner_new_order',
        label: 'Alerta de Pedido Web Nuevo al Dueño',
        badge: 'Interno',
        desc: 'Aviso inmediato al dueño cuando entra un pedido web desde la tienda online.',
        vars: ['{pedido}', '{tienda}', '{cliente}', '{telefono}', '{entrega}', '{total}', '{total_bs_paren}', '{items}'],
    },
    {
        key: 'capture_ack',
        label: 'Acuse de Recibido de Capture',
        badge: 'Verificación',
        desc: 'Confirmación automática enviada al cliente cuando adjunta su comprobante de pago.',
        vars: ['{cliente}', '{tienda}', '{pedido}', '{pedido_paren}'],
    },
    {
        key: 'credit_originated',
        label: 'Crédito / Fiado Anotado',
        badge: 'Créditos · PNG',
        desc: 'Comprobante enviado al anotar un fiado o venta por cuotas en el POS.',
        vars: ['{cliente}', '{tienda}', '{codigo}', '{total}', '{inicial}', '{saldo}', '{saldo_bs_paren}', '{vencimiento}'],
    },
    {
        key: 'credit_payment_receipt',
        label: 'Recibo de Abono a Crédito',
        badge: 'Créditos · PNG',
        desc: 'Confirmación automática enviada con recibo PNG al abonar una cuota o saldo.',
        vars: ['{cliente}', '{tienda}', '{recibo}', '{abono}', '{abono_bs_paren}', '{saldo}', '{saldo_bs_paren}'],
    },
    {
        key: 'credit_paid_off',
        label: 'Cuenta Saldada por Completo',
        badge: 'Créditos · PNG',
        desc: 'Felicitación al cliente cuando cancela el 100% de su libreta o cuenta fiada.',
        vars: ['{cliente}', '{tienda}', '{recibo}', '{abono}', '{abono_bs_paren}'],
    },
    {
        key: 'credit_remind_pre',
        label: 'Recordatorio Preventivo (Antes de Vencer)',
        badge: 'Créditos · Auto',
        desc: 'Aviso amable N días antes de la fecha acordada (solo cuentas con auto-recordatorio).',
        vars: ['{cliente}', '{tienda}', '{codigo}', '{saldo}', '{saldo_bs_paren}', '{vencimiento}', '{tasa}', '{bloque_pago}'],
    },
    {
        key: 'credit_due_today',
        label: 'Recordatorio Día del Vencimiento',
        badge: 'Créditos · Auto',
        desc: 'Aviso cortés el mismo día que vence el compromiso de pago.',
        vars: ['{cliente}', '{tienda}', '{codigo}', '{saldo}', '{saldo_bs_paren}', '{tasa}', '{bloque_pago}'],
    },
    {
        key: 'credit_overdue',
        label: 'Recordatorio Saldo Vencido',
        badge: 'Créditos · Auto',
        desc: 'Seguimiento amigable cuando una cuenta supera su fecha acordada sin abonos.',
        vars: ['{cliente}', '{tienda}', '{codigo}', '{saldo}', '{saldo_bs_paren}', '{vencimiento}', '{bloque_pago}'],
    },
];

function renderWhatsAppRichText(text: string): React.ReactNode {
    const lines = text.split('\n');
    return lines.map((line, lineIdx) => {
        const parts: React.ReactNode[] = [];
        const regex = /(\*[^*]+\*|_[^_]+_)/g;
        let lastIdx = 0;
        let match: RegExpExecArray | null;
        let partIdx = 0;
        while ((match = regex.exec(line)) !== null) {
            if (match.index > lastIdx) {
                parts.push(line.slice(lastIdx, match.index));
            }
            const token = match[0];
            if (token.startsWith('*') && token.endsWith('*')) {
                parts.push(<strong key={`${lineIdx}-${partIdx++}`} className="font-bold">{token.slice(1, -1)}</strong>);
            } else if (token.startsWith('_') && token.endsWith('_')) {
                parts.push(<em key={`${lineIdx}-${partIdx++}`} className="italic opacity-80">{token.slice(1, -1)}</em>);
            }
            lastIdx = match.index + token.length;
        }
        if (lastIdx < line.length) {
            parts.push(line.slice(lastIdx));
        }
        return (
            <React.Fragment key={lineIdx}>
                {parts}
                {lineIdx < lines.length - 1 && <br />}
            </React.Fragment>
        );
    });
}

export const CRMNotifyStudio: React.FC<CRMNotifyStudioProps> = ({
    toggles,
    onToggleChange,
    notifyCfg,
    notifyDefaults,
    onNotifyCfgChange,
    ownerWa,
    isAdmin,
    isConnected,
}) => {
    const { settings } = useStore();
    const creditsEnabled = isCreditsPluginEnabled(settings);
    const visibleTemplates = useMemo(
        () => creditsEnabled ? TEMPLATE_META : TEMPLATE_META.filter(t => !t.key.startsWith('credit_')),
        [creditsEnabled]
    );

    const [studioTab, setStudioTab] = useState<'rules' | 'payment' | 'templates'>('rules');
    const [selectedTpl, setSelectedTpl] = useState<CrmNotifyTemplateKey>('order_pending');
    const [testPhone, setTestPhone] = useState<string>('');
    const [testingKey, setTestingKey] = useState<string | null>(null);
    const [testResult, setTestResult] = useState<{ ok: boolean; msg: string; mediaUrl?: string | null } | null>(null);
    const textareaRef = useRef<HTMLTextAreaElement | null>(null);

    const activeMeta = useMemo(
        () => visibleTemplates.find(t => t.key === selectedTpl) || visibleTemplates[0],
        [selectedTpl, visibleTemplates]
    );
    const effectiveTplKey = activeMeta.key;

    const currentTemplateText = notifyCfg.templates?.[effectiveTplKey] || notifyDefaults[effectiveTplKey] || '';

    const previewText = useMemo(() => {
        const payBlock = notifyCfg.include_payment_in_pending
            ? (notifyCfg.payment_instructions.trim()
                ? `\n*Datos de pago:*\n${notifyCfg.payment_instructions.trim()}\n`
                : '\n*Métodos aceptados:* Pago Móvil · Zelle · Efectivo\n')
            : '';
        const itemsTxt = notifyCfg.include_items_in_text
            ? '- 2x Producto Destacado (Negro/M): $30.00\n- 1x Accesorio Premium: $15.00'
            : '';
        const sampleVars: Record<string, string> = {
            '{tienda}': 'Tu Tienda',
            '{cliente}': 'María González',
            '{telefono}': '584141234567',
            '{pedido}': 'A1B2C3D4',
            '{pedido_paren}': ' (Ref #A1B2C3D4)',
            '{items}': itemsTxt,
            '{total}': '$45.00',
            '{total_bs}': 'Bs 2.925,00',
            '{total_bs_paren}': ' (Bs 2.925,00)',
            '{tasa}': 'Bs 65,00',
            '{metodo_pago}': 'Pago Móvil',
            '{entrega}': effectiveTplKey === 'order_completed_pickup' ? 'Retiro en Sede Principal' : 'Delivery / Envío',
            '{sede}': 'Sede Principal',
            '{direccion_sede}': 'C.C. Central, Local 12',
            '{direccion_sede_paren}': ' (C.C. Central, Local 12)',
            '{direccion_cliente}': 'Av. Principal, Edif. Sol, Piso 3',
            '{sede_o_direccion}': 'Dirección: Av. Principal, Edif. Sol, Piso 3',
            '{bloque_pago}': payBlock,
            '{link_tienda}': 'https://tutienda.com',
            '{horario}': `Lun-Sáb ${notifyCfg.work_start} - ${notifyCfg.work_end}`,
            '{producto}': 'Producto Estrella (Talla M)',
            '{precio}': '$25.00',
            '{precio_bs}': 'Bs 1.625,00',
            '{precio_bs_paren}': ' (Bs 1.625,00)',
            '{link}': 'https://tutienda.com/product/producto-estrella--123',
        };
        let rendered = currentTemplateText;
        for (const [k, v] of Object.entries(sampleVars)) {
            rendered = rendered.split(k).join(v);
        }
        return rendered.replace(/\n{3,}/g, '\n\n').trim();
    }, [currentTemplateText, notifyCfg, effectiveTplKey]);

    const handleInsertVar = (token: string) => {
        if (!isAdmin) return;
        const ta = textareaRef.current;
        if (ta) {
            const start = ta.selectionStart ?? currentTemplateText.length;
            const end = ta.selectionEnd ?? currentTemplateText.length;
            const nextVal = currentTemplateText.slice(0, start) + token + currentTemplateText.slice(end);
            onNotifyCfgChange(prev => ({
                ...prev,
                templates: { ...prev.templates, [effectiveTplKey]: nextVal },
            }));
            window.requestAnimationFrame(() => {
                ta.focus();
                ta.setSelectionRange(start + token.length, start + token.length);
            });
        } else {
            onNotifyCfgChange(prev => ({
                ...prev,
                templates: { ...prev.templates, [effectiveTplKey]: `${currentTemplateText} ${token}` },
            }));
        }
    };

    const handleResetTemplate = () => {
        if (!isAdmin) return;
        const defVal = notifyDefaults[effectiveTplKey];
        if (!defVal) return;
        onNotifyCfgChange(prev => ({
            ...prev,
            templates: { ...prev.templates, [effectiveTplKey]: defVal },
        }));
    };

    const handleAppendPaymentPreset = (snippet: string) => {
        if (!isAdmin) return;
        onNotifyCfgChange(prev => {
            const cur = prev.payment_instructions.trim();
            const next = cur ? `${cur}\n${snippet}` : snippet;
            return { ...prev, payment_instructions: next.slice(0, 800) };
        });
    };

    const handleSendTest = async (templateKeyToSend: string) => {
        if (!isAdmin || testingKey) return;
        const phoneToUse = (testPhone || ownerWa || '').trim();
        if (!phoneToUse) {
            setTestResult({ ok: false, msg: 'Escribe un número WhatsApp destino (ej. 584141234567) o configura el WhatsApp del Dueño.' });
            return;
        }
        setTestingKey(templateKeyToSend);
        setTestResult(null);
        try {
            const res = await api.crmTestNotify({
                template_key: templateKeyToSend,
                target_phone: phoneToUse,
                notify_config: notifyCfg,
            });
            if (res?.ok) {
                setTestResult({
                    ok: true,
                    msg: `Prueba enviada correctamente a +${res.sent_to}.`,
                    mediaUrl: res.media_url || null,
                });
            }
        } catch (err: any) {
            setTestResult({ ok: false, msg: err?.message || 'No se pudo enviar el aviso de prueba.' });
        } finally {
            setTestingKey(null);
        }
    };

    return (
        <Card className="p-5 sm:p-6 space-y-6">
            {/* Cabecera */}
            <div className="flex flex-col md:flex-row md:items-center justify-between gap-4 border-b border-gray-100 dark:border-white/10 pb-4">
                <div>
                    <div className="flex items-center gap-2 flex-wrap">
                        <Bell size={18} className="text-ios-blue" />
                        <h3 className="font-bold text-base text-gray-900 dark:text-white">
                            Mensajes Automáticos de Pedidos
                        </h3>
                        <Badge color="gray">Operación continua</Badge>
                    </div>
                    <p className="text-xs text-gray-500 dark:text-gray-400 mt-1">
                        Presupuestos y comprobantes en imagen, recordatorios de pago, bienvenida por horario y alertas operativas.
                    </p>
                </div>

                {/* Navegación interna */}
                <div className="bg-gray-100 dark:bg-white/10 p-1 rounded-xl flex w-full md:w-auto overflow-x-auto no-scrollbar shrink-0">
                    {[
                        { id: 'rules', label: 'Reglas y Horarios', icon: ShieldCheck },
                        { id: 'payment', label: 'Datos de Pago', icon: CreditCard },
                        { id: 'templates', label: 'Plantillas y Pruebas', icon: FileText },
                    ].map(tab => {
                        const Icon = tab.icon;
                        const active = studioTab === tab.id;
                        return (
                            <button
                                key={tab.id}
                                type="button"
                                onClick={() => setStudioTab(tab.id as 'rules' | 'payment' | 'templates')}
                                className={`flex-1 md:flex-none flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap ${
                                    active
                                        ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-sm'
                                        : 'text-gray-500 dark:text-gray-400 hover:text-gray-700'
                                }`}
                            >
                                <Icon size={14} /> {tab.label}
                            </button>
                        );
                    })}
                </div>
            </div>

            {/* SUB-TAB 1: REGLAS Y HORARIOS */}
            {studioTab === 'rules' && (
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
                    {/* Columna izquierda: Pedidos + Seguimiento */}
                    <div className="lg:col-span-6 space-y-5">
                        <div className="space-y-2">
                            <p className="text-[11px] font-bold uppercase tracking-wider text-gray-400 flex items-center gap-1.5 px-1">
                                <PackageCheck size={13} className="text-ios-blue" /> Ciclo de Pedidos y Comprobantes
                            </p>
                            <div className="rounded-2xl border border-gray-200 dark:border-white/10 divide-y divide-gray-100 dark:divide-white/5 bg-white dark:bg-zinc-900/60 overflow-hidden">
                                <SettingSwitchRow
                                    title="Omitir redirección a WhatsApp en la tienda"
                                    description="Con WhatsApp conectado, el cliente confirma su compra sin salir de la tienda y recibe el presupuesto directo en su chat."
                                    checked={notifyCfg.skip_checkout_wa_redirect}
                                    disabled={!isAdmin}
                                    onChange={v => onNotifyCfgChange(p => ({ ...p, skip_checkout_wa_redirect: v }))}
                                />
                                <SettingSwitchRow
                                    title="Enviar presupuesto automático al crear pedido"
                                    description="Envía imagen del presupuesto con detalle, tasa de cambio y datos de pago."
                                    checked={toggles.notify_order_pending}
                                    disabled={!isAdmin}
                                    onChange={v => onToggleChange('notify_order_pending', v)}
                                />
                                <SettingSwitchRow
                                    title="Confirmación de pago (Delivery / Retiro)"
                                    description="Avisa al cliente con dirección de retiro o inicio de preparación."
                                    checked={toggles.notify_order_completed}
                                    disabled={!isAdmin}
                                    onChange={v => onToggleChange('notify_order_completed', v)}
                                />
                                <SettingSwitchRow
                                    title="Adjuntar comprobante pagado en imagen"
                                    description="Genera recibo gráfico al aprobar el pago o emitir ticket en caja."
                                    checked={notifyCfg.send_receipt_png_completed}
                                    disabled={!isAdmin}
                                    onChange={v => onNotifyCfgChange(p => ({ ...p, send_receipt_png_completed: v }))}
                                />
                                <SettingSwitchRow
                                    title="Ticket digital automático en ventas de caja (POS)"
                                    description="Si el cliente tiene teléfono registrado, recibe su comprobante por WhatsApp."
                                    checked={toggles.notify_pos_receipt}
                                    disabled={!isAdmin}
                                    onChange={v => onToggleChange('notify_pos_receipt', v)}
                                />
                                <SettingSwitchRow
                                    title="Aviso de pedido cancelado"
                                    description="Informa al cliente e invita a escribir por el chat si fue un error."
                                    checked={toggles.notify_order_cancelled}
                                    disabled={!isAdmin}
                                    onChange={v => onToggleChange('notify_order_cancelled', v)}
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <p className="text-[11px] font-bold uppercase tracking-wider text-gray-400 px-1">
                                Seguimiento y Reposición
                            </p>
                            <div className="rounded-2xl border border-gray-200 dark:border-white/10 divide-y divide-gray-100 dark:divide-white/5 bg-white dark:bg-zinc-900/60 overflow-hidden">
                                <SettingSwitchRow
                                    title="Recordatorio de presupuesto sin pago"
                                    description="Solo se envía si el pedido sigue pendiente y aún no llega capture."
                                    checked={notifyCfg.pending_reminder_enabled}
                                    disabled={!isAdmin}
                                    onChange={v => onNotifyCfgChange(p => ({ ...p, pending_reminder_enabled: v }))}
                                >
                                    {notifyCfg.pending_reminder_enabled && (
                                        <div className="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300 pt-1">
                                            <span>Enviar después de</span>
                                            <input
                                                type="number"
                                                min={1}
                                                max={48}
                                                disabled={!isAdmin}
                                                value={notifyCfg.pending_reminder_hours}
                                                onChange={e => onNotifyCfgChange(p => ({ ...p, pending_reminder_hours: Math.max(1, Math.min(48, Number(e.target.value) || 3)) }))}
                                                className="w-16 px-2 py-1 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white font-bold text-center border border-gray-200 dark:border-white/10 outline-none"
                                            />
                                            <span>horas (respeta horario nocturno)</span>
                                        </div>
                                    )}
                                </SettingSwitchRow>

                                <SettingSwitchRow
                                    title="Seguimiento post-compra"
                                    description="Pregunta al cliente si recibió todo conforme después de completar su pedido."
                                    checked={notifyCfg.post_purchase_enabled}
                                    disabled={!isAdmin}
                                    onChange={v => onNotifyCfgChange(p => ({ ...p, post_purchase_enabled: v }))}
                                >
                                    {notifyCfg.post_purchase_enabled && (
                                        <div className="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300 pt-1">
                                            <span>Enviar después de</span>
                                            <input
                                                type="number"
                                                min={2}
                                                max={168}
                                                disabled={!isAdmin}
                                                value={notifyCfg.post_purchase_hours}
                                                onChange={e => onNotifyCfgChange(p => ({ ...p, post_purchase_hours: Math.max(2, Math.min(168, Number(e.target.value) || 24)) }))}
                                                className="w-16 px-2 py-1 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white font-bold text-center border border-gray-200 dark:border-white/10 outline-none"
                                            />
                                            <span>horas de completada la venta</span>
                                        </div>
                                    )}
                                </SettingSwitchRow>

                                <SettingSwitchRow
                                    title="Avisar a lista de espera al entrar mercancía"
                                    description="Notifica variante, precio en divisas y bolívares, más el enlace al producto."
                                    checked={toggles.notify_stock_arrival}
                                    disabled={!isAdmin}
                                    onChange={v => onToggleChange('notify_stock_arrival', v)}
                                />
                            </div>
                        </div>
                    </div>

                    {/* Columna derecha: Dueño + Cortesía Nocturna + Auto-Bienvenida */}
                    <div className="lg:col-span-6 space-y-5">
                        <div className="space-y-2">
                            <p className="text-[11px] font-bold uppercase tracking-wider text-gray-400 px-1">
                                Alertas al WhatsApp del Dueño {ownerWa ? `(${ownerWa})` : '(sin configurar)'}
                            </p>
                            <div className="rounded-2xl border border-gray-200 dark:border-white/10 divide-y divide-gray-100 dark:divide-white/5 bg-white dark:bg-zinc-900/60 overflow-hidden">
                                <SettingSwitchRow
                                    title="Avisar al recibir un pedido web nuevo"
                                    description="Te notifica por WhatsApp apenas un cliente realiza una compra en la tienda."
                                    checked={notifyCfg.new_order_owner_alert}
                                    disabled={!isAdmin}
                                    onChange={v => onNotifyCfgChange(p => ({ ...p, new_order_owner_alert: v }))}
                                />
                                <SettingSwitchRow
                                    title="Aviso de despacho al confirmar delivery o retiro"
                                    description="Envía resumen de cliente, dirección o sede, pago e ítems listo para preparar."
                                    checked={notifyCfg.dispatch_owner_alert}
                                    disabled={!isAdmin}
                                    onChange={v => onNotifyCfgChange(p => ({ ...p, dispatch_owner_alert: v }))}
                                />
                                <SettingSwitchRow
                                    title="Cierre diario de caja (20:30) y alertas de merma"
                                    description="Ventas USD y bolívares, ticket promedio, desglose por método, más vendidos y stock bajo."
                                    checked={toggles.notify_owner_daily}
                                    disabled={!isAdmin}
                                    onChange={v => onToggleChange('notify_owner_daily', v)}
                                />
                                <SettingSwitchRow
                                    title="Alerta instantánea de stock bajo o agotado"
                                    description="Avisa cuando una venta baja un producto de su mínimo configurado (máximo una por día)."
                                    checked={notifyCfg.low_stock_owner_alert}
                                    disabled={!isAdmin}
                                    onChange={v => onNotifyCfgChange(p => ({ ...p, low_stock_owner_alert: v }))}
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <p className="text-[11px] font-bold uppercase tracking-wider text-gray-400 px-1">
                                Horarios de Envío y Bienvenida
                            </p>
                            <div className="rounded-2xl border border-gray-200 dark:border-white/10 divide-y divide-gray-100 dark:divide-white/5 bg-white dark:bg-zinc-900/60 overflow-hidden">
                                <SettingSwitchRow
                                    title="Horario nocturno (no molestar)"
                                    description="Pospone recordatorios, post-compra y reposición nocturnos hasta la mañana siguiente. Presupuestos y pagos siempre salen al instante."
                                    checked={notifyCfg.quiet_hours_enabled}
                                    disabled={!isAdmin}
                                    onChange={v => onNotifyCfgChange(p => ({ ...p, quiet_hours_enabled: v }))}
                                >
                                    {notifyCfg.quiet_hours_enabled && (
                                        <div className="grid grid-cols-2 gap-3 text-xs pt-1">
                                            <div>
                                                <label className="text-[10px] font-bold text-gray-400 uppercase flex items-center gap-1 mb-1">
                                                    <Moon size={11} /> Pausar desde
                                                </label>
                                                <input
                                                    type="time"
                                                    disabled={!isAdmin}
                                                    value={notifyCfg.quiet_start}
                                                    onChange={e => onNotifyCfgChange(p => ({ ...p, quiet_start: e.target.value }))}
                                                    className="w-full p-2 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white border border-gray-200 dark:border-white/10 outline-none"
                                                />
                                            </div>
                                            <div>
                                                <label className="text-[10px] font-bold text-gray-400 uppercase block mb-1">
                                                    Reanudar a las
                                                </label>
                                                <input
                                                    type="time"
                                                    disabled={!isAdmin}
                                                    value={notifyCfg.quiet_end}
                                                    onChange={e => onNotifyCfgChange(p => ({ ...p, quiet_end: e.target.value }))}
                                                    className="w-full p-2 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white border border-gray-200 dark:border-white/10 outline-none"
                                                />
                                            </div>
                                        </div>
                                    )}
                                </SettingSwitchRow>

                                <SettingSwitchRow
                                    title="Saludo automático de bienvenida y fuera de horario"
                                    description="Cuando el asistente conversacional no está activo, responde el primer mensaje según el horario laboral y registra captures de pago."
                                    checked={notifyCfg.auto_welcome_enabled}
                                    disabled={!isAdmin}
                                    onChange={v => onNotifyCfgChange(p => ({ ...p, auto_welcome_enabled: v }))}
                                >
                                    {notifyCfg.auto_welcome_enabled && (
                                        <div className="space-y-3 pt-1">
                                            <div className="flex flex-wrap gap-1.5">
                                                {DAYS_LIST.map(d => {
                                                    const active = notifyCfg.work_days.includes(d.id);
                                                    return (
                                                        <button
                                                            key={d.id}
                                                            type="button"
                                                            disabled={!isAdmin}
                                                            onClick={() => onNotifyCfgChange(prev => ({
                                                                ...prev,
                                                                work_days: active
                                                                    ? prev.work_days.filter(x => x !== d.id)
                                                                    : [...prev.work_days, d.id].sort(),
                                                            }))}
                                                            className={`px-2.5 py-1 rounded-lg text-[11px] font-bold transition-colors ${
                                                                active
                                                                    ? 'bg-ios-blue text-white'
                                                                    : 'bg-gray-100 dark:bg-zinc-800 text-gray-500 dark:text-gray-400'
                                                            }`}
                                                        >
                                                            {d.label}
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                            <div className="grid grid-cols-3 gap-2 text-xs">
                                                <div>
                                                    <label className="text-[10px] font-bold text-gray-400 uppercase flex items-center gap-1 mb-1">
                                                        <MessageCircle size={11} /> Apertura
                                                    </label>
                                                    <input
                                                        type="time"
                                                        disabled={!isAdmin}
                                                        value={notifyCfg.work_start}
                                                        onChange={e => onNotifyCfgChange(p => ({ ...p, work_start: e.target.value }))}
                                                        className="w-full p-2 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white border border-gray-200 dark:border-white/10 outline-none"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="text-[10px] font-bold text-gray-400 uppercase block mb-1">Cierre</label>
                                                    <input
                                                        type="time"
                                                        disabled={!isAdmin}
                                                        value={notifyCfg.work_end}
                                                        onChange={e => onNotifyCfgChange(p => ({ ...p, work_end: e.target.value }))}
                                                        className="w-full p-2 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white border border-gray-200 dark:border-white/10 outline-none"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="text-[10px] font-bold text-gray-400 uppercase block mb-1">Espera (h)</label>
                                                    <input
                                                        type="number"
                                                        min={1}
                                                        max={72}
                                                        disabled={!isAdmin}
                                                        value={notifyCfg.welcome_cooldown_hours}
                                                        onChange={e => onNotifyCfgChange(p => ({ ...p, welcome_cooldown_hours: Math.max(1, Math.min(72, Number(e.target.value) || 12)) }))}
                                                        className="w-full p-2 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white border border-gray-200 dark:border-white/10 text-center font-bold outline-none"
                                                    />
                                                </div>
                                            </div>
                                        </div>
                                    )}
                                </SettingSwitchRow>
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {/* SUB-TAB 2: DATOS DE PAGO EN PRESUPUESTOS */}
            {studioTab === 'payment' && (
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
                    <div className="lg:col-span-7 space-y-3">
                        <div className="flex items-center justify-between flex-wrap gap-2">
                            <label className="text-xs font-bold text-gray-900 dark:text-white">
                                Datos de pago para presupuestos (texto e imagen adjunta)
                            </label>
                            <span className="text-[10px] font-mono text-gray-400">
                                {notifyCfg.payment_instructions.length}/800
                            </span>
                        </div>
                        <textarea
                            rows={6}
                            disabled={!isAdmin}
                            value={notifyCfg.payment_instructions}
                            onChange={e => onNotifyCfgChange(p => ({ ...p, payment_instructions: e.target.value.slice(0, 800) }))}
                            placeholder={"Ejemplo:\nPago Móvil Banesco (0134) · 0414-0000000 · V-12345678\nZelle: pagos@tutienda.com (Titular: Tu Nombre)\nBinance Pay ID: 123456789"}
                            className="w-full p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white font-mono outline-none focus:ring-2 focus:ring-ios-blue/20"
                        />
                        {isAdmin && (
                            <div className="flex flex-wrap gap-2">
                                <span className="text-[11px] text-gray-400 self-center">Plantillas rápidas:</span>
                                {[
                                    { label: '+ Pago Móvil', text: 'Pago Móvil Banesco (0134) · 0414-0000000 · V-00000000' },
                                    { label: '+ Zelle', text: 'Zelle: pagos@tutienda.com (Titular: Nombre)' },
                                    { label: '+ Binance Pay', text: 'Binance Pay: correo@tutienda.com (ID: 000000000)' },
                                ].map(p => (
                                    <button
                                        key={p.label}
                                        type="button"
                                        onClick={() => handleAppendPaymentPreset(p.text)}
                                        className="px-2.5 py-1 rounded-lg text-[11px] font-bold bg-gray-100 hover:bg-ios-blue/10 hover:text-ios-blue dark:bg-white/10 dark:text-gray-200 transition-colors"
                                    >
                                        {p.label}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>

                    <div className="lg:col-span-5 space-y-4">
                        <p className="text-[11px] font-bold uppercase tracking-wider text-gray-400 px-1">
                            Opciones de contenido
                        </p>
                        <div className="rounded-2xl border border-gray-200 dark:border-white/10 divide-y divide-gray-100 dark:divide-white/5 bg-white dark:bg-zinc-900/60 overflow-hidden">
                            <SettingSwitchRow
                                title="Mostrar datos de pago en presupuestos"
                                description="Imprime hasta 3 líneas en el pie de la imagen del presupuesto y rellena {bloque_pago}."
                                checked={notifyCfg.include_payment_in_pending}
                                disabled={!isAdmin}
                                onChange={v => onNotifyCfgChange(p => ({ ...p, include_payment_in_pending: v }))}
                            />
                            <SettingSwitchRow
                                title="Incluir lista de artículos en el texto"
                                description="Completa {items} para que el cliente lea el detalle aunque no descargue la imagen."
                                checked={notifyCfg.include_items_in_text}
                                disabled={!isAdmin}
                                onChange={v => onNotifyCfgChange(p => ({ ...p, include_items_in_text: v }))}
                            />
                        </div>

                        <div className="p-4 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs text-gray-600 dark:text-gray-300 space-y-1.5">
                            <p className="font-bold text-gray-900 dark:text-white flex items-center gap-1.5">
                                <FileText size={14} className="text-ios-blue" /> Documentos automáticos en imagen
                            </p>
                            <p className="text-[11px] leading-relaxed">
                                <strong className="text-gray-800 dark:text-gray-200">Presupuesto (Pendiente):</strong> incluye detalle, tasa de cambio y cuentas de pago.
                            </p>
                            <p className="text-[11px] leading-relaxed">
                                <strong className="text-gray-800 dark:text-gray-200">Comprobante Pagado (Completado / Caja):</strong> recibo con método verificado y estado pagado.
                            </p>
                        </div>
                    </div>
                </div>
            )}

            {/* SUB-TAB 3: EDITOR DE PLANTILLAS + VISTA PREVIA WHATSAPP + ENVÍO DE PRUEBA */}
            {studioTab === 'templates' && (
                <div className="space-y-5">
                    <div className="grid grid-cols-1 lg:grid-cols-12 gap-5">
                        {/* Editor */}
                        <div className="lg:col-span-7 space-y-3">
                            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                <div className="flex-1">
                                    <label className="text-[10px] font-bold uppercase text-gray-400 block mb-1">
                                        Plantilla a personalizar
                                    </label>
                                    <select
                                        value={effectiveTplKey}
                                        onChange={e => {
                                            setSelectedTpl(e.target.value as CrmNotifyTemplateKey);
                                            setTestResult(null);
                                        }}
                                        className="w-full px-3 py-2.5 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs font-bold dark:text-white outline-none"
                                    >
                                        {visibleTemplates.map(t => (
                                            <option key={t.key} value={t.key} className="dark:bg-zinc-900">
                                                {t.label} ({t.badge})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                {isAdmin && (
                                    <button
                                        type="button"
                                        onClick={handleResetTemplate}
                                        className="self-end px-3 py-2.5 rounded-xl text-xs font-bold bg-gray-100 hover:bg-gray-200 dark:bg-white/10 dark:hover:bg-white/20 text-gray-600 dark:text-gray-300 flex items-center gap-1.5 whitespace-nowrap"
                                    >
                                        <RotateCcw size={13} /> Restaurar
                                    </button>
                                )}
                            </div>

                            <p className="text-[11px] text-gray-500 dark:text-gray-400">{activeMeta.desc}</p>

                            <textarea
                                ref={textareaRef}
                                rows={7}
                                disabled={!isAdmin}
                                value={currentTemplateText}
                                onChange={e => onNotifyCfgChange(prev => ({
                                    ...prev,
                                    templates: { ...prev.templates, [effectiveTplKey]: e.target.value.slice(0, 1500) },
                                }))}
                                className="w-full p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white font-mono leading-relaxed outline-none focus:ring-2 focus:ring-ios-blue/20"
                            />

                            {/* Variables clicables */}
                            <div className="space-y-1.5">
                                <span className="text-[10px] font-bold uppercase text-gray-400">
                                    Variables disponibles (clic para insertar):
                                </span>
                                <div className="flex flex-wrap gap-1.5">
                                    {activeMeta.vars.map(v => (
                                        <button
                                            key={v}
                                            type="button"
                                            disabled={!isAdmin}
                                            onClick={() => handleInsertVar(v)}
                                            className="px-2 py-1 rounded-lg bg-ios-blue/10 hover:bg-ios-blue/20 text-ios-blue text-[11px] font-mono font-bold transition-colors disabled:opacity-50"
                                        >
                                            {v}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        </div>

                        {/* Vista Previa WhatsApp en Vivo */}
                        <div className="lg:col-span-5 flex flex-col space-y-3">
                            <div className="flex items-center justify-between">
                                <span className="text-[10px] font-bold uppercase text-gray-400">
                                    Vista Previa en WhatsApp
                                </span>
                                {activeMeta.hasPng && (
                                    <Badge color={activeMeta.hasPng === 'receipt' ? 'green' : 'blue'}>
                                        {activeMeta.hasPng === 'receipt' ? 'Adjunta PNG Pagado' : 'Adjunta PNG Presupuesto'}
                                    </Badge>
                                )}
                            </div>

                            <div className="flex-1 p-4 rounded-2xl bg-[#efeae2] dark:bg-zinc-900 border border-gray-200 dark:border-white/10 flex flex-col justify-start">
                                <div className="max-w-full bg-[#d9fdd3] dark:bg-emerald-950/80 text-gray-900 dark:text-gray-100 rounded-2xl rounded-tr-sm p-3 shadow-sm space-y-2 border border-emerald-200/50 dark:border-emerald-800/40">
                                    {activeMeta.hasPng && (
                                        <div className={`rounded-xl px-3 py-2.5 text-[11px] font-bold flex items-center justify-between ${
                                            activeMeta.hasPng === 'receipt'
                                                ? 'bg-emerald-600 text-white'
                                                : 'bg-slate-900 text-amber-300'
                                        }`}>
                                            <span className="inline-flex items-center gap-1.5">
                                                {activeMeta.hasPng === 'receipt'
                                                    ? <CheckCircle2 size={13} />
                                                    : <FileText size={13} />}
                                                {activeMeta.hasPng === 'receipt'
                                                    ? 'COMPROBANTE PAGADO #A1B2C3D4'
                                                    : 'PRESUPUESTO #A1B2C3D4'}
                                            </span>
                                            <span className="text-[10px] opacity-80">PNG</span>
                                        </div>
                                    )}
                                    <div className="text-xs leading-relaxed break-words">
                                        {renderWhatsAppRichText(previewText)}
                                    </div>
                                    <div className="text-[9px] text-right text-gray-500 dark:text-gray-400 inline-flex items-center justify-end gap-1 w-full">
                                        <span>{new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</span>
                                        <CheckCheck size={11} className="text-sky-500" />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Barra de Envío de Prueba Real */}
                    {isAdmin && (
                        <div className="p-4 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 space-y-3">
                            <div className="flex flex-col md:flex-row md:items-center gap-3">
                                <div className="flex-1">
                                    <p className="text-xs font-bold text-gray-900 dark:text-white">
                                        Enviar mensaje de prueba por WhatsApp
                                    </p>
                                    <p className="text-[11px] text-gray-500 dark:text-gray-400">
                                        Prueba esta plantilla con tu diseño en imagen y datos de pago actuales antes o después de guardar.
                                    </p>
                                </div>
                                <div className="flex flex-wrap items-center gap-2">
                                    <input
                                        type="text"
                                        value={testPhone}
                                        onChange={e => setTestPhone(e.target.value)}
                                        placeholder={ownerWa || '584141234567'}
                                        className="w-40 px-3 py-2 rounded-xl bg-white dark:bg-zinc-800 border border-gray-200 dark:border-white/10 text-xs font-mono dark:text-white outline-none"
                                    />
                                    <Button
                                        type="button"
                                        disabled={!isConnected || !!testingKey}
                                        onClick={() => handleSendTest(effectiveTplKey)}
                                        className="px-4 py-2 text-xs font-bold"
                                    >
                                        {testingKey === effectiveTplKey
                                            ? <Loader2 size={14} className="animate-spin mr-1.5" />
                                            : <Send size={14} className="mr-1.5" />}
                                        Probar Plantilla
                                    </Button>
                                    <button
                                        type="button"
                                        disabled={!isConnected || !!testingKey}
                                        onClick={() => handleSendTest('daily_summary')}
                                        className="px-3 py-2 rounded-xl text-xs font-bold bg-white dark:bg-zinc-800 border border-gray-200 dark:border-white/10 text-gray-700 dark:text-gray-200 hover:border-ios-blue disabled:opacity-50 inline-flex items-center gap-1.5"
                                    >
                                        {testingKey === 'daily_summary' ? <Loader2 size={13} className="animate-spin" /> : <BarChart3 size={13} />}
                                        Probar Cierre
                                    </button>
                                    <button
                                        type="button"
                                        disabled={!isConnected || !!testingKey}
                                        onClick={() => handleSendTest('low_stock')}
                                        className="px-3 py-2 rounded-xl text-xs font-bold bg-white dark:bg-zinc-800 border border-gray-200 dark:border-white/10 text-gray-700 dark:text-gray-200 hover:border-ios-blue disabled:opacity-50 inline-flex items-center gap-1.5"
                                    >
                                        {testingKey === 'low_stock' ? <Loader2 size={13} className="animate-spin" /> : <AlertTriangle size={13} />}
                                        Probar Stock Bajo
                                    </button>
                                </div>
                            </div>
                            {!isConnected && (
                                <p className="text-[11px] text-amber-600 dark:text-amber-400 font-medium">
                                    Conecta tu WhatsApp con el código QR en la pestaña WhatsApp y Atención para enviar avisos de prueba.
                                </p>
                            )}
                            {testResult && (
                                <div className={`p-3 rounded-xl text-xs font-medium flex items-center justify-between gap-3 ${
                                    testResult.ok
                                        ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/20 dark:text-emerald-300'
                                        : 'bg-red-50 text-red-600 dark:bg-red-900/20 dark:text-red-300'
                                }`}>
                                    <span>{testResult.msg}</span>
                                    {testResult.mediaUrl && (
                                        <a
                                            href={testResult.mediaUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex items-center gap-1 font-bold underline shrink-0"
                                        >
                                            Ver Imagen <ExternalLink size={12} />
                                        </a>
                                    )}
                                </div>
                            )}
                        </div>
                    )}
                </div>
            )}
        </Card>
    );
};
