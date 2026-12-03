import React from 'react';
import { ArrowUpRight, ArrowDownRight } from 'lucide-react';

export const StatCard = ({ title, value, icon, color, trend, trendValue, subtitle, badge, footer }: any) => (
    <div className="bg-white dark:bg-zinc-900 p-5 sm:p-6 rounded-[1.5rem] border border-gray-100 dark:border-white/5 relative overflow-hidden group hover:shadow-lg transition-all duration-300 flex flex-col justify-between">
        <div>
            <div className="flex justify-between items-start mb-3.5 relative z-10 gap-2">
                <div className={`w-11 h-11 sm:w-12 sm:h-12 rounded-2xl flex items-center justify-center text-white shadow-lg ${color} transition-transform group-hover:scale-110 duration-500 shrink-0`}>
                    {icon}
                </div>
                <div className="flex flex-wrap items-center justify-end gap-1.5">
                    {badge && (
                        <span className="px-2 py-0.5 rounded-full text-[10px] font-black bg-gray-100 dark:bg-white/10 text-gray-600 dark:text-gray-300 border border-gray-200/60 dark:border-white/10">
                            {badge}
                        </span>
                    )}
                    {trend && (
                        <div className={`flex items-center gap-0.5 px-2.5 py-1 rounded-full text-xs font-bold border ${
                            trend === 'up'
                                ? 'bg-green-50 text-green-600 border-green-100 dark:bg-green-900/20 dark:text-green-400 dark:border-green-900/30'
                                : 'bg-red-50 text-red-600 border-red-100 dark:bg-red-900/20 dark:text-red-400 dark:border-red-900/30'
                        }`}>
                            {trend === 'up' ? <ArrowUpRight size={14} /> : <ArrowDownRight size={14} />}
                            {trendValue}%
                        </div>
                    )}
                </div>
            </div>
            <div className="relative z-10">
                <p className="text-gray-400 text-[10px] font-bold uppercase tracking-widest mb-1">{title}</p>
                <h3 className="text-2xl sm:text-3xl font-black text-ios-text dark:text-white tracking-tight truncate">{value}</h3>
                {subtitle && <p className="text-xs text-gray-500 dark:text-gray-400 mt-1.5 font-medium">{subtitle}</p>}
            </div>
        </div>
        {footer && (
            <div className="relative z-10 mt-3 pt-2.5 border-t border-gray-100 dark:border-white/5 text-[11px] text-gray-500 dark:text-gray-400">
                {footer}
            </div>
        )}
        <div className={`absolute -right-8 -bottom-8 w-32 h-32 rounded-full opacity-[0.03] dark:opacity-[0.05] ${color} group-hover:scale-150 transition-transform duration-700 ease-out pointer-events-none`}></div>
    </div>
);

const LABEL_MAP: Record<string, string> = {
    sales: 'Venta Neta',
    prevSales: 'Período Anterior',
    profit: 'Ganancia Bruta',
    operatingProfit: 'Ganancia Operativa',
    cost: 'Costo (COGS)',
    discounts: 'Descuentos',
    orders: 'Pedidos',
    units: 'Unidades',
    aov: 'Ticket Promedio',
    value: 'Valor',
    total: 'Total',
    revenue: 'Facturación',
    commission: 'Comisión',
    originatedUsd: 'Fiado otorgado',
    collectedUsd: 'Cobrado',
};

const CURRENCY_KEYS = new Set([
    'sales',
    'prevSales',
    'profit',
    'operatingProfit',
    'cost',
    'discounts',
    'aov',
    'value',
    'total',
    'revenue',
    'commission',
    'originatedUsd',
    'collectedUsd',
]);

export const CustomTooltip = ({ active, payload, label }: any) => {
    if (active && payload && payload.length) {
        return (
            <div className="bg-white/95 dark:bg-zinc-900/95 backdrop-blur-xl border border-gray-200 dark:border-white/10 p-3.5 rounded-2xl shadow-xl text-xs z-50 min-w-[180px]">
                <p className="font-bold text-gray-800 dark:text-white mb-2 border-b border-gray-100 dark:border-white/10 pb-1.5">{label}</p>
                {payload.map((entry: any, index: number) => {
                    const key = String(entry.dataKey || entry.name || '');
                    const rawName = String(entry.name || '');
                    const displayLabel = LABEL_MAP[rawName]
                        || (rawName && rawName !== key ? rawName : LABEL_MAP[key])
                        || key;
                    const isCurrency = CURRENCY_KEYS.has(key) || CURRENCY_KEYS.has(rawName);
                    return (
                        <div key={index} className="flex items-center justify-between gap-4 mb-1 last:mb-0">
                            <div className="flex items-center gap-2">
                                <div className="w-2.5 h-2.5 rounded-full shrink-0" style={{ backgroundColor: entry.color || entry.fill || '#007AFF' }} />
                                <span className="text-gray-500 dark:text-gray-400">
                                    {displayLabel}:
                                </span>
                            </div>
                            <span className="font-bold dark:text-white font-mono">
                                {isCurrency
                                    ? `$${Number(entry.value || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
                                    : entry.value}
                            </span>
                        </div>
                    );
                })}
            </div>
        );
    }
    return null;
};

export const PIE_COLORS = ['#007AFF', '#5856D6', '#AF52DE', '#FF2D55', '#FF9500', '#34C759', '#5AC8FA', '#6366F1'];
