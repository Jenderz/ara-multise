import React, { useState, useEffect, useCallback } from 'react';
import {
    Send, ShieldCheck, Users, AlertTriangle, Play, Pause, Trash2,
    Loader2, Image as ImageIcon, RefreshCw, Sparkles, TrendingUp, CheckCircle2, XCircle
} from 'lucide-react';
import { Coupon, CrmCampaign, CrmCampaignPreview, CrmSettings } from '../../../types';
import { api } from '../../../services/api';
import { useStore } from '../../../context/StoreContext';
import { Card, Button, Input, Badge } from '../../UIComponents';

interface WhatsAppCampaignsTabProps {
    coupons: Coupon[];
    storeName: string;
}

const SEGMENTS = [
    { id: 'all', label: 'Todos los clientes con teléfono' },
    { id: 'vip', label: 'Clientes VIP (≥$100 o etiqueta VIP)' },
    { id: 'wholesale', label: 'Mayoristas' },
    { id: 'recurring', label: 'Recurrentes (≥2 pedidos)' },
    { id: 'inactive_30', label: 'Inactivos (>30 días sin comprar)' },
    { id: 'inactive_60', label: 'Inactivos (>60 días sin comprar)' },
    { id: 'category', label: 'Compraron una Categoría específica' },
    { id: 'stagnant', label: 'Liquidación / Stock Estancado' },
];

const CAMPAIGN_STATUS_LABEL: Record<string, string> = {
    draft: 'Borrador',
    running: 'En curso',
    paused: 'Pausada',
    completed: 'Completada',
    cancelled: 'Cancelada',
};

export const WhatsAppCampaignsTab: React.FC<WhatsAppCampaignsTabProps> = ({ coupons, storeName }) => {
    const { categories, products } = useStore();
    const [crmSettings, setCrmSettings] = useState<CrmSettings | null>(null);
    const [loadingState, setLoadingState] = useState(true);

    // Constructor de campaña
    const [name, setName] = useState('');
    const [segmentType, setSegmentType] = useState('all');
    const [selectedCategory, setSelectedCategory] = useState('');
    const [selectedProductId, setSelectedProductId] = useState('');
    const [couponCode, setCouponCode] = useState('');
    const [mediaUrl, setMediaUrl] = useState('');
    const [uploadingImg, setUploadingImg] = useState(false);
    const [includeOptOut, setIncludeOptOut] = useState(true);
    const [template, setTemplate] = useState(
        `{saludo}\n\nEn *${storeName}* tenemos novedades pensadas para ti. Usa el cupón *{cupon}* en tu próxima compra.\n\n{link}`
    );

    const [preview, setPreview] = useState<CrmCampaignPreview | null>(null);
    const [loadingPreview, setLoadingPreview] = useState(false);
    const [creating, setCreating] = useState(false);

    // Lista de campañas
    const [campaigns, setCampaigns] = useState<CrmCampaign[]>([]);
    const [loadingCampaigns, setLoadingCampaigns] = useState(false);

    const loadAll = useCallback(async () => {
        setLoadingState(true);
        try {
            const stRes = await api.crmGetState();
            if (stRes?.ok) {
                setCrmSettings(stRes.settings);
            }
            if (stRes?.settings?.crm_tier === 'ai' && stRes?.settings?.campaigns_enabled) {
                setLoadingCampaigns(true);
                const cRes = await api.crmGetCampaigns();
                if (cRes?.ok) setCampaigns(cRes.campaigns || []);
            }
        } catch (err) {
            console.warn('CRM campañas no disponible aún:', err);
        } finally {
            setLoadingState(false);
            setLoadingCampaigns(false);
        }
    }, []);

    useEffect(() => {
        loadAll();
    }, [loadAll]);

    // Auto-refresh ligero cada 12s mientras haya campañas en ejecución
    const hasRunningCampaign = campaigns.some(c => c.status === 'running');
    useEffect(() => {
        if (!hasRunningCampaign || crmSettings?.crm_tier !== 'ai' || !crmSettings?.campaigns_enabled) return;
        const id = window.setInterval(async () => {
            if (document.visibilityState !== 'visible') return;
            try {
                const cRes = await api.crmGetCampaigns();
                if (cRes?.ok) setCampaigns(cRes.campaigns || []);
            } catch {}
        }, 12000);
        return () => window.clearInterval(id);
    }, [hasRunningCampaign, crmSettings?.crm_tier, crmSettings?.campaigns_enabled]);

    // Leer borrador desde Stock Estancado si viene redirigido
    useEffect(() => {
        try {
            const rawDraft = localStorage.getItem('ara_wa_campaign_draft');
            if (rawDraft) {
                const draft = JSON.parse(rawDraft);
                localStorage.removeItem('ara_wa_campaign_draft');
                if (draft?.productTitle) {
                    setName(`Liquidación: ${draft.productTitle}`);
                    setSegmentType('stagnant');
                    if (draft.productId) setSelectedProductId(String(draft.productId));
                    if (draft.category) setSelectedCategory(String(draft.category));
                    setTemplate(
                        `{saludo}\n\nLiquidación especial en *${storeName}*:\nTenemos *${draft.productTitle}* con precio promocional`
                        + (draft.salePrice ? ` de *$${Number(draft.salePrice).toFixed(2)}*` : '')
                        + ` por tiempo limitado.\n\nEscríbenos por aquí para apartar el tuyo.`
                    );
                }
            }
        } catch {}
    }, [storeName]);

    const runPreview = useCallback(async () => {
        if (!crmSettings || crmSettings.crm_tier !== 'ai' || !crmSettings.campaigns_enabled) return;
        setLoadingPreview(true);
        try {
            const prodObj = products.find(p => p.id === selectedProductId);
            const res = await api.crmPreviewCampaignSegment(segmentType, {
                category: selectedCategory,
                product_id: selectedProductId,
                product_title: prodObj?.title || '',
            });
            if (res?.ok) setPreview(res);
        } catch {
            setPreview(null);
        } finally {
            setLoadingPreview(false);
        }
    }, [crmSettings, segmentType, selectedCategory, selectedProductId, products]);

    useEffect(() => {
        if (crmSettings?.crm_tier === 'ai' && crmSettings?.campaigns_enabled) {
            runPreview();
        }
    }, [crmSettings?.crm_tier, crmSettings?.campaigns_enabled, runPreview]);

    const handleUploadImage = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;
        setUploadingImg(true);
        try {
            const url = await api.uploadImage(file);
            if (url) setMediaUrl(url);
        } catch (err: any) {
            alert(err?.message || 'Error subiendo imagen');
        } finally {
            setUploadingImg(false);
            e.target.value = '';
        }
    };

    const handleCreateCampaign = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!name.trim() || !template.trim()) return;
        setCreating(true);
        try {
            const prodObj = products.find(p => p.id === selectedProductId);
            await api.crmCreateCampaign({
                name: name.trim(),
                segment_type: segmentType,
                segment_filter: {
                    category: selectedCategory,
                    product_id: selectedProductId,
                    product_title: prodObj?.title || '',
                    link: window.location.origin,
                    include_optout: includeOptOut,
                },
                message_template: template.trim(),
                media_url: mediaUrl.trim() || undefined,
                coupon_code: couponCode || undefined,
                start_now: true,
            });
            setName('');
            const cRes = await api.crmGetCampaigns();
            if (cRes?.ok) setCampaigns(cRes.campaigns || []);
        } catch (err: any) {
            alert(err?.message || 'No se pudo lanzar la campaña');
        } finally {
            setCreating(false);
        }
    };

    const handleToggleCampaign = async (c: CrmCampaign, next: 'running' | 'paused' | 'cancelled') => {
        try {
            await api.crmToggleCampaign(c.id, next);
            const cRes = await api.crmGetCampaigns();
            if (cRes?.ok) setCampaigns(cRes.campaigns || []);
        } catch (err: any) {
            alert(err?.message || 'Error actualizando campaña');
        }
    };

    const handleDeleteCampaign = async (c: CrmCampaign) => {
        if (!window.confirm(`¿Eliminar la campaña "${c.name}" y su historial?`)) return;
        try {
            await api.crmDeleteCampaign(c.id);
            setCampaigns(prev => prev.filter(x => x.id !== c.id));
        } catch (err: any) {
            alert(err?.message || 'No se pudo eliminar la campaña');
        }
    };

    if (loadingState) {
        return <div className="py-16 text-center"><Loader2 className="animate-spin mx-auto text-ios-blue" /></div>;
    }

    if (!crmSettings || crmSettings.crm_tier !== 'ai' || !crmSettings.campaigns_enabled) {
        return (
            <Card className="p-8 text-center space-y-3 max-w-2xl mx-auto">
                <div className="w-14 h-14 rounded-3xl bg-emerald-100 dark:bg-emerald-900/30 text-emerald-600 flex items-center justify-center mx-auto">
                    <Send size={26} />
                </div>
                <h3 className="text-lg font-black dark:text-white">Campañas WhatsApp Anti-Ban</h3>
                <p className="text-xs text-gray-500 max-w-md mx-auto leading-relaxed">
                    Disponible en el plan <strong>CRM Avanzado (+$20/mes)</strong> con envío por goteo inteligente (20-45s), rotación de saludos anti-ban, exclusión automática de bajas y medición real de ROI, <strong>sin afectar tu cupo de atención al cliente</strong>.
                </p>
                {crmSettings?.crm_tier === 'ai' && !crmSettings.campaigns_enabled && (
                    <Badge color="gray">Pendiente habilitar campañas en Super-Admin para proteger reputación IP</Badge>
                )}
            </Card>
        );
    }

    return (
        <div className="space-y-6">
            {/* Banner Anti-Ban */}
            <div className="p-4 rounded-2xl bg-emerald-50 dark:bg-emerald-950/30 border border-emerald-200 dark:border-emerald-800/40 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div className="flex items-start gap-3">
                    <ShieldCheck size={20} className="text-emerald-600 shrink-0 mt-0.5" />
                    <div className="text-xs">
                        <p className="font-black text-emerald-900 dark:text-emerald-200">
                            Motor Anti-Ban Activo · Tope: {crmSettings.campaign_daily_limit} envíos/día · No consume cupo de chat
                        </p>
                        <p className="text-emerald-700 dark:text-emerald-300 mt-0.5">
                            Cola por goteo aleatoria cada 20–45 segundos en horario diurno (8:30 AM – 7:30 PM), con Spintax y pausa automática ante fallos.
                        </p>
                    </div>
                </div>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                {/* Constructor de Campaña */}
                <Card className="lg:col-span-7 p-5 sm:p-6">
                    <form onSubmit={handleCreateCampaign} className="space-y-4">
                        <h3 className="font-bold text-base dark:text-white flex items-center gap-2">
                            <Send size={18} className="text-ios-blue" /> Nueva Campaña WhatsApp
                        </h3>

                        <Input
                            label="Nombre de la Campaña"
                            placeholder="Ej: Promo Fin de Semana VIP"
                            value={name}
                            onChange={e => setName(e.target.value)}
                            required
                        />

                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label className="text-xs font-bold text-gray-500 block mb-1">Segmento de Audiencia</label>
                                <select
                                    value={segmentType}
                                    onChange={e => setSegmentType(e.target.value)}
                                    className="w-full p-2.5 rounded-xl bg-gray-50 dark:bg-white/5 text-xs dark:text-white outline-none"
                                >
                                    {SEGMENTS.map(s => <option key={s.id} value={s.id}>{s.label}</option>)}
                                </select>
                            </div>
                            <div>
                                <label className="text-xs font-bold text-gray-500 block mb-1">Cupón asociado (ROI)</label>
                                <select
                                    value={couponCode}
                                    onChange={e => setCouponCode(e.target.value)}
                                    className="w-full p-2.5 rounded-xl bg-gray-50 dark:bg-white/5 text-xs dark:text-white outline-none"
                                >
                                    <option value="">Sin cupón</option>
                                    {coupons.filter(c => c.active).map(c => (
                                        <option key={c.code} value={c.code}>{c.code}</option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        {segmentType === 'category' && (
                            <div>
                                <label className="text-xs font-bold text-gray-500 block mb-1">Categoría comprada</label>
                                <select
                                    value={selectedCategory}
                                    onChange={e => setSelectedCategory(e.target.value)}
                                    className="w-full p-2.5 rounded-xl bg-gray-50 dark:bg-white/5 text-xs dark:text-white outline-none"
                                >
                                    <option value="">Todas las categorías</option>
                                    {categories.map(c => <option key={c.id} value={c.name}>{c.name}</option>)}
                                </select>
                            </div>
                        )}

                        {segmentType === 'stagnant' && (
                            <div>
                                <label className="text-xs font-bold text-gray-500 block mb-1">Producto en liquidación</label>
                                <select
                                    value={selectedProductId}
                                    onChange={e => setSelectedProductId(e.target.value)}
                                    className="w-full p-2.5 rounded-xl bg-gray-50 dark:bg-white/5 text-xs dark:text-white outline-none"
                                >
                                    <option value="">Audiencia general / recurrente</option>
                                    {products.slice(0, 150).map(p => <option key={p.id} value={p.id}>{p.title}</option>)}
                                </select>
                            </div>
                        )}

                        {/* Variables rápidas */}
                        <div className="space-y-1.5">
                            <div className="flex flex-wrap gap-1.5 items-center">
                                <span className="text-[10px] font-bold uppercase text-gray-400">Variables:</span>
                                {['{saludo}', '{nombre}', '{tienda}', '{cupon}', '{producto}', '{link}'].map(v => (
                                    <button
                                        key={v}
                                        type="button"
                                        onClick={() => setTemplate(prev => prev + ' ' + v)}
                                        className="px-2 py-0.5 rounded-lg bg-gray-100 dark:bg-white/10 text-[10px] font-mono font-bold text-ios-blue"
                                    >
                                        {v}
                                    </button>
                                ))}
                            </div>
                            <textarea
                                rows={4}
                                value={template}
                                onChange={e => setTemplate(e.target.value)}
                                required
                                className="w-full p-3 rounded-2xl bg-gray-50 dark:bg-white/5 text-xs dark:text-white outline-none focus:ring-2 focus:ring-ios-blue/20"
                            />
                        </div>

                        {/* Imagen promocional opcional */}
                        <div className="flex flex-col sm:flex-row sm:items-center gap-3">
                            <label className="inline-flex items-center gap-2 px-3 py-2 rounded-xl bg-gray-100 dark:bg-white/5 text-xs font-bold cursor-pointer hover:text-ios-blue">
                                {uploadingImg ? <Loader2 size={14} className="animate-spin" /> : <ImageIcon size={14} />}
                                {mediaUrl ? 'Cambiar imagen' : 'Adjuntar imagen promo (opcional)'}
                                <input type="file" accept="image/*" className="hidden" onChange={handleUploadImage} />
                            </label>
                            {mediaUrl && (
                                <div className="flex items-center gap-2 text-xs text-green-600">
                                    <CheckCircle2 size={14} /> Imagen lista
                                    <button type="button" onClick={() => setMediaUrl('')} className="text-red-500 underline text-[11px]">Quitar</button>
                                </div>
                            )}
                        </div>

                        <label className="flex items-center gap-2 text-xs text-gray-600 dark:text-gray-300 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={includeOptOut}
                                onChange={e => setIncludeOptOut(e.target.checked)}
                                className="w-4 h-4 accent-ios-blue"
                            />
                            Incluir pie automático &ldquo;Responde PARAR si no deseas recibir promociones&rdquo;
                        </label>

                        <Button
                            type="submit"
                            loading={creating}
                            disabled={!preview || preview.total_matched === 0}
                            className="w-full py-3 text-xs font-bold"
                        >
                            Iniciar Campaña Anti-Ban ({preview?.total_matched ?? 0} destinatarios)
                        </Button>
                    </form>
                </Card>

                {/* Preview de Audiencia y Seguridad */}
                <Card className="lg:col-span-5 p-5 sm:p-6 space-y-4">
                    <div className="flex items-center justify-between">
                        <h4 className="font-bold text-sm dark:text-white flex items-center gap-2">
                            <Users size={16} className="text-ios-blue" /> Diagnóstico de Audiencia
                        </h4>
                        <button type="button" onClick={runPreview} className="p-1.5 rounded-xl bg-gray-100 dark:bg-white/5 text-gray-500">
                            <RefreshCw size={14} className={loadingPreview ? 'animate-spin' : ''} />
                        </button>
                    </div>

                    {preview ? (
                        <div className="space-y-3">
                            <div className="grid grid-cols-2 gap-2 text-xs">
                                <div className="p-3 rounded-2xl bg-blue-50 dark:bg-blue-950/30">
                                    <span className="text-[10px] text-gray-500 block">Elegibles Total</span>
                                    <span className="text-xl font-black text-ios-blue">{preview.total_matched}</span>
                                </div>
                                <div className="p-3 rounded-2xl bg-emerald-50 dark:bg-emerald-950/30">
                                    <span className="text-[10px] text-gray-500 block">Contactos Tibios (Chat previo)</span>
                                    <span className="text-xl font-black text-emerald-600">{preview.warm_contacts}</span>
                                </div>
                                <div className="p-3 rounded-2xl bg-amber-50 dark:bg-amber-950/30">
                                    <span className="text-[10px] text-gray-500 block">Números Fríos POS</span>
                                    <span className="text-xl font-black text-amber-600">{preview.cold_contacts}</span>
                                </div>
                                <div className="p-3 rounded-2xl bg-gray-100 dark:bg-white/5">
                                    <span className="text-[10px] text-gray-500 block">Excluidos (PARAR)</span>
                                    <span className="text-xl font-black text-gray-600 dark:text-gray-300">{preview.excluded_optout}</span>
                                </div>
                            </div>

                            {preview.sample.length > 0 && (
                                <div className="space-y-1.5">
                                    <p className="text-[10px] font-bold uppercase text-gray-400">Muestra priorizada (tibios primero):</p>
                                    <div className="divide-y divide-gray-100 dark:divide-white/5 border border-gray-100 dark:border-white/5 rounded-xl text-xs">
                                        {preview.sample.map((s, i) => (
                                            <div key={i} className="px-3 py-1.5 flex items-center justify-between">
                                                <span className="truncate dark:text-white">{s.name}</span>
                                                <Badge color={s.warm ? 'green' : 'gray'}>{s.warm ? 'Tibio' : 'POS'}</Badge>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </div>
                    ) : (
                        <p className="text-xs text-gray-400">Calculando audiencia...</p>
                    )}
                </Card>
            </div>

            {/* Historial y ROI de Campañas */}
            <Card className="p-5 sm:p-6 space-y-4">
                <div className="flex items-center justify-between">
                    <h3 className="font-bold text-base dark:text-white flex items-center gap-2">
                        <TrendingUp size={18} className="text-ios-blue" /> Campañas &amp; Retorno (ROI)
                    </h3>
                    <button type="button" onClick={loadAll} className="p-2 rounded-xl bg-gray-100 dark:bg-white/5 text-gray-500">
                        <RefreshCw size={14} className={loadingCampaigns ? 'animate-spin' : ''} />
                    </button>
                </div>

                {campaigns.length === 0 ? (
                    <p className="text-xs text-gray-400 py-8 text-center">No hay campañas WhatsApp creadas todavía.</p>
                ) : (
                    <div className="space-y-3">
                        {campaigns.map(c => {
                            const pct = c.total_targets > 0 ? Math.min(100, Math.round((c.sent_count / c.total_targets) * 100)) : 0;
                            return (
                                <div key={c.id} className="p-4 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/5 space-y-3">
                                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                        <div>
                                            <div className="flex items-center gap-2 flex-wrap">
                                                <h4 className="font-bold text-sm dark:text-white">{c.name}</h4>
                                                <Badge color={c.status === 'running' ? 'green' : c.status === 'paused' ? 'orange' : c.status === 'completed' ? 'blue' : 'red'}>
                                                    {CAMPAIGN_STATUS_LABEL[c.status] || c.status}
                                                </Badge>
                                                {c.coupon_code && <Badge color="purple">Cupón: {c.coupon_code}</Badge>}
                                            </div>
                                            <p className="text-[11px] text-gray-400 mt-0.5">
                                                Segmento: {SEGMENTS.find(s => s.id === c.segment_type)?.label || c.segment_type} · Creada {new Date(c.created_at).toLocaleString()}
                                            </p>
                                        </div>
                                        <div className="flex items-center gap-1.5">
                                            {c.status === 'running' && (
                                                <button onClick={() => handleToggleCampaign(c, 'paused')} className="px-3 py-1.5 rounded-xl bg-amber-100 text-amber-700 text-xs font-bold flex items-center gap-1">
                                                    <Pause size={13} /> Pausar
                                                </button>
                                            )}
                                            {c.status === 'paused' && (
                                                <button onClick={() => handleToggleCampaign(c, 'running')} className="px-3 py-1.5 rounded-xl bg-emerald-100 text-emerald-700 text-xs font-bold flex items-center gap-1">
                                                    <Play size={13} /> Reanudar
                                                </button>
                                            )}
                                            {['running', 'paused', 'draft'].includes(c.status) && (
                                                <button onClick={() => handleToggleCampaign(c, 'cancelled')} className="px-2.5 py-1.5 rounded-xl bg-red-50 text-red-600 text-xs font-bold">
                                                    Cancelar
                                                </button>
                                            )}
                                            <button onClick={() => handleDeleteCampaign(c)} className="p-2 text-gray-400 hover:text-red-500">
                                                <Trash2 size={14} />
                                            </button>
                                        </div>
                                    </div>

                                    <div className="w-full h-1.5 bg-gray-200 dark:bg-white/10 rounded-full overflow-hidden">
                                        <div className="h-full bg-ios-blue transition-all" style={{ width: `${pct}%` }} />
                                    </div>

                                    <div className="grid grid-cols-2 sm:grid-cols-5 gap-2 text-xs">
                                        <div><span className="text-[10px] text-gray-400 block">Enviados</span><span className="font-bold dark:text-white">{c.sent_count} / {c.total_targets}</span></div>
                                        <div><span className="text-[10px] text-gray-400 block">Fallidos</span><span className="font-bold text-red-500">{c.failed_count}</span></div>
                                        <div><span className="text-[10px] text-gray-400 block">Respuestas 48h</span><span className="font-bold text-ios-blue">{c.replied_count}</span></div>
                                        <div><span className="text-[10px] text-gray-400 block">Pedidos atribuidos</span><span className="font-bold text-emerald-600">{c.attributed_orders ?? 0}</span></div>
                                        <div><span className="text-[10px] text-gray-400 block">Ingresos ROI</span><span className="font-black text-emerald-600">${(c.attributed_revenue ?? 0).toFixed(2)}</span></div>
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                )}
            </Card>
        </div>
    );
};
