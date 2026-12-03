import React, { useState } from 'react';
import { MessageSquare, Users, Settings2 } from 'lucide-react';
import { CrmStateResponse, Customer, Order } from '../../types';
import { useStore } from '../../context/StoreContext';
import { api } from '../../services/api';
import { CustomersModule } from './CustomersModule';
import { CRMInboxTab } from './crm/CRMInboxTab';
import { CRMConfigTab } from './crm/CRMConfigTab';
import { ReceiptModal } from './orders/ReceiptModal';
import { OrderEditModal } from './orders/OrderEditModal';

interface CRMHubProps {
    orders: Order[];
    crmState: CrmStateResponse | null;
    onRefreshCrmState: () => void;
}

export const CRMHub: React.FC<CRMHubProps> = ({ orders, crmState, onRefreshCrmState }) => {
    const { products, settings, branches, currentBranch, userRole, updateOrder, refreshStoreData } = useStore();
    const [activeTab, setActiveTab] = useState<'inbox' | 'customers' | 'config'>('inbox');
    const [activeConvId, setActiveConvId] = useState<string | null>(null);
    const [ordersRefreshTick, setOrdersRefreshTick] = useState(0);

    const [viewingBudgetOrder, setViewingBudgetOrder] = useState<Order | null>(null);
    const [editingBudgetOrder, setEditingBudgetOrder] = useState<Order | null>(null);

    const crmSettings = crmState?.settings;
    const isCrmActive = settings.plugin_crm_enabled !== false && !!crmSettings && crmSettings.crm_tier !== 'off';

    if (!isCrmActive) {
        return <CustomersModule orders={orders} />;
    }

    const handleOpenCrmChat = async (c: Customer) => {
        try {
            const res = await api.crmOpenOrCreateChat(c.phone, c.name || '');
            if (res?.conversation?.id) {
                setActiveConvId(res.conversation.id);
                setActiveTab('inbox');
            }
        } catch (err: any) {
            alert(err?.message || 'No se pudo abrir el chat CRM');
        }
    };

    const handleCompleteOrder = async (order: Order) => {
        try {
            const targetBranchId = order.pickupBranchId
                || (order.branchId && order.branchId > 0 ? order.branchId : undefined)
                || (branches.length === 1 ? branches[0].id : currentBranch?.id)
                || branches[0]?.id;
            const payload = targetBranchId
                ? { ...order, status: 'completed' as const, branchId: targetBranchId }
                : { ...order, status: 'completed' as const };
            await (updateOrder as any)(payload, true);
            await refreshStoreData();
            onRefreshCrmState();
            setOrdersRefreshTick(t => t + 1);
        } catch (err: any) {
            alert(err?.message || 'Error al confirmar el pedido');
        }
    };

    const unreadTotal = crmState?.unread_total || 0;
    const waitingPay  = crmState?.waiting_payment_count || 0;

    return (
        <div className="space-y-5 h-full flex flex-col">
            {/* Cabecera del Hub CRM */}
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3 shrink-0">
                <div>
                    <div className="flex items-center gap-2">
                        <h2 className="text-2xl font-bold dark:text-white">CRM WhatsApp</h2>
                        <span className={`px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase ${
                            crmSettings.crm_tier === 'ai'
                                ? 'bg-blue-100 text-ios-blue dark:bg-blue-900/30 dark:text-blue-300'
                                : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300'
                        }`}>
                            {crmSettings.crm_tier === 'ai' ? 'Atención 24/7' : 'WhatsApp Conectado'}
                        </span>
                    </div>
                    <p className="text-xs text-gray-500">
                        Bandeja en vivo, presupuestos oficiales y base de clientes conectada.
                    </p>
                </div>

                {/* Switcher tipo iOS (patrón InventoryHub) */}
                <div className="bg-gray-100 dark:bg-white/10 p-1 rounded-xl flex w-full sm:w-auto overflow-x-auto no-scrollbar">
                    <button
                        type="button"
                        onClick={() => setActiveTab('inbox')}
                        className={`flex-1 sm:flex-none flex items-center justify-center gap-2 px-5 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap ${
                            activeTab === 'inbox'
                                ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-sm'
                                : 'text-gray-500 dark:text-gray-400 hover:text-gray-700'
                        }`}
                    >
                        <MessageSquare size={15} />
                        Bandeja
                        {(unreadTotal > 0 || waitingPay > 0) && (
                            <span className={`px-1.5 py-0.2 rounded-full text-[10px] text-white ${waitingPay > 0 ? 'bg-amber-500' : 'bg-ios-blue'}`}>
                                {unreadTotal || waitingPay}
                            </span>
                        )}
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('customers')}
                        className={`flex-1 sm:flex-none flex items-center justify-center gap-2 px-5 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap ${
                            activeTab === 'customers'
                                ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-sm'
                                : 'text-gray-500 dark:text-gray-400 hover:text-gray-700'
                        }`}
                    >
                        <Users size={15} /> Clientes
                    </button>
                    <button
                        type="button"
                        onClick={() => setActiveTab('config')}
                        className={`flex-1 sm:flex-none flex items-center justify-center gap-2 px-5 py-2 rounded-lg text-xs font-bold transition-all whitespace-nowrap ${
                            activeTab === 'config'
                                ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-sm'
                                : 'text-gray-500 dark:text-gray-400 hover:text-gray-700'
                        }`}
                    >
                        <Settings2 size={15} /> Configuración
                    </button>
                </div>
            </div>

            {/* Contenido */}
            <div className="flex-1 overflow-y-auto overflow-x-hidden flex flex-col">
                {activeTab === 'inbox' && (
                    <CRMInboxTab
                        crmSettings={crmSettings}
                        advisorAlias={crmState?.notify_config?.advisor_alias}
                        paymentInstructions={crmState?.notify_config?.payment_instructions}
                        activeConversationId={activeConvId}
                        ordersRefreshTick={ordersRefreshTick}
                        onSelectConversation={setActiveConvId}
                        onRefreshState={onRefreshCrmState}
                        onEditOrder={setEditingBudgetOrder}
                        onViewBudget={setViewingBudgetOrder}
                        onCompleteOrder={handleCompleteOrder}
                    />
                )}

                {activeTab === 'customers' && (
                    <CustomersModule orders={orders} onOpenCrmChat={handleOpenCrmChat} />
                )}

                {activeTab === 'config' && (
                    <CRMConfigTab
                        crmSettings={crmSettings}
                        notifyConfig={crmState?.notify_config}
                        notifyDefaults={crmState?.notify_defaults}
                        products={products}
                        isAdmin={userRole === 'admin'}
                        onSettingsSaved={onRefreshCrmState}
                    />
                )}
            </div>

            {viewingBudgetOrder && (
                <ReceiptModal
                    order={viewingBudgetOrder}
                    settings={settings}
                    crmEnabled={true}
                    onCrmSent={onRefreshCrmState}
                    onClose={() => setViewingBudgetOrder(null)}
                />
            )}

            {editingBudgetOrder && (
                <OrderEditModal
                    order={editingBudgetOrder}
                    crmEnabled={true}
                    onSave={async (updated) => {
                        await updateOrder(updated);
                        await refreshStoreData();
                        onRefreshCrmState();
                        setOrdersRefreshTick(t => t + 1);
                    }}
                    onClose={() => setEditingBudgetOrder(null)}
                />
            )}
        </div>
    );
};
