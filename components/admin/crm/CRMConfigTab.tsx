import React, { useState, useEffect, useCallback } from 'react';
import {
    Bell,
    CheckCircle2,
    Clock,
    Loader2,
    MessageSquare,
    Plus,
    Power,
    QrCode,
    RefreshCw,
    Search,
    Send,
    Trash2,
    UserCheck,
    Wrench,
    Zap,
} from 'lucide-react';
import {
    CrmHybridSchedule,
    CrmMissedSearch,
    CrmMode,
    CrmNotifyConfig,
    CrmNotifyTemplates,
    CrmRubricKey,
    CrmSettings,
    CrmWaitlistItem,
    Product,
} from '../../../types';
import { api } from '../../../services/api';
import { Card, Button, Input, Badge } from '../../UIComponents';
import {
    CRMNotifyStudio,
    CrmBasicNotifyToggles,
    IOSSwitch,
    SettingSwitchRow,
} from './CRMNotifyStudio';

interface CRMConfigTabProps {
    crmSettings: CrmSettings;
    notifyConfig?: CrmNotifyConfig;
    notifyDefaults?: CrmNotifyTemplates;
    products: Product[];
    isAdmin: boolean;
    onSettingsSaved: () => void;
}

const DEFAULT_NOTIFY_TEMPLATES: CrmNotifyTemplates = {
    order_pending:
        '*Presupuesto #{pedido}* - *{tienda}*\nHola {cliente}, aquí tienes el detalle de tu pedido:\n\n{items}\n\n*Total:* {total}{total_bs_paren}\n*Entrega:* {entrega}\n{bloque_pago}\nEnvíanos el capture de tu pago por este chat para verificarlo y confirmar tu pedido.',
    order_pending_remind:
        'Hola {cliente}, te recordamos que tu presupuesto *#{pedido}* en *{tienda}* ({total}{total_bs_paren}) sigue disponible.\n{bloque_pago}\nSi ya realizaste el pago envíanos el capture por aquí, o escríbenos si deseas ajustar algún producto.',
    order_completed_pickup:
        '*Pago confirmado.* Tu pedido *#{pedido}* de *{tienda}* está listo para retirar.\n\n{items}\n\n*Pagado:* {total}{total_bs_paren} ({metodo_pago})\n*Retiro en:* {sede}{direccion_sede_paren}\n\nTe esperamos.',
    order_completed_delivery:
        '*Pago confirmado.* Tu pedido *#{pedido}* de *{tienda}* ya entró en preparación para envío.\n\n{items}\n\n*Pagado:* {total}{total_bs_paren} ({metodo_pago})\n*Destino:* {direccion_cliente}\n\nTe avisaremos apenas salga en camino. Gracias por tu compra.',
    order_completed_pos:
        '*Comprobante de compra #{pedido}* - *{tienda}*\nGracias por tu visita, {cliente}.\n\n{items}\n\n*Total pagado:* {total}{total_bs_paren}\n*Método:* {metodo_pago}',
    order_cancelled:
        'Hola {cliente}, te informamos que tu pedido *#{pedido}* en *{tienda}* fue cancelado.\nSi fue un error o deseas reactivarlo, escríbenos por aquí y con gusto te ayudamos.',
    post_purchase:
        'Hola {cliente}, gracias nuevamente por tu compra *#{pedido}* en *{tienda}*.\n¿Recibiste todo bien? Cualquier cosa estamos a la orden.',
    waitlist_restock:
        'Hola, ya volvió a estar disponible *{producto}* en *{tienda}* ({precio}{precio_bs_paren}).\nVer en tienda: {link}\n\nEscríbenos por aquí si deseas apartarlo.',
    welcome_work:
        'Hola {cliente}, gracias por escribirnos a *{tienda}*.\nEn un momento te atiende alguien de nuestro equipo por aquí.\n\nMientras tanto, puedes ver disponibilidad y precios en nuestro catálogo: {link_tienda}\nHorario: {horario}',
    welcome_offhours:
        'Hola {cliente}, gracias por escribirnos a *{tienda}*.\nAhorita estamos fuera de horario ({horario}), pero ya nos quedó tu mensaje y a primera hora te respondemos.\n\nSi quieres adelantar, aquí tienes el catálogo actualizado: {link_tienda}',
    owner_dispatch:
        '*DESPACHO CONFIRMADO #{pedido}* ({entrega})\nCliente: {cliente} ({telefono})\n{sede_o_direccion}\nPago: {metodo_pago} · {total}\n\n{items}',
    owner_new_order:
        '*Nuevo pedido web #{pedido}* ({tienda})\nCliente: {cliente} ({telefono})\nEntrega: {entrega}\n*Total:* {total}{total_bs_paren}\n\n{items}',
    capture_ack:
        'Recibido, {cliente}. Ya pasamos tu comprobante{pedido_paren} para verificarlo en cuenta y confirmarte por aquí.',
    credit_originated:
        'Hola {cliente}, te compartimos el resumen de tu nota en *{tienda}* ({codigo}).\nTotal: {total} | Inicial: {inicial}\nSaldo pendiente: *{saldo}*{saldo_bs_paren}\nFecha acordada: {vencimiento}.',
    credit_payment_receipt:
        'Hola {cliente}, confirmamos tu abono de *{abono}*{abono_bs_paren} (Recibo {recibo}).\nSaldo pendiente actual: *{saldo}*{saldo_bs_paren}.\nAdjuntamos tu comprobante.',
    credit_paid_off:
        'Hola {cliente}, recibimos tu pago de *{abono}*{abono_bs_paren} (Recibo {recibo}). Tu cuenta en *{tienda}* quedó al día ($0,00).\nGracias por tu pago.',
    credit_remind_pre:
        'Hola {cliente}, te escribimos de *{tienda}*. Te recordamos que tu saldo de *{saldo}*{saldo_bs_paren} ({codigo}) vence el *{vencimiento}*.\nTasa referencial: {tasa}.{bloque_pago}',
    credit_due_today:
        'Hola {cliente}, buen día. Hoy vence tu saldo pendiente en *{tienda}* ({codigo}) por *{saldo}*{saldo_bs_paren}.\nTasa del día: {tasa}.{bloque_pago}\nCuando realices el pago nos pasas el capture por aquí.',
    credit_overdue:
        'Hola {cliente}, te saludamos de *{tienda}*. Tienes pendiente tu saldo de *{saldo}*{saldo_bs_paren} ({codigo}, fecha {vencimiento}).\nAvísanos por aquí para coordinar tu abono.{bloque_pago}',
};

const DEFAULT_NOTIFY_CONFIG: CrmNotifyConfig = {
    payment_instructions: '',
    advisor_alias: '',
    chat_tone: 'warm',
    business_rubric: 'auto',
    shipping_summary: '',
    sticky_human_takeover: false,
    natural_splitting: true,
    skip_checkout_wa_redirect: true,
    new_order_owner_alert: false,
    send_receipt_png_completed: true,
    include_items_in_text: true,
    include_payment_in_pending: true,
    pending_reminder_enabled: false,
    pending_reminder_hours: 3,
    post_purchase_enabled: false,
    post_purchase_hours: 24,
    auto_welcome_enabled: false,
    welcome_cooldown_hours: 12,
    low_stock_owner_alert: false,
    dispatch_owner_alert: true,
    quiet_hours_enabled: true,
    quiet_start: '20:30',
    quiet_end: '08:30',
    work_days: [1, 2, 3, 4, 5, 6],
    work_start: '08:30',
    work_end: '18:00',
    templates: DEFAULT_NOTIFY_TEMPLATES,
};

const DEFAULT_HYBRID: CrmHybridSchedule = {
    enabled: false,
    work_days: [1, 2, 3, 4, 5],
    start: '08:30',
    end: '18:00',
    work_mode: 'copilot',
    off_mode: 'auto',
};

const TOOL_HUMAN_LABELS: Record<string, string> = {
    buscar_productos: 'Consultó catálogo',
    detalle_producto: 'Verificó variantes y stock',
    listar_categorias: 'Revisó categorías',
    info_tienda: 'Consultó horarios y sedes',
    estado_pedido: 'Consultó estado de pedido',
    crear_presupuesto: 'Generó presupuesto PNG',
    actualizar_presupuesto: 'Actualizó presupuesto PNG',
    enviar_ficha_producto: 'Envió ficha de producto',
    escalar_a_humano: 'Derivó a asesor humano',
    resumen_ventas_hoy: 'Consultó cierre de ventas',
    alertas_stock_bajo: 'Revisó stock mínimo',
};

const RUBRIC_OPTIONS: Array<{ value: CrmRubricKey; label: string }> = [
    { value: 'auto', label: 'Detectar automáticamente según catálogo' },
    { value: 'general', label: 'Comercio General / Tienda Multi-rubro' },
    { value: 'ropa', label: 'Ropa, Moda y Calzado' },
    { value: 'repuestos', label: 'Repuestos y Autopartes' },
    { value: 'belleza', label: 'Belleza, Estética y Cosmética' },
    { value: 'joyeria', label: 'Joyería y Relojería' },
    { value: 'tecnologia', label: 'Tecnología, Celulares y Accesorios' },
    { value: 'farmacia', label: 'Farmacia y Salud' },
    { value: 'alimentos', label: 'Alimentos, Cafetería y Bebidas' },
    { value: 'hogar', label: 'Hogar, Cocina y Ferretería' },
];

const INSTRUCTION_PRESETS: Array<{ label: string; text: string }> = [
    {
        label: '+ Envíos MRW / Zoom',
        text: 'Envíos nacionales cobro en destino por MRW y Zoom (salen el mismo día confirmando antes de las 2:00 pm).',
    },
    {
        label: '+ Tasa BCV y Pagos',
        text: 'Trabajamos a tasa BCV vigente. Aceptamos Pago Móvil, Zelle, Binance Pay y divisas en efectivo en tienda.',
    },
    {
        label: '+ Cambios y Garantía',
        text: 'Cambios dentro de las primeras 48 horas con etiqueta y factura; artículos eléctricos o en promoción no tienen cambio.',
    },
    {
        label: '+ Atención al Mayor',
        text: 'Manejamos precios especiales al mayor a partir de 6 unidades; pasa la solicitud al equipo para cotizar volumen.',
    },
];

const DAYS_LIST = [
    { id: 1, label: 'Lun' },
    { id: 2, label: 'Mar' },
    { id: 3, label: 'Mié' },
    { id: 4, label: 'Jue' },
    { id: 5, label: 'Vie' },
    { id: 6, label: 'Sáb' },
    { id: 7, label: 'Dom' },
];

type ConfigSectionTab = 'whatsapp' | 'messages' | 'demand' | 'test';

export const CRMConfigTab: React.FC<CRMConfigTabProps> = ({
    crmSettings,
    notifyConfig,
    notifyDefaults,
    products,
    isAdmin,
    onSettingsSaved,
}) => {
    const [configTab, setConfigTab] = useState<ConfigSectionTab>('whatsapp');

    // QR / Conexión
    const [qrLoading, setQrLoading] = useState(false);
    const [qrData, setQrData] = useState<{ status: string; base64?: string; pairingCode?: string } | null>(null);
    const [connError, setConnError] = useState('');

    // Ajustes de Atención y Mensajería
    const [mode, setMode] = useState<CrmMode>(crmSettings.mode || 'notify');
    const [takeoverMins, setTakeoverMins] = useState<number>(crmSettings.human_takeover_minutes || 30);
    const [ownerWa, setOwnerWa] = useState<string>(crmSettings.owner_whatsapp || '');
    const [customInstr, setCustomInstr] = useState<string>(crmSettings.ai_custom_instructions || '');
    const [toggles, setToggles] = useState<CrmBasicNotifyToggles>({
        notify_order_pending: !!crmSettings.notify_order_pending,
        notify_order_completed: !!crmSettings.notify_order_completed,
        notify_order_cancelled: !!crmSettings.notify_order_cancelled,
        notify_pos_receipt: !!crmSettings.notify_pos_receipt,
        notify_stock_arrival: !!crmSettings.notify_stock_arrival,
        notify_owner_daily: !!crmSettings.notify_owner_daily,
    });
    const [notifyCfgState, setNotifyCfgState] = useState<CrmNotifyConfig>(() => ({
        ...DEFAULT_NOTIFY_CONFIG,
        ...(notifyConfig || {}),
        templates: {
            ...DEFAULT_NOTIFY_TEMPLATES,
            ...(notifyDefaults || {}),
            ...(notifyConfig?.templates || {}),
        },
    }));

    const [hybrid, setHybrid] = useState<CrmHybridSchedule>(() => {
        try {
            if (crmSettings.hybrid_schedule_json) {
                return { ...DEFAULT_HYBRID, ...JSON.parse(crmSettings.hybrid_schedule_json) };
            }
        } catch {}
        return DEFAULT_HYBRID;
    });
    const [saving, setSaving] = useState(false);
    const [saveMsg, setSaveMsg] = useState('');

    // Demanda y Espera
    const [missed, setMissed] = useState<CrmMissedSearch[]>([]);
    const [waitlist, setWaitlist] = useState<CrmWaitlistItem[]>([]);
    const [loadingInsights, setLoadingInsights] = useState(false);
    const [newWaitProdId, setNewWaitProdId] = useState('');
    const [newWaitPhone, setNewWaitPhone] = useState('');

    // Probador de Chat
    const [sandboxMsg, setSandboxMsg] = useState('');
    const [sandboxHistory, setSandboxHistory] = useState<Array<{
        sender: 'customer' | 'bot';
        content: string;
        tools?: any[];
        budgetUrl?: string | null;
    }>>([]);
    const [sandboxLoading, setSandboxLoading] = useState(false);
    const [showTechDetails, setShowTechDetails] = useState(false);

    useEffect(() => {
        setMode(crmSettings.mode || 'notify');
        setTakeoverMins(crmSettings.human_takeover_minutes || 30);
        setOwnerWa(crmSettings.owner_whatsapp || '');
        setCustomInstr(crmSettings.ai_custom_instructions || '');
        setToggles({
            notify_order_pending: !!crmSettings.notify_order_pending,
            notify_order_completed: !!crmSettings.notify_order_completed,
            notify_order_cancelled: !!crmSettings.notify_order_cancelled,
            notify_pos_receipt: !!crmSettings.notify_pos_receipt,
            notify_stock_arrival: !!crmSettings.notify_stock_arrival,
            notify_owner_daily: !!crmSettings.notify_owner_daily,
        });
        try {
            if (crmSettings.hybrid_schedule_json) {
                setHybrid({ ...DEFAULT_HYBRID, ...JSON.parse(crmSettings.hybrid_schedule_json) });
            }
        } catch {}
    }, [crmSettings]);

    useEffect(() => {
        if (!notifyConfig) return;
        setNotifyCfgState({
            ...DEFAULT_NOTIFY_CONFIG,
            ...notifyConfig,
            templates: {
                ...DEFAULT_NOTIFY_TEMPLATES,
                ...(notifyDefaults || {}),
                ...(notifyConfig.templates || {}),
            },
        });
    }, [notifyConfig, notifyDefaults]);

    const loadInsights = useCallback(async () => {
        setLoadingInsights(true);
        try {
            const res = await api.crmGetInsights();
            if (res?.ok) {
                setMissed(res.missed_searches || []);
                setWaitlist(res.waitlist || []);
            }
        } catch (err) {
            console.error('Error cargando insights CRM:', err);
        } finally {
            setLoadingInsights(false);
        }
    }, []);

    useEffect(() => {
        loadInsights();
    }, [loadInsights]);

    const handleFetchQr = async () => {
        setQrLoading(true);
        setConnError('');
        try {
            const res = await api.crmGetQr();
            if (res?.ok) {
                setQrData({
                    status: res.status,
                    base64: res.qr?.base64 || undefined,
                    pairingCode: res.qr?.pairingCode || undefined,
                });
                onSettingsSaved();
            }
        } catch (err: any) {
            setConnError(err?.message || 'No se pudo consultar el QR.');
        } finally {
            setQrLoading(false);
        }
    };

    // Auto-polling cada 5s mientras el QR esté visible esperando escaneo (máx. 60s)
    useEffect(() => {
        if (!qrData?.base64 || qrData.status === 'open') return;
        let active = true;
        let attempts = 0;
        const intervalId = window.setInterval(async () => {
            if (!active) return;
            attempts += 1;
            if (attempts > 12) {
                window.clearInterval(intervalId);
                return;
            }
            try {
                const res = await api.crmGetQr();
                if (!active || !res?.ok) return;
                setQrData(prev => ({
                    status: res.status,
                    base64: res.qr?.base64 || (res.status === 'open' ? undefined : prev?.base64),
                    pairingCode: res.qr?.pairingCode || prev?.pairingCode,
                }));
                if (res.status === 'open') {
                    window.clearInterval(intervalId);
                    onSettingsSaved();
                }
            } catch {
                // Silencioso en auto-polling de QR
            }
        }, 5000);
        return () => {
            active = false;
            window.clearInterval(intervalId);
        };
    }, [qrData?.base64, qrData?.status, onSettingsSaved]);

    const handleRestartInstance = async () => {
        setQrLoading(true);
        try {
            await api.crmRestartInstance();
            await handleFetchQr();
        } catch (err: any) {
            alert(err?.message || 'Error al reiniciar instancia');
            setQrLoading(false);
        }
    };

    const handleLogoutInstance = async () => {
        if (!window.confirm('¿Desconectar la sesión actual de WhatsApp? Tendrás que escanear un nuevo QR.')) return;
        setQrLoading(true);
        try {
            await api.crmLogoutInstance();
            setQrData(null);
            onSettingsSaved();
        } catch (err: any) {
            alert(err?.message || 'Error al desconectar');
        } finally {
            setQrLoading(false);
        }
    };

    const handleSaveSettings = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!isAdmin) return;
        setSaving(true);
        setSaveMsg('');
        try {
            await api.crmSaveSettings({
                mode,
                human_takeover_minutes: takeoverMins,
                owner_whatsapp: ownerWa,
                ai_custom_instructions: customInstr,
                hybrid_schedule_json: JSON.stringify(hybrid),
                notify_config: notifyCfgState,
                ...toggles,
            });
            setSaveMsg('Configuración y plantillas guardadas.');
            onSettingsSaved();
        } catch (err: any) {
            alert(err?.message || 'Error guardando configuración');
        } finally {
            setSaving(false);
        }
    };

    const handleAddWaitlist = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!newWaitProdId || !newWaitPhone.trim()) return;
        try {
            await api.crmSaveWaitlist({ product_id: newWaitProdId, customer_phone: newWaitPhone.trim() });
            setNewWaitPhone('');
            await loadInsights();
        } catch (err: any) {
            alert(err?.message || 'No se pudo registrar en lista de espera');
        }
    };

    const handleAppendInstructionPreset = (snippet: string) => {
        if (!isAdmin) return;
        setCustomInstr(prev => {
            const cur = prev.trim();
            if (cur.includes(snippet)) return prev;
            return cur ? `${cur}\n${snippet}` : snippet;
        });
    };

    const handleSendSandbox = async (e: React.FormEvent) => {
        e.preventDefault();
        const text = sandboxMsg.trim();
        if (!text || sandboxLoading) return;
        setSandboxLoading(true);
        const nextHistory = [...sandboxHistory, { sender: 'customer' as const, content: text }];
        setSandboxHistory(nextHistory);
        setSandboxMsg('');
        try {
            const res = await api.crmSandboxChat({
                message: text,
                history: nextHistory.map(h => ({ sender: h.sender, content: h.content })),
                custom_instructions: customInstr,
                notify_config: {
                    advisor_alias: notifyCfgState.advisor_alias,
                    chat_tone: notifyCfgState.chat_tone,
                    business_rubric: notifyCfgState.business_rubric || 'auto',
                    shipping_summary: notifyCfgState.shipping_summary || '',
                    payment_instructions: notifyCfgState.payment_instructions || '',
                },
            });
            if (res?.ok) {
                setSandboxHistory(prev => [
                    ...prev,
                    {
                        sender: 'bot',
                        content: res.reply,
                        tools: res.tools_used,
                        budgetUrl: res.budget_preview_url,
                    },
                ]);
            }
        } catch (err: any) {
            setSandboxHistory(prev => [
                ...prev,
                { sender: 'bot', content: `No se pudo generar prueba: ${err?.message || 'Sin respuesta'}` },
            ]);
        } finally {
            setSandboxLoading(false);
        }
    };

    const isConnected = crmSettings.evolution_status === 'open' || qrData?.status === 'open';
    const hasAiAccess = crmSettings.crm_tier === 'ai' || (crmSettings.crm_tier === 'whatsapp' && crmSettings.ai_trial_msgs_left > 0);
    const modeLabelMap: Record<string, string> = {
        off: 'Solo Manual',
        notify: 'Solo Avisos',
        copilot: 'Sugerencias',
        auto: 'Atención 24/7',
    };
    const connStatusLabel = isConnected
        ? 'Conectado'
        : crmSettings.evolution_status === 'connecting'
            ? 'Esperando QR'
            : 'Desconectado';

    return (
        <div className="space-y-6 pb-20">
            {/* Barra de sub-secciones */}
            <div className="bg-gray-100 dark:bg-white/10 p-1 rounded-2xl flex overflow-x-auto no-scrollbar gap-1">
                {[
                    { id: 'whatsapp', label: 'WhatsApp y Atención', icon: QrCode },
                    { id: 'messages', label: 'Mensajes y Pagos', icon: Bell },
                    { id: 'demand', label: 'Demanda y Espera', icon: Search },
                    { id: 'test', label: 'Probar Chat', icon: MessageSquare },
                ].map(tab => {
                    const Icon = tab.icon;
                    const active = configTab === tab.id;
                    return (
                        <button
                            key={tab.id}
                            type="button"
                            onClick={() => setConfigTab(tab.id as ConfigSectionTab)}
                            className={`flex-1 min-w-[140px] flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl text-xs font-bold transition-all whitespace-nowrap ${
                                active
                                    ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-sm'
                                    : 'text-gray-500 dark:text-gray-400 hover:text-gray-800 dark:hover:text-gray-200'
                            }`}
                        >
                            <Icon size={15} /> {tab.label}
                        </button>
                    );
                })}
            </div>

            {/* FORMULARIO UNIFICADO PARA WHATSAPP/ATENCIÓN Y MENSAJES/PAGOS */}
            <form onSubmit={handleSaveSettings} className="space-y-6">
                {configTab === 'whatsapp' && (
                    <div className="space-y-6">
                        {/* Tarjeta 1: Conexión WhatsApp / QR */}
                        <Card className="p-5 sm:p-6 space-y-4">
                            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                                <div className="flex items-center gap-3">
                                    <div className={`w-12 h-12 rounded-2xl flex items-center justify-center ${
                                        isConnected
                                            ? 'bg-emerald-50 text-emerald-600 dark:bg-emerald-900/30 dark:text-emerald-400'
                                            : 'bg-gray-100 text-gray-500 dark:bg-white/10 dark:text-gray-300'
                                    }`}>
                                        <QrCode size={22} />
                                    </div>
                                    <div>
                                        <div className="flex items-center gap-2 flex-wrap">
                                            <h3 className="font-bold text-base text-gray-900 dark:text-white">Conexión WhatsApp</h3>
                                            <Badge color={isConnected ? 'green' : 'gray'}>
                                                {connStatusLabel}
                                            </Badge>
                                        </div>
                                        <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                                            Instancia: <span className="font-mono font-semibold">{crmSettings.evolution_instance || 'Pendiente de aprovisionar'}</span>
                                            {crmSettings.proxy_label ? ` · Proxy: ${crmSettings.proxy_label}` : ''}
                                        </p>
                                    </div>
                                </div>

                                {isAdmin && (
                                    <div className="flex flex-wrap gap-2">
                                        <Button
                                            type="button"
                                            onClick={handleFetchQr}
                                            disabled={qrLoading || !crmSettings.evolution_instance}
                                            className="text-xs py-2 px-4"
                                        >
                                            {qrLoading ? <Loader2 size={14} className="animate-spin mr-1.5" /> : <QrCode size={14} className="mr-1.5" />}
                                            {isConnected ? 'Verificar Estado' : 'Ver / Escanear QR'}
                                        </Button>
                                        {crmSettings.evolution_instance && (
                                            <>
                                                <Button
                                                    type="button"
                                                    variant="secondary"
                                                    onClick={handleRestartInstance}
                                                    disabled={qrLoading}
                                                    className="text-xs py-2 px-3"
                                                >
                                                    <RefreshCw size={14} className="mr-1" /> Reiniciar
                                                </Button>
                                                {isConnected && (
                                                    <button
                                                        type="button"
                                                        onClick={handleLogoutInstance}
                                                        disabled={qrLoading}
                                                        className="px-3 py-2 rounded-xl text-xs font-bold bg-red-50 text-red-600 hover:bg-red-100 dark:bg-red-900/20 dark:text-red-400"
                                                    >
                                                        <Power size={14} className="inline mr-1" /> Desconectar
                                                    </button>
                                                )}
                                            </>
                                        )}
                                    </div>
                                )}
                            </div>

                            {connError && (
                                <div className="p-3 rounded-xl bg-red-50 dark:bg-red-900/20 text-xs text-red-600 dark:text-red-300 font-medium">
                                    {connError}
                                </div>
                            )}

                            {qrData?.base64 && qrData.status !== 'open' && (
                                <div className="p-5 rounded-2xl bg-gray-50 dark:bg-black/30 border border-gray-200 dark:border-white/10 flex flex-col sm:flex-row items-center gap-6">
                                    <img
                                        src={qrData.base64.startsWith('data:') ? qrData.base64 : `data:image/png;base64,${qrData.base64}`}
                                        alt="QR WhatsApp"
                                        className="w-52 h-52 rounded-2xl bg-white p-2 shadow-md"
                                    />
                                    <div className="space-y-2 text-xs text-gray-600 dark:text-gray-300">
                                        <p className="font-bold text-sm text-gray-900 dark:text-white">
                                            Escanea desde tu WhatsApp Business o personal:
                                        </p>
                                        <ol className="list-decimal pl-4 space-y-1">
                                            <li>Abre WhatsApp -&gt; Dispositivos vinculados -&gt; Vincular dispositivo.</li>
                                            <li>Apunta la cámara a este código QR (expira en ~45 segundos).</li>
                                            <li>Procura mantener menos de 4 dispositivos vinculados para mayor estabilidad.</li>
                                        </ol>
                                        {qrData.pairingCode && (
                                            <p className="font-mono font-bold text-ios-blue">Código emparejamiento: {qrData.pairingCode}</p>
                                        )}
                                    </div>
                                </div>
                            )}
                        </Card>

                        {/* Tarjeta 2: Atención al Cliente y Horarios */}
                        <Card className="p-5 sm:p-6 space-y-5">
                            <div className="flex items-center justify-between flex-wrap gap-2">
                                <h3 className="font-bold text-base text-gray-900 dark:text-white flex items-center gap-2">
                                    <MessageSquare size={18} className="text-ios-blue" /> Atención al Cliente y Horarios
                                </h3>
                                <Badge color="blue">
                                    Activo ahora: {modeLabelMap[crmSettings.effective_mode || 'notify'] || crmSettings.effective_mode}
                                </Badge>
                            </div>

                            {/* Selector de Modo */}
                            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                                {[
                                    { id: 'off', title: 'Manual', desc: 'Solo bandeja del equipo' },
                                    { id: 'notify', title: 'Avisos', desc: 'Bandeja + pedidos automáticos' },
                                    { id: 'copilot', title: 'Sugerencias', desc: 'Propone respuestas al asesor', ai: true },
                                    { id: 'auto', title: 'Auto 24/7', desc: 'Atención automática en vivo', ai: true },
                                ].map(item => {
                                    const disabled = !isAdmin || (item.ai && !hasAiAccess);
                                    const active = mode === item.id;
                                    return (
                                        <button
                                            key={item.id}
                                            type="button"
                                            disabled={disabled}
                                            onClick={() => setMode(item.id as CrmMode)}
                                            className={`p-3.5 rounded-2xl border text-left transition-all ${
                                                active
                                                    ? 'border-ios-blue bg-ios-blue/10 text-ios-blue'
                                                    : 'border-gray-200 dark:border-white/10 text-gray-700 dark:text-gray-300 hover:border-gray-300 dark:hover:border-white/20'
                                            } ${disabled ? 'opacity-50 cursor-not-allowed' : ''}`}
                                        >
                                            <p className="text-xs font-bold">{item.title}</p>
                                            <p className="text-[11px] opacity-75 mt-0.5">{item.desc}</p>
                                        </button>
                                    );
                                })}
                            </div>

                            {/* Medidor compacto de consumo (reubicado desde la bandeja para liberar espacio) */}
                            {(() => {
                                const isTrial = crmSettings.crm_tier === 'whatsapp';
                                if (!isTrial && crmSettings.crm_tier !== 'ai') return null;
                                if (isTrial && (crmSettings.ai_trial_msgs_left ?? 0) <= 0) return null;
                                const used = isTrial ? Math.max(0, 50 - (crmSettings.ai_trial_msgs_left ?? 0)) : (crmSettings.ai_monthly_msg_used ?? 0);
                                const total = isTrial ? 50 : Math.max(1, crmSettings.ai_monthly_msg_limit || 1500);
                                const pct = Math.min(100, Math.round((used / total) * 100));
                                const barColor = pct >= 100 ? 'bg-red-500' : pct >= 80 ? 'bg-amber-500' : 'bg-ios-blue';
                                return (
                                    <div className="px-3.5 py-2.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200/70 dark:border-white/10 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                                        <div className="flex items-center gap-2 text-xs">
                                            <Zap size={13} className="text-ios-blue shrink-0" />
                                            <span className="font-semibold text-gray-700 dark:text-gray-200">
                                                {isTrial ? 'Mensajes de prueba disponibles:' : 'Cupo mensual de respuestas:'}
                                            </span>
                                            <span className="font-mono font-bold text-gray-900 dark:text-white">
                                                {isTrial ? `${crmSettings.ai_trial_msgs_left} / 50` : `${used} / ${total} (${pct}%)`}
                                            </span>
                                        </div>
                                        <div className="flex items-center gap-3 sm:w-52 shrink-0">
                                            <div className="flex-1 h-1.5 rounded-full bg-gray-200 dark:bg-white/10 overflow-hidden">
                                                <div className={`h-full transition-all ${barColor}`} style={{ width: `${pct}%` }} />
                                            </div>
                                            <span className="text-[10px] text-gray-400 whitespace-nowrap">Avisos no consumen</span>
                                        </div>
                                    </div>
                                );
                            })()}

                            {/* Horario y Reglas de Toma Humana */}
                            <div className="rounded-2xl border border-gray-200 dark:border-white/10 divide-y divide-gray-100 dark:divide-white/5 bg-white dark:bg-zinc-900/60 overflow-hidden">
                                <SettingSwitchRow
                                    title="Alternar atención por horario comercial"
                                    description="Usa un modo distinto durante el horario laboral y fuera de horario (por ejemplo sugerencias de día y automático de noche)."
                                    checked={hybrid.enabled}
                                    disabled={!isAdmin || !hasAiAccess}
                                    onChange={v => setHybrid(prev => ({ ...prev, enabled: v }))}
                                >
                                    {hybrid.enabled && (
                                        <div className="space-y-3 pt-1">
                                            <div className="flex flex-wrap gap-1.5">
                                                {DAYS_LIST.map(d => {
                                                    const active = hybrid.work_days.includes(d.id);
                                                    return (
                                                        <button
                                                            key={d.id}
                                                            type="button"
                                                            disabled={!isAdmin}
                                                            onClick={() => setHybrid(prev => ({
                                                                ...prev,
                                                                work_days: active
                                                                    ? prev.work_days.filter(x => x !== d.id)
                                                                    : [...prev.work_days, d.id],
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
                                            <div className="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs">
                                                <div>
                                                    <label className="text-[10px] text-gray-400 font-bold uppercase flex items-center gap-1 mb-1">
                                                        <Clock size={11} /> Inicio laboral
                                                    </label>
                                                    <input
                                                        type="time"
                                                        disabled={!isAdmin}
                                                        value={hybrid.start}
                                                        onChange={e => setHybrid(p => ({ ...p, start: e.target.value }))}
                                                        className="w-full p-2 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white border border-gray-200 dark:border-white/10 outline-none"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="text-[10px] text-gray-400 font-bold uppercase block mb-1">
                                                        Fin laboral
                                                    </label>
                                                    <input
                                                        type="time"
                                                        disabled={!isAdmin}
                                                        value={hybrid.end}
                                                        onChange={e => setHybrid(p => ({ ...p, end: e.target.value }))}
                                                        className="w-full p-2 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white border border-gray-200 dark:border-white/10 outline-none"
                                                    />
                                                </div>
                                                <div>
                                                    <label className="text-[10px] text-gray-400 font-bold uppercase block mb-1">
                                                        En horario
                                                    </label>
                                                    <select
                                                        disabled={!isAdmin}
                                                        value={hybrid.work_mode}
                                                        onChange={e => setHybrid(p => ({ ...p, work_mode: e.target.value as CrmMode }))}
                                                        className="w-full p-2 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white border border-gray-200 dark:border-white/10 outline-none"
                                                    >
                                                        <option value="copilot">Sugerencias</option>
                                                        <option value="notify">Solo Avisos</option>
                                                        <option value="auto">Auto 24/7</option>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label className="text-[10px] text-gray-400 font-bold uppercase block mb-1">
                                                        Fuera de horario
                                                    </label>
                                                    <select
                                                        disabled={!isAdmin}
                                                        value={hybrid.off_mode}
                                                        onChange={e => setHybrid(p => ({ ...p, off_mode: e.target.value as CrmMode }))}
                                                        className="w-full p-2 rounded-xl bg-gray-50 dark:bg-zinc-800 dark:text-white border border-gray-200 dark:border-white/10 outline-none"
                                                    >
                                                        <option value="auto">Auto 24/7</option>
                                                        <option value="copilot">Sugerencias</option>
                                                        <option value="notify">Solo Avisos</option>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>
                                    )}
                                </SettingSwitchRow>

                                <SettingSwitchRow
                                    title="Mantener pausa manual tras atender un asesor"
                                    description="Si escribes en el chat desde aquí o tu móvil, permanece en atención manual hasta que presiones Reanudar en la bandeja."
                                    checked={notifyCfgState.sticky_human_takeover}
                                    disabled={!isAdmin}
                                    onChange={v => setNotifyCfgState(p => ({ ...p, sticky_human_takeover: v }))}
                                />

                                <SettingSwitchRow
                                    title="Ritmo natural en respuestas extensas"
                                    description="Muestra escribiendo de forma proporcional y divide textos largos en bloques breves."
                                    checked={notifyCfgState.natural_splitting}
                                    disabled={!isAdmin}
                                    onChange={v => setNotifyCfgState(p => ({ ...p, natural_splitting: v }))}
                                />
                            </div>

                            {/* Identidad de atención + rubro + envíos + dueño */}
                            <div className="space-y-3 pt-1">
                                <p className="text-[11px] font-bold uppercase tracking-wider text-gray-400 flex items-center gap-1.5 px-1">
                                    <UserCheck size={13} className="text-ios-blue" /> Rubro del negocio, tono y contactos
                                </p>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div>
                                        <label className="text-[10px] font-bold uppercase text-gray-400 block mb-1">
                                            Rubro / giro de la tienda
                                        </label>
                                        <select
                                            disabled={!isAdmin}
                                            value={notifyCfgState.business_rubric || 'auto'}
                                            onChange={e => setNotifyCfgState(p => ({ ...p, business_rubric: e.target.value as CrmRubricKey }))}
                                            className="w-full px-3.5 py-2.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white outline-none"
                                        >
                                            {RUBRIC_OPTIONS.map(opt => (
                                                <option key={opt.value} value={opt.value} className="dark:bg-zinc-900">
                                                    {opt.label}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="text-[10px] font-bold uppercase text-gray-400 block mb-1">
                                            Estilo de conversación
                                        </label>
                                        <select
                                            disabled={!isAdmin}
                                            value={notifyCfgState.chat_tone}
                                            onChange={e => setNotifyCfgState(p => ({ ...p, chat_tone: e.target.value as any }))}
                                            className="w-full px-3.5 py-2.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white outline-none"
                                        >
                                            <option value="warm" className="dark:bg-zinc-900">Cercano y amable (natural venezolano)</option>
                                            <option value="direct" className="dark:bg-zinc-900">Directo y conciso</option>
                                            <option value="formal" className="dark:bg-zinc-900">Cordial y respetuoso (de usted)</option>
                                        </select>
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div>
                                        <label className="text-[10px] font-bold uppercase text-gray-400 block mb-1">
                                            Nombre o firma de atención (opcional)
                                        </label>
                                        <input
                                            type="text"
                                            disabled={!isAdmin}
                                            value={notifyCfgState.advisor_alias}
                                            onChange={e => setNotifyCfgState(p => ({ ...p, advisor_alias: e.target.value.slice(0, 50) }))}
                                            placeholder="Ej: Laura o Equipo de Ventas"
                                            className="w-full px-3.5 py-2.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white outline-none focus:ring-2 focus:ring-ios-blue/20"
                                        />
                                    </div>
                                    <div>
                                        <label className="text-[10px] font-bold uppercase text-gray-400 block mb-1">
                                            Envíos y zonas de entrega (opcional)
                                        </label>
                                        <input
                                            type="text"
                                            disabled={!isAdmin}
                                            value={notifyCfgState.shipping_summary || ''}
                                            onChange={e => setNotifyCfgState(p => ({ ...p, shipping_summary: e.target.value.slice(0, 300) }))}
                                            placeholder="Ej: Delivery en Caracas desde $3 · MRW/Zoom cobro destino"
                                            className="w-full px-3.5 py-2.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white outline-none focus:ring-2 focus:ring-ios-blue/20"
                                        />
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <Input
                                        label="WhatsApp del Dueño (Consultas y Alertas)"
                                        placeholder="584141234567"
                                        value={ownerWa}
                                        disabled={!isAdmin}
                                        onChange={e => setOwnerWa(e.target.value)}
                                    />
                                    <Input
                                        label={notifyCfgState.sticky_human_takeover ? 'Pausa rápida por defecto (min, modo manual activo)' : 'Pausa tras respuesta humana (minutos)'}
                                        type="number"
                                        min={1}
                                        max={1440}
                                        value={takeoverMins}
                                        disabled={!isAdmin || notifyCfgState.sticky_human_takeover}
                                        onChange={e => setTakeoverMins(Number(e.target.value) || 30)}
                                    />
                                </div>
                            </div>

                            {/* Indicaciones del negocio */}
                            <div className="space-y-2">
                                <label className="text-xs font-bold text-gray-700 dark:text-gray-300">
                                    Indicaciones y políticas de tu negocio (garantías, mayorista, reglas especiales)
                                </label>
                                <textarea
                                    rows={4}
                                    disabled={!isAdmin}
                                    value={customInstr}
                                    onChange={e => setCustomInstr(e.target.value)}
                                    placeholder="Ej: Si el cliente pregunta por cambios, indicar 48h con factura. Los pagos en Zelle requieren captura con nombre del titular..."
                                    className="w-full p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white outline-none focus:ring-2 focus:ring-ios-blue/20"
                                />
                                {isAdmin && (
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span className="text-[11px] text-gray-400 mr-1">Atajos rápidos:</span>
                                        {INSTRUCTION_PRESETS.map(p => (
                                            <button
                                                key={p.label}
                                                type="button"
                                                onClick={() => handleAppendInstructionPreset(p.text)}
                                                className="px-2.5 py-1 rounded-lg text-[11px] font-bold bg-gray-100 hover:bg-ios-blue/10 hover:text-ios-blue dark:bg-white/10 dark:text-gray-200 transition-colors"
                                            >
                                                {p.label}
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </Card>
                    </div>
                )}

                {configTab === 'messages' && (
                    <CRMNotifyStudio
                        toggles={toggles}
                        onToggleChange={(k, v) => setToggles(prev => ({ ...prev, [k]: v }))}
                        notifyCfg={notifyCfgState}
                        notifyDefaults={{ ...DEFAULT_NOTIFY_TEMPLATES, ...(notifyDefaults || {}) }}
                        onNotifyCfgChange={setNotifyCfgState}
                        ownerWa={ownerWa}
                        isAdmin={isAdmin}
                        isConnected={isConnected}
                    />
                )}

                {/* BARRA DE GUARDADO UNIFICADA */}
                {isAdmin && (configTab === 'whatsapp' || configTab === 'messages') && (
                    <Card className="p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div className="min-w-0">
                            {saveMsg ? (
                                <span className="text-xs font-bold text-emerald-600 dark:text-emerald-400 flex items-center gap-1.5">
                                    <CheckCircle2 size={15} /> {saveMsg}
                                </span>
                            ) : (
                                <p className="text-xs text-gray-500 dark:text-gray-400">
                                    Guarda los cambios de conexión, atención, reglas y plantillas antes de salir.
                                </p>
                            )}
                        </div>
                        <Button type="submit" loading={saving} className="px-6 py-2.5 text-xs font-bold shrink-0">
                            Guardar Cambios
                        </Button>
                    </Card>
                )}
            </form>

            {/* SUB-TAB 3: DEMANDA NO CUBIERTA & LISTA DE ESPERA */}
            {configTab === 'demand' && (
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
                    <Card className="lg:col-span-5 p-5 sm:p-6 space-y-4">
                        <div className="flex items-center justify-between">
                            <div>
                                <h3 className="font-bold text-base text-gray-900 dark:text-white flex items-center gap-2">
                                    <Search size={17} className="text-ios-blue" /> Demanda No Cubierta
                                </h3>
                                <p className="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">
                                    Consultas de clientes sin stock o sin coincidencia en catálogo.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={loadInsights}
                                className="p-2 rounded-xl bg-gray-100 dark:bg-white/5 text-gray-500 hover:text-ios-blue transition-colors"
                                title="Actualizar"
                            >
                                <RefreshCw size={14} className={loadingInsights ? 'animate-spin' : ''} />
                            </button>
                        </div>

                        {missed.length === 0 ? (
                            <p className="text-xs text-gray-400 py-8 text-center">
                                Sin búsquedas fallidas registradas aún.
                            </p>
                        ) : (
                            <div className="max-h-96 overflow-y-auto divide-y divide-gray-100 dark:divide-white/5 border border-gray-200 dark:border-white/10 rounded-2xl">
                                {missed.map((ms, i) => (
                                    <div key={i} className="px-3.5 py-2.5 flex items-center justify-between text-xs gap-3">
                                        <span className="font-semibold text-gray-900 dark:text-white truncate">{ms.query_text}</span>
                                        <div className="flex items-center gap-2 shrink-0">
                                            <Badge color={ms.reason === 'out_of_stock' ? 'gray' : 'red'}>
                                                {ms.reason === 'out_of_stock' ? 'Agotado' : 'No existe'}
                                            </Badge>
                                            <span className="font-mono text-[11px] text-gray-500">x{ms.total}</span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </Card>

                    <Card className="lg:col-span-7 p-5 sm:p-6 space-y-4">
                        <div>
                            <h3 className="font-bold text-base text-gray-900 dark:text-white">
                                Lista de Espera por Reposición
                            </h3>
                            <p className="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">
                                Envía un aviso automático por WhatsApp en cuanto vuelva a entrar inventario del producto.
                            </p>
                        </div>

                        <form onSubmit={handleAddWaitlist} className="flex flex-col sm:flex-row gap-2">
                            <select
                                value={newWaitProdId}
                                onChange={e => setNewWaitProdId(e.target.value)}
                                className="flex-1 px-3 py-2.5 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white outline-none"
                            >
                                <option value="">Seleccionar producto...</option>
                                {products.slice(0, 150).map(p => (
                                    <option key={p.id} value={p.id} className="dark:bg-zinc-900">
                                        {p.title} ({p.code})
                                    </option>
                                ))}
                            </select>
                            <div className="flex gap-2">
                                <input
                                    type="text"
                                    placeholder="58414..."
                                    value={newWaitPhone}
                                    onChange={e => setNewWaitPhone(e.target.value)}
                                    className="w-full sm:w-36 px-3 py-2.5 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white outline-none"
                                />
                                <Button type="submit" className="px-4 py-2 text-xs shrink-0">
                                    <Plus size={14} className="mr-1" /> Añadir
                                </Button>
                            </div>
                        </form>

                        <div className="max-h-80 overflow-y-auto divide-y divide-gray-100 dark:divide-white/5 border border-gray-200 dark:border-white/10 rounded-2xl">
                            {waitlist.length === 0 ? (
                                <p className="text-xs text-gray-400 p-6 text-center">Sin clientes registrados en lista de espera.</p>
                            ) : waitlist.map(w => (
                                <div key={w.id} className="px-3.5 py-2.5 flex items-center justify-between text-xs gap-2">
                                    <div className="min-w-0">
                                        <p className="font-semibold text-gray-900 dark:text-white truncate">
                                            {w.product_title || w.product_id}
                                        </p>
                                        <p className="text-[11px] font-mono text-gray-400">{w.customer_phone}</p>
                                    </div>
                                    <div className="flex items-center gap-2 shrink-0">
                                        <Badge color={w.notified ? 'green' : 'blue'}>
                                            {w.notified ? 'Avisado' : 'En espera'}
                                        </Badge>
                                        <button
                                            type="button"
                                            onClick={async () => { await api.crmDeleteWaitlist(w.id); loadInsights(); }}
                                            className="p-1 text-gray-400 hover:text-red-500 transition-colors"
                                            title="Eliminar de lista de espera"
                                        >
                                            <Trash2 size={14} />
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </Card>
                </div>
            )}

            {/* SUB-TAB 4: PROBADOR DE RESPUESTAS */}
            {configTab === 'test' && (
                <Card className="p-5 sm:p-6 space-y-4">
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 dark:border-white/10 pb-4">
                        <div>
                            <h3 className="font-bold text-base text-gray-900 dark:text-white flex items-center gap-2">
                                <MessageSquare size={18} className="text-ios-blue" /> Probador de Atención al Cliente
                            </h3>
                            <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                                Simula consultas reales con tu catálogo, rubro ({RUBRIC_OPTIONS.find(r => r.value === (notifyCfgState.business_rubric || 'auto'))?.label || 'Automático'}), firma y políticas antes de publicar.
                            </p>
                        </div>
                        <div className="flex items-center gap-3 shrink-0">
                            <div className="flex items-center gap-2">
                                <span className="text-xs text-gray-500 dark:text-gray-400 font-medium">Detalle técnico</span>
                                <IOSSwitch
                                    checked={showTechDetails}
                                    onChange={setShowTechDetails}
                                    label="Mostrar detalle técnico"
                                />
                            </div>
                            {sandboxHistory.length > 0 && (
                                <button
                                    type="button"
                                    onClick={() => setSandboxHistory([])}
                                    className="px-3 py-1.5 rounded-xl text-xs font-bold bg-gray-100 dark:bg-white/10 text-gray-600 dark:text-gray-300 hover:text-red-500 transition-colors"
                                >
                                    Limpiar
                                </button>
                            )}
                        </div>
                    </div>

                    <div className="min-h-[300px] max-h-[420px] overflow-y-auto p-4 rounded-2xl bg-gray-50 dark:bg-black/30 border border-gray-200 dark:border-white/10 space-y-3">
                        {sandboxHistory.length === 0 ? (
                            <div className="text-center py-16 space-y-2">
                                <p className="text-xs font-medium text-gray-500 dark:text-gray-400">
                                    Escribe una consulta como si fueras un cliente por WhatsApp.
                                </p>
                                <p className="text-[11px] text-gray-400">
                                    Por ejemplo: &ldquo;¿Qué tienes disponible y a qué precio?&rdquo; o &ldquo;Cotízame 2 unidades con retiro en tienda&rdquo;.
                                </p>
                            </div>
                        ) : (
                            sandboxHistory.map((m, idx) => (
                                <div key={idx} className={`flex ${m.sender === 'customer' ? 'justify-end' : 'justify-start'}`}>
                                    <div className={`max-w-[85%] p-3.5 rounded-2xl text-xs space-y-1.5 ${
                                        m.sender === 'customer'
                                            ? 'bg-ios-blue text-white rounded-br-sm'
                                            : 'bg-white dark:bg-zinc-800 dark:text-gray-100 border border-gray-200 dark:border-white/10 rounded-bl-sm shadow-sm'
                                    }`}>
                                        <p className="whitespace-pre-wrap leading-relaxed">{m.content}</p>
                                        {m.tools && m.tools.length > 0 && (
                                            <div className="flex flex-wrap gap-1 pt-1">
                                                {m.tools.map((t, ti) => (
                                                    <span key={ti} className="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-gray-100 dark:bg-white/10 text-[10px] font-medium text-gray-600 dark:text-gray-300">
                                                        {showTechDetails ? (
                                                            <>
                                                                <Wrench size={10} /> <span className="font-mono">{t.name}</span>
                                                            </>
                                                        ) : (
                                                            TOOL_HUMAN_LABELS[t.name] || 'Verificó información'
                                                        )}
                                                    </span>
                                                ))}
                                            </div>
                                        )}
                                        {m.budgetUrl && (
                                            <a
                                                href={m.budgetUrl}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-block text-[11px] font-bold text-ios-blue underline pt-1"
                                            >
                                                Ver presupuesto generado
                                            </a>
                                        )}
                                    </div>
                                </div>
                            ))
                        )}
                    </div>

                    <form onSubmit={handleSendSandbox} className="flex gap-2">
                        <input
                            type="text"
                            disabled={!isAdmin || !hasAiAccess || sandboxLoading}
                            value={sandboxMsg}
                            onChange={e => setSandboxMsg(e.target.value)}
                            placeholder={hasAiAccess ? 'Escribe una consulta de prueba...' : 'Activa Sugerencias o Auto 24/7 para probar respuestas'}
                            className="flex-1 px-4 py-2.5 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 text-xs dark:text-white outline-none focus:ring-2 focus:ring-ios-blue/20"
                        />
                        <Button
                            type="submit"
                            disabled={!isAdmin || !hasAiAccess || sandboxLoading || !sandboxMsg.trim()}
                            className="px-5 py-2.5 text-xs font-bold"
                        >
                            {sandboxLoading ? <Loader2 size={15} className="animate-spin" /> : <Send size={15} />}
                        </Button>
                    </form>
                </Card>
            )}
        </div>
    );
};
