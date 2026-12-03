import * as XLSX from 'xlsx';
import { Order, Product, Customer, Branch } from '../types';
import {
    now as serverNow,
    startOfBusinessDay,
    toBusinessDateString,
    getBusinessHour,
    BUSINESS_TZ
} from './serverClock';

export type StatsTimeRange = 'today' | '7d' | '30d' | '90d' | 'year' | 'all' | 'custom';
export type StatsChannelFilter = 'all' | 'pos' | 'delivery' | 'pickup';
export type RfmSegmentId = 'champions' | 'loyal' | 'potential' | 'at_risk' | 'hibernating';

export interface TimeSeriesPoint {
    key: string;
    label: string;
    sales: number;
    prevSales: number;
    profit: number;
    operatingProfit: number;
    cost: number;
    discounts: number;
    orders: number;
    units: number;
    aov: number;
}

export interface ChannelMetricRow {
    id: 'pos' | 'delivery' | 'pickup';
    name: string;
    revenue: number;
    orders: number;
    aov: number;
    share: number;
}

export interface PaymentMetricRow {
    name: string;
    total: number;
    count: number;
    share: number;
}

export interface CategoryPerfRow {
    name: string;
    revenue: number;
    cost: number;
    profit: number;
    margin: number;
    units: number;
    share: number;
}

export interface BranchPerfRow {
    branchId: number;
    name: string;
    revenue: number;
    profit: number;
    margin: number;
    orders: number;
    aov: number;
    share: number;
}

export interface ProductAbcRow {
    productId: string;
    code: string;
    name: string;
    category: string;
    qty: number;
    revenue: number;
    cost: number;
    profit: number;
    margin: number;
    revenueShare: number;
    cumulativeShare: number;
    abcClass: 'A' | 'B' | 'C';
    currentStock: number;
    dailyVelocity: number;
    daysOfStock: number | null;
}

export interface WeekdayMetricRow {
    dayIndex: number;
    label: string;
    revenue: number;
    orders: number;
    aov: number;
    share: number;
}

export interface HeatmapCell {
    dayIndex: number;
    dayLabel: string;
    hourSlot: number;
    hourLabel: string;
    revenue: number;
    orders: number;
}

export interface CouponMetricRow {
    code: string;
    uses: number;
    discountTotal: number;
    revenueGenerated: number;
    avgTicket: number;
}

export interface RfmSegmentRow {
    id: RfmSegmentId;
    label: string;
    count: number;
    revenue: number;
    avgSpent: number;
    description: string;
}

export interface CustomerAnalyticsRow {
    phone: string;
    name: string;
    ordersInPeriod: number;
    spentInPeriod: number;
    lifetimeOrders: number;
    lifetimeSpent: number;
    avgTicket: number;
    lastOrderDate: number;
    daysSinceLastOrder: number;
    segment: RfmSegmentId;
}

export interface RestockRecommendationRow {
    productId: string;
    code: string;
    title: string;
    category: string;
    stock: number;
    minStock: number;
    cost: number;
    price: number;
    sold30d: number;
    dailyVelocity: number;
    daysOfStock: number | null;
    suggestedReorderQty: number;
    estimatedReorderCost: number;
    revenue30d: number;
    profit30d: number;
    abcClass: 'A' | 'B' | 'C';
    urgency: 'critical' | 'warning' | 'healthy';
}

export interface ExecutiveInsight {
    type: 'positive' | 'warning' | 'danger' | 'info';
    category: string;
    title: string;
    detail: string;
}

export interface AdvancedStatsResponse {
    meta: {
        source: 'server' | 'local';
        range: StatsTimeRange;
        startDate: string;
        endDate: string;
        prevStartDate: string;
        prevEndDate: string;
        daysCount: number;
        branchId: number;
        ordersAnalyzed: number;
        generatedAt: number;
    };
    kpis: {
        grossSales: number;
        discounts: number;
        discountRate: number;
        revenue: number;
        prevRevenue: number;
        revenueGrowth: number;
        cogs: number;
        costCoveragePct: number;
        uncostedItemsCount: number;
        grossProfit: number;
        prevGrossProfit: number;
        grossProfitGrowth: number;
        grossMargin: number;
        prevGrossMargin: number;
        commissions: number;
        operatingProfit: number;
        prevOperatingProfit: number;
        operatingProfitGrowth: number;
        operatingMargin: number;
        completedOrders: number;
        prevCompletedOrders: number;
        ordersGrowth: number;
        pendingOrders: number;
        pendingAmount: number;
        cancelledOrders: number;
        cancelledAmount: number;
        totalOrders: number;
        completionRate: number;
        cancellationRate: number;
        avgTicket: number;
        prevAvgTicket: number;
        avgTicketGrowth: number;
        unitsSold: number;
        prevUnitsSold: number;
        unitsGrowth: number;
        unitsPerOrder: number;
        dailyRunRate: number;
        monthlyForecast: number;
        daysRemainingInMonth: number;
        monthToDateRevenue: number;
    };
    timeSeries: TimeSeriesPoint[];
    channels: ChannelMetricRow[];
    payments: PaymentMetricRow[];
    categories: CategoryPerfRow[];
    branches: BranchPerfRow[];
    productsAbc: ProductAbcRow[];
    abcSummary: Record<'A' | 'B' | 'C', { count: number; revenue: number; share: number }>;
    weekdayStats: WeekdayMetricRow[];
    heatmap: HeatmapCell[];
    peakMoment: {
        bestDay: string;
        bestDayRevenue: number;
        bestHourLabel: string;
        bestHourRevenue: number;
    };
    coupons: CouponMetricRow[];
    customers: {
        uniqueBuyers: number;
        totalRegisteredBuyers: number;
        newCustomers: number;
        returningCustomers: number;
        newRevenue: number;
        returningRevenue: number;
        repeatRate: number;
        avgLtv: number;
        avgOrdersPerCustomer: number;
        top20RevenueShare: number;
        rfmSegments: RfmSegmentRow[];
        topCustomers: CustomerAnalyticsRow[];
        atRiskCustomers: CustomerAnalyticsRow[];
    };
    bestSellerBanner: {
        name: string;
        total: number;
        count: number;
        isAdvisor: boolean;
        assistedSalesTotal: number;
        assistedCount: number;
    } | null;
    inventoryIntelligence: {
        gmroi: number;
        annualizedTurnover: number;
        criticalRestockCount: number;
        warningRestockCount: number;
        totalInventoryCostValue: number;
        restockItems: RestockRecommendationRow[];
    };
    insights: ExecutiveInsight[];
    treasury?: {
        billedRevenue: number;
        cashAtSaleUsd: number;
        creditOriginatedUsd: number;
        creditOriginatedCount?: number;
        collectionsUsd: number;
        collectionsCount?: number;
        earlyDiscountsUsd?: number;
        reversalsUsd?: number;
        realCashFlowUsd: number;
        creditSharePct?: number;
        historicalRecoveryPct?: number;
        avgCollectionDays?: number | null;
        receivableBalanceUsd: number;
        overdueBalanceUsd: number;
        openAccountsCount: number;
        overdueCount: number;
        defaultRatePct?: number;
        par15Usd?: number;
        par15Pct?: number;
        walletTotalUsd: number;
        collectionsCurrency?: {
            usdDirectUsd: number;
            vesEquivUsd: number;
            vesNativeTotal: number;
        };
        collectionsByMethod: Array<{ method: string; amountUsd: number; count: number }>;
        agingBuckets?: Array<{ id: string; label: string; count: number; amountUsd: number; sharePct: number }>;
        byRatePolicy?: Array<{ policy: string; label: string; count: number; balanceUsd: number; sharePct: number }>;
        byCreditType?: Array<{ type: string; label: string; count: number; balanceUsd: number; sharePct: number }>;
        creditTimeline?: Array<{ key: string; label: string; originatedUsd: number; collectedUsd: number }>;
        topDebtors?: Array<{
            phone: string;
            name: string;
            balanceUsd: number;
            overdueUsd: number;
            openAccounts: number;
            maxDaysOverdue: number;
            lastPaymentAt: number | null;
            creditLimit: number | null;
            utilizationPct: number | null;
        }>;
    } | null;
}

const normalizeMs = (raw: any): number => {
    const n = Number(raw || 0);
    if (!Number.isFinite(n) || n <= 0) return 0;
    return n < 100000000000 ? n * 1000 : n;
};

const computeGrowth = (curr: number, prev: number): number => {
    if (Math.abs(prev) < 0.0001) {
        return curr > 0 ? 100 : curr < 0 ? -100 : 0;
    }
    return Number((((curr - prev) / Math.abs(prev)) * 100).toFixed(2));
};

const normalizeOrderChannel = (o: Order): 'pos' | 'delivery' | 'pickup' => {
    const dm = (o.deliveryMethod || '').toLowerCase();
    if (dm === 'pos') return 'pos';
    if (dm === 'pickup') return 'pickup';
    if (dm === 'delivery') return 'delivery';
    const sid = (o.sellerId || '').toLowerCase();
    if (!sid || sid === 'web-client' || sid === 'online') return 'delivery';
    return 'pos';
};

const classifyRfmLocal = (daysSince: number, orderCount: number, totalSpent: number, medianSpent: number): RfmSegmentId => {
    const highThreshold = Math.max(50, medianSpent * 1.5);
    if (daysSince <= 30 && orderCount >= 3 && totalSpent >= highThreshold) return 'champions';
    if (daysSince <= 45 && orderCount >= 2) return 'loyal';
    if (daysSince <= 30 && orderCount === 1) return 'potential';
    if (daysSince > 45 && daysSince <= 90) return 'at_risk';
    if (daysSince > 90) return 'hibernating';
    return 'potential';
};

const getCaracasWeekday = (ms: number): number => {
    // 1 = Lun .. 7 = Dom
    const shortEn = new Intl.DateTimeFormat('en-US', { timeZone: BUSINESS_TZ, weekday: 'short' }).format(new Date(ms));
    const map: Record<string, number> = { Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6, Sun: 7 };
    return map[shortEn] || 1;
};

/**
 * Motor local idéntico al endpoint PHP para pre-renderizado instantáneo y modo fallback sin latencia.
 */
export const computeLocalAdvancedStats = (params: {
    orders: Order[];
    products: Product[];
    customers?: Customer[];
    branches: Branch[];
    branchId: number;
    range: StatsTimeRange;
    startDate?: string;
    endDate?: string;
    sellerFilter?: string;
    channelFilter?: StatsChannelFilter;
}): AdvancedStatsResponse => {
    const {
        orders,
        products,
        branches,
        branchId,
        range,
        startDate,
        endDate,
        sellerFilter = 'all',
        channelFilter = 'all'
    } = params;

    const nowMs = serverNow();
    const msPerDay = 86400000;
    const todayStart = startOfBusinessDay(nowMs);
    const todayStr = toBusinessDateString(nowMs);
    const [curYear, curMonth, curDay] = todayStr.split('-').map(Number);

    let currentStartMs = todayStart;
    let currentEndMs = todayStart + msPerDay - 1;
    let daysCount = 30;
    let prevStartMs = currentStartMs - (daysCount * msPerDay);
    let prevEndMs = currentStartMs - 1;

    if (range === 'today') {
        daysCount = 1;
        prevEndMs = currentStartMs - 1;
        prevStartMs = currentStartMs - msPerDay;
    } else if (range === '7d') {
        daysCount = 7;
        currentStartMs = todayStart - (6 * msPerDay);
        prevEndMs = currentStartMs - 1;
        prevStartMs = currentStartMs - (7 * msPerDay);
    } else if (range === '30d') {
        daysCount = 30;
        currentStartMs = todayStart - (29 * msPerDay);
        prevEndMs = currentStartMs - 1;
        prevStartMs = currentStartMs - (30 * msPerDay);
    } else if (range === '90d') {
        daysCount = 90;
        currentStartMs = todayStart - (89 * msPerDay);
        prevEndMs = currentStartMs - 1;
        prevStartMs = currentStartMs - (90 * msPerDay);
    } else if (range === 'year') {
        // Últimos 12 meses calendario (1º del mes hace 11 meses hasta hoy) en hora Caracas
        const startMonthDate = new Date(Date.UTC(curYear, curMonth - 1 - 11, 1, 4, 0, 0, 0));
        currentStartMs = startMonthDate.getTime();
        daysCount = Math.max(1, Math.round((currentEndMs - currentStartMs) / msPerDay));
        const sy = Number(toBusinessDateString(currentStartMs).slice(0, 4));
        const sm = Number(toBusinessDateString(currentStartMs).slice(5, 7));
        prevStartMs = Date.UTC(sy - 1, sm - 1, 1, 4, 0, 0, 0);
        prevEndMs = Date.UTC(curYear - 1, curMonth - 1, curDay, 27, 59, 59, 999);
    } else if (range === 'custom' && startDate && endDate) {
        const [sy, sm, sd] = startDate.split('-').map(Number);
        const [ey, em, ed] = endDate.split('-').map(Number);
        if (sy && sm && sd && ey && em && ed) {
            const sMs = Date.UTC(sy, sm - 1, sd, 4, 0, 0, 0);
            const eMs = Date.UTC(ey, em - 1, ed, 27, 59, 59, 999);
            currentStartMs = Math.min(sMs, eMs);
            currentEndMs = Math.max(sMs, eMs);
            daysCount = Math.max(1, Math.round((currentEndMs - currentStartMs) / msPerDay));
        }
        prevEndMs = currentStartMs - 1;
        prevStartMs = currentStartMs - (daysCount * msPerDay);
    } else if (range === 'all') {
        const minOrderDate = orders.reduce((min, o) => {
            const d = normalizeMs(o.date);
            return d > 0 && d < min ? d : min;
        }, todayStart);
        currentStartMs = startOfBusinessDay(minOrderDate);
        daysCount = Math.max(1, Math.round((currentEndMs - currentStartMs) / msPerDay));
        prevEndMs = currentStartMs - 1;
        prevStartMs = currentStartMs - (daysCount * msPerDay);
    }

    // Indexar catálogo de productos y variantes
    const prodMap = new Map<string, Product>();
    const varToParent = new Map<string, Product>();
    let totalInventoryCostValue = 0;

    products.forEach(p => {
        prodMap.set(String(p.id), p);
        const stk = branchId === 0 && p.globalStock !== undefined ? Number(p.globalStock) : (Number(p.stock) || 0);
        totalInventoryCostValue += Math.max(0, stk) * (Number(p.cost) || 0);
        (p.variants || []).forEach(v => {
            if (v.id) varToParent.set(String(v.id), p);
            if (v.sku) varToParent.set(`sku:${v.sku.toLowerCase()}`, p);
        });
    });

    const findProduct = (it: { productId: string; variantId?: string; variantSku?: string }): Product | undefined => {
        if (it.productId && prodMap.has(String(it.productId))) return prodMap.get(String(it.productId));
        if (it.variantId && varToParent.has(String(it.variantId))) return varToParent.get(String(it.variantId));
        if (it.variantSku && varToParent.has(`sku:${it.variantSku.toLowerCase()}`)) return varToParent.get(`sku:${it.variantSku.toLowerCase()}`);
        return undefined;
    };

    // Filtrar órdenes base por sede, vendedor y canal
    const baseOrders = orders.filter(o => {
        if (branchId > 0 && Number(o.branchId || 1) !== Number(branchId)) return false;
        if (sellerFilter && sellerFilter !== 'all') {
            if (sellerFilter === 'web') {
                const sid = o.sellerId || '';
                if (sid && sid !== 'web-client' && sid !== 'online') return false;
            } else if (o.sellerId !== sellerFilter && o.advisorId !== sellerFilter) {
                return false;
            }
        }
        const ch = normalizeOrderChannel(o);
        if (channelFilter !== 'all' && ch !== channelFilter) return false;
        return true;
    });

    const currentAllOrders: Order[] = [];
    const currentCompleted: Order[] = [];
    const prevCompleted: Order[] = [];

    baseOrders.forEach(o => {
        const d = normalizeMs(o.date);
        const st = (o.status || 'pending').toLowerCase();
        if (d >= currentStartMs && d <= currentEndMs) {
            currentAllOrders.push(o);
            if (st === 'completed') currentCompleted.push(o);
        } else if (range !== 'all' && d >= prevStartMs && d <= prevEndMs) {
            if (st === 'completed') prevCompleted.push(o);
        }
    });

    const summarize = (list: Order[]) => {
        let grossSales = 0;
        let discounts = 0;
        let revenue = 0;
        let cogs = 0;
        let commissions = 0;
        let units = 0;
        let totalLines = 0;
        let costedLines = 0;
        let uncostedItemsCount = 0;

        list.forEach(o => {
            const tot = Number(o.total) || 0;
            const disc = Math.max(0, Number(o.discount) || 0);
            const sub = Number(o.subtotal) > 0 ? Number(o.subtotal) : (tot + disc);

            grossSales += sub;
            discounts += disc;
            revenue += tot;
            commissions += Math.max(0, Number(o.advisorCommission) || 0) + Math.max(0, Number(o.sellerCommission) || 0);

            (o.items || []).forEach(it => {
                const q = Math.max(1, Number(it.quantity) || 1);
                units += q;
                totalLines++;
                const p = findProduct(it);
                const c = p ? (Number(p.cost) || 0) : 0;
                if (c > 0) {
                    costedLines++;
                    cogs += c * q;
                } else {
                    uncostedItemsCount++;
                }
            });
        });

        const grossProfit = revenue - cogs;
        const operatingProfit = grossProfit - commissions;
        const count = list.length;

        return {
            grossSales: Number(grossSales.toFixed(2)),
            discounts: Number(discounts.toFixed(2)),
            discountRate: grossSales > 0 ? Number(((discounts / grossSales) * 100).toFixed(2)) : 0,
            revenue: Number(revenue.toFixed(2)),
            cogs: Number(cogs.toFixed(2)),
            costCoveragePct: totalLines > 0 ? Number(((costedLines / totalLines) * 100).toFixed(1)) : 100,
            uncostedItemsCount,
            grossProfit: Number(grossProfit.toFixed(2)),
            grossMargin: revenue > 0 ? Number(((grossProfit / revenue) * 100).toFixed(2)) : 0,
            commissions: Number(commissions.toFixed(2)),
            operatingProfit: Number(operatingProfit.toFixed(2)),
            operatingMargin: revenue > 0 ? Number(((operatingProfit / revenue) * 100).toFixed(2)) : 0,
            orders: count,
            units,
            aov: count > 0 ? Number((revenue / count).toFixed(2)) : 0,
            upt: count > 0 ? Number((units / count).toFixed(2)) : 0
        };
    };

    const curSum = summarize(currentCompleted);
    const prevSum = summarize(prevCompleted);

    let pendingOrders = 0;
    let pendingAmount = 0;
    let cancelledOrders = 0;
    let cancelledAmount = 0;
    currentAllOrders.forEach(o => {
        const st = (o.status || '').toLowerCase();
        if (st === 'pending') {
            pendingOrders++;
            pendingAmount += Number(o.total) || 0;
        } else if (st === 'cancelled') {
            cancelledOrders++;
            cancelledAmount += Number(o.total) || 0;
        }
    });

    const totalOrdersPeriod = currentAllOrders.length;
    const completionRate = totalOrdersPeriod > 0 ? Number(((curSum.orders / totalOrdersPeriod) * 100).toFixed(1)) : 0;
    const cancellationRate = totalOrdersPeriod > 0 ? Number(((cancelledOrders / totalOrdersPeriod) * 100).toFixed(1)) : 0;

    // Proyección de cierre de mes
    const daysInMonth = new Date(curYear, curMonth, 0).getDate();
    const daysRemainingInMonth = Math.max(0, daysInMonth - curDay);
    const monthStartMs = Date.UTC(curYear, curMonth - 1, 1, 4, 0, 0, 0);

    const monthToDateRevenue = baseOrders
        .filter(o => (o.status || '').toLowerCase() === 'completed' && normalizeMs(o.date) >= monthStartMs && normalizeMs(o.date) <= nowMs)
        .reduce((acc, o) => acc + (Number(o.total) || 0), 0);
    const monthlyForecast = Number(((monthToDateRevenue / Math.max(1, curDay)) * daysInMonth).toFixed(2));
    const dailyRunRate = daysCount > 0 ? Number((curSum.revenue / daysCount).toFixed(2)) : 0;

    // Serie Temporal
    const granularity = daysCount <= 1 ? 'hour' : daysCount <= 120 ? 'day' : 'month';
    const timeSeries: TimeSeriesPoint[] = [];
    const bucketIdx = new Map<string, number>();

    if (granularity === 'hour') {
        for (let h = 0; h < 24; h += 2) {
            const k = `${String(h).padStart(2, '0')}:00`;
            bucketIdx.set(k, timeSeries.length);
            timeSeries.push({ key: k, label: k, sales: 0, prevSales: 0, profit: 0, operatingProfit: 0, cost: 0, discounts: 0, orders: 0, units: 0, aov: 0 });
        }
    } else if (granularity === 'day') {
        for (let i = 0; i < daysCount; i++) {
            const dMs = currentStartMs + (i * msPerDay);
            const k = toBusinessDateString(dMs);
            const lbl = new Intl.DateTimeFormat('es-ES', { timeZone: BUSINESS_TZ, day: '2-digit', month: 'short' }).format(new Date(dMs));
            bucketIdx.set(k, timeSeries.length);
            timeSeries.push({ key: k, label: lbl, sales: 0, prevSales: 0, profit: 0, operatingProfit: 0, cost: 0, discounts: 0, orders: 0, units: 0, aov: 0 });
        }
    } else {
        const startStr = toBusinessDateString(currentStartMs);
        const endStr = toBusinessDateString(currentEndMs);
        let mY = Number(startStr.slice(0, 4));
        let mM = Number(startStr.slice(5, 7));
        const endYM = endStr.slice(0, 7);
        const monthShortEs = ['', 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        let guard = 0;
        while (`${mY}-${String(mM).padStart(2, '0')}` <= endYM && guard < 60) {
            const k = `${mY}-${String(mM).padStart(2, '0')}`;
            const lbl = `${monthShortEs[mM]} ${String(mY).slice(-2)}`;
            bucketIdx.set(k, timeSeries.length);
            timeSeries.push({ key: k, label: lbl, sales: 0, prevSales: 0, profit: 0, operatingProfit: 0, cost: 0, discounts: 0, orders: 0, units: 0, aov: 0 });
            mM += 1;
            if (mM > 12) {
                mM = 1;
                mY += 1;
            }
            guard++;
        }
    }

    const channelMap: Record<'pos' | 'delivery' | 'pickup', { id: 'pos' | 'delivery' | 'pickup'; name: string; revenue: number; orders: number }> = {
        pos: { id: 'pos', name: 'Tienda Física (POS)', revenue: 0, orders: 0 },
        delivery: { id: 'delivery', name: 'Delivery Web', revenue: 0, orders: 0 },
        pickup: { id: 'pickup', name: 'Retiro en Tienda', revenue: 0, orders: 0 }
    };
    const paymentMap = new Map<string, { total: number; count: number }>();
    const categoryMap = new Map<string, { revenue: number; cost: number; profit: number; units: number }>();
    const branchMap = new Map<number, { revenue: number; profit: number; orders: number }>();
    const prodPerfMap = new Map<string, { productId: string; code: string; name: string; category: string; qty: number; revenue: number; cost: number; profit: number; currentStock: number }>();
    const couponMap = new Map<string, { uses: number; discountTotal: number; revenueGenerated: number }>();
    const sellerBannerMap = new Map<string, { name: string; total: number; count: number; isAdvisor: boolean }>();
    let assistedSalesTotal = 0;
    let assistedCount = 0;

    const dayLabels: Record<number, string> = { 1: 'Lun', 2: 'Mar', 3: 'Mié', 4: 'Jue', 5: 'Vie', 6: 'Sáb', 7: 'Dom' };
    const weekdayMap = new Map<number, { dayIndex: number; label: string; revenue: number; orders: number }>();
    const heatmapMap = new Map<string, HeatmapCell>();
    const hourTotals = new Map<number, number>();
    const hourSlots = [8, 10, 12, 14, 16, 18, 20, 22];

    for (let d = 1; d <= 7; d++) {
        weekdayMap.set(d, { dayIndex: d, label: dayLabels[d], revenue: 0, orders: 0 });
        hourSlots.forEach(hs => {
            heatmapMap.set(`${d}_${hs}`, {
                dayIndex: d,
                dayLabel: dayLabels[d],
                hourSlot: hs,
                hourLabel: `${String(hs).padStart(2, '0')}h`,
                revenue: 0,
                orders: 0
            });
        });
    }

    const periodBuyers = new Map<string, { phone: string; name: string; orders: number; spent: number }>();

    currentCompleted.forEach(o => {
        const dMs = normalizeMs(o.date);
        const tot = Number(o.total) || 0;
        const disc = Math.max(0, Number(o.discount) || 0);
        const comm = Math.max(0, Number(o.advisorCommission) || 0) + Math.max(0, Number(o.sellerCommission) || 0);

        let orderCost = 0;
        let orderUnits = 0;
        (o.items || []).forEach(it => {
            const q = Math.max(1, Number(it.quantity) || 1);
            const pr = Number(it.price) || 0;
            const lineRev = pr * q;
            const prod = findProduct(it);
            const unitCost = prod ? (Number(prod.cost) || 0) : 0;
            const lineCost = unitCost * q;
            const lineProfit = lineRev - lineCost;

            orderCost += lineCost;
            orderUnits += q;

            const catName = prod?.category || 'General';
            const catEntry = categoryMap.get(catName) || { revenue: 0, cost: 0, profit: 0, units: 0 };
            catEntry.revenue += lineRev;
            catEntry.cost += lineCost;
            catEntry.profit += lineProfit;
            catEntry.units += q;
            categoryMap.set(catName, catEntry);

            const rawPid = String(it.productId || '');
            const key = (!rawPid || rawPid === 'custom' || rawPid.startsWith('manual-'))
                ? `custom:${it.productTitle || 'Ítem'}`
                : (prod ? String(prod.id) : rawPid);

            const pStk = prod
                ? (branchId === 0 && prod.globalStock !== undefined ? Number(prod.globalStock) : (Number(prod.stock) || 0))
                : 0;

            const pEntry = prodPerfMap.get(key) || {
                productId: prod ? String(prod.id) : rawPid,
                code: prod?.code || it.variantSku || 'MANUAL',
                name: prod?.title || it.productTitle || 'Producto',
                category: catName,
                qty: 0,
                revenue: 0,
                cost: 0,
                profit: 0,
                currentStock: pStk
            };
            pEntry.qty += q;
            pEntry.revenue += lineRev;
            pEntry.cost += lineCost;
            pEntry.profit += lineProfit;
            prodPerfMap.set(key, pEntry);
        });

        const orderProfit = tot - orderCost;
        const orderOpProfit = orderProfit - comm;

        // Serie temporal
        let bKey = '';
        if (granularity === 'hour') {
            const hr = Math.floor(getBusinessHour(dMs) / 2) * 2;
            bKey = `${String(hr).padStart(2, '0')}:00`;
        } else if (granularity === 'day') {
            bKey = toBusinessDateString(dMs);
        } else {
            const dStr = toBusinessDateString(dMs);
            bKey = dStr.slice(0, 7);
        }
        const bIndex = bucketIdx.get(bKey);
        if (bIndex !== undefined) {
            const pt = timeSeries[bIndex];
            pt.sales += tot;
            pt.cost += orderCost;
            pt.profit += orderProfit;
            pt.operatingProfit += orderOpProfit;
            pt.discounts += disc;
            pt.orders += 1;
            pt.units += orderUnits;
        }

        // Canal
        const ch = normalizeOrderChannel(o);
        channelMap[ch].revenue += tot;
        channelMap[ch].orders += 1;

        // Pago
        const methodStr = o.paymentMethod || 'Otros';
        if (Number(o.creditAmountUsd || 0) > 0.009 || o.creditAccountId) {
            const credAmt = Math.min(tot, Math.max(0, Number(o.creditAmountUsd || 0)));
            const cashAmt = Math.min(Math.max(0, tot - credAmt), Math.max(0, Number(o.cashPaidUsd || 0)));
            const walletRem = Number(Math.max(0, tot - credAmt - cashAmt).toFixed(2));
            if (credAmt > 0.009) {
                const cur = paymentMap.get('Crédito / Fiado') || { total: 0, count: 0 };
                cur.total += credAmt;
                cur.count += 1;
                paymentMap.set('Crédito / Fiado', cur);
            }
            if (cashAmt > 0.009) {
                const mInit = methodStr.match(/Inicial\s*\(([^)]+)\)/i);
                const initPm = (mInit && mInit[1]) ? mInit[1].trim() : 'Inicial en Caja';
                const cur = paymentMap.get(initPm) || { total: 0, count: 0 };
                cur.total += cashAmt;
                cur.count += 1;
                paymentMap.set(initPm, cur);
            }
            if (walletRem > 0.009) {
                const cur = paymentMap.get('Saldo a Favor') || { total: 0, count: 0 };
                cur.total += walletRem;
                cur.count += 1;
                paymentMap.set('Saldo a Favor', cur);
            }
        } else if (methodStr.includes('+')) {
            let parsedAny = false;
            methodStr.split('+').forEach(part => {
                const m = part.match(/\$\s*([0-9,.]+)/);
                if (m && m[1]) {
                    const name = part.substring(0, m.index).replace(/[()]/g, '').trim() || 'Otros';
                    const amt = parseFloat(m[1].replace(/,/g, ''));
                    if (!isNaN(amt) && amt > 0) {
                        const cur = paymentMap.get(name) || { total: 0, count: 0 };
                        cur.total += amt;
                        cur.count += 1;
                        paymentMap.set(name, cur);
                        parsedAny = true;
                    }
                }
            });
            if (!parsedAny) {
                const cur = paymentMap.get('Pago Mixto') || { total: 0, count: 0 };
                cur.total += tot;
                cur.count += 1;
                paymentMap.set('Pago Mixto', cur);
            }
        } else {
            const cleanName = methodStr.split('(')[0].trim() || 'Otros';
            const cur = paymentMap.get(cleanName) || { total: 0, count: 0 };
            cur.total += tot;
            cur.count += 1;
            paymentMap.set(cleanName, cur);
        }

        // Sede
        const bid = Number(o.branchId) || 1;
        const bCur = branchMap.get(bid) || { revenue: 0, profit: 0, orders: 0 };
        bCur.revenue += tot;
        bCur.profit += orderProfit;
        bCur.orders += 1;
        branchMap.set(bid, bCur);

        // Día de semana y Heatmap
        const wd = getCaracasWeekday(dMs);
        const hr = getBusinessHour(dMs);
        const wdEntry = weekdayMap.get(wd);
        if (wdEntry) {
            wdEntry.revenue += tot;
            wdEntry.orders += 1;
        }
        const slot = Math.max(8, Math.min(22, Math.floor(hr / 2) * 2));
        const hmCell = heatmapMap.get(`${wd}_${slot}`);
        if (hmCell) {
            hmCell.revenue += tot;
            hmCell.orders += 1;
        }
        hourTotals.set(slot, (hourTotals.get(slot) || 0) + tot);

        // Cupón
        if (o.couponCode) {
            const code = o.couponCode.toUpperCase().trim();
            const cp = couponMap.get(code) || { uses: 0, discountTotal: 0, revenueGenerated: 0 };
            cp.uses += 1;
            cp.discountTotal += disc;
            cp.revenueGenerated += tot;
            couponMap.set(code, cp);
        }

        // Mejor vendedor / asesor
        const hasAdv = Boolean(
            (o.advisorId && o.advisorId !== 'direct' && o.advisorId !== 'venta directa') ||
            (o.advisorName && o.advisorName.toLowerCase() !== 'direct' && o.advisorName.toLowerCase() !== 'venta directa')
        );
        if (hasAdv) {
            assistedSalesTotal += tot;
            assistedCount += 1;
            const advKey = o.advisorId || `adv_${o.advisorName}`;
            const curS = sellerBannerMap.get(advKey) || { name: `${o.advisorName || 'Asesor'} (Asesor)`, total: 0, count: 0, isAdvisor: true };
            curS.total += tot;
            curS.count += 1;
            sellerBannerMap.set(advKey, curS);
        } else if (o.sellerId && o.sellerId !== 'web-client' && o.sellerId !== 'online') {
            const curS = sellerBannerMap.get(o.sellerId) || { name: o.sellerName || 'Caja Mostrador', total: 0, count: 0, isAdvisor: false };
            curS.total += tot;
            curS.count += 1;
            sellerBannerMap.set(o.sellerId, curS);
        }

        // Comprador
        const pClean = (o.customerPhone || '').replace(/\s+/g, '').trim();
        if (pClean.length >= 5) {
            const cb = periodBuyers.get(pClean) || { phone: o.customerPhone, name: o.customerName || 'Cliente', orders: 0, spent: 0 };
            cb.orders += 1;
            cb.spent += tot;
            periodBuyers.set(pClean, cb);
        }
    });

    // Superponer período anterior
    if (range !== 'all' && prevCompleted.length > 0 && timeSeries.length > 0) {
        const len = timeSeries.length;
        prevCompleted.forEach(po => {
            const pMs = normalizeMs(po.date);
            let idx = -1;
            if (granularity === 'hour') {
                const hr = Math.floor(getBusinessHour(pMs) / 2) * 2;
                idx = bucketIdx.get(`${String(hr).padStart(2, '0')}:00`) ?? -1;
            } else if (granularity === 'day') {
                const offset = Math.floor((pMs - prevStartMs) / msPerDay);
                if (offset >= 0 && offset < len) idx = offset;
            } else if (range === 'year') {
                const pStr = toBusinessDateString(pMs);
                const nextYearKey = `${Number(pStr.slice(0, 4)) + 1}-${pStr.slice(5, 7)}`;
                idx = bucketIdx.get(nextYearKey) ?? -1;
            } else {
                const span = Math.max(1, prevEndMs - prevStartMs);
                idx = Math.min(len - 1, Math.max(0, Math.floor(((pMs - prevStartMs) / span) * len)));
            }
            if (idx >= 0 && idx < len) {
                timeSeries[idx].prevSales += Number(po.total) || 0;
            }
        });
    }

    timeSeries.forEach(pt => {
        pt.sales = Number(pt.sales.toFixed(2));
        pt.prevSales = Number(pt.prevSales.toFixed(2));
        pt.profit = Number(pt.profit.toFixed(2));
        pt.operatingProfit = Number(pt.operatingProfit.toFixed(2));
        pt.cost = Number(pt.cost.toFixed(2));
        pt.discounts = Number(pt.discounts.toFixed(2));
        pt.aov = pt.orders > 0 ? Number((pt.sales / pt.orders).toFixed(2)) : 0;
    });

    const totalRev = curSum.revenue;
    const channels: ChannelMetricRow[] = Object.values(channelMap)
        .map(c => ({
            ...c,
            revenue: Number(c.revenue.toFixed(2)),
            aov: c.orders > 0 ? Number((c.revenue / c.orders).toFixed(2)) : 0,
            share: totalRev > 0 ? Number(((c.revenue / totalRev) * 100).toFixed(1)) : 0
        }))
        .sort((a, b) => b.revenue - a.revenue);

    const totalPaySum = Array.from(paymentMap.values()).reduce((s, p) => s + p.total, 0);
    const payments: PaymentMetricRow[] = Array.from(paymentMap.entries())
        .map(([name, p]) => ({
            name,
            total: Number(p.total.toFixed(2)),
            count: p.count,
            share: totalPaySum > 0 ? Number(((p.total / totalPaySum) * 100).toFixed(1)) : 0
        }))
        .sort((a, b) => b.total - a.total);

    const totalCatSum = Array.from(categoryMap.values()).reduce((s, c) => s + c.revenue, 0);
    const categories: CategoryPerfRow[] = Array.from(categoryMap.entries())
        .map(([name, c]) => ({
            name,
            revenue: Number(c.revenue.toFixed(2)),
            cost: Number(c.cost.toFixed(2)),
            profit: Number(c.profit.toFixed(2)),
            margin: c.revenue > 0 ? Number(((c.profit / c.revenue) * 100).toFixed(1)) : 0,
            units: c.units,
            share: totalCatSum > 0 ? Number(((c.revenue / totalCatSum) * 100).toFixed(1)) : 0
        }))
        .sort((a, b) => b.revenue - a.revenue);

    const branchesOut: BranchPerfRow[] = Array.from(branchMap.entries())
        .map(([bid, b]) => ({
            branchId: bid,
            name: branches.find(br => br.id === bid)?.name || `Sede ${bid}`,
            revenue: Number(b.revenue.toFixed(2)),
            profit: Number(b.profit.toFixed(2)),
            margin: b.revenue > 0 ? Number(((b.profit / b.revenue) * 100).toFixed(1)) : 0,
            orders: b.orders,
            aov: b.orders > 0 ? Number((b.revenue / b.orders).toFixed(2)) : 0,
            share: totalRev > 0 ? Number(((b.revenue / totalRev) * 100).toFixed(1)) : 0
        }))
        .sort((a, b) => b.revenue - a.revenue);

    // Productos ABC
    const sortedProds = Array.from(prodPerfMap.values()).sort((a, b) => b.revenue - a.revenue);
    const totalProdRev = sortedProds.reduce((s, p) => s + p.revenue, 0);
    let cumShare = 0;
    const abcSummary: Record<'A' | 'B' | 'C', { count: number; revenue: number; share: number }> = {
        A: { count: 0, revenue: 0, share: 0 },
        B: { count: 0, revenue: 0, share: 0 },
        C: { count: 0, revenue: 0, share: 0 }
    };
    const abcByPid = new Map<string, 'A' | 'B' | 'C'>();

    const productsAbc: ProductAbcRow[] = sortedProds.map(p => {
        const share = totalProdRev > 0 ? (p.revenue / totalProdRev) * 100 : 0;
        const prevCum = cumShare;
        cumShare += share;
        const abcClass: 'A' | 'B' | 'C' = (prevCum < 80 || abcSummary.A.count === 0) ? 'A' : prevCum < 95 ? 'B' : 'C';
        abcSummary[abcClass].count += 1;
        abcSummary[abcClass].revenue += p.revenue;
        if (p.productId) abcByPid.set(p.productId, abcClass);

        const dailyVel = daysCount > 0 ? p.qty / daysCount : 0;
        const daysOfStock = dailyVel > 0 ? Math.floor(p.currentStock / dailyVel) : null;

        return {
            productId: p.productId,
            code: p.code,
            name: p.name,
            category: p.category,
            qty: p.qty,
            revenue: Number(p.revenue.toFixed(2)),
            cost: Number(p.cost.toFixed(2)),
            profit: Number(p.profit.toFixed(2)),
            margin: p.revenue > 0 ? Number(((p.profit / p.revenue) * 100).toFixed(1)) : 0,
            revenueShare: Number(share.toFixed(2)),
            cumulativeShare: Number(Math.min(100, cumShare).toFixed(1)),
            abcClass,
            currentStock: p.currentStock,
            dailyVelocity: Number(dailyVel.toFixed(2)),
            daysOfStock
        };
    });

    (['A', 'B', 'C'] as const).forEach(cls => {
        abcSummary[cls].revenue = Number(abcSummary[cls].revenue.toFixed(2));
        abcSummary[cls].share = totalProdRev > 0 ? Number(((abcSummary[cls].revenue / totalProdRev) * 100).toFixed(1)) : 0;
    });

    // Día de semana y Heatmap
    let bestDayRow: WeekdayMetricRow | null = null;
    const weekdayStats: WeekdayMetricRow[] = Array.from(weekdayMap.values()).map(w => {
        const row: WeekdayMetricRow = {
            dayIndex: w.dayIndex,
            label: w.label,
            revenue: Number(w.revenue.toFixed(2)),
            orders: w.orders,
            aov: w.orders > 0 ? Number((w.revenue / w.orders).toFixed(2)) : 0,
            share: totalRev > 0 ? Number(((w.revenue / totalRev) * 100).toFixed(1)) : 0
        };
        if (!bestDayRow || row.revenue > bestDayRow.revenue) bestDayRow = row;
        return row;
    });

    let bestHourSlot = 12;
    let bestHourRev = -1;
    hourTotals.forEach((rev, slot) => {
        if (rev > bestHourRev) {
            bestHourRev = rev;
            bestHourSlot = slot;
        }
    });

    const peakMoment = {
        bestDay: bestDayRow && (bestDayRow as WeekdayMetricRow).revenue > 0 ? (bestDayRow as WeekdayMetricRow).label : '-',
        bestDayRevenue: bestDayRow && (bestDayRow as WeekdayMetricRow).revenue > 0 ? (bestDayRow as WeekdayMetricRow).revenue : 0,
        bestHourLabel: bestHourRev > 0 ? `${String(bestHourSlot).padStart(2, '0')}:00 - ${String(bestHourSlot + 2).padStart(2, '0')}:00` : '-',
        bestHourRevenue: bestHourRev > 0 ? Number(bestHourRev.toFixed(2)) : 0
    };

    const heatmap: HeatmapCell[] = Array.from(heatmapMap.values()).map(c => ({
        ...c,
        revenue: Number(c.revenue.toFixed(2))
    }));

    const coupons: CouponMetricRow[] = Array.from(couponMap.entries())
        .map(([code, c]) => ({
            code,
            uses: c.uses,
            discountTotal: Number(c.discountTotal.toFixed(2)),
            revenueGenerated: Number(c.revenueGenerated.toFixed(2)),
            avgTicket: c.uses > 0 ? Number((c.revenueGenerated / c.uses).toFixed(2)) : 0
        }))
        .sort((a, b) => b.revenueGenerated - a.revenueGenerated);

    // Clientes RFM desde órdenes completadas históricas disponibles
    const lifetimeCustMap = new Map<string, { phone: string; name: string; orders: number; spent: number; firstDate: number; lastDate: number }>();
    orders
        .filter(o => (o.status || '').toLowerCase() === 'completed' && (branchId === 0 || Number(o.branchId || 1) === Number(branchId)))
        .forEach(o => {
            const pKey = (o.customerPhone || '').replace(/\s+/g, '').trim();
            if (pKey.length < 5) return;
            const d = normalizeMs(o.date);
            const tot = Number(o.total) || 0;
            const cur = lifetimeCustMap.get(pKey);
            if (!cur) {
                lifetimeCustMap.set(pKey, {
                    phone: o.customerPhone,
                    name: o.customerName || 'Cliente',
                    orders: 1,
                    spent: tot,
                    firstDate: d,
                    lastDate: d
                });
            } else {
                cur.orders += 1;
                cur.spent += tot;
                if (d < cur.firstDate) cur.firstDate = d;
                if (d > cur.lastDate) cur.lastDate = d;
            }
        });

    const spentsSorted = Array.from(lifetimeCustMap.values()).map(c => c.spent).sort((a, b) => a - b);
    const medianSpent = spentsSorted.length > 0 ? spentsSorted[Math.floor(spentsSorted.length / 2)] : 50;

    const rfmMeta: Record<RfmSegmentId, RfmSegmentRow> = {
        champions: { id: 'champions', label: 'Campeones', count: 0, revenue: 0, avgSpent: 0, description: 'Recientes, frecuentes y mayor ticket' },
        loyal: { id: 'loyal', label: 'Leales', count: 0, revenue: 0, avgSpent: 0, description: 'Compran con regularidad (≥2 pedidos)' },
        potential: { id: 'potential', label: 'Prometedores', count: 0, revenue: 0, avgSpent: 0, description: 'Compradores recientes con potencial de fidelizar' },
        at_risk: { id: 'at_risk', label: 'En Riesgo', count: 0, revenue: 0, avgSpent: 0, description: 'Entre 45 y 90 días sin volver a comprar' },
        hibernating: { id: 'hibernating', label: 'Hibernando', count: 0, revenue: 0, avgSpent: 0, description: 'Más de 90 días de inactividad' }
    };

    let newCustomers = 0;
    let returningCustomers = 0;
    let newRevenue = 0;
    let returningRevenue = 0;
    let sumLifetimeSpent = 0;
    let sumLifetimeOrders = 0;
    const allCustRows: CustomerAnalyticsRow[] = [];
    const atRiskCustomers: CustomerAnalyticsRow[] = [];

    lifetimeCustMap.forEach((lc, pKey) => {
        const daysSince = Math.max(0, Math.floor((nowMs - lc.lastDate) / msPerDay));
        const seg = classifyRfmLocal(daysSince, lc.orders, lc.spent, medianSpent);
        rfmMeta[seg].count += 1;
        rfmMeta[seg].revenue += lc.spent;
        sumLifetimeSpent += lc.spent;
        sumLifetimeOrders += lc.orders;

        const inP = periodBuyers.get(pKey);
        if (inP) {
            if (lc.firstDate >= currentStartMs) {
                newCustomers++;
                newRevenue += inP.spent;
            } else {
                returningCustomers++;
                returningRevenue += inP.spent;
            }
        }

        const row: CustomerAnalyticsRow = {
            phone: lc.phone,
            name: lc.name,
            ordersInPeriod: inP ? inP.orders : 0,
            spentInPeriod: inP ? Number(inP.spent.toFixed(2)) : 0,
            lifetimeOrders: lc.orders,
            lifetimeSpent: Number(lc.spent.toFixed(2)),
            avgTicket: lc.orders > 0 ? Number((lc.spent / lc.orders).toFixed(2)) : 0,
            lastOrderDate: lc.lastDate,
            daysSinceLastOrder: daysSince,
            segment: seg
        };
        allCustRows.push(row);
        if ((seg === 'at_risk' || seg === 'hibernating') && (lc.orders >= 2 || lc.spent >= medianSpent)) {
            atRiskCustomers.push(row);
        }
    });

    allCustRows.sort((a, b) => b.lifetimeSpent - a.lifetimeSpent);
    atRiskCustomers.sort((a, b) => b.lifetimeSpent - a.lifetimeSpent);

    const custTotal = allCustRows.length;
    const top20Count = Math.max(1, Math.ceil(custTotal * 0.2));
    const top20Rev = allCustRows.slice(0, top20Count).reduce((s, c) => s + c.lifetimeSpent, 0);
    const top20RevenueShare = sumLifetimeSpent > 0 ? Number(((top20Rev / sumLifetimeSpent) * 100).toFixed(1)) : 0;

    const rfmSegments: RfmSegmentRow[] = Object.values(rfmMeta).map(s => ({
        ...s,
        revenue: Number(s.revenue.toFixed(2)),
        avgSpent: s.count > 0 ? Number((s.revenue / s.count).toFixed(2)) : 0
    }));

    const uniqueBuyers = newCustomers + returningCustomers;
    const repeatRate = uniqueBuyers > 0 ? Number(((returningCustomers / uniqueBuyers) * 100).toFixed(1)) : 0;

    // Inteligencia de Reposición (últimos 30d)
    const since30d = nowMs - (30 * msPerDay);
    const sales30d = new Map<string, { qty: number; revenue: number; profit: number }>();
    let cogs30d = 0;
    let gp30d = 0;

    orders
        .filter(o => (o.status || '').toLowerCase() === 'completed' && normalizeMs(o.date) >= since30d && (branchId === 0 || Number(o.branchId || 1) === Number(branchId)))
        .forEach(o => {
            let ordCost = 0;
            (o.items || []).forEach(it => {
                const prod = findProduct(it);
                if (!prod) return;
                const pid = String(prod.id);
                const q = Math.max(1, Number(it.quantity) || 1);
                const rev = (Number(it.price) || 0) * q;
                const cst = (Number(prod.cost) || 0) * q;
                ordCost += cst;
                const cur = sales30d.get(pid) || { qty: 0, revenue: 0, profit: 0 };
                cur.qty += q;
                cur.revenue += rev;
                cur.profit += (rev - cst);
                sales30d.set(pid, cur);
            });
            cogs30d += ordCost;
            gp30d += ((Number(o.total) || 0) - ordCost);
        });

    const gmroi = totalInventoryCostValue > 0 ? Number(((gp30d * 12) / totalInventoryCostValue).toFixed(2)) : 0;
    const annualizedTurnover = totalInventoryCostValue > 0 ? Number(((cogs30d * 12) / totalInventoryCostValue).toFixed(2)) : 0;

    let criticalRestockCount = 0;
    let warningRestockCount = 0;
    const restockItems: RestockRecommendationRow[] = [];

    products.forEach(p => {
        if (p.trackStock === false) return;
        const pid = String(p.id);
        const s30 = sales30d.get(pid);
        if (!s30 || s30.qty <= 0) return;
        const stk = branchId === 0 && p.globalStock !== undefined ? Number(p.globalStock) : (Number(p.stock) || 0);
        const vel = s30.qty / 30;
        const daysCov = vel > 0 ? Math.floor(stk / vel) : null;
        if (daysCov !== null && daysCov <= 30) {
            let urgency: 'critical' | 'warning' | 'healthy' = 'healthy';
            if (stk <= 0 || daysCov <= 7) {
                urgency = 'critical';
                criticalRestockCount++;
            } else if (daysCov <= 15) {
                urgency = 'warning';
                warningRestockCount++;
            }
            const minStk = Number(p.minStock) || 5;
            const target = Math.max(minStk, Math.ceil(vel * 30));
            const suggested = Math.max(0, target - stk);
            restockItems.push({
                productId: pid,
                code: p.code || '',
                title: p.title,
                category: p.category || 'General',
                stock: stk,
                minStock: minStk,
                cost: Number(p.cost) || 0,
                price: Number(p.price) || 0,
                sold30d: s30.qty,
                dailyVelocity: Number(vel.toFixed(2)),
                daysOfStock: daysCov,
                suggestedReorderQty: suggested,
                estimatedReorderCost: Number((suggested * (Number(p.cost) || 0)).toFixed(2)),
                revenue30d: Number(s30.revenue.toFixed(2)),
                profit30d: Number(s30.profit.toFixed(2)),
                abcClass: abcByPid.get(pid) || 'C',
                urgency
            });
        }
    });

    restockItems.sort((a, b) => {
        const prio = { critical: 0, warning: 1, healthy: 2 };
        if (prio[a.urgency] !== prio[b.urgency]) return prio[a.urgency] - prio[b.urgency];
        return b.revenue30d - a.revenue30d;
    });

    const sortedSellers = Array.from(sellerBannerMap.values()).sort((a, b) => b.total - a.total);
    const bestSellerBanner = sortedSellers.length > 0 && sortedSellers[0].total > 0 ? {
        ...sortedSellers[0],
        total: Number(sortedSellers[0].total.toFixed(2)),
        assistedSalesTotal: Number(assistedSalesTotal.toFixed(2)),
        assistedCount
    } : null;

    // Insights ejecutivos
    const insights: ExecutiveInsight[] = [];
    const revGrowth = computeGrowth(curSum.revenue, prevSum.revenue);
    if (range !== 'all' && prevSum.revenue > 0) {
        if (revGrowth >= 10) {
            insights.push({
                type: 'positive',
                category: 'growth',
                title: `Crecimiento acelerado (+${revGrowth}%)`,
                detail: `La facturación superó al período anterior en $${(curSum.revenue - prevSum.revenue).toFixed(2)} con un ticket promedio de $${curSum.aov.toFixed(2)}.`
            });
        } else if (revGrowth <= -10) {
            insights.push({
                type: 'warning',
                category: 'growth',
                title: `Contracción de ventas (${revGrowth}%)`,
                detail: `Se facturaron $${Math.abs(curSum.revenue - prevSum.revenue).toFixed(2)} menos que en el período previo.`
            });
        }
    }
    if (curSum.uncostedItemsCount > 0 && curSum.costCoveragePct < 90) {
        insights.push({
            type: 'warning',
            category: 'margin',
            title: `Cobertura de costos incompleta (${curSum.costCoveragePct}%)`,
            detail: `${curSum.uncostedItemsCount} líneas vendidas tienen costo unitario en $0, lo que puede sobreestimar el margen.`
        });
    }
    if (cancellationRate >= 10 && cancelledOrders >= 3) {
        insights.push({
            type: 'danger',
            category: 'funnel',
            title: `Tasa de cancelación elevada (${cancellationRate}%)`,
            detail: `${cancelledOrders} pedidos cancelados equivalen a $${cancelledAmount.toFixed(2)} en ventas no concretadas.`
        });
    }
    if (peakMoment.bestDay !== '-' && peakMoment.bestHourLabel !== '-') {
        insights.push({
            type: 'info',
            category: 'timing',
            title: `Ventana pico: ${peakMoment.bestDay} (${peakMoment.bestHourLabel})`,
            detail: `Los ${peakMoment.bestDay} concentran $${peakMoment.bestDayRevenue.toFixed(2)} en facturación.`
        });
    }
    if (criticalRestockCount > 0) {
        insights.push({
            type: 'danger',
            category: 'inventory',
            title: `${criticalRestockCount} productos en riesgo de quiebre (≤7 días)`,
            detail: `Artículos de alta rotación requieren reposición inmediata para evitar ventas perdidas.`
        });
    }

    return {
        meta: {
            source: 'local',
            range,
            startDate: toBusinessDateString(currentStartMs),
            endDate: toBusinessDateString(currentEndMs),
            prevStartDate: toBusinessDateString(prevStartMs),
            prevEndDate: toBusinessDateString(prevEndMs),
            daysCount,
            branchId,
            ordersAnalyzed: totalOrdersPeriod,
            generatedAt: nowMs
        },
        kpis: {
            grossSales: curSum.grossSales,
            discounts: curSum.discounts,
            discountRate: curSum.discountRate,
            revenue: curSum.revenue,
            prevRevenue: prevSum.revenue,
            revenueGrowth: revGrowth,
            cogs: curSum.cogs,
            costCoveragePct: curSum.costCoveragePct,
            uncostedItemsCount: curSum.uncostedItemsCount,
            grossProfit: curSum.grossProfit,
            prevGrossProfit: prevSum.grossProfit,
            grossProfitGrowth: computeGrowth(curSum.grossProfit, prevSum.grossProfit),
            grossMargin: curSum.grossMargin,
            prevGrossMargin: prevSum.grossMargin,
            commissions: curSum.commissions,
            operatingProfit: curSum.operatingProfit,
            prevOperatingProfit: prevSum.operatingProfit,
            operatingProfitGrowth: computeGrowth(curSum.operatingProfit, prevSum.operatingProfit),
            operatingMargin: curSum.operatingMargin,
            completedOrders: curSum.orders,
            prevCompletedOrders: prevSum.orders,
            ordersGrowth: computeGrowth(curSum.orders, prevSum.orders),
            pendingOrders,
            pendingAmount: Number(pendingAmount.toFixed(2)),
            cancelledOrders,
            cancelledAmount: Number(cancelledAmount.toFixed(2)),
            totalOrders: totalOrdersPeriod,
            completionRate,
            cancellationRate,
            avgTicket: curSum.aov,
            prevAvgTicket: prevSum.aov,
            avgTicketGrowth: computeGrowth(curSum.aov, prevSum.aov),
            unitsSold: curSum.units,
            prevUnitsSold: prevSum.units,
            unitsGrowth: computeGrowth(curSum.units, prevSum.units),
            unitsPerOrder: curSum.upt,
            dailyRunRate,
            monthlyForecast,
            daysRemainingInMonth,
            monthToDateRevenue: Number(monthToDateRevenue.toFixed(2))
        },
        timeSeries,
        channels,
        payments,
        categories,
        branches: branchesOut,
        productsAbc: productsAbc.slice(0, 50),
        abcSummary,
        weekdayStats,
        heatmap,
        peakMoment,
        coupons,
        customers: {
            uniqueBuyers,
            totalRegisteredBuyers: custTotal,
            newCustomers,
            returningCustomers,
            newRevenue: Number(newRevenue.toFixed(2)),
            returningRevenue: Number(returningRevenue.toFixed(2)),
            repeatRate,
            avgLtv: custTotal > 0 ? Number((sumLifetimeSpent / custTotal).toFixed(2)) : 0,
            avgOrdersPerCustomer: custTotal > 0 ? Number((sumLifetimeOrders / custTotal).toFixed(2)) : 0,
            top20RevenueShare,
            rfmSegments,
            topCustomers: allCustRows.slice(0, 30),
            atRiskCustomers: atRiskCustomers.slice(0, 20)
        },
        bestSellerBanner,
        inventoryIntelligence: {
            gmroi,
            annualizedTurnover,
            criticalRestockCount,
            warningRestockCount,
            totalInventoryCostValue: Number(totalInventoryCostValue.toFixed(2)),
            restockItems: restockItems.slice(0, 60)
        },
        insights
    };
};

/**
 * Exporta un reporte ejecutivo completo de Business Intelligence en Excel (.xlsx) con múltiples hojas.
 */
export const exportAdvancedStatsToExcel = (stats: AdvancedStatsResponse, branchLabel: string = 'Global') => {
    const wb = XLSX.utils.book_new();
    const k = stats.kpis;
    const m = stats.meta;

    // 1. Hoja Resumen Ejecutivo
    const summaryRows = [
        { Indicador: 'Sede / Vista', Valor: branchLabel, Comparativa: `Rango: ${m.startDate} a ${m.endDate} (${m.daysCount} días)` },
        { Indicador: 'Venta Bruta (Antes de Descuentos) ($)', Valor: k.grossSales, Comparativa: '-' },
        { Indicador: 'Descuentos y Cupones ($)', Valor: k.discounts, Comparativa: `${k.discountRate}% sobre venta bruta` },
        { Indicador: 'Venta Neta Facturada ($)', Valor: k.revenue, Comparativa: `Previo: $${k.prevRevenue} (${k.revenueGrowth >= 0 ? '+' : ''}${k.revenueGrowth}%)` },
        { Indicador: 'Costo de Mercancía Vendida - COGS ($)', Valor: k.cogs, Comparativa: `Cobertura de costos: ${k.costCoveragePct}%` },
        { Indicador: 'Ganancia Bruta ($)', Valor: k.grossProfit, Comparativa: `Margen Bruto: ${k.grossMargin}%` },
        { Indicador: 'Comisiones Generadas ($)', Valor: k.commissions, Comparativa: '-' },
        { Indicador: 'Ganancia Operativa Neta ($)', Valor: k.operatingProfit, Comparativa: `Margen Operativo: ${k.operatingMargin}%` },
        { Indicador: 'Pedidos Completados', Valor: k.completedOrders, Comparativa: `Tasa de cierre: ${k.completionRate}%` },
        { Indicador: 'Pedidos Pendientes', Valor: k.pendingOrders, Comparativa: `$${k.pendingAmount} por cobrar/despachar` },
        { Indicador: 'Pedidos Cancelados', Valor: k.cancelledOrders, Comparativa: `$${k.cancelledAmount} (${k.cancellationRate}% cancelación)` },
        { Indicador: 'Ticket Promedio - AOV ($)', Valor: k.avgTicket, Comparativa: `Previo: $${k.prevAvgTicket} (${k.avgTicketGrowth >= 0 ? '+' : ''}${k.avgTicketGrowth}%)` },
        { Indicador: 'Unidades Vendidas', Valor: k.unitsSold, Comparativa: `${k.unitsPerOrder} unidades por ticket (UPT)` },
        { Indicador: 'Ritmo Diario (Run Rate) ($/día)', Valor: k.dailyRunRate, Comparativa: `Proyección cierre de mes: $${k.monthlyForecast}` },
        { Indicador: 'GMROI Inventario', Valor: stats.inventoryIntelligence.gmroi, Comparativa: `Rotación anualizada: ${stats.inventoryIntelligence.annualizedTurnover}x` }
    ];
    if (stats.treasury) {
        const tr = stats.treasury;
        summaryRows.push(
            { Indicador: 'Flujo Real de Caja ($)', Valor: tr.realCashFlowUsd, Comparativa: `Contado + Inicial: $${tr.cashAtSaleUsd} | Abonos: $${tr.collectionsUsd}` },
            { Indicador: 'Fiado Otorgado en Período ($)', Valor: tr.creditOriginatedUsd, Comparativa: `${tr.creditSharePct ?? 0}% sobre facturación neta` },
            { Indicador: 'Abonos Cobrados en Período ($)', Valor: tr.collectionsUsd, Comparativa: `${tr.collectionsCount ?? 0} cobro(s)` },
            { Indicador: 'Cartera por Cobrar Activa ($)', Valor: tr.receivableBalanceUsd, Comparativa: `${tr.openAccountsCount} cuenta(s) abierta(s)` },
            { Indicador: 'Cartera en Mora ($)', Valor: tr.overdueBalanceUsd, Comparativa: `${tr.defaultRatePct ?? 0}% de cartera (${tr.overdueCount} vencidas)` },
            { Indicador: 'Recuperación Histórica (%)', Valor: tr.historicalRecoveryPct ?? 0, Comparativa: tr.avgCollectionDays !== null && tr.avgCollectionDays !== undefined ? `Plazo real promedio: ${tr.avgCollectionDays} días` : 'Sin cuentas cerradas' }
        );
    }
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(summaryRows), 'Resumen KPI');

    // 2. Hoja Serie Temporal
    if (stats.timeSeries.length > 0) {
        const seriesRows = stats.timeSeries.map(pt => ({
            Fecha_Periodo: pt.label,
            Venta_Neta_USD: pt.sales,
            Periodo_Anterior_USD: pt.prevSales,
            Costo_USD: pt.cost,
            Ganancia_Bruta_USD: pt.profit,
            Ganancia_Operativa_USD: pt.operatingProfit,
            Descuentos_USD: pt.discounts,
            Pedidos: pt.orders,
            Unidades: pt.units,
            Ticket_Promedio_USD: pt.aov
        }));
        XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(seriesRows), 'Serie Temporal');
    }

    // 3. Hoja Productos ABC (Pareto)
    if (stats.productsAbc.length > 0) {
        const abcRows = stats.productsAbc.map((p, idx) => ({
            Ranking: idx + 1,
            Clase_ABC: p.abcClass,
            Codigo_SKU: p.code,
            Producto: p.name,
            Categoria: p.category,
            Unidades_Vendidas: p.qty,
            Facturacion_USD: p.revenue,
            Costo_Total_USD: p.cost,
            Ganancia_USD: p.profit,
            Margen_Pct: p.margin,
            Participacion_Pct: p.revenueShare,
            Pareto_Acumulado_Pct: p.cumulativeShare,
            Stock_Actual: p.currentStock,
            Velocidad_Diaria: p.dailyVelocity,
            Dias_Cobertura_DOH: p.daysOfStock ?? 'N/A'
        }));
        XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(abcRows), 'Productos ABC');
    }

    // 4. Hoja Rentabilidad por Categorías
    if (stats.categories.length > 0) {
        const catRows = stats.categories.map(c => ({
            Categoria: c.name,
            Unidades: c.units,
            Facturacion_USD: c.revenue,
            Costo_USD: c.cost,
            Ganancia_USD: c.profit,
            Margen_Pct: c.margin,
            Cuota_Ventas_Pct: c.share
        }));
        XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(catRows), 'Categorias P&L');
    }

    // 5. Hoja Canales y Métodos de Pago
    const channelAndPayRows = [
        ...stats.channels.map(ch => ({
            Tipo: 'Canal de Venta',
            Nombre: ch.name,
            Monto_USD: ch.revenue,
            Transacciones: ch.orders,
            Ticket_Promedio_USD: ch.aov,
            Participacion_Pct: ch.share
        })),
        ...stats.payments.map(pm => ({
            Tipo: 'Método de Pago',
            Nombre: pm.name,
            Monto_USD: pm.total,
            Transacciones: pm.count,
            Ticket_Promedio_USD: pm.count > 0 ? Number((pm.total / pm.count).toFixed(2)) : 0,
            Participacion_Pct: pm.share
        }))
    ];
    if (channelAndPayRows.length > 0) {
        XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(channelAndPayRows), 'Canales y Pagos');
    }

    // 6. Hoja Clientes VIP y RFM
    if (stats.customers.topCustomers.length > 0) {
        const custRows = stats.customers.topCustomers.map((c, idx) => ({
            Ranking: idx + 1,
            Cliente: c.name,
            Telefono: c.phone,
            Segmento_RFM: c.segment.toUpperCase(),
            Pedidos_Periodo: c.ordersInPeriod,
            Gasto_Periodo_USD: c.spentInPeriod,
            Pedidos_Historicos: c.lifetimeOrders,
            LTV_Historico_USD: c.lifetimeSpent,
            Ticket_Promedio_USD: c.avgTicket,
            Dias_Sin_Comprar: c.daysSinceLastOrder
        }));
        XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(custRows), 'Clientes RFM');
    }

    // 7. Hoja Plan de Reposición de Stock
    if (stats.inventoryIntelligence.restockItems.length > 0) {
        const restockRows = stats.inventoryIntelligence.restockItems.map(r => ({
            Urgencia: r.urgency === 'critical' ? 'CRÍTICO (≤7d)' : r.urgency === 'warning' ? 'ALERTA (≤15d)' : 'PREVENTIVO',
            Clase_ABC: r.abcClass,
            Codigo: r.code,
            Producto: r.title,
            Categoria: r.category,
            Stock_Actual: r.stock,
            Ventas_30d: r.sold30d,
            Velocidad_Diaria: r.dailyVelocity,
            Dias_Cobertura: r.daysOfStock ?? 0,
            Cantidad_Sugerida_Reponer: r.suggestedReorderQty,
            Inversion_Estimada_USD: r.estimatedReorderCost
        }));
        XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(restockRows), 'Reposicion Stock');
    }

    // 8. Hoja Cartera y Cobranza (solo si el plugin de créditos está activo)
    if (stats.treasury) {
        const tr = stats.treasury;
        const aoa: any[][] = [
            ['ANTIGÜEDAD DE CARTERA POR COBRAR', '', '', ''],
            ['Tramo', 'Cuentas', 'Monto_USD', 'Participacion_Pct'],
            ...(tr.agingBuckets || []).map(ab => [ab.label, ab.count, ab.amountUsd, ab.sharePct]),
            [],
            ['PRINCIPALES SALDOS POR COBRAR', '', '', '', '', '', ''],
            ['Cliente', 'Telefono', 'Cuentas_Abiertas', 'Dias_Max_Mora', 'Saldo_Vencido_USD', 'Saldo_Total_USD', 'Uso_Cupo_Pct'],
            ...(tr.topDebtors || []).map(d => [
                d.name,
                d.phone,
                d.openAccounts,
                d.maxDaysOverdue,
                d.overdueUsd,
                d.balanceUsd,
                d.utilizationPct !== null && d.utilizationPct !== undefined ? `${d.utilizationPct}%` : 'Sin límite'
            ])
        ];
        XLSX.utils.book_append_sheet(wb, XLSX.utils.aoa_to_sheet(aoa), 'Cartera y Cobranza');
    }

    const cleanBranch = branchLabel.replace(/[^a-zA-Z0-9_-]/g, '_');
    XLSX.writeFile(wb, `Reporte_BI_ARA_${cleanBranch}_${m.startDate}_a_${m.endDate}.xlsx`);
};
