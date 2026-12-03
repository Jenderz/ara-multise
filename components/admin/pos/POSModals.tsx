
import React, { useState, useEffect } from 'react';
import { Customer, Product } from '../../../types';
import { Button } from '../../UIComponents';
import { X, CheckCircle2, DollarSign, Store, Globe, Check, AlertCircle, MapPin, Package, Wallet } from 'lucide-react';
import { DEFAULT_IMAGE } from '../../../config';
import { useStore } from '../../../context/StoreContext';
import { usePOS } from '../../../context/POSContext';
import { api } from '../../../services/api';
import { isCreditsPluginEnabled } from '../../../plugins/credits';

// --- MODAL SELECCIÓN DE VARIANTE ---
export const VariantSelectorModal = ({ product, isOpen, onClose, onConfirm }: { product: Product | null, isOpen: boolean, onClose: () => void, onConfirm: (p: Product, options: Record<string, string>, price: number, sku: string, image: string, variantId?: string) => void }) => {
    const { currentBranch, activeExchangeRate, activeCurrencySymbol } = useStore();
    const [selections, setSelections] = useState<Record<string, string>>({});
    const [selectedVariantId, setSelectedVariantId] = useState<string>('');

    useEffect(() => {
        setSelections({});
        setSelectedVariantId('');
    }, [product]);

    if (!isOpen || !product) return null;

    // Ancho dinámico: si hay muchas variantes sin opciones estructuradas, ampliar el modal
    const needsWiderModal = !Boolean(product.variantOptions && product.variantOptions.length > 0)
        && product.variants && product.variants.length > 8;

    const isGlobalView = currentBranch?.id === 0;
    // Productos con variantes pero sin opciones estructuradas (cada variante con selections = {})
    const hasStructuredOptions = Boolean(product.variantOptions && product.variantOptions.length > 0);

    /**
     * Calcula la disponibilidad y el stock exacto de una opción
     * basándose en las selecciones actuales de los otros atributos.
     */
    const getOptionState = (optionName: string, value: string) => {
        if (!product.variants) return { stock: 0 };

        // 1. Filtramos las variantes que coinciden con el valor que estamos evaluando
        // Y que TAMBIÉN coinciden con lo que el usuario ya ha seleccionado en otros campos.
        const compatibleVariants = product.variants.filter(v => {
            // Debe coincidir con el valor del botón actual (ej: "Rojo")
            if (v.selections[optionName] !== value) return false;

            // Debe ser compatible con las otras selecciones (ej: Si ya eligió Talla "M")
            // Iteramos las selecciones actuales, ignorando la categoría que estamos renderizando ahorita
            return Object.entries(selections).every(([k, selectedVal]) => {
                if (k === optionName) return true; // Ignorar la propia categoría
                return v.selections[k] === selectedVal;
            });
        });

        // 2. Sumamos el stock de las variantes compatibles
        // Parseamos a Number() por seguridad contra strings de PHP
        const totalStock = compatibleVariants.reduce((acc, v) => acc + (Number(v.stock) || 0), 0);

        return { stock: totalStock };
    };

    const getRepresentativeImage = (optionName: string, value: string) => {
        if (!product.variants) return null;
        // Buscamos la primera variante que tenga este valor seleccionado y tenga foto
        const variantWithImg = product.variants.find(v => v.selections[optionName] === value && v.image);
        return variantWithImg?.image || null;
    };
    const getSelectedVariant = () => {
        if (!product.variants) return null;
        if (!hasStructuredOptions) {
            return selectedVariantId ? (product.variants.find(v => v.id === selectedVariantId) || null) : null;
        }
        return product.variants.find(v =>
            Object.entries(selections).every(([k, val]) => v.selections[k] === val)
        );
    };

    const selectedVariant = getSelectedVariant();

    // Datos finales para renderizar
    const basePrice = selectedVariant && selectedVariant.price > 0 ? selectedVariant.price : product.price;
    const salePrice = selectedVariant?.salePrice || 0;

    // Determine effective price
    let effectivePrice = basePrice;
    if (salePrice > 0 && salePrice < basePrice) {
        effectivePrice = salePrice;
    } else if (selectedVariant && selectedVariant.price === 0) {
        // Fallback to product sale price if variant has no specific price override (price 0 usually means "use master")
        // But here we handled selectedVariant.price > 0 above. 
        // If variant.price is 0, we used product.price.
        // Now check product sale price? 
        // The original logic was: selectedVariant.price > 0 ? selectedVariant.price : product.price

        // Let's stick to variant specific first.
        if (product.salePrice && product.salePrice > 0 && product.salePrice < product.price) {
            effectivePrice = product.salePrice;
        }
    }

    const currentImage = selectedVariant?.image || product.images[0] || DEFAULT_IMAGE;

    // Validation de Formulario
    const allOptionsSelected = hasStructuredOptions
        ? product.variantOptions?.every(opt => selections[opt.name])
        : Boolean(selectedVariantId);

    // Stock final de la selección completa
    const finalStock = selectedVariant ? Number(selectedVariant.stock) : 0;

    // Permitir agregar si está completo y hay stock local
    const canAdd = allOptionsSelected && selectedVariant && (finalStock > 0);

    return (
        <div className="fixed inset-0 z-[100000] flex items-center justify-center p-4">
            <div className="absolute inset-0 bg-black/60 backdrop-blur-sm" onClick={onClose} />
            <div className={`bg-white dark:bg-zinc-900 w-full ${needsWiderModal ? 'max-w-lg' : 'max-w-md'} rounded-2xl shadow-2xl relative p-6 animate-slide-up border border-white/10 flex flex-col max-h-[90vh]`}>
                <button onClick={onClose} className="absolute top-4 right-4 p-2 hover:bg-gray-100 dark:hover:bg-white/10 rounded-full transition dark:text-white z-10"><X size={20} /></button>

                {/* Header Producto */}
                <div className="flex gap-3 sm:gap-4 mb-5 sm:mb-6 shrink-0 pr-8">
                    <div className="w-18 h-18 sm:w-20 sm:h-20 rounded-xl bg-gray-100 overflow-hidden border border-gray-200 dark:border-white/10 relative shrink-0">
                        <img src={currentImage} className="w-full h-full object-cover" />
                    </div>
                    <div className="flex-1 min-w-0">
                        <h3 className="font-bold text-base sm:text-lg dark:text-white line-clamp-2 leading-snug">{product.title}</h3>
                        
                        <div className="flex items-center gap-2 mt-1 flex-wrap">
                            <p className="text-gray-400 text-xs font-mono">{product.code}</p>
                            {/* Badge de Sede */}
                            <div className="flex items-center gap-1 px-2 py-0.5 rounded-md bg-gray-100 dark:bg-white/10 text-[10px] font-bold text-gray-500 border border-gray-200 dark:border-white/10 shrink-0">
                                {isGlobalView ? <Globe size={10} /> : <MapPin size={10} />}
                                <span className="truncate max-w-[120px]">{currentBranch?.name}</span>
                            </div>
                        </div>

                        <div className="flex items-baseline gap-2 mt-1.5 flex-wrap">
                            {effectivePrice < basePrice ? (
                                <div className="flex items-baseline gap-1.5 flex-wrap">
                                    <span className="text-red-500 font-black text-lg sm:text-xl">{activeCurrencySymbol}{effectivePrice.toFixed(2)}</span>
                                    <span className="text-gray-400 line-through text-xs">{activeCurrencySymbol}{basePrice.toFixed(2)}</span>
                                </div>
                            ) : (
                                <span className="text-ios-blue font-black text-lg sm:text-xl">{activeCurrencySymbol}{effectivePrice.toFixed(2)}</span>
                            )}

                            {activeExchangeRate > 0 && (
                                <span className="text-[10px] sm:text-[11px] font-bold text-gray-400">
                                    {(effectivePrice * activeExchangeRate).toLocaleString('es-VE', { minimumFractionDigits: 2 })} Bs
                                </span>
                            )}
                        </div>
                    </div>
                </div>

                {/* Opciones Scrollable */}
                <div className="space-y-5 mb-6 overflow-y-auto pr-1 custom-scrollbar">
                    {!hasStructuredOptions && (
                        <div>
                            <div className="flex justify-between mb-2">
                                <label className="text-xs font-bold text-gray-500 uppercase tracking-wider">Seleccionar Variante</label>
                                {selectedVariant && <span className="text-xs font-bold text-ios-blue">{selectedVariant.sku}</span>}
                            </div>
                            <div className="grid grid-cols-4 gap-2">
                                {product.variants?.map(v => {
                                    const vStock = Number(v.stock) || 0;
                                    const isSelected = selectedVariantId === v.id;
                                    const label = v.sku || 'Variante';
                                    const hasStock = vStock > 0;
                                    const variantImage = v.image || product.images[0] || DEFAULT_IMAGE;

                                    return (
                                        <button
                                            key={v.id}
                                            onClick={() => setSelectedVariantId(v.id)}
                                            disabled={!hasStock}
                                            className={`
                                                relative aspect-square rounded-xl overflow-hidden border-2 transition-all group
                                                ${isSelected
                                                    ? 'border-ios-blue ring-2 ring-ios-blue/30 scale-[1.03] shadow-lg shadow-ios-blue/20 z-10'
                                                    : hasStock
                                                        ? 'border-gray-200 dark:border-white/10 hover:border-gray-400 dark:hover:border-white/30 hover:shadow-md hover:scale-[1.02]'
                                                        : 'border-red-300/50 dark:border-red-900/30 opacity-50 grayscale cursor-not-allowed'
                                                }
                                            `}
                                        >
                                            {/* Imagen de la variante */}
                                            <img
                                                src={variantImage}
                                                alt={label}
                                                className="w-full h-full object-cover"
                                                loading="lazy"
                                            />

                                            {/* Overlay inferior con SKU */}
                                            <div className="absolute bottom-0 inset-x-0 bg-gradient-to-t from-black/80 via-black/40 to-transparent px-1.5 pt-4 pb-1">
                                                <span className="text-white text-[8px] font-bold line-clamp-1 leading-tight drop-shadow-sm">{label}</span>
                                            </div>

                                            {/* Badge de stock */}
                                            <div className={`absolute top-1 right-1 text-[7px] font-black px-1 py-0.5 rounded-md shadow-sm
                                                ${hasStock ? 'bg-green-500/90 text-white' : 'bg-red-500/90 text-white'}`}
                                            >
                                                {vStock}
                                            </div>

                                            {/* Checkmark cuando seleccionado */}
                                            {isSelected && (
                                                <div className="absolute inset-0 bg-ios-blue/20 flex items-center justify-center backdrop-brightness-110">
                                                    <div className="w-7 h-7 rounded-full bg-ios-blue/90 flex items-center justify-center shadow-lg">
                                                        <Check size={16} className="text-white" strokeWidth={3} />
                                                    </div>
                                                </div>
                                            )}

                                            {/* Diagonal de agotado */}
                                            {!hasStock && !isSelected && (
                                                <div className="absolute inset-0 flex items-center justify-center pointer-events-none bg-black/20">
                                                    <div className="w-[140%] h-[2px] bg-red-500/80 rotate-45 transform shadow-sm"></div>
                                                </div>
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                    {product.variantOptions?.map(opt => {
                        const activeValues = opt.values.filter(val =>
                            product.variants?.some(v => v.selections && v.selections[opt.name] === val)
                        );
                        if (activeValues.length === 0) return null;

                        return (
                        <div key={opt.name}>
                            <div className="flex justify-between mb-2">
                                <label className="text-xs font-bold text-gray-500 uppercase tracking-wider">{opt.name}</label>
                                {selections[opt.name] && <span className="text-xs font-bold text-ios-blue">{selections[opt.name]}</span>}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                {activeValues.map(val => {
                                    const { stock } = getOptionState(opt.name, val);
                                    const isSelected = selections[opt.name] === val;
                                    const isColor = opt.type === 'color';
                                    const colorHex = opt.colorValues?.[val] || '#eeeeee';
                                    const thumbnail = getRepresentativeImage(opt.name, val);
                                    const hasStock = stock > 0;

                                    return (
                                        <button
                                            key={val}
                                            onClick={() => setSelections(prev => ({ ...prev, [opt.name]: val }))}
                                            className={`
                                                relative transition-all border flex items-center gap-1.5 group overflow-hidden
                                                ${isColor
                                                    ? 'w-12 h-12 rounded-full justify-center'
                                                    : 'px-3 py-2 rounded-lg text-xs font-bold'
                                                }
                                                ${isSelected
                                                    ? 'border-ios-blue ring-2 ring-ios-blue/20 z-10'
                                                    : hasStock
                                                        ? 'border-gray-200 dark:border-white/10 hover:border-gray-300 dark:hover:border-white/20'
                                                        : 'border-red-200 dark:border-red-900/30 bg-red-50/50 dark:bg-red-900/10 opacity-80'
                                                }
                                                ${!isColor && isSelected ? 'bg-ios-blue text-white' : ''}
                                                ${!isColor && !isSelected ? 'text-gray-700 dark:text-gray-300 bg-white dark:bg-white/5' : ''}
                                            `}
                                            style={isColor ? {
                                                backgroundColor: thumbnail ? 'transparent' : colorHex,
                                                backgroundImage: thumbnail ? `url(${thumbnail})` : 'none',
                                                backgroundSize: 'cover',
                                                backgroundPosition: 'center'
                                            } : {}}
                                            title={`${val} - Stock: ${stock}`}
                                        >
                                            {!isColor && (
                                                <span className="flex items-center gap-1 min-w-0 max-w-full">
                                                    <span className="truncate">{val}</span>
                                                    {/* Indicador de Stock Inline - CRUCIAL PARA UX POS */}
                                                    <span className={`text-[9px] font-normal shrink-0 ${isSelected ? 'text-white/80' : hasStock ? 'text-gray-400' : 'text-red-500 font-bold'}`}>
                                                        ({stock})
                                                    </span>
                                                </span>
                                            )}

                                            {isColor && isSelected && (
                                                <div className="absolute inset-0 flex items-center justify-center bg-black/30">
                                                    <Check size={16} className="text-white" strokeWidth={4} />
                                                </div>
                                            )}

                                            {/* Indicador de Agotado para colores (Diagonal) */}
                                            {isColor && !hasStock && !isSelected && (
                                                <div className="absolute inset-0 flex items-center justify-center pointer-events-none">
                                                    <div className="w-[120%] h-px bg-red-500/80 rotate-45 transform"></div>
                                                </div>
                                            )}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                        );
                    })}
                </div>

                {/* Footer Status */}
                <div className="mt-auto pt-4 border-t border-gray-100 dark:border-white/5">
                    <div className={`flex justify-between items-center mb-4 p-3 rounded-xl border ${finalStock > 0 ? 'bg-green-50 dark:bg-green-900/10 border-green-100 dark:border-green-900/20' : 'bg-red-50 dark:bg-red-900/10 border-red-100 dark:border-red-900/20'}`}>
                        <span className="text-xs font-bold text-gray-500 flex items-center gap-2 shrink-0">
                            <Package size={14} /> Disponibilidad:
                        </span>
                        <div className="text-right min-w-0 pl-2">
                            {allOptionsSelected ? (
                                selectedVariant ? (
                                    finalStock > 0 ? (
                                        <span className="text-sm font-black text-green-600 dark:text-green-400 flex items-center justify-end gap-1 truncate">
                                            <CheckCircle2 size={16} className="shrink-0" /> {finalStock} Unds.
                                        </span>
                                    ) : (
                                        <span className="text-sm font-black text-red-500 flex items-center justify-end gap-1 truncate">
                                            <AlertCircle size={16} className="shrink-0" /> Agotado
                                        </span>
                                    )
                                ) : (
                                    <span className="text-xs font-bold text-orange-500 truncate block">Variante no existe</span>
                                )
                            ) : (
                                <span className="text-xs font-medium text-gray-400 italic truncate block">Seleccione opciones...</span>
                            )}
                        </div>
                    </div>

                    <Button
                        onClick={() => {
                            if (canAdd && selectedVariant) {
                                onConfirm(product, selections, effectivePrice, selectedVariant.sku, currentImage, selectedVariant.id);
                                onClose();
                            }
                        }}
                        disabled={!canAdd}
                        className={`w-full h-12 text-sm font-bold shadow-lg transition-all ${canAdd
                            ? 'bg-ios-blue hover:brightness-110 text-white shadow-ios-blue/30'
                            : 'bg-gray-200 dark:bg-white/10 text-gray-400 dark:text-gray-500 shadow-none cursor-not-allowed'
                            }`}
                    >
                        {canAdd ? 'Agregar al Carrito' : 'No Disponible'}
                    </Button>
                </div>
            </div>
        </div>
    );
};

// --- MODAL DE CONFIRMACIÓN DE COBRO ---
export const CheckoutModal = ({ isOpen, onClose, onConfirm, total, cart, customerName }: any) => {
    const { activeExchangeRate, activeCurrencySymbol, settings } = useStore();
    const { checkoutDetails } = usePOS();
    const [receivedAmount, setReceivedAmount] = useState<string>('');
    const [saveChangeToWallet, setSaveChangeToWallet] = useState(false);
    const [isProcessing, setIsProcessing] = useState(false);

    if (!isOpen) return null;

    const received = parseFloat(receivedAmount) || 0;
    const netToPay = Math.max(0, Number((total - Number(checkoutDetails?.walletUsedUsd || 0)).toFixed(2)));
    const change = received - netToPay;
    const totalBs = netToPay * activeExchangeRate;
    const creditsOn = isCreditsPluginEnabled(settings);
    const custPhone = String(checkoutDetails?.phone || '');
    const canSaveWallet = creditsOn && change > 0.01 && custPhone.replace(/\D+/g, '').length >= 7;

    const handleConfirm = async () => {
        setIsProcessing(true);
        try {
            await onConfirm();
            if (canSaveWallet && saveChangeToWallet) {
                try {
                    await api.creditsAddWallet({
                        customer_phone: custPhone,
                        customer_name: customerName || checkoutDetails?.name || 'Cliente',
                        amount_usd: Number(change.toFixed(2)),
                        notes: 'Vuelto guardado en caja POS como Saldo a Favor',
                        payment_method: 'Vuelto en Caja',
                    });
                    window.dispatchEvent(new CustomEvent('ara:credits_updated'));
                } catch (e) {
                    console.error('Error guardando vuelto en Saldo a Favor:', e);
                }
            }
        } finally {
            setIsProcessing(false);
            setSaveChangeToWallet(false);
            setReceivedAmount('');
            onClose();
        }
    };

    return (
        <div className="fixed inset-0 z-[100000] flex items-center justify-center p-4">
            <div className="absolute inset-0 bg-black/70 backdrop-blur-md" onClick={onClose} />
            <div className="bg-white dark:bg-zinc-900 w-full max-w-lg rounded-[2.5rem] shadow-2xl relative p-8 animate-slide-up border border-white/10 flex flex-col gap-6">
                <div className="flex justify-between items-start">
                    <div>
                        <h2 className="text-2xl font-black dark:text-white flex items-center gap-2">
                            <CheckCircle2 className="text-green-500" size={28} /> Confirmar Venta
                        </h2>
                        <p className="text-gray-500 dark:text-gray-400 text-sm mt-1">Resumen final antes de procesar.</p>
                    </div>
                    <button onClick={onClose} className="p-2 bg-gray-100 dark:bg-white/10 rounded-full hover:bg-gray-200 transition"><X size={20} className="dark:text-white" /></button>
                </div>

                <div className="bg-gray-50 dark:bg-white/5 p-4 rounded-2xl border border-gray-100 dark:border-white/5 space-y-3">
                    <div className="flex justify-between text-sm">
                        <span className="text-gray-500">Cliente:</span>
                        <span className="font-bold dark:text-white">{customerName}</span>
                    </div>
                    <div className="flex justify-between text-sm">
                        <span className="text-gray-500">Items:</span>
                        <span className="font-bold dark:text-white">{cart.length} productos</span>
                    </div>
                    <div className="border-t border-gray-200 dark:border-white/10 my-2"></div>
                    <div className="flex justify-between items-end">
                        <span className="text-lg font-bold text-gray-600 dark:text-gray-300">Total a Cobrar:</span>
                        <div className="text-right">
                            <p className="text-3xl font-black text-ios-blue">{activeCurrencySymbol}{netToPay.toFixed(2)}</p>
                            {Number(checkoutDetails?.walletUsedUsd || 0) > 0.009 && (
                                <p className="text-[11px] font-bold text-indigo-600">Incluye -{activeCurrencySymbol}{Number(checkoutDetails.walletUsedUsd).toFixed(2)} Saldo a Favor</p>
                            )}
                            <p className="text-sm text-gray-500 font-medium">({settings.currencyRateMode === 'paralelo' ? 'P' : settings.currencyRateMode === 'euro_bcv' ? 'EUR' : 'BCV'}) {totalBs.toLocaleString('es-VE', { minimumFractionDigits: 2 })} Bs</p>
                        </div>
                    </div>
                </div>

                {netToPay <= 0.009 ? (
                    <div className="p-4 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 flex items-center justify-between">
                        <span className="text-xs font-bold text-gray-600 dark:text-gray-300 flex items-center gap-2">
                            <Wallet size={15} className="text-ios-blue" /> Cubierto con saldo a favor
                        </span>
                        <span className="text-xs font-black text-emerald-600 dark:text-emerald-400">Listo para registrar</span>
                    </div>
                ) : (
                    <>
                        <div className="space-y-2">
                            <label className="text-xs font-bold text-gray-500 uppercase ml-1">Dinero Recibido ($ USD o Equivalente)</label>
                            <div className="relative">
                                <DollarSign className="absolute left-4 top-1/2 -translate-y-1/2 text-gray-400" size={18} />
                                <input
                                    type="number"
                                    autoFocus
                                    className="w-full bg-gray-100 dark:bg-black/20 rounded-2xl pl-10 pr-4 py-3 text-lg font-bold outline-none border-2 border-transparent focus:border-ios-blue transition-all dark:text-white"
                                    placeholder="Monto recibido..."
                                    value={receivedAmount}
                                    onChange={(e) => setReceivedAmount(e.target.value)}
                                />
                            </div>
                        </div>

                        {received > 0 && (
                            <div className="space-y-2">
                                <div className={`p-4 rounded-2xl flex justify-between items-center ${change >= 0 ? 'bg-green-50 dark:bg-green-900/20 text-green-700 dark:text-green-300' : 'bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-300'}`}>
                                    <span className="font-bold text-sm uppercase">{change >= 0 ? 'Su Cambio:' : 'Falta:'}</span>
                                    <span className="text-2xl font-black">{activeCurrencySymbol}{Math.abs(change).toFixed(2)}</span>
                                </div>
                                {canSaveWallet && (
                                    <label className="flex items-center justify-between gap-2 p-3 rounded-2xl bg-gray-50 dark:bg-white/5 border border-gray-200 dark:border-white/10 cursor-pointer select-none">
                                        <span className="text-xs font-semibold text-gray-700 dark:text-gray-200 flex items-center gap-2">
                                            <Wallet size={14} className="text-ios-blue shrink-0" /> Guardar vuelto ({activeCurrencySymbol}{change.toFixed(2)}) como saldo a favor
                                        </span>
                                        <input
                                            type="checkbox"
                                            checked={saveChangeToWallet}
                                            onChange={e => setSaveChangeToWallet(e.target.checked)}
                                            className="rounded accent-ios-blue"
                                        />
                                    </label>
                                )}
                            </div>
                        )}
                    </>
                )}

                <Button
                    onClick={handleConfirm}
                    loading={isProcessing}
                    disabled={netToPay > 0.009 && received > 0 && change < -0.01}
                    className="w-full py-4 text-lg font-black bg-green-500 hover:bg-green-600 shadow-xl shadow-green-500/30 rounded-2xl"
                >
                    <CheckCircle2 size={24} className="mr-2" strokeWidth={3} /> Procesar Venta
                </Button>
            </div>
        </div>
    );
};
