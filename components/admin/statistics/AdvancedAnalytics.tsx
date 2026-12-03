import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useStore } from '../../../context/StoreContext';
import { api } from '../../../services/api';
import { Order, Product, Customer, UserAccount } from '../../../types';
import { StatCard, CustomTooltip, PIE_COLORS } from './SharedStatsComponents';
import {
    AdvancedStatsResponse, StatsTimeRange, StatsChannelFilter,
    computeLocalAdvancedStats, exportAdvancedStatsToExcel
} from '../../../utils/analyticsEngine';
import {
    DollarSign, Wallet, PieChart as PieIcon, ShoppingBag, TrendingUp, Download, RefreshCcw,
    AlertTriangle, Lightbulb, CheckCircle2, Users, Package, Clock, Trophy, MessageCircle, Layers, Search, Calendar, BookOpen
} from 'lucide-react';
import {
    ResponsiveContainer, ComposedChart, Area, Line, CartesianGrid, XAxis, YAxis, Tooltip,
    PieChart, Pie, Cell, BarChart, Bar
} from 'recharts';
import { now as serverNow, toBusinessDateString } from '../../../utils/serverClock';

interface Props {
    orders: Order[];
    products: Product[];
    customers: Customer[];
    onNavigateToSellers?: () => void;
}

type Tab = 'overview' | 'credits' | 'products' | 'customers' | 'operations';

const money = (v: number, d = 2) => `$${Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d })}`;
const trendOf = (g: number) => (g >= 0 ? 'up' : 'down');

const INSIGHT_STYLE: Record<string, string> = {
    positive: 'bg-emerald-50 dark:bg-emerald-950/20 border-emerald-200/60 dark:border-emerald-900/30 text-emerald-700 dark:text-emerald-300',
    warning: 'bg-amber-50 dark:bg-amber-950/20 border-amber-200/60 dark:border-amber-900/30 text-amber-700 dark:text-amber-300',
    danger: 'bg-rose-50 dark:bg-rose-950/20 border-rose-200/60 dark:border-rose-900/30 text-rose-700 dark:text-rose-300',
    info: 'bg-blue-50 dark:bg-blue-950/20 border-blue-200/60 dark:border-blue-900/30 text-blue-700 dark:text-blue-300'
};

const RANGES: { id: StatsTimeRange; label: string }[] = [
    { id: 'today', label: 'Hoy' }, { id: '7d', label: '7D' }, { id: '30d', label: 'Mes' },
    { id: '90d', label: '3M' }, { id: 'year', label: '1 Año' }, { id: 'all', label: 'Todo' },
    { id: 'custom', label: 'Rango' }
];

export const AdvancedAnalytics: React.FC<Props> = ({ orders, products, customers, onNavigateToSellers }) => {
    const { userRole, currentUser, settings, branches, currentBranch } = useStore();
    const branchId = currentBranch?.id ?? 0;

    const [range, setRange] = useState<StatsTimeRange>('30d');
    const [customStart, setCustomStart] = useState(() => toBusinessDateString(serverNow() - 29 * 86400000));
    const [customEnd, setCustomEnd] = useState(() => toBusinessDateString(serverNow()));
    const [seller, setSeller] = useState('all');
    const [channel, setChannel] = useState<StatsChannelFilter>('all');
    const [tab, setTab] = useState<Tab>('overview');
    const [abcFilter, setAbcFilter] = useState<'ALL' | 'A' | 'B' | 'C'>('ALL');
    const [prodQuery, setProdQuery] = useState('');
    const [serverStats, setServerStats] = useState<AdvancedStatsResponse | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const reqRef = useRef(0);

    const sellerFilter = userRole === 'seller' && currentUser ? currentUser.id : seller;

    // Cálculo local instantáneo (fallback mientras llega el servidor o si falla)
    const localStats = useMemo(() => computeLocalAdvancedStats({
        orders, products, customers, branches, branchId, range,
        startDate: range === 'custom' ? customStart : undefined,
        endDate: range === 'custom' ? customEnd : undefined,
        sellerFilter, channelFilter: channel
    }), [orders, products, customers, branches, branchId, range, customStart, customEnd, sellerFilter, channel]);

    const load = async () => {
        if (range === 'custom' && (!customStart || !customEnd)) return;
        const id = ++reqRef.current;
        setLoading(true);
        setError(null);
        try {
            const res = await api.getAdvancedStats({
                range,
                startDate: range === 'custom' ? customStart : undefined,
                endDate: range === 'custom' ? customEnd : undefined,
                seller: sellerFilter,
                channel,
                branchId
            });
            if (id !== reqRef.current) return;
            if (res && res.kpis) setServerStats({ ...res, meta: { ...res.meta, source: 'server' } });
        } catch (e: any) {
            if (id !== reqRef.current) return;
            setServerStats(null);
            setError(e?.message || 'No se pudo consultar el servidor; mostrando cálculo local.');
        } finally {
            if (id === reqRef.current) setLoading(false);
        }
    };

    useEffect(() => { load(); }, [range, customStart, customEnd, sellerFilter, channel, branchId]);

    const s: AdvancedStatsResponse = serverStats || localStats;
    const k = s.kpis;
    const isAdmin = userRole === 'admin';
    const maxHeat = Math.max(1, ...s.heatmap.map(c => c.revenue));

    useEffect(() => {
        if (tab === 'credits' && !loading && !s.treasury) {
            setTab('overview');
        }
    }, [tab, loading, s.treasury]);

    const tabs: { id: Tab; label: string; icon: React.ReactNode }[] = [
        { id: 'overview', label: 'Resumen', icon: <DollarSign size={14} /> },
        ...(s.treasury ? [{ id: 'credits' as Tab, label: 'Cobranza', icon: <BookOpen size={14} /> }] : []),
        { id: 'products', label: 'Productos ABC', icon: <Package size={14} /> },
        { id: 'customers', label: 'Clientes RFM', icon: <Users size={14} /> },
        { id: 'operations', label: 'Operación', icon: <Clock size={14} /> }
    ];

    return (
        <div className="space-y-6 animate-fade-in">
            {/* Filtros */}
            <div className="flex flex-col lg:flex-row justify-between gap-3">
                <div className="flex flex-wrap gap-2">
                    {isAdmin && (
                        <select value={seller} onChange={e => setSeller(e.target.value)} className="px-3 py-2 bg-white dark:bg-zinc-900 border border-gray-100 dark:border-white/10 rounded-xl text-xs font-bold dark:text-gray-200 outline-none">
                            <option value="all">Todo el Equipo</option>
                            <option value="web">Ventas Web</option>
                            {settings.users?.map((u: UserAccount) => <option key={u.id} value={u.id}>{u.name}</option>)}
                        </select>
                    )}
                    <select value={channel} onChange={e => setChannel(e.target.value as StatsChannelFilter)} className="px-3 py-2 bg-white dark:bg-zinc-900 border border-gray-100 dark:border-white/10 rounded-xl text-xs font-bold dark:text-gray-200 outline-none">
                        <option value="all">Todos los canales</option>
                        <option value="pos">Tienda (POS)</option>
                        <option value="delivery">Delivery</option>
                        <option value="pickup">Retiro en tienda</option>
                    </select>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <div className="flex flex-wrap bg-white dark:bg-zinc-900 p-1 rounded-xl border border-gray-100 dark:border-white/10 shadow-sm">
                        {RANGES.map(r => (
                            <button key={r.id} onClick={() => setRange(r.id)} className={`px-2.5 sm:px-3 py-1.5 rounded-lg text-[10px] font-bold uppercase tracking-wider transition-all ${range === r.id ? 'bg-ios-blue text-white shadow-sm' : 'text-gray-400 hover:text-gray-600'}`}>{r.label}</button>
                        ))}
                    </div>
                    <button onClick={load} disabled={loading} title="Recalcular" className="p-2 rounded-xl bg-white dark:bg-zinc-900 border border-gray-100 dark:border-white/10 text-gray-500 hover:text-ios-blue">
                        <RefreshCcw size={15} className={loading ? 'animate-spin' : ''} />
                    </button>
                    <button onClick={() => exportAdvancedStatsToExcel(s, currentBranch?.name || 'Global')} className="px-3 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm">
                        <Download size={14} /> Excel BI
                    </button>
                </div>
            </div>

            {range === 'custom' && (
                <div className="flex flex-wrap items-center gap-2 bg-white dark:bg-zinc-900 p-3 rounded-2xl border border-gray-100 dark:border-white/10 w-fit">
                    <Calendar size={14} className="text-ios-blue" />
                    <span className="text-[11px] font-bold text-gray-500">Desde:</span>
                    <input type="date" value={customStart} max={customEnd} onChange={e => setCustomStart(e.target.value)} className="px-2.5 py-1.5 rounded-xl bg-gray-50 dark:bg-white/5 text-xs font-bold dark:text-white border border-gray-200 dark:border-white/10 outline-none" />
                    <span className="text-[11px] font-bold text-gray-500">Hasta:</span>
                    <input type="date" value={customEnd} min={customStart} onChange={e => setCustomEnd(e.target.value)} className="px-2.5 py-1.5 rounded-xl bg-gray-50 dark:bg-white/5 text-xs font-bold dark:text-white border border-gray-200 dark:border-white/10 outline-none" />
                </div>
            )}

            <div className="flex items-center justify-between flex-wrap gap-2 text-[11px] text-gray-400">
                <span>{s.meta.startDate} → {s.meta.endDate} · {s.meta.ordersAnalyzed} pedidos · fuente: {s.meta.source === 'server' ? 'servidor (histórico completo)' : 'local (últimos pedidos cargados)'}</span>
                {error && <span className="text-amber-600 font-bold">{error}</span>}
            </div>

            {/* Insights */}
            {s.insights.length > 0 && (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
                    {s.insights.map((ins, i) => (
                        <div key={i} className={`p-3.5 rounded-2xl border flex gap-3 ${INSIGHT_STYLE[ins.type]}`}>
                            <div className="shrink-0 mt-0.5">
                                {ins.type === 'positive' ? <CheckCircle2 size={18} /> : ins.type === 'info' ? <Lightbulb size={18} /> : <AlertTriangle size={18} />}
                            </div>
                            <div className="min-w-0">
                                <p className="text-xs font-black">{ins.title}</p>
                                <p className="text-[11px] opacity-80 mt-0.5">{ins.detail}</p>
                            </div>
                        </div>
                    ))}
                </div>
            )}

            {s.bestSellerBanner && (
                <div className="bg-gradient-to-r from-amber-500/15 via-orange-500/10 to-transparent p-4 rounded-2xl border border-amber-500/20 flex flex-col sm:flex-row justify-between gap-3 sm:items-center">
                    <div className="flex items-center gap-3">
                        <div className="w-10 h-10 rounded-xl bg-amber-500 text-white flex items-center justify-center shrink-0"><Trophy size={20} /></div>
                        <div>
                            <p className="text-[10px] font-black uppercase tracking-wider text-amber-600">Destacado del periodo: <span className="text-gray-900 dark:text-white">{s.bestSellerBanner.name}</span></p>
                            <p className="text-xs text-gray-500">Facturó {money(s.bestSellerBanner.total)} en {s.bestSellerBanner.count} pedidos
                                {s.bestSellerBanner.assistedSalesTotal > 0 && <> · Asistido en piso: <strong className="text-ios-blue">{money(s.bestSellerBanner.assistedSalesTotal)}</strong> ({s.bestSellerBanner.assistedCount})</>}
                            </p>
                        </div>
                    </div>
                    {onNavigateToSellers && <button onClick={onNavigateToSellers} className="text-xs font-bold text-ios-blue hover:underline">Ver rendimiento de vendedores →</button>}
                </div>
            )}

            {/* Pestañas */}
            <div className="flex gap-1 bg-gray-100 dark:bg-white/10 p-1 rounded-2xl w-full sm:w-fit overflow-x-auto no-scrollbar">
                {tabs.map(t => (
                    <button key={t.id} onClick={() => setTab(t.id)} className={`flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-bold whitespace-nowrap transition-all ${tab === t.id ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-sm' : 'text-gray-500'}`}>
                        {t.icon}{t.label}
                    </button>
                ))}
            </div>

            {tab === 'overview' && (
                <>
                    <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 sm:gap-6">
                        <StatCard title="Venta Neta" value={money(k.revenue)} icon={<DollarSign size={22} />} color="bg-gradient-to-br from-blue-500 to-blue-700"
                            trend={trendOf(k.revenueGrowth)} trendValue={Math.abs(k.revenueGrowth).toFixed(1)}
                            subtitle={`Bruta ${money(k.grossSales)} · Desc. ${money(k.discounts)} (${k.discountRate}%)`}
                            footer={`Periodo anterior: ${money(k.prevRevenue)}`} />
                        <StatCard title={isAdmin ? 'Ganancia Bruta' : 'Pedidos'} value={isAdmin ? money(k.grossProfit) : k.completedOrders} icon={<Wallet size={22} />} color="bg-gradient-to-br from-green-500 to-green-700"
                            trend={isAdmin ? trendOf(k.grossProfitGrowth) : trendOf(k.ordersGrowth)} trendValue={Math.abs(isAdmin ? k.grossProfitGrowth : k.ordersGrowth).toFixed(1)}
                            subtitle={isAdmin ? `Margen bruto ${k.grossMargin}% · COGS ${money(k.cogs)}` : 'Completados'}
                            footer={isAdmin ? `Cobertura de costos: ${k.costCoveragePct}%` : undefined} />
                        <StatCard title={isAdmin ? 'Ganancia Operativa' : 'Ticket Promedio'} value={isAdmin ? money(k.operatingProfit) : money(k.avgTicket)} icon={<PieIcon size={22} />} color="bg-gradient-to-br from-purple-500 to-purple-700"
                            trend={isAdmin ? trendOf(k.operatingProfitGrowth) : trendOf(k.avgTicketGrowth)} trendValue={Math.abs(isAdmin ? k.operatingProfitGrowth : k.avgTicketGrowth).toFixed(1)}
                            subtitle={isAdmin ? `Margen ${k.operatingMargin}% · Comisiones ${money(k.commissions)}` : 'Por pedido'} />
                        <StatCard title="Pedidos Completados" value={k.completedOrders} icon={<ShoppingBag size={22} />} color="bg-gradient-to-br from-orange-400 to-orange-600"
                            trend={trendOf(k.ordersGrowth)} trendValue={Math.abs(k.ordersGrowth).toFixed(1)}
                            subtitle={`Ticket ${money(k.avgTicket)} · ${k.unitsPerOrder} u./pedido`}
                            footer={`Pendientes ${k.pendingOrders} (${money(k.pendingAmount)}) · Cancelados ${k.cancelledOrders} (${k.cancellationRate}%)`} />
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div className="bg-white dark:bg-zinc-900 p-4 rounded-2xl border border-gray-100 dark:border-white/5">
                            <p className="text-[10px] font-bold uppercase text-gray-400">Ritmo diario</p>
                            <p className="text-xl font-black dark:text-white">{money(k.dailyRunRate)}</p>
                        </div>
                        <div className="bg-white dark:bg-zinc-900 p-4 rounded-2xl border border-gray-100 dark:border-white/5">
                            <p className="text-[10px] font-bold uppercase text-gray-400">Proyección cierre de mes</p>
                            <p className="text-xl font-black text-ios-blue">{money(k.monthlyForecast)}</p>
                            <p className="text-[10px] text-gray-400">Acumulado {money(k.monthToDateRevenue)} · faltan {k.daysRemainingInMonth} días</p>
                        </div>
                        <div className="bg-white dark:bg-zinc-900 p-4 rounded-2xl border border-gray-100 dark:border-white/5">
                            <p className="text-[10px] font-bold uppercase text-gray-400">Tasa de cierre</p>
                            <p className="text-xl font-black text-emerald-600">{k.completionRate}%</p>
                            <p className="text-[10px] text-gray-400">{k.completedOrders} de {k.totalOrders} pedidos</p>
                        </div>
                    </div>

                    {s.treasury && (
                        <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h3 className="font-bold text-base text-gray-900 dark:text-white flex items-center gap-2">
                                    <Wallet size={17} className="text-ios-blue" /> Caja real y cobranza
                                </h3>
                                <button type="button" onClick={() => setTab('credits')} className="text-xs font-bold text-ios-blue hover:underline">
                                    Ver análisis de cartera →
                                </button>
                            </div>
                            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                                <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/5 tabular-nums">
                                    <p className="text-[10px] font-bold uppercase text-gray-400">Caja real</p>
                                    <p className="text-xl font-black text-emerald-600 dark:text-emerald-400 mt-0.5">{money(s.treasury.realCashFlowUsd)}</p>
                                    <p className="text-[10px] text-gray-500 mt-0.5">Contado {money(s.treasury.cashAtSaleUsd)} + Abonos {money(s.treasury.collectionsUsd)}</p>
                                </div>
                                <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/5 tabular-nums">
                                    <p className="text-[10px] font-bold uppercase text-gray-400">Fiado en período</p>
                                    <p className="text-xl font-black text-gray-900 dark:text-white mt-0.5">{money(s.treasury.creditOriginatedUsd)}</p>
                                    <p className="text-[10px] text-gray-500 mt-0.5">Facturado: {money(s.treasury.billedRevenue)}</p>
                                </div>
                                <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/5 tabular-nums">
                                    <p className="text-[10px] font-bold uppercase text-gray-400">Por cobrar</p>
                                    <p className="text-xl font-black text-rose-600 dark:text-rose-400 mt-0.5">{money(s.treasury.receivableBalanceUsd)}</p>
                                    <p className="text-[10px] text-gray-500 mt-0.5">{s.treasury.overdueCount} vencidas ({money(s.treasury.overdueBalanceUsd)})</p>
                                </div>
                                <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/5 tabular-nums">
                                    <p className="text-[10px] font-bold uppercase text-gray-400">Abonos cobrados</p>
                                    <p className="text-xl font-black text-ios-blue mt-0.5">{money(s.treasury.collectionsUsd)}</p>
                                    <p className="text-[10px] text-gray-500 mt-0.5">Saldo a favor: {money(s.treasury.walletTotalUsd)}</p>
                                </div>
                            </div>
                        </div>
                    )}

                    <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm">
                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-4">
                            <div>
                                <h3 className="font-bold text-lg dark:text-white">Flujo de Caja vs Periodo Anterior</h3>
                                <p className="text-xs text-gray-400">Comparativa: {s.meta.prevStartDate} → {s.meta.prevEndDate}</p>
                            </div>
                            <div className="flex flex-wrap items-center gap-4 text-xs font-bold text-gray-500">
                                <span className="flex items-center gap-1.5"><span className="w-3 h-3 rounded-full bg-blue-500" /> Venta Neta</span>
                                {isAdmin && <span className="flex items-center gap-1.5"><span className="w-3 h-3 rounded-full bg-green-500" /> Ganancia Bruta</span>}
                                <span className="flex items-center gap-1.5"><span className="w-4 border-t-2 border-dashed border-gray-400" /> Periodo Anterior</span>
                            </div>
                        </div>
                        <div className="h-[300px]">
                            <ResponsiveContainer width="100%" height="100%">
                                <ComposedChart data={s.timeSeries} margin={{ top: 10, right: 10, left: 0, bottom: 0 }}>
                                    <defs>
                                        <linearGradient id="advSales" x1="0" y1="0" x2="0" y2="1"><stop offset="5%" stopColor="#3b82f6" stopOpacity={0.25} /><stop offset="95%" stopColor="#3b82f6" stopOpacity={0} /></linearGradient>
                                    </defs>
                                    <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#f0f0f0" className="dark:opacity-10" />
                                    <XAxis dataKey="label" axisLine={false} tickLine={false} tick={{ fontSize: 10, fill: '#8E8E93' }} minTickGap={24} />
                                    <YAxis axisLine={false} tickLine={false} tick={{ fontSize: 10, fill: '#8E8E93' }} tickFormatter={v => `$${v}`} />
                                    <Tooltip content={<CustomTooltip />} />
                                    <Area type="monotone" dataKey="sales" stroke="#3b82f6" strokeWidth={3} fill="url(#advSales)" />
                                    {isAdmin && <Line type="monotone" dataKey="profit" stroke="#22c55e" strokeWidth={2} dot={false} />}
                                    <Line type="monotone" dataKey="prevSales" stroke="#9ca3af" strokeWidth={2} strokeDasharray="5 5" dot={false} />
                                </ComposedChart>
                            </ResponsiveContainer>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                        <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5">
                            <h3 className="font-bold dark:text-white mb-3">Canales de venta</h3>
                            <div className="h-[170px]">
                                <ResponsiveContainer width="100%" height="100%">
                                    <PieChart>
                                        <Pie data={s.channels.filter(c => c.revenue > 0)} dataKey="revenue" nameKey="name" innerRadius={45} outerRadius={70} paddingAngle={4} stroke="none">
                                            {s.channels.map((_, i) => <Cell key={i} fill={PIE_COLORS[i % PIE_COLORS.length]} />)}
                                        </Pie>
                                        <Tooltip content={<CustomTooltip />} />
                                    </PieChart>
                                </ResponsiveContainer>
                            </div>
                            <div className="space-y-1.5 mt-2">
                                {s.channels.map((c, i) => (
                                    <div key={c.id} className="flex justify-between text-xs">
                                        <span className="flex items-center gap-2 text-gray-600 dark:text-gray-300"><span className="w-2.5 h-2.5 rounded-full" style={{ background: PIE_COLORS[i % PIE_COLORS.length] }} />{c.name}</span>
                                        <span className="font-bold dark:text-white">{money(c.revenue, 0)} · {c.share}%</span>
                                    </div>
                                ))}
                            </div>
                        </div>
                        <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5">
                            <h3 className="font-bold dark:text-white mb-3">Métodos de pago</h3>
                            <div className="space-y-2.5">
                                {s.payments.slice(0, 7).map((p, i) => (
                                    <div key={p.name}>
                                        <div className="flex justify-between text-xs mb-1"><span className="font-medium dark:text-gray-200 truncate">{p.name}</span><span className="font-bold dark:text-white">{money(p.total, 0)} · {p.share}%</span></div>
                                        <div className="h-1.5 bg-gray-100 dark:bg-white/10 rounded-full overflow-hidden"><div className="h-full rounded-full" style={{ width: `${p.share}%`, background: PIE_COLORS[i % PIE_COLORS.length] }} /></div>
                                    </div>
                                ))}
                                {s.payments.length === 0 && <p className="text-xs text-gray-400">Sin datos.</p>}
                            </div>
                        </div>
                        <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5">
                            <h3 className="font-bold dark:text-white mb-3">{currentBranch?.id === 0 ? 'Rendimiento por sede' : 'Cupones'}</h3>
                            <div className="space-y-2 text-xs max-h-56 overflow-y-auto">
                                {currentBranch?.id === 0
                                    ? s.branches.map(b => (
                                        <div key={b.branchId} className="flex justify-between p-2 bg-gray-50 dark:bg-white/5 rounded-xl">
                                            <span className="font-medium dark:text-white">{b.name}<span className="block text-[10px] text-gray-400">{b.orders} pedidos · margen {b.margin}%</span></span>
                                            <span className="font-black dark:text-white">{money(b.revenue, 0)}</span>
                                        </div>))
                                    : s.coupons.map(c => (
                                        <div key={c.code} className="flex justify-between p-2 bg-gray-50 dark:bg-white/5 rounded-xl">
                                            <span className="font-mono font-bold dark:text-white">{c.code}<span className="block text-[10px] text-gray-400 font-sans">{c.uses} usos · desc. {money(c.discountTotal)}</span></span>
                                            <span className="font-black dark:text-white">{money(c.revenueGenerated, 0)}</span>
                                        </div>))}
                                {((currentBranch?.id === 0 && s.branches.length === 0) || (currentBranch?.id !== 0 && s.coupons.length === 0)) && <p className="text-gray-400">Sin datos.</p>}
                            </div>
                        </div>
                    </div>

                    <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5 overflow-x-auto">
                        <h3 className="font-bold dark:text-white mb-3">{isAdmin ? 'Rentabilidad por categoría' : 'Ventas por categoría'}</h3>
                        <table className="w-full text-xs text-left min-w-[520px]">
                            <thead><tr className="text-[10px] uppercase text-gray-400 border-b border-gray-100 dark:border-white/5">
                                <th className="py-2">Categoría</th><th className="text-right">Unid.</th><th className="text-right">Venta</th>
                                {isAdmin && <><th className="text-right">Ganancia</th><th className="text-right">Margen</th></>}
                                <th className="text-right">Cuota</th>
                            </tr></thead>
                            <tbody className="divide-y divide-gray-50 dark:divide-white/5">
                                {s.categories.map(c => (
                                    <tr key={c.name}>
                                        <td className="py-2 font-bold dark:text-white">{c.name}</td>
                                        <td className="text-right">{c.units}</td>
                                        <td className="text-right font-bold dark:text-white">{money(c.revenue)}</td>
                                        {isAdmin && <>
                                            <td className="text-right text-emerald-600 font-bold">{money(c.profit)}</td>
                                            <td className={`text-right font-bold ${c.margin < 20 ? 'text-rose-500' : 'text-gray-600 dark:text-gray-300'}`}>{c.margin}%</td>
                                        </>}
                                        <td className="text-right">{c.share}%</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {s.categories.length === 0 && <p className="text-xs text-gray-400 py-4 text-center">Sin ventas por categoría en este periodo.</p>}
                    </div>
                </>
            )}

            {tab === 'credits' && s.treasury && (() => {
                const tr = s.treasury!;
                const agingColors: Record<string, string> = {
                    current: '#10b981',
                    d1_15: '#f59e0b',
                    d16_30: '#f97316',
                    d31_60: '#ef4444',
                    d60_plus: '#991b1b',
                };
                const agingList = tr.agingBuckets || [];
                const timeline = tr.creditTimeline || [];
                const policies = tr.byRatePolicy || [];
                const creditTypes = tr.byCreditType || [];
                const collCurr = tr.collectionsCurrency || { usdDirectUsd: 0, vesEquivUsd: 0, vesNativeTotal: 0 };
                const debtors = tr.topDebtors || [];
                const agingTotal = agingList.reduce((acc, a) => acc + a.amountUsd, 0);

                return (
                    <>
                        {/* Fila 1: 4 tarjetas ejecutivas limpias */}
                        <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                            <div className="bg-white dark:bg-zinc-900 p-5 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm tabular-nums">
                                <p className="text-[10px] font-bold uppercase tracking-wider text-gray-400">Cartera activa</p>
                                <p className="text-2xl font-black text-gray-900 dark:text-white mt-1">{money(tr.receivableBalanceUsd)}</p>
                                <p className="text-[11px] text-gray-500 mt-1">{tr.openAccountsCount} cuentas · {tr.creditSharePct ?? 0}% de ventas a crédito</p>
                            </div>

                            <div className="bg-white dark:bg-zinc-900 p-5 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm tabular-nums">
                                <p className="text-[10px] font-bold uppercase tracking-wider text-gray-400">Saldo en mora</p>
                                <p className={`text-2xl font-black mt-1 ${tr.overdueBalanceUsd > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-900 dark:text-white'}`}>
                                    {money(tr.overdueBalanceUsd)}
                                </p>
                                <p className="text-[11px] text-gray-500 mt-1">{tr.defaultRatePct ?? 0}% de cartera · Riesgo &gt;15d: {tr.par15Pct ?? 0}%</p>
                            </div>

                            <div className="bg-white dark:bg-zinc-900 p-5 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm tabular-nums">
                                <p className="text-[10px] font-bold uppercase tracking-wider text-gray-400">Recuperación histórica</p>
                                <p className="text-2xl font-black text-emerald-600 dark:text-emerald-400 mt-1">{tr.historicalRecoveryPct ?? 0}%</p>
                                <p className="text-[11px] text-gray-500 mt-1">Abonos del período: {money(tr.collectionsUsd)} ({tr.collectionsCount ?? 0})</p>
                            </div>

                            <div className="bg-white dark:bg-zinc-900 p-5 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm tabular-nums">
                                <p className="text-[10px] font-bold uppercase tracking-wider text-gray-400">Plazo real de cobro</p>
                                <p className="text-2xl font-black text-gray-900 dark:text-white mt-1">
                                    {tr.avgCollectionDays !== null && tr.avgCollectionDays !== undefined ? `${tr.avgCollectionDays} días` : 'Sin cierres'}
                                </p>
                                <p className="text-[11px] text-gray-500 mt-1">Saldo a favor clientes: {money(tr.walletTotalUsd)}</p>
                            </div>
                        </div>

                        {/* Fila 2: Antigüedad de saldos + Gráfica Fiado vs Cobrado */}
                        <div className="grid grid-cols-1 lg:grid-cols-12 gap-6">
                            <div className="lg:col-span-5 bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm space-y-4">
                                <div className="flex items-center justify-between gap-2">
                                    <h3 className="font-bold text-base dark:text-white">Antigüedad de cartera</h3>
                                    <span className="text-[11px] font-semibold text-gray-400 tabular-nums">{money(agingTotal)}</span>
                                </div>

                                <div className="h-3 rounded-full overflow-hidden flex bg-gray-100 dark:bg-white/10">
                                    {agingTotal > 0 ? agingList.map(ab => (
                                        ab.amountUsd > 0 ? (
                                            <div
                                                key={ab.id}
                                                style={{ width: `${ab.sharePct}%`, backgroundColor: agingColors[ab.id] || '#64748b' }}
                                                title={`${ab.label}: ${money(ab.amountUsd)} (${ab.sharePct}%)`}
                                            />
                                        ) : null
                                    )) : null}
                                </div>

                                <div className="space-y-2.5 pt-1">
                                    {agingList.map(ab => (
                                        <div key={ab.id} className="flex items-center justify-between text-xs tabular-nums">
                                            <div className="flex items-center gap-2.5 min-w-0">
                                                <span className="w-2.5 h-2.5 rounded-full shrink-0" style={{ backgroundColor: agingColors[ab.id] || '#64748b' }} />
                                                <span className="font-semibold text-gray-700 dark:text-gray-200 truncate">{ab.label}</span>
                                                <span className="text-[11px] text-gray-400">({ab.count})</span>
                                            </div>
                                            <div className="text-right shrink-0">
                                                <span className="font-bold text-gray-900 dark:text-white">{money(ab.amountUsd)}</span>
                                                <span className="text-[11px] text-gray-400 ml-2">{ab.sharePct}%</span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </div>

                            <div className="lg:col-span-7 bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm">
                                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 mb-4">
                                    <div>
                                        <h3 className="font-bold text-base dark:text-white">Originación vs cobranza</h3>
                                        <p className="text-xs text-gray-400">Fiado otorgado frente a cobros del período</p>
                                    </div>
                                    <div className="flex items-center gap-4 text-xs font-bold text-gray-500">
                                        <span className="flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-full bg-[#64748b]" /> Fiado otorgado</span>
                                        <span className="flex items-center gap-1.5"><span className="w-2.5 h-2.5 rounded-full bg-[#10b981]" /> Cobrado</span>
                                    </div>
                                </div>
                                <div className="h-[250px]">
                                    <ResponsiveContainer width="100%" height="100%">
                                        <BarChart data={timeline} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
                                            <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#f0f0f0" className="dark:opacity-10" />
                                            <XAxis dataKey="label" axisLine={false} tickLine={false} tick={{ fontSize: 10, fill: '#8E8E93' }} minTickGap={24} />
                                            <YAxis axisLine={false} tickLine={false} tick={{ fontSize: 10, fill: '#8E8E93' }} tickFormatter={v => `$${v}`} />
                                            <Tooltip content={<CustomTooltip />} cursor={{ fill: 'transparent' }} />
                                            <Bar dataKey="originatedUsd" name="Fiado otorgado" fill="#64748b" radius={[4, 4, 0, 0]} />
                                            <Bar dataKey="collectedUsd" name="Cobrado" fill="#10b981" radius={[4, 4, 0, 0]} />
                                        </BarChart>
                                    </ResponsiveContainer>
                                </div>
                            </div>
                        </div>

                        {/* Fila 3: Anclaje cambiario / modalidad + Composición de cobros */}
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                            <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm space-y-4">
                                <h3 className="font-bold text-base dark:text-white">Anclaje cambiario y modalidad</h3>
                                <div className="space-y-3">
                                    {policies.map(p => (
                                        <div key={p.policy} className="tabular-nums">
                                            <div className="flex justify-between text-xs mb-1">
                                                <span className="font-semibold text-gray-700 dark:text-gray-200">{p.label} <span className="text-gray-400 font-normal">({p.count})</span></span>
                                                <span className="font-bold dark:text-white">{money(p.balanceUsd)} · {p.sharePct}%</span>
                                            </div>
                                            <div className="h-1.5 bg-gray-100 dark:bg-white/10 rounded-full overflow-hidden">
                                                <div className="h-full bg-ios-blue rounded-full" style={{ width: `${p.sharePct}%` }} />
                                            </div>
                                        </div>
                                    ))}
                                </div>
                                <div className="pt-3 border-t border-gray-100 dark:border-white/5 flex flex-wrap gap-2">
                                    {creditTypes.map(ct => (
                                        <span key={ct.type} className="px-3 py-1.5 rounded-xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/5 text-xs font-semibold text-gray-700 dark:text-gray-200 tabular-nums">
                                            {ct.label}: <strong className="text-gray-900 dark:text-white">{money(ct.balanceUsd)}</strong> ({ct.count})
                                        </span>
                                    ))}
                                </div>
                            </div>

                            <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm space-y-4">
                                <h3 className="font-bold text-base dark:text-white">Composición de cobros del período</h3>
                                <div className="grid grid-cols-2 gap-3 tabular-nums">
                                    <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/5">
                                        <p className="text-[10px] font-bold uppercase text-gray-400">Recibido en divisas</p>
                                        <p className="text-lg font-black text-gray-900 dark:text-white mt-0.5">{money(collCurr.usdDirectUsd)}</p>
                                    </div>
                                    <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/5">
                                        <p className="text-[10px] font-bold uppercase text-gray-400">Recibido en bolívares</p>
                                        <p className="text-lg font-black text-gray-900 dark:text-white mt-0.5">{money(collCurr.vesEquivUsd)}</p>
                                        <p className="text-[10px] text-gray-500 mt-0.5 font-mono">
                                            Bs {Number(collCurr.vesNativeTotal || 0).toLocaleString('es-VE', { minimumFractionDigits: 2 })}
                                        </p>
                                    </div>
                                </div>

                                <div className="space-y-2 tabular-nums">
                                    {tr.collectionsByMethod.length === 0 ? (
                                        <p className="text-xs text-gray-400 py-2">Sin abonos registrados en este período.</p>
                                    ) : tr.collectionsByMethod.map(cm => (
                                        <div key={cm.method} className="flex items-center justify-between text-xs py-1 border-b border-gray-50 dark:border-white/5 last:border-b-0">
                                            <span className="font-medium text-gray-700 dark:text-gray-200">{cm.method} <span className="text-gray-400">({cm.count})</span></span>
                                            <span className="font-bold dark:text-white">{money(cm.amountUsd)}</span>
                                        </div>
                                    ))}
                                </div>

                                {((tr.earlyDiscountsUsd || 0) > 0 || (tr.reversalsUsd || 0) > 0) && (
                                    <p className="text-[11px] text-gray-400 pt-1 tabular-nums">
                                        {(tr.earlyDiscountsUsd || 0) > 0 ? `Descuentos pronto pago: ${money(tr.earlyDiscountsUsd || 0)}` : ''}
                                        {(tr.earlyDiscountsUsd || 0) > 0 && (tr.reversalsUsd || 0) > 0 ? ' · ' : ''}
                                        {(tr.reversalsUsd || 0) > 0 ? `Reversos descontados: ${money(tr.reversalsUsd || 0)}` : ''}
                                    </p>
                                )}
                            </div>
                        </div>

                        {/* Fila 4: Principales saldos por cobrar */}
                        <div className="bg-white dark:bg-zinc-900 rounded-[2rem] border border-gray-100 dark:border-white/5 shadow-sm overflow-x-auto">
                            <div className="px-6 py-4 border-b border-gray-100 dark:border-white/5 flex items-center justify-between">
                                <h3 className="font-bold text-base dark:text-white">Principales saldos por cobrar</h3>
                                <span className="text-xs text-gray-400">{debtors.length} clientes</span>
                            </div>
                            {debtors.length === 0 ? (
                                <p className="text-xs text-gray-400 py-8 text-center">No hay cuentas pendientes por cobrar en esta sede.</p>
                            ) : (
                                <table className="w-full text-xs text-left">
                                    <thead className="bg-gray-50 dark:bg-white/5 text-[10px] uppercase text-gray-400">
                                        <tr>
                                            <th className="py-3 px-4">Cliente</th>
                                            <th className="py-3 px-3 text-right">Cuentas</th>
                                            <th className="py-3 px-3">Estado</th>
                                            <th className="py-3 px-3 text-right">Vencido</th>
                                            <th className="py-3 px-3 text-right">Saldo total</th>
                                            <th className="py-3 px-4 text-right">Cupo</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-gray-100 dark:divide-white/5 tabular-nums">
                                        {debtors.map((d, idx) => (
                                            <tr key={`${d.phone}-${idx}`}>
                                                <td className="py-3 px-4">
                                                    <div className="font-bold text-gray-900 dark:text-white">{d.name}</div>
                                                    <div className="text-[11px] font-mono text-gray-400">{d.phone}</div>
                                                </td>
                                                <td className="py-3 px-3 text-right font-semibold text-gray-600 dark:text-gray-300">{d.openAccounts}</td>
                                                <td className="py-3 px-3">
                                                    {d.maxDaysOverdue > 0 ? (
                                                        <span className="px-2 py-0.5 rounded-full bg-rose-50 text-rose-600 dark:bg-rose-900/30 dark:text-rose-300 text-[10px] font-bold">
                                                            {d.maxDaysOverdue}d vencido
                                                        </span>
                                                    ) : (
                                                        <span className="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300 text-[10px] font-bold">
                                                            Al día
                                                        </span>
                                                    )}
                                                </td>
                                                <td className={`py-3 px-3 text-right font-bold ${d.overdueUsd > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-gray-400'}`}>
                                                    {money(d.overdueUsd)}
                                                </td>
                                                <td className="py-3 px-3 text-right font-black text-gray-900 dark:text-white">{money(d.balanceUsd)}</td>
                                                <td className="py-3 px-4 text-right text-gray-500">
                                                    {d.utilizationPct !== null && d.utilizationPct !== undefined ? `${d.utilizationPct}%` : 'Sin límite'}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            )}
                        </div>
                    </>
                );
            })()}

            {tab === 'products' && (
                <>
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        {(['A', 'B', 'C'] as const).map(c => (
                            <div key={c} className="bg-white dark:bg-zinc-900 p-5 rounded-2xl border border-gray-100 dark:border-white/5">
                                <p className="text-[10px] font-black uppercase text-gray-400">Clase {c} {c === 'A' ? '(80% ventas)' : c === 'B' ? '(15%)' : '(5%)'}</p>
                                <p className="text-2xl font-black dark:text-white">{s.abcSummary[c].count} <span className="text-sm text-gray-400">productos</span></p>
                                <p className="text-xs text-gray-500">{money(s.abcSummary[c].revenue, 0)} · {s.abcSummary[c].share}% del ingreso</p>
                            </div>
                        ))}
                    </div>
                    <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5 overflow-x-auto">
                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
                            <h3 className="font-bold dark:text-white">Top productos (Pareto 80/20)</h3>
                            <div className="flex flex-wrap items-center gap-2">
                                <div className="relative">
                                    <Search size={13} className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
                                    <input
                                        type="text"
                                        placeholder="Buscar producto o SKU..."
                                        value={prodQuery}
                                        onChange={e => setProdQuery(e.target.value)}
                                        className="pl-8 pr-3 py-1.5 rounded-xl bg-gray-50 dark:bg-white/5 text-xs dark:text-white border border-gray-200 dark:border-white/10 outline-none w-48"
                                    />
                                </div>
                                <div className="flex bg-gray-100 dark:bg-white/10 p-0.5 rounded-xl">
                                    {(['ALL', 'A', 'B', 'C'] as const).map(cls => (
                                        <button key={cls} onClick={() => setAbcFilter(cls)} className={`px-2.5 py-1 rounded-lg text-[10px] font-black transition-all ${abcFilter === cls ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-xs' : 'text-gray-500'}`}>
                                            {cls === 'ALL' ? 'Todos' : `Clase ${cls}`}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        </div>
                        <table className="w-full text-xs text-left min-w-[760px]">
                            <thead><tr className="text-[10px] uppercase text-gray-400 border-b border-gray-100 dark:border-white/5">
                                <th className="py-2">#</th><th>Producto</th><th className="text-center">ABC</th><th className="text-right">Unid.</th><th className="text-right">Venta</th>
                                {isAdmin && <th className="text-right">Margen</th>}<th className="text-right">Acum.</th><th className="text-right">Stock</th><th className="text-right">Cobertura</th>
                            </tr></thead>
                            <tbody className="divide-y divide-gray-50 dark:divide-white/5">
                                {s.productsAbc
                                    .filter(p => (abcFilter === 'ALL' || p.abcClass === abcFilter) && (!prodQuery.trim() || p.name.toLowerCase().includes(prodQuery.toLowerCase()) || p.code.toLowerCase().includes(prodQuery.toLowerCase())))
                                    .map((p, i) => (
                                    <tr key={`${p.productId}-${i}`}>
                                        <td className="py-2 text-gray-400">{i + 1}</td>
                                        <td className="font-bold dark:text-white max-w-[220px] truncate">{p.name}<span className="block text-[10px] font-mono text-gray-400 font-normal">{p.code}</span></td>
                                        <td className="text-center"><span className={`px-2 py-0.5 rounded-md font-black ${p.abcClass === 'A' ? 'bg-emerald-100 text-emerald-700' : p.abcClass === 'B' ? 'bg-amber-100 text-amber-700' : 'bg-gray-100 text-gray-600'}`}>{p.abcClass}</span></td>
                                        <td className="text-right">{p.qty}</td>
                                        <td className="text-right font-bold dark:text-white">{money(p.revenue)}</td>
                                        {isAdmin && <td className={`text-right font-bold ${p.margin < 20 ? 'text-rose-500' : 'text-emerald-600'}`}>{p.margin}%</td>}
                                        <td className="text-right">{p.cumulativeShare}%</td>
                                        <td className="text-right">{p.currentStock}</td>
                                        <td className={`text-right font-bold ${p.daysOfStock !== null && p.daysOfStock <= 7 ? 'text-rose-500' : ''}`}>{p.daysOfStock === null ? '—' : `${p.daysOfStock}d`}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {s.productsAbc.length === 0 && <p className="text-xs text-gray-400 py-6 text-center">Sin ventas en el periodo.</p>}
                    </div>

                    {isAdmin && (
                        <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5 overflow-x-auto">
                            <div className="flex flex-wrap justify-between gap-2 mb-3">
                                <h3 className="font-bold dark:text-white flex items-center gap-2"><Layers size={18} className="text-purple-500" /> Plan de reposición (30 días)</h3>
                                <p className="text-[11px] text-gray-400">GMROI {s.inventoryIntelligence.gmroi} · Rotación anual {s.inventoryIntelligence.annualizedTurnover}x · Inventario al costo {money(s.inventoryIntelligence.totalInventoryCostValue, 0)}</p>
                            </div>
                            <table className="w-full text-xs text-left min-w-[720px]">
                                <thead><tr className="text-[10px] uppercase text-gray-400 border-b border-gray-100 dark:border-white/5">
                                    <th className="py-2">Producto</th><th className="text-center">Urgencia</th><th className="text-right">Stock</th><th className="text-right">Vend. 30d</th><th className="text-right">Cobertura</th><th className="text-right">Reponer</th><th className="text-right">Inversión</th>
                                </tr></thead>
                                <tbody className="divide-y divide-gray-50 dark:divide-white/5">
                                    {s.inventoryIntelligence.restockItems.slice(0, 20).map(r => (
                                        <tr key={r.productId}>
                                            <td className="py-2 font-bold dark:text-white max-w-[220px] truncate">{r.title}<span className="ml-1 text-[10px] text-gray-400">({r.abcClass})</span></td>
                                            <td className="text-center"><span className={`px-2 py-0.5 rounded-full text-[10px] font-black ${r.urgency === 'critical' ? 'bg-rose-100 text-rose-700' : r.urgency === 'warning' ? 'bg-amber-100 text-amber-700' : 'bg-gray-100 text-gray-600'}`}>{r.urgency === 'critical' ? 'Crítico' : r.urgency === 'warning' ? 'Alerta' : 'Preventivo'}</span></td>
                                            <td className="text-right">{r.stock}</td>
                                            <td className="text-right">{r.sold30d}</td>
                                            <td className="text-right font-bold">{r.daysOfStock}d</td>
                                            <td className="text-right font-black text-ios-blue">{r.suggestedReorderQty}</td>
                                            <td className="text-right">{money(r.estimatedReorderCost)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            {s.inventoryIntelligence.restockItems.length === 0 && <p className="text-xs text-gray-400 py-6 text-center">Sin productos con riesgo de quiebre.</p>}
                        </div>
                    )}
                </>
            )}

            {tab === 'customers' && (
                <>
                    <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
                        <StatCard title="Compradores únicos" value={s.customers.uniqueBuyers} icon={<Users size={20} />} color="bg-blue-600" subtitle={`${s.customers.newCustomers} nuevos · ${s.customers.returningCustomers} recurrentes`} />
                        <StatCard title="Tasa de recompra" value={`${s.customers.repeatRate}%`} icon={<TrendingUp size={20} />} color="bg-emerald-600" subtitle={`Ingreso recurrente ${money(s.customers.returningRevenue, 0)}`} />
                        <StatCard title="LTV promedio" value={money(s.customers.avgLtv)} icon={<DollarSign size={20} />} color="bg-purple-600" subtitle={`${s.customers.avgOrdersPerCustomer} pedidos/cliente`} />
                        <StatCard title="Concentración" value={`${s.customers.top20RevenueShare}%`} icon={<PieIcon size={20} />} color="bg-orange-500" subtitle="Ingresos del top 20% de clientes" />
                    </div>

                    <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5">
                        <h3 className="font-bold dark:text-white mb-3">Segmentación RFM</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                            {s.customers.rfmSegments.map((seg, i) => (
                                <div key={seg.id} className="p-4 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-100 dark:border-white/5">
                                    <p className="text-[10px] font-black uppercase" style={{ color: PIE_COLORS[i % PIE_COLORS.length] }}>{seg.label}</p>
                                    <p className="text-2xl font-black dark:text-white">{seg.count}</p>
                                    <p className="text-[11px] text-gray-500">{money(seg.revenue, 0)} · prom. {money(seg.avgSpent, 0)}</p>
                                    <p className="text-[10px] text-gray-400 mt-1">{seg.description}</p>
                                </div>
                            ))}
                        </div>
                    </div>

                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5">
                            <h3 className="font-bold dark:text-white mb-3">Top clientes (LTV)</h3>
                            <div className="space-y-2 max-h-80 overflow-y-auto">
                                {s.customers.topCustomers.slice(0, 10).map((c, i) => (
                                    <div key={c.phone} className="flex justify-between items-center p-2.5 bg-gray-50 dark:bg-white/5 rounded-xl text-xs">
                                        <span className="font-bold dark:text-white truncate">{i + 1}. {c.name}<span className="block text-[10px] text-gray-400 font-normal">{c.lifetimeOrders} pedidos · hace {c.daysSinceLastOrder}d</span></span>
                                        <span className="font-black dark:text-white">{money(c.lifetimeSpent)}</span>
                                    </div>
                                ))}
                            </div>
                        </div>
                        <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5">
                            <h3 className="font-bold dark:text-white mb-3">Clientes valiosos en riesgo de fuga</h3>
                            <div className="space-y-2 max-h-80 overflow-y-auto">
                                {s.customers.atRiskCustomers.slice(0, 10).map(c => (
                                    <div key={c.phone} className="flex justify-between items-center p-2.5 bg-amber-50/60 dark:bg-amber-950/10 rounded-xl text-xs gap-2">
                                        <span className="font-bold dark:text-white truncate">{c.name}<span className="block text-[10px] text-gray-400 font-normal">{c.daysSinceLastOrder} días sin comprar · {money(c.lifetimeSpent)}</span></span>
                                        <a href={`https://wa.me/${c.phone.replace(/\D/g, '')}?text=${encodeURIComponent(`Hola ${c.name}, te extrañamos. Tenemos novedades para ti.`)}`} target="_blank" rel="noreferrer" className="p-2 rounded-xl bg-green-50 text-green-600 shrink-0" title="Reactivar por WhatsApp"><MessageCircle size={15} /></a>
                                    </div>
                                ))}
                                {s.customers.atRiskCustomers.length === 0 && <p className="text-xs text-gray-400">Sin clientes en riesgo.</p>}
                            </div>
                        </div>
                    </div>
                </>
            )}

            {tab === 'operations' && (
                <>
                    <div className="grid grid-cols-2 gap-4">
                        <StatCard title="Mejor día" value={s.peakMoment.bestDay} icon={<Clock size={20} />} color="bg-indigo-600" subtitle={money(s.peakMoment.bestDayRevenue)} />
                        <StatCard title="Hora pico" value={s.peakMoment.bestHourLabel} icon={<TrendingUp size={20} />} color="bg-pink-600" subtitle={money(s.peakMoment.bestHourRevenue)} />
                    </div>

                    <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5 overflow-x-auto">
                        <h3 className="font-bold dark:text-white mb-1">Mapa de calor: día × hora</h3>
                        <p className="text-xs text-gray-400 mb-4">Intensidad por facturación (hora de Caracas)</p>
                        <div className="min-w-[480px]">
                            <div className="grid grid-cols-[48px_repeat(8,1fr)] gap-1 text-[10px] text-gray-400 mb-1">
                                <span />
                                {[8, 10, 12, 14, 16, 18, 20, 22].map(h => <span key={h} className="text-center">{String(h).padStart(2, '0')}h</span>)}
                            </div>
                            {[1, 2, 3, 4, 5, 6, 7].map(d => (
                                <div key={d} className="grid grid-cols-[48px_repeat(8,1fr)] gap-1 mb-1">
                                    <span className="text-[11px] font-bold text-gray-500 flex items-center">{['', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'][d]}</span>
                                    {s.heatmap.filter(c => c.dayIndex === d).map(c => (
                                        <div key={c.hourSlot} title={`${c.dayLabel} ${c.hourLabel}: ${money(c.revenue)} · ${c.orders} pedidos`}
                                            className="h-8 rounded-md bg-ios-blue"
                                            style={{ opacity: c.revenue > 0 ? 0.12 + (c.revenue / maxHeat) * 0.88 : 0.05 }} />
                                    ))}
                                </div>
                            ))}
                        </div>
                    </div>

                    <div className="bg-white dark:bg-zinc-900 p-6 rounded-[2rem] border border-gray-100 dark:border-white/5">
                        <h3 className="font-bold dark:text-white mb-3">Ventas por día de la semana</h3>
                        <div className="h-[240px]">
                            <ResponsiveContainer width="100%" height="100%">
                                <BarChart data={s.weekdayStats}>
                                    <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#f0f0f0" className="dark:opacity-10" />
                                    <XAxis dataKey="label" axisLine={false} tickLine={false} tick={{ fontSize: 11, fill: '#8E8E93' }} />
                                    <YAxis axisLine={false} tickLine={false} tick={{ fontSize: 10, fill: '#8E8E93' }} tickFormatter={v => `$${v}`} />
                                    <Tooltip content={<CustomTooltip />} cursor={{ fill: 'transparent' }} />
                                    <Bar dataKey="revenue" name="revenue" radius={[6, 6, 0, 0]} barSize={32}>
                                        {s.weekdayStats.map((w, i) => <Cell key={i} fill={w.label === s.peakMoment.bestDay ? '#007AFF' : '#c7d2fe'} />)}
                                    </Bar>
                                </BarChart>
                            </ResponsiveContainer>
                        </div>
                    </div>
                </>
            )}
        </div>
    );
};
