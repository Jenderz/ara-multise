
import { API_URL } from '../config';
import { Product, Category, Order, Customer, StoreSettings, Coupon, StockMovement, Branch, StagnantStockResponse } from '../types';

const TIMEOUT_MS = 60000;

export interface PaginatedResponse<T> {
    data: T[];
    meta?: { totalRevenue?: number; totalCount?: number; };
    pagination: { total: number; page: number; limit: number; pages: number; };
}

// Helper para obtener la sede activa del almacenamiento local
const getActiveBranchId = () => {
    return localStorage.getItem('lyberate_branch_id') || '1';
};

// Helper para obtener el token de sesión de autenticación
const getAuthToken = () => {
    return localStorage.getItem('lyberate_auth_token') || '';
};

const fetchApi = async (action: string, method: 'GET' | 'POST' = 'GET', data?: any) => {
    const controller = new AbortController();
    const id = setTimeout(() => controller.abort(), TIMEOUT_MS);

    try {
        const authToken = getAuthToken();
        const headers: Record<string, string> = {
            'X-Branch-ID': getActiveBranchId(),
            'X-App-Token': 'AraEcom_v5_Secure', // Token para evitar bloqueos del WAF/Antivirus
            'Accept': 'application/json',
            // FIX BUG: Cache-Control reemplaza al &t=Date.now() como anti-caché.
            // Es el método correcto y estándar — no genera URLs únicas que disparan rate-limiting.
            'Cache-Control': 'no-store, no-cache',
            'Pragma': 'no-cache',
            ...(authToken ? {
                'Authorization': `Bearer ${authToken}`,
                'X-Admin-Token': authToken
            } : {})
        };

        if (!(data instanceof FormData)) {
            headers['Content-Type'] = 'application/json';
        }


        const options: RequestInit = {
            method,
            headers,
            cache: 'no-store',
            body: data ? (data instanceof FormData ? data : JSON.stringify(data)) : undefined,
            signal: controller.signal
        };

        // FIX SEGURIDAD: El cache-buster &t=Date.now() solo es necesario en mutaciones
        // POST (donde necesitamos datos frescos del servidor tras un write).
        // Aplicarlo en todas las GETs invalida el cache del servidor/CDN innecesariamente,
        // lo que multiplica la carga y puede activar límites de rate-limiting del hosting.
        const isMutation = method === 'POST';
        const url = isMutation
            ? `${API_URL}?action=${action}&t=${Date.now()}`
            : `${API_URL}?action=${action}`;
        const response = await fetch(url, options);

        clearTimeout(id);

        const text = await response.text();

        let json: any = null;
        let parseFailed = false;

        try {
            json = JSON.parse(text);
        } catch (e) {
            parseFailed = true;
            const firstBrace = text.indexOf('{');
            const lastBrace = text.lastIndexOf('}');
            if (firstBrace !== -1 && lastBrace !== -1) {
                try {
                    json = JSON.parse(text.substring(firstBrace, lastBrace + 1));
                    parseFailed = false;
                } catch (retryErr) {
                    parseFailed = true;
                }
            }
        }

        if (parseFailed) {
            console.error("Respuesta no válida del servidor (RAW):", text);
            if (!response.ok) throw new Error(`Server Error ${response.status}`);
            const isHtml = text.trim().toLowerCase().startsWith('<!doctype') || text.trim().toLowerCase().startsWith('<html');
            if (isHtml) {
                throw new Error("El servidor devolvió una página HTML en lugar de JSON. Verifique que Nginx tenga configurado correctamente el bloque FastCGI / PHP-FPM y que 'api.php' y 'lib/' existan en la raíz web.");
            }
            throw new Error("El servidor devolvió datos inválidos.");
        }

        if (!response.ok) {
            if (response.status === 402 || json?.error === 'STORE_SUSPENDED') {
                window.dispatchEvent(new CustomEvent('lyberate:suspended', {
                    detail: {
                        reason: json?.reason || 'Esta tienda se encuentra temporalmente suspendida.',
                        contact: json?.contact || ''
                    }
                }));
            }
            if (response.status === 401 && action !== 'login') {
                window.dispatchEvent(new Event('lyberate:unauthorized'));
            }
            const errorMsg = json?.error || json?.details || json?.message || `Server Error ${response.status}`;
            throw new Error(errorMsg);
        }

        if (json?.error) {
            const errorMsg = json.error + (json.details ? `: ${json.details}` : '');
            throw new Error(errorMsg);
        }

        return json;

    } catch (error: any) {
        clearTimeout(id);
        console.error(`API Error (${action}):`, error);
        throw error;
    }
};

export const api = {
    getServerTime: () => fetchApi('server_time'),
    login: (username: string, password: string) => fetchApi('login', 'POST', { username, password }),
    runMigration: () => fetchApi('migrate', 'POST'),
    getAllData: () => fetchApi('get_all'),
    getSettings: () => fetchApi('get_settings'),

    getProducts: (page = 1, limit = 100, search = '', category = '', fresh = false) =>
        fetchApi(`get_products&page=${page}&limit=${limit}&search=${encodeURIComponent(search)}&category=${encodeURIComponent(category)}${fresh ? `&_=${Date.now()}` : ''}`),

    getProduct: (id: string) =>
        fetchApi(`get_product&id=${encodeURIComponent(id)}`),

    bulkUpdatePrices: (updates: Array<{ id: string; price: number; salePrice?: number; variants?: Array<{ id: string; price: number; salePrice?: number }> }>) =>
        fetchApi('bulk_update_prices', 'POST', { updates }),

    getOrders: (filters: any) => {
        let qs = `get_orders&page=${filters.page || 1}&limit=${filters.limit || 50}`;
        if (filters.startDate) qs += `&startDate=${filters.startDate}`;
        if (filters.endDate) qs += `&endDate=${filters.endDate}`;
        if (filters.method) qs += `&method=${filters.method}`;
        if (filters.seller) qs += `&seller=${filters.seller}`;
        if (filters.status) qs += `&status=${filters.status}`;
        if (filters.search) qs += `&search=${encodeURIComponent(filters.search)}`;
        return fetchApi(qs);
    },

    getCustomers: (page = 1, limit = 50, search = '', fresh = false) =>
        fetchApi(`get_customers&page=${page}&limit=${limit}&search=${encodeURIComponent(search)}${fresh ? `&_=${Date.now()}` : ''}`),

    saveProduct: (p: Product, userId?: string, userName?: string) =>
        fetchApi('save_product', 'POST', { ...p, userId, userName }),

    deleteProduct: (id: string, imgs: string[] = []) => fetchApi('delete_product', 'POST', { id, images: imgs }),

    saveCategory: (c: Category) => fetchApi('save_category', 'POST', c),
    deleteCategory: (id: string) => fetchApi('delete_category', 'POST', { id }),

    saveOrder: (o: Order, stock = false) => fetchApi('save_order', 'POST', { ...o, processStock: stock }),
    deleteOrder: (id: string) => fetchApi('delete_order', 'POST', { id }),

    saveCustomer: (c: Customer) => fetchApi('save_customer', 'POST', c),
    deleteCustomer: (phone: string) => fetchApi('delete_customer', 'POST', { phone }),

    saveSettings: (s: StoreSettings) => fetchApi('save_settings', 'POST', s),

    saveCoupon: (c: Coupon) => fetchApi('save_coupon', 'POST', c),
    deleteCoupon: (code: string) => fetchApi('delete_coupon', 'POST', { code }),

    saveBranch: (b: Partial<Branch>) => fetchApi('save_branch', 'POST', b),
    deleteBranch: (id: number) => fetchApi('delete_branch', 'POST', { id }),

    saveSubscription: (sub: any) => fetchApi('subscribe_push', 'POST', sub),
    syncPushActivity: (data: { endpoint: string; cart?: any[]; userName?: string }) => fetchApi('sync_push_activity', 'POST', data),
    testPush: (endpoint?: string) => fetchApi('test_push', 'POST', { endpoint }),
    sendCustomPush: (data: { title?: string; body: string; url?: string; branchId?: number }) => fetchApi('send_custom_push', 'POST', data),
    getPushStats: () => fetchApi('get_push_stats'),
    resetDatabase: (opts: string[]) => fetchApi('reset_database', 'POST', { options: opts }),

    getTransactions: (filters: any) => api.getOrders({ ...filters, limit: 1000 }).then(res => res?.data || []),
    getProductHistory: (pid: string) => fetchApi(`get_product_history&product_id=${encodeURIComponent(pid)}`),

    getMovements: (page = 1, limit = 50, productId = '', type = '', search = '', branchId: number | string = '') => {
        const params = new URLSearchParams({
            page: page.toString(),
            limit: limit.toString(),
            ...(productId && { product_id: productId }),
            ...(type && type !== 'all' && { type }),
            ...(search && { search }),
            ...(branchId && branchId !== 'all' && { branch_id: branchId.toString() })
        });
        return fetchApi(`get_movements&${params.toString()}`);
    },

    getStagnantStock: (days: number = 30, branchId?: number | string): Promise<StagnantStockResponse> => {
        const params = new URLSearchParams({ days: days.toString() });
        if (branchId !== undefined && branchId !== 'all') {
            params.append('branch_id', branchId.toString());
        }
        return fetchApi(`get_stagnant_stock&${params.toString()}`);
    },

    getAdvancedStats: (filters: {
        range?: 'today' | '7d' | '30d' | '90d' | 'year' | 'all' | 'custom';
        startDate?: string;
        endDate?: string;
        seller?: string;
        channel?: 'all' | 'pos' | 'delivery' | 'pickup';
        branchId?: number;
    } = {}) => {
        const params = new URLSearchParams();
        if (filters.range) params.append('range', filters.range);
        if (filters.startDate) params.append('startDate', filters.startDate);
        if (filters.endDate) params.append('endDate', filters.endDate);
        if (filters.seller && filters.seller !== 'all') params.append('seller', filters.seller);
        if (filters.channel && filters.channel !== 'all') params.append('channel', filters.channel);
        if (filters.branchId !== undefined) params.append('branch_id', String(filters.branchId));
        return fetchApi(`get_advanced_stats&${params.toString()}`);
    },

    updateProductOffer: (id: string, salePrice: number) =>
        fetchApi('update_product_offer', 'POST', { id, salePrice }),

    adjustStock: (pid: string, uid: string, uname: string, type: string, amt: number, ref: string, targetBranchId?: number) =>
        fetchApi('adjust_stock', 'POST', { productId: pid, userId: uid, userName: uname, type, amount: amt, reference: ref, targetBranchId }),

    getStockBreakdown: (pid: string) => fetchApi(`get_stock_breakdown&product_id=${encodeURIComponent(pid)}`),

    getInventoryAudit: (repair = false) => fetchApi(repair ? 'get_inventory_audit&repair=1' : 'get_inventory_audit'),

    acknowledgeAuditOrder: (orderIds: string[]) => fetchApi('acknowledge_audit_order', 'POST', { orderIds }),

    transferStock: (pid: string, fromBranch: number, toBranch: number, amount: number, uid: string, uname: string, variantSku?: string, variantName?: string) =>
        fetchApi('transfer_stock', 'POST', {
            productId: pid,
            fromBranchId: fromBranch,
            toBranchId: toBranch,
            amount,
            userId: uid,
            userName: uname,
            variantSku,
            variantName
        }),

    uploadImage: async (file: File) => {
        // Convertir archivo a Base64 para subida sigilosa (evita bloqueos de antivirus)
        const base64 = await new Promise<string>((resolve) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result as string);
            reader.readAsDataURL(file);
        });

        const res = await fetchApi('upload_image_stealth', 'POST', {
            base64,
            name: file.name
        });
        return res.url;
    },

    uploadPWAScreenshot: async (base64: string, fileName: string) => {
        return fetchApi('upload_pwa_screenshot', 'POST', { base64, fileName });
    },

    updatePWAIcon: async (base64: string) => {
        return fetchApi('update_pwa_icon', 'POST', { base64 });
    },

    // --- NUEVO: IMPORTACIÓN MASIVA ---
    importBatch: (type: 'products' | 'orders' | 'customers' | 'categories' | 'credit_accounts' | 'credit_installments' | 'credit_ledger', items: any[]) =>
        fetchApi('batch_write', 'POST', { type, items }),

    // --- LOGS V2 (SQL) ---
    getLogs: (page = 1, limit = 50, search = '', userId = '') =>
        fetchApi(`get_logs&page=${page}&limit=${limit}&search=${encodeURIComponent(search)}&user_id=${userId}`),

    logActivity: (userId: string, userName: string, userRole: string, action: string, details: any) =>
        fetchApi('log_activity', 'POST', { userId, userName, userRole, action, details }),

    clearLogs: () => fetchApi('clear_logs', 'POST'),

    // --- MÓDULO CRM WHATSAPP + AGENTE IA ---
    crmGetState: async () => {
        const res = await fetchApi('crm_get_state');
        if (res?.settings?.crm_tier) {
            try { sessionStorage.setItem('ara_crm_tier', res.settings.crm_tier); } catch {}
        }
        return res;
    },
    crmGetQr: () => fetchApi('crm_get_qr'),
    crmRestartInstance: () => fetchApi('crm_restart_instance', 'POST', {}),
    crmLogoutInstance: () => fetchApi('crm_logout_instance', 'POST', {}),
    crmGetConversations: (filter = 'all', search = '', limit = 50) =>
        fetchApi(`crm_get_conversations&filter=${encodeURIComponent(filter)}&search=${encodeURIComponent(search)}&limit=${limit}`),
    crmGetMessages: (conversationId: string, since = 0) =>
        fetchApi(`crm_get_messages&conversation_id=${encodeURIComponent(conversationId)}&since=${since}`),
    crmOpenOrCreateChat: (phone: string, name = '') =>
        fetchApi('crm_open_or_create_chat', 'POST', { phone, name }),
    crmSendMessage: (payload: { conversation_id: string; text?: string; image_base64?: string; related_order_id?: string }) =>
        fetchApi('crm_send_message', 'POST', payload),
    crmSendOrderBudget: (orderId: string, imageBase64?: string, caption?: string) =>
        fetchApi('crm_send_order_budget', 'POST', { order_id: orderId, image_base64: imageBase64 || '', caption: caption || '' }),
    crmUpdateConversation: (payload: { conversation_id: string; status?: string; resume_bot?: boolean; silence_minutes?: number; use_default_silence?: boolean; crm_profile_json?: string; clear_draft?: boolean }) =>
        fetchApi('crm_update_conversation', 'POST', payload),
    crmReviewCapture: (payload: { capture_id: string; decision: 'approved_by_human' | 'rejected_by_human'; order_id?: string; credit_id?: string; conversation_id?: string }) =>
        fetchApi('crm_review_capture', 'POST', payload),
    crmSaveSettings: (payload: Record<string, any>) =>
        fetchApi('crm_save_settings', 'POST', payload),
    crmTestNotify: (payload: { template_key: string; target_phone?: string; notify_config?: Record<string, any> }) =>
        fetchApi('crm_test_notify', 'POST', payload),
    crmGetInsights: () => fetchApi('crm_get_insights'),
    crmSaveWaitlist: (payload: { product_id: string; customer_phone: string; variant_id?: string }) =>
        fetchApi('crm_save_waitlist', 'POST', payload),
    crmDeleteWaitlist: (id: string) =>
        fetchApi('crm_delete_waitlist', 'POST', { id }),
    crmSandboxChat: (payload: {
        message: string;
        history?: Array<{ sender: string; content: string }>;
        custom_instructions?: string;
        notify_config?: {
            advisor_alias?: string;
            chat_tone?: string;
            business_rubric?: string;
            shipping_summary?: string;
            payment_instructions?: string;
        };
    }) => fetchApi('crm_sandbox_chat', 'POST', payload),
    crmPreviewCampaignSegment: (segment_type: string, segment_filter: Record<string, any> = {}) =>
        fetchApi('crm_preview_campaign_segment', 'POST', { segment_type, segment_filter }),
    crmGetCampaigns: () => fetchApi('crm_get_campaigns'),
    crmCreateCampaign: (payload: {
        name: string;
        segment_type: string;
        segment_filter?: Record<string, any>;
        message_template: string;
        media_url?: string;
        coupon_code?: string;
        start_now?: boolean;
    }) => fetchApi('crm_create_campaign', 'POST', payload),
    crmToggleCampaign: (campaign_id: string, status: 'running' | 'paused' | 'cancelled') =>
        fetchApi('crm_toggle_campaign', 'POST', { campaign_id, status }),
    crmDeleteCampaign: (campaign_id: string) =>
        fetchApi('crm_delete_campaign', 'POST', { campaign_id }),

    // --- PLUGIN CUENTAS POR COBRAR / FIADOS VE ---
    creditsGetSummary: (filter = 'debtors', search = '', branchId?: number) => {
        const bq = branchId !== undefined ? `&branch_id=${branchId}` : '';
        return fetchApi(`credits_get_summary&filter=${encodeURIComponent(filter)}&search=${encodeURIComponent(search)}${bq}`);
    },
    creditsGetCustomerLedger: (phone: string) =>
        fetchApi(`credits_get_customer_ledger&phone=${encodeURIComponent(phone)}`),
    creditsCreateManual: (payload: Record<string, any>) =>
        fetchApi('credits_create_manual', 'POST', payload),
    creditsRecordPayment: (payload: Record<string, any>) =>
        fetchApi('credits_record_payment', 'POST', payload),
    creditsAddWallet: (payload: Record<string, any>) =>
        fetchApi('credits_add_wallet', 'POST', payload),
    creditsReverseEntry: (payload: { entry_id?: string; receipt_code?: string; reason: string }) =>
        fetchApi('credits_reverse_entry', 'POST', payload),
    creditsSaveProfile: (payload: Record<string, any>) =>
        fetchApi('credits_save_profile', 'POST', payload),
    creditsToggleAccountRemind: (credit_id: string, auto_remind: boolean) =>
        fetchApi('credits_toggle_account_remind', 'POST', { credit_id, auto_remind }),
    creditsGetCollections: (startDate: string, endDate: string, branchId?: number, method = 'all') => {
        const bq = branchId !== undefined ? `&branch_id=${branchId}` : '';
        return fetchApi(`credits_get_collections&startDate=${encodeURIComponent(startDate)}&endDate=${encodeURIComponent(endDate)}&method=${encodeURIComponent(method)}${bq}`);
    },
    creditsGetPendingCaptures: () =>
        fetchApi('credits_get_pending_captures'),
    creditsSendReminder: (payload: { customer_phone: string; credit_id?: string; send_via_crm?: boolean }) =>
        fetchApi('credits_send_reminder', 'POST', payload),
    creditsGeneratePng: (type: 'statement' | 'receipt', target: string) =>
        fetchApi('credits_generate_png', 'POST', { type, target }),
    creditsGetReceipt: (receiptCode: string) =>
        fetchApi(`credits_get_receipt&receipt_code=${encodeURIComponent(receiptCode)}`),
    creditsSaveConfig: (payload: Record<string, any>) =>
        fetchApi('credits_save_config', 'POST', payload),
};
