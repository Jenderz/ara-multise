
import React, { createContext, useContext, useState, useEffect, ReactNode } from 'react';
import { CartItem, Order, Customer, Coupon, Product, CreditPlanInput } from '../types';
import { api } from '../services/api';
import { useAuth } from './AuthContext';
import { useSettings } from './SettingsContext';
import { DEFAULT_IMAGE } from '../config';
import { updateAppBadge } from '../utils/nativePwa';
import { now } from '../utils/serverClock';
import { extractCedula } from '../utils/customerUtils';

export interface CreateOrderResult {
    orderId: string;
    hasSnapshot: boolean;
    date: number;
    crmAutoSent: boolean;
    credit?: {
        payment_status?: string;
        credit_account_id?: string | null;
        credit_code?: string;
        cash_paid_usd?: number;
        credit_amount_usd?: number;
    } | null;
}

interface CartContextType {
    cart: CartItem[];
    orders: Order[];
    setOrders: (o: Order[]) => void;
    customers: Customer[];
    setCustomers: (c: Customer[]) => void;
    coupons: Coupon[];
    setCoupons: (c: Coupon[]) => void;
    wishlist: string[];
    setWishlist: (w: string[]) => void;
    clearWishlist: () => void;

    addToCart: (product: Product, selectedOptions: Record<string, string>, quantity: number) => void;
    removeFromCart: (cartId: string) => void;
    updateCartQuantity: (cartId: string, delta: number) => void;
    clearCart: () => void;

    createOrder: (customerName: string, customerPhone: string, customerAddress: string, items?: CartItem[], total?: number, paymentMethod?: string, status?: 'pending' | 'completed' | 'cancelled', discount?: number, deliveryMethod?: 'delivery' | 'pickup' | 'pos', pickupBranchId?: number, sellerId?: string, sellerName?: string, sellerCommission?: number, commissionRate?: number, couponCode?: string, advisorId?: string, advisorName?: string, advisorCommission?: number, advisorRate?: number, customerCedula?: string, creditOptions?: { creditPlan?: CreditPlanInput; walletUsedUsd?: number }) => Promise<CreateOrderResult>;
    updateOrder: (order: Order, processStock?: boolean) => Promise<void>;
    deleteOrder: (id: string) => Promise<void>;

    updateCustomer: (customer: Customer) => Promise<void>;
    deleteCustomer: (phone: string) => Promise<void>;

    addCoupon: (coupon: Coupon) => Promise<void>;
    toggleCoupon: (code: string) => Promise<void>;
    deleteCoupon: (code: string) => Promise<void>;

    toggleWishlist: (productId: string) => void;

    isCartOpen: boolean;
    setIsCartOpen: (isOpen: boolean) => void;
    isSearchOpen: boolean;
    setIsSearchOpen: (isOpen: boolean) => void;
}

const CartContext = createContext<CartContextType | undefined>(undefined);
const OFFLINE_DATA_KEY = 'lyberate_api_offline_cache';

export const CartProvider: React.FC<{ children: ReactNode }> = ({ children }) => {
    const { currentUser, logActivity } = useAuth();
    const { settings } = useSettings();

    const [cart, setCart] = useState<CartItem[]>(() => {
        try {
            const saved = localStorage.getItem('lyberate_cart');
            return saved ? JSON.parse(saved) : [];
        } catch { return []; }
    });

    const [orders, setOrders] = useState<Order[]>([]);
    const [customers, setCustomers] = useState<Customer[]>([]);
    const [coupons, setCoupons] = useState<Coupon[]>([]);
    const [wishlist, setWishlist] = useState<string[]>(() => {
        try {
            const saved = localStorage.getItem('lyberate_wishlist');
            return saved ? JSON.parse(saved) : [];
        } catch { return []; }
    });

    const [isCartOpen, setIsCartOpen] = useState(false);
    const [isSearchOpen, setIsSearchOpen] = useState(false);

    useEffect(() => {
        localStorage.setItem('lyberate_cart', JSON.stringify(cart));
        const totalItems = cart.reduce((acc, item) => acc + item.quantity, 0);
        updateAppBadge(totalItems).catch(() => {});

        // Sincronizar estado del carrito en segundo plano para la automatización de Carrito Abandonado
        const pushEndpoint = localStorage.getItem('ara_push_endpoint');
        if (pushEndpoint) {
            const timer = setTimeout(() => {
                api.syncPushActivity({
                    endpoint: pushEndpoint,
                    cart: cart.map(i => ({
                        productId: i.productId,
                        productTitle: i.productTitle,
                        price: i.price,
                        quantity: i.quantity,
                        image: i.image
                    }))
                }).catch(() => {});
            }, 3000);
            return () => clearTimeout(timer);
        }
    }, [cart]);
    useEffect(() => localStorage.setItem('lyberate_wishlist', JSON.stringify(wishlist)), [wishlist]);

    const updateLocalCache = (key: 'orders' | 'customers', data: any[]) => {
        try {
            const cache = localStorage.getItem(OFFLINE_DATA_KEY);
            if (cache) {
                const parsed = JSON.parse(cache);
                parsed[key] = data;
                localStorage.setItem(OFFLINE_DATA_KEY, JSON.stringify(parsed));
            }
        } catch (e) { console.warn("Cache update failed", e); }
    };

    const addToCart = (product: Product, selectedOptions: Record<string, string>, quantity: number) => {
        const matchingVariant = product.variants.find(v =>
            Object.entries(selectedOptions).every(([k, val]) => v.selections[k] === val)
        );
        const finalPrice = matchingVariant ? matchingVariant.price : (product.salePrice && product.salePrice > 0 ? product.salePrice : product.price);
        const cartId = `${product.id}-${JSON.stringify(selectedOptions)}`;
        const itemImage = matchingVariant?.image || product.images[0] || DEFAULT_IMAGE;

        setCart(prev => {
            const existing = prev.find(item => item.cartId === cartId);
            if (existing) {
                return prev.map(item => item.cartId === cartId ? { ...item, quantity: item.quantity + quantity } : item);
            }
            return [...prev, {
                cartId, productId: product.id, productTitle: product.title,
                variantSku: matchingVariant?.sku || product.code,
                variantId: matchingVariant?.id,
                price: finalPrice, image: itemImage, selectedOptions, quantity
            }];
        });
        setIsCartOpen(true);
    };

    const removeFromCart = (cartId: string) => setCart(prev => prev.filter(item => item.cartId !== cartId));
    const updateCartQuantity = (cartId: string, delta: number) => {
        setCart(prev => prev.map(item => item.cartId === cartId ? { ...item, quantity: Math.max(1, item.quantity + delta) } : item));
    };
    const clearCart = () => {
        setCart([]);
        const pushEndpoint = localStorage.getItem('ara_push_endpoint');
        if (pushEndpoint) {
            api.syncPushActivity({ endpoint: pushEndpoint, cart: [] }).catch(() => {});
        }
    };
    const toggleWishlist = (productId: string) => setWishlist(prev => prev.includes(productId) ? prev.filter(id => id !== productId) : [...prev, productId]);
    const clearWishlist = () => setWishlist([]);

    const createOrder = async (
        customerName: string,
        customerPhone: string,
        customerAddress: string,
        items?: CartItem[],
        total?: number,
        paymentMethod?: string,
        status: 'pending' | 'completed' | 'cancelled' = 'pending',
        discount?: number,
        deliveryMethod?: 'delivery' | 'pickup' | 'pos',
        pickupBranchId?: number,
        sellerId?: string,
        sellerName?: string,
        sellerCommission?: number,
        commissionRate?: number,
        couponCode?: string,
        advisorId?: string,
        advisorName?: string,
        advisorCommission?: number,
        advisorRate?: number,
        customerCedula?: string,
        creditOptions?: { creditPlan?: CreditPlanInput; walletUsedUsd?: number }
    ): Promise<CreateOrderResult> => {
        const finalItems = items && items.length > 0 ? items : [...cart];

        // Calcular subtotal real (usando originalPrice si hubo descuento individual en el item)
        const subtotalCalc = finalItems.reduce((sum, item) => sum + ((item.originalPrice !== undefined && item.originalPrice > item.price ? item.originalPrice : item.price) * (item.quantity || 1)), 0);
        
        let orderTotal: number;
        let orderDiscount: number;

        if (total !== undefined && discount !== undefined) {
            orderTotal = total;
            orderDiscount = discount;
        } else if (total !== undefined) {
            orderTotal = total;
            orderDiscount = Math.max(0, subtotalCalc - orderTotal);
        } else if (discount !== undefined) {
            orderDiscount = discount;
            orderTotal = Math.max(0, subtotalCalc - orderDiscount);
        } else {
            orderTotal = subtotalCalc;
            orderDiscount = 0;
        }

        // La caja / cuenta que factura se toma automáticamente de la sesión activa en el POS
        const isPOSOrder = deliveryMethod === 'pos';
        const activeSellerId = isPOSOrder 
            ? (currentUser ? currentUser.id : (sellerId || 'web-client')) 
            : (sellerId || 'web-client');
        const activeSellerName = isPOSOrder 
            ? (currentUser ? currentUser.name : (sellerName || 'Tienda Online')) 
            : (sellerName || 'Tienda Online');
        
        // Asesor de venta de piso (opcional) y cálculo de su comisión
        const activeAdvisorId = advisorId || undefined;
        let activeAdvisorName = advisorName || undefined;
        if (activeAdvisorId && !activeAdvisorName) {
            const foundAdv = (settings?.salesAdvisors || []).find((a: any) => a.id === activeAdvisorId);
            activeAdvisorName = foundAdv?.name;
        }
        const activeAdvisorRate = advisorRate !== undefined 
            ? advisorRate 
            : (activeAdvisorId ? ((settings?.salesAdvisors || []).find((a: any) => a.id === activeAdvisorId)?.commissionRate || 0) : 0);
        const activeAdvisorCommission = advisorCommission !== undefined 
            ? advisorCommission 
            : (activeAdvisorRate > 0 ? (orderTotal * (activeAdvisorRate / 100)) : 0);

        // Comisión de la cuenta de caja/vendedor si aplica
        let finalRate = commissionRate;
        if (finalRate === undefined) {
            const foundUser = (settings?.users || []).find((u: any) => u.id === activeSellerId);
            finalRate = foundUser?.commissionRate ?? 0;
        }

        let finalCommission = sellerCommission;
        if (finalCommission === undefined) {
            finalCommission = finalRate > 0 ? (orderTotal * (finalRate / 100)) : 0;
        }

        const finalPaymentMethod = paymentMethod || 'Por Definir';

        // Lógica de Sede:
        // - Si es Pickup, usamos la sede seleccionada.
        // - Si es Delivery (o no definido), usamos 0 (Global) para que aparezca en todas las sedes con permisos.
        // - Si es un pedido creado desde el POS (sin deliveryMethod explícito), mantiene el comportamiento actual (localStorage).
        let activeBranchId = parseInt(localStorage.getItem('lyberate_branch_id') || '1');

        if ((deliveryMethod === 'pickup' || deliveryMethod === 'pos') && pickupBranchId) {
            activeBranchId = pickupBranchId;
        } else if (deliveryMethod === 'delivery') {
            activeBranchId = 0; // Global
        }

        const newOrder: Order = {
            id: Math.random().toString(36).substr(2, 9).toUpperCase(),
            branchId: activeBranchId,
            customerName, customerPhone, customerAddress,
            items: finalItems,
            subtotal: subtotalCalc,
            discount: orderDiscount,
            total: orderTotal,
            status: status,
            date: now(),
            paymentMethod: finalPaymentMethod,
            sellerId: activeSellerId,
            sellerName: activeSellerName,
            sellerCommission: finalCommission,
            commissionRate: finalRate,
            advisorId: activeAdvisorId,
            advisorName: activeAdvisorName,
            advisorCommission: activeAdvisorCommission,
            advisorRate: activeAdvisorRate,
            deliveryMethod,
            pickupBranchId,
            couponCode: couponCode || undefined
        };

        setOrders(prev => {
            const newState = [newOrder, ...prev];
            updateLocalCache('orders', newState);
            return newState;
        });

        try {
            logActivity('sale', `Creó pedido #${newOrder.id} ($${orderTotal.toFixed(2)})`);
        } catch (e) { }

        // Await order persistence to ensure data reaches server before any potential reload
        let hasSnapshot = false;
        let crmAutoSent = false;
        let orderDate = newOrder.date;
        let creditResult: CreateOrderResult['credit'] = null;
        try {
            const pushEndpoint = localStorage.getItem('ara_push_endpoint');
            const orderPayload: any = {
                ...newOrder,
                ...(customerCedula ? { customerCedula } : {}),
                ...(creditOptions?.creditPlan ? { creditPlan: creditOptions.creditPlan } : {}),
                ...(creditOptions?.walletUsedUsd ? { walletUsedUsd: creditOptions.walletUsedUsd } : {}),
                ...(pushEndpoint && { pushEndpoint })
            };
            const saveRes: any = await api.saveOrder(orderPayload, true);
            crmAutoSent = Boolean(saveRes?.crm_auto_sent);
            creditResult = saveRes?.credit || null;
            if (saveRes?.date || creditResult) {
                if (saveRes?.date) orderDate = Number(saveRes.date);
                setOrders(prev => {
                    const newState = prev.map(o => o.id === newOrder.id ? {
                        ...o,
                        date: orderDate,
                        ...(creditResult ? {
                            paymentStatus: creditResult.payment_status as Order['paymentStatus'],
                            creditAccountId: creditResult.credit_account_id || undefined,
                            cashPaidUsd: Number(creditResult.cash_paid_usd ?? 0),
                            creditAmountUsd: Number(creditResult.credit_amount_usd ?? 0),
                        } : {})
                    } : o);
                    updateLocalCache('orders', newState);
                    return newState;
                });
            }
            if (creditResult) {
                window.dispatchEvent(new CustomEvent('ara:credits_updated', { detail: creditResult }));
            }
            if (saveRes?.stockAfter && typeof saveRes.stockAfter === 'object' && Object.keys(saveRes.stockAfter).length > 0) {
                hasSnapshot = true;
                window.dispatchEvent(new CustomEvent('lyberate:stock_snapshot', {
                    detail: { stockAfter: saveRes.stockAfter }
                }));
            }
        } catch (saveError) {
            // Si el servidor rechaza la orden (concurrencia, falta de stock, etc.), revertir del estado local
            setOrders(prev => {
                const reverted = prev.filter(o => o.id !== newOrder.id);
                updateLocalCache('orders', reverted);
                return reverted;
            });
            throw saveError;
        }

        const safePhone = customerPhone.replace(/\s/g, '').trim();
        const resolvedCedula = (customerCedula || '').trim() || extractCedula(undefined, customerAddress);
        setCustomers(prev => {
            const existingIndex = prev.findIndex(c => c.phone.replace(/\s/g, '') === safePhone);
            let newState: Customer[];
            if (existingIndex >= 0) {
                const existing = prev[existingIndex];
                const finalCedula = resolvedCedula || existing.cedula || '';
                const usedWallet = Number(creditOptions?.walletUsedUsd || creditOptions?.creditPlan?.walletUsedUsd || 0);
                const newCreditBal = Number(creditResult?.credit_amount_usd || 0);
                const updatedCustomer: Customer = { 
                    ...existing, 
                    name: customerName, 
                    cedula: finalCedula,
                    address: customerAddress, 
                    totalSpent: (Number(existing.totalSpent) || 0) + orderTotal, 
                    orderCount: (Number(existing.orderCount) || 0) + 1, 
                    lastOrderDate: orderDate, 
                    orderIds: [newOrder.id, ...(existing.orderIds || [])],
                    ...(usedWallet > 0 ? { walletBalanceUsd: Math.max(0, Number(existing.walletBalanceUsd || 0) - usedWallet) } : {}),
                    ...(newCreditBal > 0 ? { creditBalanceUsd: Number((Number(existing.creditBalanceUsd || 0) + newCreditBal).toFixed(2)) } : {}),
                };
                newState = [...prev];
                newState[existingIndex] = updatedCustomer;
                api.saveCustomer(updatedCustomer).catch(console.error);
            } else {
                const newCustomer: Customer = { 
                    phone: customerPhone, 
                    name: customerName, 
                    cedula: resolvedCedula,
                    address: customerAddress, 
                    totalSpent: orderTotal, 
                    orderCount: 1, 
                    lastOrderDate: orderDate, 
                    orderIds: [newOrder.id],
                    ...(Number(creditResult?.credit_amount_usd || 0) > 0 ? { creditBalanceUsd: Number(creditResult?.credit_amount_usd || 0) } : {}),
                };
                api.saveCustomer(newCustomer).catch(console.error);
                newState = [newCustomer, ...prev];
            }
            updateLocalCache('customers', newState);
            return newState;
        });

        // Retornamos el identificador de la orden y la fecha confirmada por el servidor
        return {
            orderId: newOrder.id,
            hasSnapshot,
            date: orderDate,
            crmAutoSent,
            credit: creditResult
        };
    };

    const updateOrder = async (updatedOrder: Order, processStock = false): Promise<void> => {
        // --- AUDITORÍA DE CAMBIOS ---
        const oldOrder = orders.find(o => o.id === updatedOrder.id);
        if (oldOrder) {
            const changes: string[] = [];

            // Detectar cambios clave
            if (oldOrder.status !== updatedOrder.status) {
                changes.push(`Estado: ${oldOrder.status} -> ${updatedOrder.status}`);
            }
            if (oldOrder.total !== updatedOrder.total) {
                changes.push(`Total: $${oldOrder.total} -> $${updatedOrder.total}`);
            }
            if (oldOrder.paymentMethod !== updatedOrder.paymentMethod) {
                changes.push(`Pago: ${oldOrder.paymentMethod} -> ${updatedOrder.paymentMethod}`);
            }
            if (JSON.stringify(oldOrder.items) !== JSON.stringify(updatedOrder.items)) {
                changes.push(`Items modificados (${updatedOrder.items.length} items)`);
            }

            const details = changes.length > 0 ? changes.join('. ') : 'Actualización general de datos';
            try {
                logActivity('other', `Editó Pedido #${updatedOrder.id.slice(0, 8)}. ${details}`);
            } catch (e) { }
        }

        setOrders(prev => {
            const newState = prev.map(o => o.id === updatedOrder.id ? updatedOrder : o);
            updateLocalCache('orders', newState);
            return newState;
        });
        const saveRes: any = await api.saveOrder(updatedOrder, processStock);
        if (saveRes?.stockAfter && typeof saveRes.stockAfter === 'object') {
            window.dispatchEvent(new CustomEvent('lyberate:stock_snapshot', {
                detail: { stockAfter: saveRes.stockAfter }
            }));
        }
    };

    const deleteOrder = async (id: string): Promise<void> => {
        const deletedIdx = orders.findIndex(o => o.id === id);
        const deletedOrder = deletedIdx !== -1 ? orders[deletedIdx] : undefined;

        setOrders(prev => {
            const newState = prev.filter(o => o.id !== id);
            updateLocalCache('orders', newState);
            return newState;
        });

        try {
            await api.deleteOrder(id);
            try {
                logActivity('other', `Eliminó Pedido #${id.slice(0, 8)}`);
            } catch (e) { }
        } catch (error) {
            if (deletedOrder) {
                setOrders(prev => {
                    if (prev.some(o => o.id === deletedOrder.id)) return prev;
                    const next = [...prev];
                    const insertAt = deletedIdx >= 0 && deletedIdx <= next.length ? deletedIdx : 0;
                    next.splice(insertAt, 0, deletedOrder);
                    updateLocalCache('orders', next);
                    return next;
                });
            }
            console.error('Error al eliminar pedido:', error);
            throw error;
        }
    };

    const updateCustomer = async (customer: Customer) => {
        setCustomers(prev => {
            const exists = prev.some(c => c.phone === customer.phone);
            let newState: Customer[];
            if (exists) {
                newState = prev.map(c => c.phone === customer.phone ? customer : c);
            } else {
                newState = [customer, ...prev];
            }
            updateLocalCache('customers', newState);
            return newState;
        });
        try {
            logActivity('other', `Actualizó datos del cliente: ${customer.name}`);
        } catch (e) { }
        await api.saveCustomer(customer);
    };

    const deleteCustomer = async (phone: string): Promise<void> => {
        const deletedIdx = customers.findIndex(c => c.phone === phone);
        const deletedCust = deletedIdx !== -1 ? customers[deletedIdx] : undefined;

        setCustomers(prev => {
            const newState = prev.filter(c => c.phone !== phone);
            updateLocalCache('customers', newState);
            return newState;
        });

        try {
            await api.deleteCustomer(phone);
        } catch (error) {
            if (deletedCust) {
                setCustomers(prev => {
                    if (prev.some(c => c.phone === deletedCust.phone)) return prev;
                    const next = [...prev];
                    const insertAt = deletedIdx >= 0 && deletedIdx <= next.length ? deletedIdx : 0;
                    next.splice(insertAt, 0, deletedCust);
                    updateLocalCache('customers', next);
                    return next;
                });
            }
            console.error('Error al eliminar cliente:', error);
            throw error;
        }
    };

    const addCoupon = async (coupon: Coupon): Promise<void> => {
        const cleanCoupon: Coupon = {
            code: coupon.code.toUpperCase().replace(/\s/g, ''),
            discountType: coupon.discountType || 'percentage',
            value: Number(coupon.value) || 0,
            active: coupon.active !== undefined ? Boolean(coupon.active) : true
        };
        setCoupons(prev => [...prev.filter(c => c.code !== cleanCoupon.code), cleanCoupon]);
        try {
            await api.saveCoupon(cleanCoupon);
        } catch (error) {
            setCoupons(prev => prev.filter(c => c.code !== cleanCoupon.code));
            console.error('Error al guardar cupón:', error);
            throw error;
        }
    };

    const toggleCoupon = async (code: string): Promise<void> => {
        const existing = coupons.find(c => c.code === code);
        if (!existing) return;
        const updatedCoupon: Coupon = { ...existing, active: !existing.active };
        setCoupons(prev => prev.map(c => c.code === code ? updatedCoupon : c));
        try {
            await api.saveCoupon(updatedCoupon);
        } catch (error) {
            setCoupons(prev => prev.map(c => c.code === code ? existing : c));
            console.error('Error al cambiar estado de cupón:', error);
            throw error;
        }
    };

    const deleteCoupon = async (code: string): Promise<void> => {
        const deletedCoup = coupons.find(c => c.code === code);
        setCoupons(prev => prev.filter(c => c.code !== code));
        try {
            await api.deleteCoupon(code);
        } catch (error) {
            if (deletedCoup) {
                setCoupons(prev => prev.some(c => c.code === deletedCoup.code) ? prev : [...prev, deletedCoup]);
            }
            console.error('Error al eliminar cupón:', error);
            throw error;
        }
    };

    return (
        <CartContext.Provider value={{
            cart, orders, setOrders, customers, setCustomers, coupons, setCoupons, wishlist, setWishlist,
            addToCart, removeFromCart, updateCartQuantity, clearCart,
            createOrder, updateOrder, deleteOrder, updateCustomer, deleteCustomer,
            addCoupon, toggleCoupon, deleteCoupon, toggleWishlist, clearWishlist,
            isCartOpen, setIsCartOpen, isSearchOpen, setIsSearchOpen
        }}>
            {children}
        </CartContext.Provider>
    );
};

export const useCart = () => {
    const context = useContext(CartContext);
    if (!context) throw new Error("useCart must be used within CartProvider");
    return context;
};
