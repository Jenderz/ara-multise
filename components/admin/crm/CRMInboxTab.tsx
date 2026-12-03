import React, { useState, useEffect, useRef, useCallback, useMemo } from 'react';
import {
    Search, Send, User, Clock, Check, CheckCheck, CheckCircle2,
    FileText, Zap, Pause, Play, RefreshCw, Loader2, Eye, Edit,
    AlertCircle, MessageSquare, ChevronLeft, Paperclip, ShieldCheck, Receipt, CreditCard, BookOpen, DollarSign
} from 'lucide-react';
import {
    CrmConversation, CrmMessage, CrmOrderCapture, CrmSettings, Customer, Order
} from '../../../types';
import { api } from '../../../services/api';
import { useStore } from '../../../context/StoreContext';
import { Badge, Button } from '../../UIComponents';
import { QuickPaymentModal, fmtUsd, hasCreditPerm, isCreditsPluginEnabled } from '../../../plugins/credits';

interface CRMInboxTabProps {
    crmSettings: CrmSettings;
    advisorAlias?: string;
    paymentInstructions?: string;
    activeConversationId: string | null;
    ordersRefreshTick?: number;
    onSelectConversation: (id: string | null) => void;
    onRefreshState: () => void;
    onEditOrder: (order: Order) => void;
    onViewBudget: (order: Order) => void;
    onCompleteOrder: (order: Order) => Promise<void>;
}

const STATUS_META: Record<string, { label: string; color: 'green' | 'blue' | 'orange' | 'gray' }> = {
    bot: { label: 'Automático', color: 'green' },
    human: { label: 'Asesor', color: 'blue' },
    waiting_payment: { label: 'Verificar Pago', color: 'orange' },
    closed: { label: 'Cerrado', color: 'gray' },
};

function formatMsgDateLabel(ts: number): string {
    const d = new Date(ts);
    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);
    const key = (dt: Date) => `${dt.getFullYear()}-${dt.getMonth()}-${dt.getDate()}`;
    if (key(d) === key(today)) return 'Hoy';
    if (key(d) === key(yesterday)) return 'Ayer';
    return d.toLocaleDateString('es-VE', { day: '2-digit', month: 'short' });
}

export const CRMInboxTab: React.FC<CRMInboxTabProps> = ({
    crmSettings,
    advisorAlias,
    paymentInstructions,
    activeConversationId,
    ordersRefreshTick = 0,
    onSelectConversation,
    onRefreshState,
    onEditOrder,
    onViewBudget,
    onCompleteOrder,
}) => {
    const { settings, branches, currentUser } = useStore();
    const creditsOn = isCreditsPluginEnabled(settings);
    const canCollectCredit = creditsOn && hasCreditPerm(currentUser, 'credits_collect');
    const [creditSummary, setCreditSummary] = useState<any>(null);
    const [payCaptureModal, setPayCaptureModal] = useState<{ open: boolean; captureId?: string | null; creditId?: string | null; imageUrl?: string | null }>({ open: false });
    const [conversations, setConversations] = useState<CrmConversation[]>([]);
    const [filter, setFilter] = useState<'all' | 'waiting_payment' | 'human' | 'bot'>('all');
    const [search, setSearch] = useState('');
    const [loadingList, setLoadingList] = useState(false);

    const [activeConv, setActiveConv] = useState<CrmConversation | null>(null);
    const [messages, setMessages] = useState<CrmMessage[]>([]);
    const [customer, setCustomer] = useState<Customer | null>(null);
    const [orders, setOrders] = useState<Order[]>([]);
    const [captures, setCaptures] = useState<CrmOrderCapture[]>([]);
    const [loadingChat, setLoadingChat] = useState(false);

    const [draftText, setDraftText] = useState('');
    const [sending, setSending] = useState(false);
    const [zoomImage, setZoomImage] = useState<string | null>(null);
    const [profileNote, setProfileNote] = useState('');
    const [savingProfile, setSavingProfile] = useState(false);
    const [reviewingCaptureId, setReviewingCaptureId] = useState<string | null>(null);

    const lastMsgTsRef = useRef<number>(0);
    const messagesEndRef = useRef<HTMLDivElement>(null);
    const fileInputRef = useRef<HTMLInputElement>(null);

    const loadConversations = useCallback(async (silent = false) => {
        if (!silent) setLoadingList(true);
        try {
            const res = await api.crmGetConversations(filter, search, 60);
            if (res?.ok) {
                setConversations(res.conversations || []);
            }
        } catch (err) {
            console.error('Error cargando conversaciones:', err);
        } finally {
            if (!silent) setLoadingList(false);
        }
    }, [filter, search]);

    const loadChatFull = useCallback(async (convId: string) => {
        setLoadingChat(true);
        lastMsgTsRef.current = 0;
        try {
            const res = await api.crmGetMessages(convId, 0);
            if (res?.ok) {
                setActiveConv(res.conversation);
                setMessages(res.messages || []);
                setCustomer(res.customer || null);
                setOrders(res.orders || []);
                setCaptures(res.captures || []);
                setCreditSummary(res.credit_summary || null);
                setProfileNote(res.conversation?.crm_profile_json || '');
                const msgs: CrmMessage[] = res.messages || [];
                if (msgs.length > 0) {
                    lastMsgTsRef.current = msgs[msgs.length - 1].created_at;
                }
                setTimeout(() => messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' }), 60);
            }
        } catch (err) {
            console.error('Error cargando chat:', err);
        } finally {
            setLoadingChat(false);
        }
    }, []);

    const pollDelta = useCallback(async () => {
        if (document.visibilityState === 'hidden') return;
        await loadConversations(true);
        if (!activeConversationId) return;
        try {
            const res = await api.crmGetMessages(activeConversationId, lastMsgTsRef.current);
            if (res?.ok) {
                setActiveConv(res.conversation);
                setCustomer(res.customer || null);
                setOrders(res.orders || []);
                setCaptures(res.captures || []);
                if (res.credit_summary !== undefined) setCreditSummary(res.credit_summary);
                const incoming: CrmMessage[] = res.messages || [];
                if (incoming.length > 0) {
                    setMessages(prev => {
                        const existingIds = new Set(prev.map(m => m.id));
                        const merged = [...prev];
                        for (const m of incoming) {
                            if (!existingIds.has(m.id)) merged.push(m);
                        }
                        return merged;
                    });
                    lastMsgTsRef.current = incoming[incoming.length - 1].created_at;
                    setTimeout(() => messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' }), 60);
                }
            }
        } catch {
            // Silencioso en polling
        }
    }, [activeConversationId, loadConversations]);

    useEffect(() => {
        const timer = setTimeout(() => {
            loadConversations(false);
        }, 250);
        return () => clearTimeout(timer);
    }, [loadConversations]);

    useEffect(() => {
        if (activeConversationId) {
            loadChatFull(activeConversationId);
        } else {
            setActiveConv(null);
            setMessages([]);
            setCustomer(null);
            setOrders([]);
            setCaptures([]);
        }
    }, [activeConversationId, loadChatFull]);

    // Polling ligero cada 4 segundos usando `since` timestamp (se pausa en pestaña oculta)
    useEffect(() => {
        const id = setInterval(() => {
            pollDelta();
        }, 4000);
        return () => clearInterval(id);
    }, [pollDelta]);

    useEffect(() => {
        if (ordersRefreshTick > 0 && activeConversationId) {
            loadChatFull(activeConversationId);
        }
    }, [ordersRefreshTick, activeConversationId, loadChatFull]);

    const handleSend = async (textOverride?: string, imgB64?: string) => {
        if (!activeConv || sending) return;
        const text = (textOverride ?? draftText).trim();
        if (!text && !imgB64) return;
        setSending(true);
        try {
            await api.crmSendMessage({
                conversation_id: activeConv.id,
                text,
                image_base64: imgB64,
            });
            if (!textOverride) setDraftText('');
            await pollDelta();
            onRefreshState();
        } catch (err: any) {
            alert(err?.message || 'Error enviando mensaje');
        } finally {
            setSending(false);
        }
    };

    const handleAttachImage = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;
        if (file.size > 5 * 1024 * 1024) {
            alert('La imagen supera el límite de 5 MB. Comprímela o elige otra más ligera.');
            e.target.value = '';
            return;
        }
        const reader = new FileReader();
        reader.onload = async () => {
            const b64 = String(reader.result || '');
            if (b64) {
                await handleSend(draftText.trim(), b64);
            }
        };
        reader.readAsDataURL(file);
        e.target.value = '';
    };

    const isConvBotPaused = (conv: CrmConversation | null) => {
        if (!conv) return false;
        const nowSec = Math.floor(Date.now() / 1000);
        if (conv.silenced_until < 0 || conv.silenced_until > nowSec) return true;
        return conv.status === 'human' && (!conv.silenced_until || conv.silenced_until === 0);
    };

    const getPauseStatusLabel = (conv: CrmConversation | null) => {
        if (!conv) return '';
        const nowSec = Math.floor(Date.now() / 1000);
        if (conv.silenced_until > nowSec) {
            const mins = Math.max(1, Math.ceil((conv.silenced_until - nowSec) / 60));
            return mins > 1440 ? 'Atención manual' : `Pausa ${mins} min`;
        }
        if (conv.silenced_until < 0 || (conv.status === 'human' && (!conv.silenced_until || conv.silenced_until === 0))) {
            return 'Atención manual';
        }
        return '';
    };

    const quickReplies = useMemo(() => {
        const list: Array<{ label: string; text: string }> = [];
        const instr = (paymentInstructions || '').trim();
        if (instr) {
            list.push({ label: 'Datos de pago', text: `Aquí tienes nuestros datos para el pago:\n${instr}` });
        } else if (settings.paymentMethods?.length) {
            const activePms = settings.paymentMethods.filter(p => p.isActive).map(p => p.name);
            if (activePms.length > 0) {
                list.push({ label: 'Métodos de pago', text: `Aceptamos: ${activePms.join(', ')}.` });
            }
        }
        const activeBranches = branches.filter(b => b.isActive !== false);
        if (activeBranches.length > 0) {
            const addrLines = activeBranches
                .map(b => `${b.name}${b.address ? ` (${b.address})` : ''}`)
                .join(' / ');
            list.push({ label: activeBranches.length > 1 ? 'Sedes' : 'Dirección', text: `Estamos ubicados en: ${addrLines}` });
        } else if (settings.contactAddress) {
            list.push({ label: 'Dirección', text: `Nuestra dirección es: ${settings.contactAddress}` });
        }
        if (settings.businessHours) {
            list.push({ label: 'Horario', text: `Nuestro horario de atención es: ${settings.businessHours}` });
        }
        list.push({ label: 'Pedir capture', text: 'Apenas hagas el pago envíame el capture por aquí para verificarlo y confirmar tu pedido.' });
        return list;
    }, [paymentInstructions, settings.paymentMethods, settings.contactAddress, settings.businessHours, branches]);

    const handleToggleBot = async () => {
        if (!activeConv) return;
        const isPaused = isConvBotPaused(activeConv);
        try {
            if (isPaused) {
                await api.crmUpdateConversation({ conversation_id: activeConv.id, resume_bot: true });
            } else {
                await api.crmUpdateConversation({
                    conversation_id: activeConv.id,
                    status: 'human',
                    use_default_silence: true,
                });
            }
            await loadChatFull(activeConv.id);
            await loadConversations(true);
        } catch (err: any) {
            alert(err?.message || 'No se pudo actualizar el estado del chat');
        }
    };

    const handleSaveProfileNote = async () => {
        if (!activeConv) return;
        setSavingProfile(true);
        try {
            await api.crmUpdateConversation({
                conversation_id: activeConv.id,
                crm_profile_json: profileNote,
            });
        } catch (err: any) {
            alert(err?.message || 'Error guardando nota');
        } finally {
            setSavingProfile(false);
        }
    };

    const handleReviewCapture = async (cap: CrmOrderCapture, decision: 'approved_by_human' | 'rejected_by_human') => {
        if (!activeConv || reviewingCaptureId) return;
        if (decision === 'approved_by_human') {
            const pendingOrd = (cap.order_id ? orders.find(o => o.id === cap.order_id) : null)
                || orders.find(o => o.status === 'pending');
            if (pendingOrd && pendingOrd.status === 'pending') {
                if (!window.confirm(`¿Confirmas que verificaste el pago en tu cuenta bancaria y deseas completar el Pedido #${pendingOrd.id.slice(0, 8)} ($${pendingOrd.total.toFixed(2)})? Esto descontará el inventario.`)) {
                    return;
                }
                setReviewingCaptureId(cap.id);
                try {
                    await onCompleteOrder(pendingOrd);
                } catch (err: any) {
                    setReviewingCaptureId(null);
                    alert(err?.message || 'Error confirmando el pedido');
                    return;
                }
            } else {
                setReviewingCaptureId(cap.id);
            }
        } else {
            if (!window.confirm('¿Marcar este comprobante como rechazado y pasar el chat a atención humana?')) return;
            setReviewingCaptureId(cap.id);
        }
        try {
            await api.crmReviewCapture({
                capture_id: cap.id,
                decision,
                conversation_id: activeConv.id,
            });
            await loadChatFull(activeConv.id);
            await loadConversations(true);
            onRefreshState();
        } catch (err: any) {
            alert(err?.message || 'Error registrando la revisión del comprobante');
        } finally {
            setReviewingCaptureId(null);
        }
    };

    return (
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 flex-1 min-h-[600px] lg:h-[calc(100dvh-180px)]">
            {/* COLUMNA 1: LISTA DE CONVERSACIONES */}
            <div className={`lg:col-span-3 flex flex-col bg-white dark:bg-zinc-900 rounded-3xl border border-gray-100 dark:border-white/5 shadow-sm overflow-hidden ${activeConversationId ? 'hidden lg:flex' : 'flex'}`}>
                <div className="p-3 border-b border-gray-100 dark:border-white/5 space-y-2.5">
                    <div className="relative">
                        <Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                        <input
                            type="text"
                            placeholder="Buscar chat o teléfono..."
                            value={search}
                            onChange={e => setSearch(e.target.value)}
                            className="w-full pl-9 pr-3 py-2 text-xs rounded-xl bg-gray-50 dark:bg-white/5 dark:text-white outline-none focus:ring-2 focus:ring-ios-blue/20"
                        />
                    </div>
                    <div className="flex gap-1 overflow-x-auto no-scrollbar">
                        {[
                            { id: 'all', label: 'Todos' },
                            { id: 'waiting_payment', label: 'Pagos' },
                            { id: 'human', label: 'Asesor' },
                            { id: 'bot', label: 'Auto' },
                        ].map(f => (
                            <button
                                key={f.id}
                                type="button"
                                onClick={() => setFilter(f.id as any)}
                                className={`px-2.5 py-1 rounded-lg text-[11px] font-bold whitespace-nowrap transition-all ${
                                    filter === f.id
                                        ? 'bg-ios-blue text-white'
                                        : 'bg-gray-100 dark:bg-white/5 text-gray-500 dark:text-gray-400'
                                }`}
                            >
                                {f.label}
                            </button>
                        ))}
                    </div>
                </div>

                <div className="flex-1 overflow-y-auto divide-y divide-gray-100 dark:divide-white/5">
                    {loadingList && conversations.length === 0 ? (
                        <div className="p-8 text-center"><Loader2 className="animate-spin mx-auto text-ios-blue" /></div>
                    ) : conversations.length === 0 ? (
                        <div className="p-8 text-center text-gray-400 text-xs space-y-2">
                            <MessageSquare size={28} className="mx-auto opacity-30" />
                            <p>Sin conversaciones en este filtro.</p>
                        </div>
                    ) : (
                        conversations.map(conv => {
                            const st = STATUS_META[conv.status] || STATUS_META.bot;
                            const isActive = conv.id === activeConversationId;
                            return (
                                <button
                                    key={conv.id}
                                    type="button"
                                    onClick={() => onSelectConversation(conv.id)}
                                    className={`w-full text-left p-3.5 transition-colors hover:bg-gray-50 dark:hover:bg-white/5 flex gap-3 items-start ${
                                        isActive ? 'bg-blue-50/70 dark:bg-blue-950/30 border-l-4 border-l-ios-blue' : ''
                                    }`}
                                >
                                    <div className="w-10 h-10 rounded-2xl bg-gradient-to-br from-blue-500/15 to-indigo-500/20 text-ios-blue font-black text-sm flex items-center justify-center shrink-0">
                                        {(conv.customer_name || conv.customer_phone || '?').charAt(0).toUpperCase()}
                                    </div>
                                    <div className="flex-1 min-w-0">
                                        <div className="flex items-center justify-between gap-1">
                                            <p className="text-xs font-bold dark:text-white truncate">
                                                {conv.customer_name || conv.customer_phone}
                                            </p>
                                            {conv.last_message_at > 0 && (
                                                <span className="text-[10px] text-gray-400 shrink-0">
                                                    {new Date(conv.last_message_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}
                                                </span>
                                            )}
                                        </div>
                                        <p className="text-[11px] text-gray-500 dark:text-gray-400 truncate mt-0.5">
                                            {conv.last_message || 'Conversación iniciada'}
                                        </p>
                                        <div className="flex items-center justify-between mt-1.5 gap-1">
                                            <Badge color={st.color} className="text-[9px] py-0 px-1.5">{st.label}</Badge>
                                            <div className="flex items-center gap-1">
                                                {Number(conv.pending_captures || 0) > 0 && (
                                                    <span className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300 text-[9px] font-bold">
                                                        <CreditCard size={9} /> Capture
                                                    </span>
                                                )}
                                                {conv.unread_count > 0 && (
                                                    <span className="px-1.5 py-0.5 rounded-full bg-ios-blue text-white text-[10px] font-black">
                                                        {conv.unread_count}
                                                    </span>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                </button>
                            );
                        })
                    )}
                </div>
            </div>

            {/* COLUMNA 2: HILO EN VIVO */}
            <div className={`lg:col-span-6 flex flex-col bg-white dark:bg-zinc-900 rounded-3xl border border-gray-100 dark:border-white/5 shadow-sm overflow-hidden ${!activeConversationId ? 'hidden lg:flex' : 'flex'}`}>
                {!activeConv ? (
                    <div className="flex-1 flex flex-col items-center justify-center p-8 text-center text-gray-400 space-y-3">
                        <MessageSquare size={44} className="opacity-20" />
                        <p className="text-sm font-bold dark:text-gray-300">Selecciona una conversación</p>
                        <p className="text-xs max-w-xs">
                            Responde por WhatsApp, revisa comprobantes de pago manualmente o edita presupuestos en vivo.
                        </p>
                    </div>
                ) : (
                    <>
                        {/* Header del chat */}
                        <div className="p-3.5 border-b border-gray-100 dark:border-white/5 flex items-center justify-between gap-2 bg-gray-50/70 dark:bg-black/20">
                            <div className="flex items-center gap-2.5 min-w-0">
                                <button
                                    type="button"
                                    onClick={() => onSelectConversation(null)}
                                    className="lg:hidden p-1.5 rounded-xl bg-white dark:bg-white/10 text-gray-600 dark:text-white"
                                >
                                    <ChevronLeft size={18} />
                                </button>
                                <div className="w-9 h-9 rounded-2xl bg-ios-blue/10 text-ios-blue font-black text-sm flex items-center justify-center shrink-0">
                                    {(activeConv.customer_name || activeConv.customer_phone || '?').charAt(0).toUpperCase()}
                                </div>
                                <div className="min-w-0">
                                    <p className="text-sm font-bold dark:text-white truncate">
                                        {activeConv.customer_name || activeConv.customer_phone}
                                    </p>
                                    <p className="text-[11px] font-mono text-gray-400 truncate">
                                        +{activeConv.customer_phone}
                                        {getPauseStatusLabel(activeConv) ? ` · ${getPauseStatusLabel(activeConv)}` : ''}
                                        {activeConv.wa_optout ? ' · Baja de promos' : ''}
                                    </p>
                                </div>
                            </div>

                            <div className="flex items-center gap-1.5 shrink-0">
                                <button
                                    type="button"
                                    onClick={handleToggleBot}
                                    className={`px-3 py-1.5 rounded-xl text-[11px] font-bold flex items-center gap-1.5 transition-all ${
                                        isConvBotPaused(activeConv)
                                            ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'
                                            : 'bg-amber-50 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300'
                                    }`}
                                >
                                    {isConvBotPaused(activeConv) ? <Play size={13} /> : <Pause size={13} />}
                                    {isConvBotPaused(activeConv) ? 'Reactivar auto' : 'Tomar chat'}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => loadChatFull(activeConv.id)}
                                    className="p-2 rounded-xl bg-gray-100 dark:bg-white/5 text-gray-500 hover:text-ios-blue"
                                    title="Recargar mensajes"
                                >
                                    <RefreshCw size={14} className={loadingChat ? 'animate-spin' : ''} />
                                </button>
                            </div>
                        </div>

                        {/* Banner de comprobantes pendientes de revisión humana */}
                        {captures.filter(c => c.review_status === 'pending_review').map(cap => (
                            <div key={cap.id} className="p-3 bg-amber-50 dark:bg-amber-950/40 border-b border-amber-200 dark:border-amber-800/40 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div className="flex items-center gap-3 min-w-0">
                                    <button type="button" onClick={() => setZoomImage(cap.image_path)} className="shrink-0">
                                        <img src={cap.image_path} alt="Capture" className="w-12 h-12 rounded-xl object-cover border border-amber-300" />
                                    </button>
                                    <div className="min-w-0">
                                        <p className="text-xs font-black text-amber-900 dark:text-amber-200 flex items-center gap-1">
                                            <ShieldCheck size={14} /> Comprobante por verificar en banco
                                        </p>
                                        <p className="text-[11px] text-amber-700 dark:text-amber-300 truncate">
                                            {cap.order_id
                                                ? `Pedido #${cap.order_id.slice(0, 8)}`
                                                : (cap.credit_id || (creditSummary?.balance_usd > 0)
                                                    ? `Abono a Libreta / Crédito (Saldo: ${fmtUsd(creditSummary?.balance_usd || 0)})`
                                                    : 'Verifica tu cuenta bancaria antes de aprobar')}
                                        </p>
                                    </div>
                                </div>
                                <div className="flex items-center gap-2 shrink-0">
                                    {canCollectCredit && !cap.order_id && (cap.credit_id || (creditSummary?.balance_usd || 0) > 0.009) && (
                                        <button
                                            type="button"
                                            onClick={() => setPayCaptureModal({
                                                open: true,
                                                captureId: cap.id,
                                                creditId: cap.credit_id || null,
                                                imageUrl: cap.image_path,
                                            })}
                                            className="py-1.5 px-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-[11px] font-bold flex items-center gap-1"
                                        >
                                            <DollarSign size={13} /> Registrar Abono
                                        </button>
                                    )}
                                    <Button
                                        onClick={() => handleReviewCapture(cap, 'approved_by_human')}
                                        disabled={reviewingCaptureId !== null}
                                        className="py-1.5 px-3 text-[11px] bg-green-600 hover:bg-green-700 text-white"
                                    >
                                        {reviewingCaptureId === cap.id ? <Loader2 size={13} className="animate-spin mr-1" /> : <CheckCircle2 size={13} className="mr-1" />}
                                        Confirmar Pago
                                    </Button>
                                    <button
                                        type="button"
                                        disabled={reviewingCaptureId !== null}
                                        onClick={() => handleReviewCapture(cap, 'rejected_by_human')}
                                        className="px-2.5 py-1.5 rounded-xl bg-red-100 text-red-700 text-[11px] font-bold hover:bg-red-200 disabled:opacity-50"
                                    >
                                        Rechazar
                                    </button>
                                </div>
                            </div>
                        ))}

                        {/* Mensajes */}
                        <div className="flex-1 overflow-y-auto p-4 space-y-3 bg-[#EFEAE2]/40 dark:bg-black/30">
                            {loadingChat && messages.length === 0 ? (
                                <div className="py-12 text-center"><Loader2 className="animate-spin mx-auto text-ios-blue" /></div>
                            ) : messages.map((m, idx) => {
                                const isCustomer = m.sender === 'customer';
                                const isBot = m.sender === 'bot';
                                const prev = idx > 0 ? messages[idx - 1] : null;
                                const curDay = new Date(m.created_at).toDateString();
                                const prevDay = prev ? new Date(prev.created_at).toDateString() : '';
                                const showDateDivider = idx === 0 || curDay !== prevDay;

                                return (
                                    <React.Fragment key={m.id}>
                                        {showDateDivider && (
                                            <div className="flex justify-center my-1">
                                                <span className="px-3 py-0.5 rounded-full bg-black/5 dark:bg-white/10 text-[10px] font-bold text-gray-500 dark:text-gray-300">
                                                    {formatMsgDateLabel(m.created_at)}
                                                </span>
                                            </div>
                                        )}
                                        <div className={`flex ${isCustomer ? 'justify-start' : 'justify-end'}`}>
                                            <div
                                                className={`max-w-[82%] rounded-2xl px-3.5 py-2.5 shadow-xs space-y-1.5 text-xs ${
                                                    isCustomer
                                                        ? 'bg-white dark:bg-zinc-800 text-gray-800 dark:text-gray-100 rounded-tl-sm'
                                                        : isBot
                                                            ? 'bg-emerald-50 dark:bg-emerald-950/60 border border-emerald-200/70 dark:border-emerald-800/40 text-gray-800 dark:text-emerald-100 rounded-tr-sm'
                                                            : 'bg-ios-blue text-white rounded-tr-sm'
                                                }`}
                                            >
                                                <div className="flex items-center gap-1.5 text-[10px] opacity-70 font-bold">
                                                    {isCustomer ? <User size={11} /> : isBot ? <Zap size={10} /> : <User size={11} />}
                                                    <span>
                                                        {isCustomer
                                                            ? 'Cliente'
                                                            : isBot
                                                                ? (advisorAlias ? `${advisorAlias} (Auto)` : 'Equipo · Auto')
                                                                : 'Asesor'}
                                                    </span>
                                                    {m.related_order_id && (
                                                        <span className="px-1.5 py-0.2 rounded bg-black/10 font-mono">
                                                            #{m.related_order_id.slice(0, 8)}
                                                        </span>
                                                    )}
                                                </div>

                                                {m.type === 'image' && m.media_url && !m.media_url.startsWith('evo_pending://') && (
                                                    <button type="button" onClick={() => setZoomImage(m.media_url!)} className="block">
                                                        <img src={m.media_url} alt="Media" className="max-h-56 rounded-xl object-contain border border-black/10" />
                                                    </button>
                                                )}

                                                {m.type === 'audio' && m.media_url && !m.media_url.startsWith('evo_pending://') && (
                                                    <audio controls src={m.media_url} className="max-w-full h-8" />
                                                )}

                                                {m.type === 'document' && m.media_url && !m.media_url.startsWith('evo_pending://') && (
                                                    <a
                                                        href={m.media_url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="inline-flex items-center gap-1.5 underline font-bold"
                                                    >
                                                        <FileText size={14} /> Abrir documento
                                                    </a>
                                                )}

                                                {m.content && (
                                                    <p className="whitespace-pre-wrap leading-relaxed break-words">{m.content}</p>
                                                )}

                                                <div className="flex items-center justify-end gap-1 text-[9px] opacity-65">
                                                    <span>{new Date(m.created_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</span>
                                                    {!isCustomer && (
                                                        m.status === 'failed'
                                                            ? <span title="No se pudo enviar" className="inline-flex items-center"><AlertCircle size={11} className="text-red-500" /></span>
                                                            : m.status === 'pending'
                                                                ? <Clock size={10} />
                                                                : (m.status === 'delivered' || m.status === 'read')
                                                                    ? <CheckCheck size={11} className={m.status === 'read' ? 'text-sky-400' : ''} />
                                                                    : <Check size={11} />
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    </React.Fragment>
                                );
                            })}
                            <div ref={messagesEndRef} />
                        </div>

                        {/* Respuesta sugerida (Copiloto) */}
                        {activeConv.bot_draft && (
                            <div className="p-3 bg-indigo-50 dark:bg-indigo-950/40 border-t border-indigo-200/70 dark:border-indigo-800/40 space-y-2">
                                <div className="flex items-center justify-between text-[11px] font-bold text-indigo-700 dark:text-indigo-300">
                                    <span className="flex items-center gap-1"><MessageSquare size={13} /> Respuesta sugerida</span>
                                    <div className="flex gap-2">
                                        <button
                                            type="button"
                                            onClick={() => setDraftText(activeConv.bot_draft || '')}
                                            className="underline"
                                        >
                                            Editar
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => handleSend(activeConv.bot_draft || '')}
                                            className="px-2 py-0.5 rounded-lg bg-indigo-600 text-white"
                                        >
                                            Enviar ahora
                                        </button>
                                        <button
                                            type="button"
                                            onClick={async () => {
                                                try {
                                                    await api.crmUpdateConversation({ conversation_id: activeConv.id, clear_draft: true });
                                                    await loadChatFull(activeConv.id);
                                                } catch (err: any) {
                                                    alert(err?.message || 'No se pudo descartar el borrador');
                                                }
                                            }}
                                            className="text-gray-400 hover:text-red-500"
                                        >
                                            Descartar
                                        </button>
                                    </div>
                                </div>
                                <p className="text-xs text-indigo-900 dark:text-indigo-100 whitespace-pre-wrap">{activeConv.bot_draft}</p>
                            </div>
                        )}

                        {/* Respuestas rápidas de 1 clic para el vendedor */}
                        {quickReplies.length > 0 && (
                            <div className="px-3 py-1.5 border-t border-gray-100 dark:border-white/5 bg-gray-50/70 dark:bg-black/20 flex items-center gap-1.5 overflow-x-auto no-scrollbar">
                                <span className="text-[10px] font-bold text-gray-400 shrink-0">Atajos:</span>
                                {quickReplies.map(qr => (
                                    <button
                                        key={qr.label}
                                        type="button"
                                        onClick={() => setDraftText(prev => prev.trim() ? `${prev.trim()}\n\n${qr.text}` : qr.text)}
                                        className="px-2.5 py-1 rounded-lg bg-white dark:bg-zinc-800 border border-gray-200/80 dark:border-white/10 text-[10px] font-bold text-gray-600 dark:text-gray-200 hover:border-ios-blue hover:text-ios-blue whitespace-nowrap transition-colors"
                                    >
                                        {qr.label}
                                    </button>
                                ))}
                            </div>
                        )}

                        {/* Compositor */}
                        <div className="p-3 border-t border-gray-100 dark:border-white/5 flex items-end gap-2 bg-white dark:bg-zinc-900">
                            <input
                                ref={fileInputRef}
                                type="file"
                                accept="image/*"
                                className="hidden"
                                onChange={handleAttachImage}
                            />
                            <button
                                type="button"
                                onClick={() => fileInputRef.current?.click()}
                                disabled={sending}
                                className="p-2.5 rounded-xl bg-gray-100 dark:bg-white/5 text-gray-500 hover:text-ios-blue transition-colors"
                                title="Enviar imagen"
                            >
                                <Paperclip size={18} />
                            </button>
                            <textarea
                                rows={1}
                                value={draftText}
                                onChange={e => setDraftText(e.target.value)}
                                onKeyDown={e => {
                                    if (e.key === 'Enter' && !e.shiftKey) {
                                        e.preventDefault();
                                        handleSend();
                                    }
                                }}
                                placeholder="Escribe un mensaje de WhatsApp..."
                                className="flex-1 resize-none bg-gray-50 dark:bg-white/5 rounded-2xl px-3.5 py-2.5 text-xs dark:text-white outline-none focus:ring-2 focus:ring-ios-blue/20"
                            />
                            <Button
                                onClick={() => handleSend()}
                                disabled={sending || !draftText.trim()}
                                className="p-2.5 rounded-2xl bg-ios-blue text-white shrink-0"
                            >
                                {sending ? <Loader2 size={18} className="animate-spin" /> : <Send size={18} />}
                            </Button>
                        </div>
                    </>
                )}
            </div>

            {/* COLUMNA 3: FICHA VIVA DEL CLIENTE, PRESUPUESTOS Y PLAN */}
            <div className="lg:col-span-3 flex flex-col gap-3 overflow-y-auto">
                {activeConv && (
                    <>
                        {/* Ficha Cliente */}
                        <div className="p-4 rounded-3xl bg-white dark:bg-zinc-900 border border-gray-100 dark:border-white/5 shadow-sm space-y-3">
                            <div className="flex items-center justify-between">
                                <h4 className="text-xs font-black uppercase tracking-wider text-gray-500">Ficha del Cliente</h4>
                                {customer?.category && (
                                    <Badge color={customer.category === 'vip' ? 'purple' : customer.category === 'wholesale' ? 'orange' : 'blue'}>
                                        {customer.category.toUpperCase()}
                                    </Badge>
                                )}
                            </div>
                            {customer ? (
                                <div className="grid grid-cols-2 gap-2 text-xs">
                                    <div className="p-2 rounded-xl bg-gray-50 dark:bg-white/5">
                                        <span className="text-[10px] text-gray-400 block">Pedidos</span>
                                        <span className="font-black dark:text-white">{customer.orderCount || 0}</span>
                                    </div>
                                    <div className="p-2 rounded-xl bg-gray-50 dark:bg-white/5">
                                        <span className="text-[10px] text-gray-400 block">Total Gastado</span>
                                        <span className="font-black text-ios-blue">${(customer.totalSpent || 0).toFixed(2)}</span>
                                    </div>
                                </div>
                            ) : (
                                <p className="text-[11px] text-gray-400">Cliente nuevo sin compras registradas aún.</p>
                            )}

                            <div className="space-y-1.5">
                                <label className="text-[10px] font-bold uppercase text-gray-400">Memoria / Notas CRM</label>
                                <textarea
                                    rows={2}
                                    value={profileNote}
                                    onChange={e => setProfileNote(e.target.value)}
                                    placeholder="Ej: Corolla 2012, talla M, prefiere retiro en sede..."
                                    className="w-full p-2 text-xs rounded-xl bg-gray-50 dark:bg-white/5 dark:text-white outline-none"
                                />
                                <button
                                    type="button"
                                    onClick={handleSaveProfileNote}
                                    disabled={savingProfile}
                                    className="text-[11px] font-bold text-ios-blue hover:underline"
                                >
                                    {savingProfile ? 'Guardando...' : 'Guardar memoria'}
                                </button>
                            </div>
                        </div>

                        {/* Cuenta por cobrar en Ficha CRM */}
                        {creditsOn && creditSummary && (creditSummary.balance_usd > 0.009 || creditSummary.wallet_balance_usd > 0.009) && (
                            <div className="p-4 rounded-3xl bg-white dark:bg-zinc-900 border border-gray-100 dark:border-white/5 shadow-sm space-y-2.5">
                                <div className="flex items-center justify-between">
                                    <h4 className="text-xs font-black uppercase tracking-wider text-gray-500 flex items-center gap-1.5">
                                        <BookOpen size={14} className="text-ios-blue" /> Cuenta por cobrar
                                    </h4>
                                    {creditSummary.overdue_usd > 0.009 && (
                                        <span className="px-2 py-0.5 rounded-full bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300 text-[9px] font-bold">Vencido</span>
                                    )}
                                </div>
                                <div className="grid grid-cols-2 gap-2 text-xs tabular-nums">
                                    <div className="p-2 rounded-xl bg-gray-50 dark:bg-white/5">
                                        <span className="text-[10px] text-gray-400 block">Pendiente</span>
                                        <span className="font-black text-rose-600 dark:text-rose-400">{fmtUsd(creditSummary.balance_usd || 0)}</span>
                                    </div>
                                    <div className="p-2 rounded-xl bg-gray-50 dark:bg-white/5">
                                        <span className="text-[10px] text-gray-400 block">Saldo a favor</span>
                                        <span className="font-black text-ios-blue">{fmtUsd(creditSummary.wallet_balance_usd || 0)}</span>
                                    </div>
                                </div>
                                {canCollectCredit && creditSummary.balance_usd > 0.009 && (
                                    <button
                                        type="button"
                                        onClick={() => setPayCaptureModal({ open: true, captureId: null, creditId: null, imageUrl: null })}
                                        className="w-full py-2 rounded-xl bg-ios-blue hover:brightness-110 text-white text-xs font-bold flex items-center justify-center gap-1 transition-all"
                                    >
                                        <DollarSign size={14} /> Registrar abono
                                    </button>
                                )}
                            </div>
                        )}

                        {/* Pedidos y Presupuestos */}
                        <div className="p-4 rounded-3xl bg-white dark:bg-zinc-900 border border-gray-100 dark:border-white/5 shadow-sm space-y-3">
                            <h4 className="text-xs font-black uppercase tracking-wider text-gray-500 flex items-center gap-1.5">
                                <Receipt size={14} className="text-ios-blue" /> Pedidos &amp; Presupuestos ({orders.length})
                            </h4>
                            {orders.length === 0 ? (
                                <p className="text-[11px] text-gray-400">No hay pedidos asociados a este teléfono.</p>
                            ) : (
                                <div className="space-y-2.5 max-h-72 overflow-y-auto pr-1">
                                    {orders.map(ord => (
                                        <div key={ord.id} className="p-3 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/5 space-y-2">
                                            <div className="flex items-center justify-between">
                                                <span className="font-mono text-xs font-bold dark:text-white">#{ord.id.slice(0, 8)}</span>
                                                <Badge color={ord.status === 'completed' ? 'green' : ord.status === 'pending' ? 'orange' : 'red'}>
                                                    {ord.status === 'pending' ? 'Presupuesto' : ord.status === 'completed' ? 'Pagado' : 'Cancelado'}
                                                </Badge>
                                            </div>
                                            <div className="flex items-center justify-between text-xs">
                                                <span className="text-gray-400">{new Date(ord.date).toLocaleDateString()}</span>
                                                <span className="font-black text-ios-blue">${ord.total.toFixed(2)}</span>
                                            </div>
                                            <div className="flex flex-wrap gap-1.5 pt-1">
                                                <button
                                                    type="button"
                                                    onClick={() => onViewBudget(ord)}
                                                    className="flex-1 py-1.5 px-2 rounded-xl bg-white dark:bg-zinc-800 border border-gray-200 dark:border-white/10 text-[10px] font-bold dark:text-white hover:text-ios-blue flex items-center justify-center gap-1"
                                                >
                                                    <Eye size={12} /> {ord.status === 'pending' ? 'PNG / WA' : 'Recibo'}
                                                </button>
                                                {ord.status === 'pending' && (
                                                    <>
                                                        <button
                                                            type="button"
                                                            onClick={() => onEditOrder(ord)}
                                                            className="flex-1 py-1.5 px-2 rounded-xl bg-white dark:bg-zinc-800 border border-gray-200 dark:border-white/10 text-[10px] font-bold dark:text-white hover:text-ios-blue flex items-center justify-center gap-1"
                                                        >
                                                            <Edit size={12} /> Editar
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={async () => {
                                                                if (!window.confirm(`¿Ya verificaste el pago en tu banco para el presupuesto #${ord.id.slice(0, 8)}? Al confirmar se descontará el inventario.`)) return;
                                                                await onCompleteOrder(ord);
                                                                if (activeConv) await loadChatFull(activeConv.id);
                                                            }}
                                                            className="w-full py-1.5 px-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-[10px] font-bold flex items-center justify-center gap-1"
                                                        >
                                                            <CheckCircle2 size={12} /> Confirmar pago verificado
                                                        </button>
                                                    </>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    </>
                )}
            </div>

            {/* Modal Zoom Imagen */}
            {zoomImage && (
                <div className="fixed inset-0 z-[200] bg-black/80 backdrop-blur-sm flex items-center justify-center p-4" onClick={() => setZoomImage(null)}>
                    <img src={zoomImage} alt="Preview" className="max-w-full max-h-[88vh] rounded-2xl shadow-2xl" />
                </div>
            )}

            {creditsOn && activeConv && (
                <QuickPaymentModal
                    isOpen={payCaptureModal.open}
                    onClose={() => setPayCaptureModal({ open: false })}
                    customerPhone={activeConv.customer_phone}
                    customerName={activeConv.customer_name || activeConv.customer_phone}
                    openDebtUsd={Number(creditSummary?.balance_usd || 0)}
                    accounts={creditSummary?.open_accounts || []}
                    defaultCreditId={payCaptureModal.creditId}
                    defaultCaptureId={payCaptureModal.captureId}
                    defaultReceiptImageUrl={payCaptureModal.imageUrl}
                    onSuccess={() => {
                        if (activeConv) loadChatFull(activeConv.id);
                        onRefreshState();
                    }}
                />
            )}
        </div>
    );
};
