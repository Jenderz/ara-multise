import React, { useState, useEffect, useMemo, useRef } from 'react';
import { Product, Category, VariantOption, ProductVariant } from '../../../types';
import { Button, Input, ImageUploader } from '../../UIComponents';
import { ImageCropper } from '../../ImageCropper';
import { api } from '../../../services/api';
import {
    X, Plus, Minus, Trash2, Save, Upload, AlertCircle, Lock, MapPin, Globe,
    Tag, Printer, Camera, Scan, Star, CheckCircle2, Barcode, Layers, Info, SlidersHorizontal
} from 'lucide-react';
import { generateId } from '../Shared';
import { useStore } from '../../../context/StoreContext';
import { generateEAN13, renderBarcodeSVG, normalizeToEAN13 } from '../../../utils/barcodeUtils';
import { BarcodePrintModal } from './BarcodePrintModal';
import { BarcodeScannerModal } from './BarcodeScannerModal';
import { StockAdjustmentModal } from './StockAdjustmentModal';
import { ProductJewelryFields, calculateJewelryPrice, isJewelryPluginEnabled as checkJewelryPlugin } from '../../../plugins/jewelry';
import { now } from '../../../utils/serverClock';

interface OptionValuesTagInputProps {
    values: string[];
    onChange: (values: string[]) => void;
    draft?: string;
    onDraftChange?: (draft: string) => void;
}

const OptionValuesTagInput: React.FC<OptionValuesTagInputProps> = ({ values, onChange, draft: externalDraft, onDraftChange }) => {
    const [internalDraft, setInternalDraft] = useState('');
    const draft = externalDraft !== undefined ? externalDraft : internalDraft;
    const setDraft = (val: string) => {
        if (onDraftChange) onDraftChange(val);
        else setInternalDraft(val);
    };

    const addValues = (raw: string) => {
        const parts = raw
            .split(',')
            .map(s => s.trim())
            .filter(Boolean);
        if (parts.length > 0) {
            const combined = Array.from(new Set([...values, ...parts]));
            onChange(combined);
            setDraft('');
        }
    };

    const removeValue = (valIdx: number) => {
        onChange(values.filter((_, i) => i !== valIdx));
    };

    return (
        <div className="flex-1 flex flex-wrap items-center gap-1.5 min-h-[42px] p-1.5 bg-white/70 dark:bg-black/20 rounded-2xl border border-gray-200/80 dark:border-white/10 focus-within:border-ios-blue transition-colors">
            {values.map((val, vIdx) => (
                <span
                    key={vIdx}
                    className="inline-flex items-center gap-1 bg-white dark:bg-zinc-800 text-gray-800 dark:text-gray-100 text-xs font-bold px-2.5 py-1 rounded-xl border border-gray-200 dark:border-white/10 shadow-xs"
                >
                    {val}
                    <button
                        type="button"
                        onClick={() => removeValue(vIdx)}
                        className="text-gray-400 hover:text-red-500 rounded-full p-0.5 transition-colors"
                        title="Eliminar valor"
                    >
                        <X size={12} />
                    </button>
                </span>
            ))}
            <div className="flex-1 min-w-[140px] flex items-center gap-1">
                <input
                    className="flex-1 bg-transparent text-xs outline-none px-2 py-1 dark:text-white placeholder-gray-400 font-medium"
                    placeholder={values.length === 0 ? "Escribe valores y pulsa Enter o coma (,)..." : "+ Añadir valor..."}
                    value={draft}
                    onChange={e => {
                        const text = e.target.value;
                        if (text.includes(',')) {
                            addValues(text);
                        } else {
                            setDraft(text);
                        }
                    }}
                    onKeyDown={e => {
                        if (e.key === 'Enter' || e.key === ',') {
                            e.preventDefault();
                            if (draft.trim()) {
                                addValues(draft);
                            }
                        } else if (e.key === 'Backspace' && draft === '' && values.length > 0) {
                            e.preventDefault();
                            removeValue(values.length - 1);
                        }
                    }}
                    onBlur={() => {
                        if (draft.trim()) {
                            addValues(draft);
                        }
                    }}
                />
                {draft.trim() && (
                    <button
                        type="button"
                        onMouseDown={e => {
                            e.preventDefault();
                            addValues(draft);
                        }}
                        className="px-2 py-1 bg-ios-blue text-white text-[10px] font-bold rounded-lg shadow-xs hover:bg-blue-600 transition shrink-0"
                        title="Agregar valor"
                    >
                        + Añadir
                    </button>
                )}
            </div>
        </div>
    );
};

// Llave canónica de una combinación
const buildCombinationKeyStatic = (selections: Record<string, string>): string =>
    Object.keys(selections || {})
        .sort()
        .map(k => `${k}:${selections[k]}`)
        .join('|');

// Normaliza variantes heredadas/manuales y sincroniza variantOptions para que nunca falten valores existentes
const normalizeAndSyncVariants = (
    rawVariants: ProductVariant[] | undefined,
    rawOptions: VariantOption[] | undefined
): { variants: ProductVariant[]; variantOptions: VariantOption[] } => {
    const list = Array.isArray(rawVariants) ? rawVariants : [];
    const opts = Array.isArray(rawOptions) ? rawOptions : [];

    if (list.length === 0) {
        return { variants: [], variantOptions: opts };
    }

    // Determinar nombre del atributo principal si hay variantes con selections vacío
    let defaultAttrName = opts.find(o => o.name?.trim())?.name?.trim() || '';
    if (!defaultAttrName) {
        for (const v of list) {
            const keys = Object.keys(v.selections || {}).filter(Boolean);
            if (keys.length > 0) {
                defaultAttrName = keys[0];
                break;
            }
        }
    }
    if (!defaultAttrName) defaultAttrName = 'Variante';

    const normalizedVariants: ProductVariant[] = list.map((v, idx) => {
        let sel: Record<string, string> = {};
        if (v.selections && typeof v.selections === 'object') {
            Object.entries(v.selections).forEach(([k, val]) => {
                if (k && val !== undefined && val !== null && String(val).trim() !== '') {
                    sel[k.trim()] = String(val).trim();
                }
            });
        }
        if (Object.keys(sel).length === 0) {
            const fallbackLabel =
                (v as any).name ||
                (v as any).option ||
                v.sku ||
                `Variante ${idx + 1}`;
            sel = { [defaultAttrName]: String(fallbackLabel).trim() };
        }
        return {
            ...v,
            selections: sel,
            combinationKey: buildCombinationKeyStatic(sel)
        };
    });

    // Construir mapa ordenado de atributos y valores reales presentes en todas las variantes
    const attrOrder: string[] = [];
    const attrValuesMap = new Map<string, Set<string>>();
    const existingOptMeta = new Map<string, VariantOption>();

    opts.forEach(o => {
        const name = (o.name || '').trim();
        if (!name) return;
        existingOptMeta.set(name.toLowerCase(), o);
        if (!attrValuesMap.has(name)) {
            attrOrder.push(name);
            attrValuesMap.set(name, new Set(o.values.map(val => String(val).trim()).filter(Boolean)));
        } else {
            const set = attrValuesMap.get(name)!;
            o.values.forEach(val => {
                if (val && String(val).trim()) set.add(String(val).trim());
            });
        }
    });

    normalizedVariants.forEach(v => {
        Object.entries(v.selections || {}).forEach(([k, val]) => {
            const cleanK = k.trim();
            const cleanV = String(val || '').trim();
            if (!cleanK || !cleanV) return;
            // Buscar si ya existe la clave (case-insensitive)
            const existingKey = attrOrder.find(ak => ak.toLowerCase() === cleanK.toLowerCase()) || cleanK;
            if (!attrValuesMap.has(existingKey)) {
                attrOrder.push(existingKey);
                attrValuesMap.set(existingKey, new Set());
            }
            attrValuesMap.get(existingKey)!.add(cleanV);
        });
    });

    const syncedOptions: VariantOption[] = attrOrder.map(name => {
        const meta = existingOptMeta.get(name.toLowerCase());
        return {
            name,
            values: Array.from(attrValuesMap.get(name) || []),
            type: meta?.type || 'text',
            ...(meta?.colorValues ? { colorValues: meta.colorValues } : {})
        };
    });

    return { variants: normalizedVariants, variantOptions: syncedOptions };
};

interface ProductFormModalProps {
    isOpen: boolean;
    onClose: () => void;
    product: Product | null;
    onSave: (p: Product) => void;
    categories: Category[];
}

export const ProductFormModal: React.FC<ProductFormModalProps> = ({ isOpen, onClose, product, onSave, categories }) => {
    const { currentBranch, settings, activeExchangeRate, activeCurrencySymbol } = useStore();
    const isJewelryPluginEnabled = checkJewelryPlugin(settings);

    // --- CROPPER STATE ---
    const [cropImage, setCropImage] = useState<string | null>(null);
    const [croppingTarget, setCroppingTarget] = useState<{ type: 'main' | 'variant', index?: number } | null>(null);

    // --- BARCODE SCANNER STATE ---
    const [scannerOpen, setScannerOpen] = useState(false);
    const [scanningTarget, setScanningTarget] = useState<{ type: 'main' | 'variant', index?: number } | null>(null);

    // --- STOCK ADJUSTMENT STATE ---
    const [showStockAdjustment, setShowStockAdjustment] = useState(false);

    // --- DRAFTS DE OPCIONES DE VARIANTES (Evita perder texto escrito sin pulsar Enter) ---
    const [optionDrafts, setOptionDrafts] = useState<Record<number, string>>({});
    const lastInitKeyRef = useRef<string | null>(null);

    const [formData, setFormData] = useState<Product>({
        id: '',
        code: '',
        title: '',
        description: '',
        cost: 0,
        price: 0,
        stock: 0,
        images: [],
        category: 'General',
        extraCategories: [],
        isVisible: true,
        isFeatured: false,
        variantOptions: [],
        variants: [],
        createdAt: now()
    });

    const [activeTab, setActiveTab] = useState<'info' | 'variants'>('info');
    const [showBarcodePrint, setShowBarcodePrint] = useState(false);

    // EAN-13: si el usuario ingresó o escaneó uno manualmente, normalizarlo; sino, generarlo al vuelo
    const ean13 = useMemo(() => {
        if (formData.barcodeEan) return normalizeToEAN13(formData.barcodeEan, formData.category, formData.code);
        if (!formData.code || !formData.category) return null;
        return generateEAN13(formData.category, formData.code);
    }, [formData.barcodeEan, formData.code, formData.category]);

    const barcodeSVGPreview = useMemo(() => {
        if (!ean13) return null;
        return renderBarcodeSVG(ean13, { height: 32, moduleWidth: 1.25, showText: true, fontSize: 7.5 });
    }, [ean13]);

    useEffect(() => {
        if (!isOpen) {
            lastInitKeyRef.current = null;
            return;
        }

        const currentKey = product ? `edit:${product.id}` : 'new';
        const isFirstOpenForProduct = lastInitKeyRef.current !== currentKey;

        if (isFirstOpenForProduct) {
            lastInitKeyRef.current = currentKey;
            setOptionDrafts({});
            if (product) {
                const cloned: Product = JSON.parse(JSON.stringify(product));
                const synced = normalizeAndSyncVariants(cloned.variants, cloned.variantOptions);
                cloned.variants = synced.variants;
                cloned.variantOptions = synced.variantOptions;
                setFormData(cloned);
            } else {
                setFormData({
                    id: '',
                    code: '',
                    barcodeEan: '',
                    title: '',
                    description: '',
                    cost: 0,
                    price: 0,
                    stock: 0,
                    images: [],
                    category: categories.length > 0 ? categories[0].name : 'General',
                    extraCategories: [],
                    isVisible: true,
                    isFeatured: false,
                    variantOptions: [],
                    variants: [],
                    createdAt: now()
                });
            }
            setActiveTab('info');
        } else if (product && product.id === formData.id) {
            // Si llegó la hidratación fresca de getProduct(id) para el mismo producto mientras el modal está abierto,
            // actualizar únicamente stocks frescos sin pisar variantes nuevas ni cambiar de pestaña
            setFormData(prev => {
                const freshVarStockMap = new Map<string, number>();
                (product.variants || []).forEach(fv => {
                    if (fv.id) freshVarStockMap.set(fv.id, Number(fv.stock) || 0);
                });
                const updatedVariants = (prev.variants || []).map(v =>
                    v.id && freshVarStockMap.has(v.id) ? { ...v, stock: freshVarStockMap.get(v.id)! } : v
                );
                return {
                    ...prev,
                    globalStock: product.globalStock ?? prev.globalStock,
                    stock: updatedVariants.length > 0
                        ? updatedVariants.reduce((acc, v) => acc + (Number(v.stock) || 0), 0)
                        : (product.stock ?? prev.stock),
                    variants: updatedVariants
                };
            });
        }
    }, [isOpen, product]);

    // --- SUMA VINCULADA: Sincronización automática de Stock ---
    useEffect(() => {
        if (formData.variants && formData.variants.length > 0) {
            const totalVariantStock = formData.variants.reduce((acc, v) => acc + (Number(v.stock) || 0), 0);

            // Solo actualizamos si hay diferencia para evitar render loops
            setFormData(prev => {
                if (prev.stock === totalVariantStock) return prev;
                return { ...prev, stock: totalVariantStock };
            });
        }
    }, [formData.variants]);

    if (!isOpen) return null;

    // Incorpora cualquier borrador escrito en los inputs de opciones antes de generar o guardar
    const getOptionsWithFlushedDrafts = (baseOptions: VariantOption[]): VariantOption[] => {
        return baseOptions.map((opt, idx) => {
            const pending = (optionDrafts[idx] || '').trim();
            if (!pending) return opt;
            const extraParts = pending.split(',').map(s => s.trim()).filter(Boolean);
            return {
                ...opt,
                values: Array.from(new Set([...opt.values, ...extraParts]))
            };
        });
    };

    const handleSave = () => {
        if (!formData.title?.trim() || !formData.price) {
            alert('Nombre y precio son obligatorios');
            return;
        }

        const optionsAfterDrafts = getOptionsWithFlushedDrafts(formData.variantOptions || []);
        let cleanedVariants = formData.variants || [];
        let cleanedOptions: VariantOption[] = [];

        // Si no quedan variantes en la tabla, vaciar completamente las opciones para no dejar variantes fantasma
        if (cleanedVariants.length === 0) {
            cleanedOptions = [];
        } else {
            // Normalizar variantes y construir opciones garantizando que TODOS los valores de cleanedVariants estén incluidos
            const synced = normalizeAndSyncVariants(cleanedVariants, optionsAfterDrafts);
            cleanedVariants = synced.variants;
            // Filtrar solo valores que realmente existan en al menos una variante guardada (pero incluyendo todas las variantes nuevas/manuales)
            cleanedOptions = synced.variantOptions
                .map(opt => ({
                    ...opt,
                    values: opt.values.filter(val =>
                        cleanedVariants.some(v => v.selections && v.selections[opt.name] === val)
                    )
                }))
                .filter(opt => opt.values.length > 0);
        }

        setOptionDrafts({});
        onSave({
            ...formData,
            variants: cleanedVariants,
            variantOptions: cleanedOptions,
            barcodeEan: formData.barcodeEan?.trim() || ean13 || ''
        });
    };

    const addOption = () => {
        setFormData(prev => ({
            ...prev,
            variantOptions: [...prev.variantOptions, { name: '', values: [], type: 'text' }]
        }));
    };

    const updateOption = (idx: number, field: keyof VariantOption, value: any) => {
        setFormData(prev => {
            const newOptions = [...prev.variantOptions];
            newOptions[idx] = { ...newOptions[idx], [field]: value };
            return { ...prev, variantOptions: newOptions };
        });
    };

    const removeOption = (idx: number) => {
        const optionToRemove = formData.variantOptions[idx];
        const newOptions = formData.variantOptions.filter((_, i) => i !== idx);

        if (newOptions.length === 0) {
            if (window.confirm('Al eliminar todas las opciones, se eliminarán todas las variantes del producto. ¿Deseas continuar?')) {
                setFormData(prev => ({
                    ...prev,
                    variantOptions: [],
                    variants: []
                }));
            }
            return;
        }

        // Depurar la clave de la opción eliminada de las variantes existentes
        const optName = optionToRemove?.name;
        const updatedVariantsMap = new Map<string, ProductVariant>();

        formData.variants.forEach(v => {
            const newSelections = { ...v.selections };
            if (optName && newSelections[optName] !== undefined) {
                delete newSelections[optName];
            }
            const newKey = buildCombinationKey(newSelections);
            if (!updatedVariantsMap.has(newKey)) {
                updatedVariantsMap.set(newKey, {
                    ...v,
                    combinationKey: newKey,
                    selections: newSelections,
                    sku: `${formData.code}-${Object.values(newSelections).join('-')}`
                });
            }
        });

        setFormData(prev => ({
            ...prev,
            variantOptions: newOptions,
            variants: Array.from(updatedVariantsMap.values())
        }));
    };

    const handleGlobalSalePriceChange = (value: number) => {
        const val = isNaN(value) ? undefined : value;
        setFormData(prev => ({
            ...prev,
            salePrice: val,
            // Automatically propagate global sale price to all variants
            variants: prev.variants.map(v => ({
                ...v,
                salePrice: val
            }))
        }));
    };

    // Llave canónica de una combinación
    const buildCombinationKey = (selections: Record<string, string>): string =>
        buildCombinationKeyStatic(selections);

    const generateVariants = () => {
        // 1. Volcar cualquier texto pendiente en los inputs de atributos (sin obligar a pulsar Enter antes)
        const flushedOptions = getOptionsWithFlushedDrafts(formData.variantOptions);
        setOptionDrafts({});

        // 2. Normalizar variantes actuales para no perder ninguna existente
        const { variants: currentNormalizedVariants } = normalizeAndSyncVariants(formData.variants, flushedOptions);

        // Determinar el primer atributo existente (para fusionar filas sin nombre o con el mismo nombre)
        const primaryExistingAttrName =
            flushedOptions.find(o => o.name.trim() !== '' && o.values.length > 0)?.name.trim() ||
            (currentNormalizedVariants[0] ? Object.keys(currentNormalizedVariants[0].selections)[0] : '') ||
            '';

        // 3. Consolidar opciones: fusionar atributos duplicados (ej. dos filas "Tono") y rescatar valores
        const consolidatedMap = new Map<string, VariantOption>();
        const consolidatedOrder: string[] = [];

        flushedOptions.forEach(opt => {
            let name = opt.name.trim();
            let vals = opt.values.map(v => v.trim()).filter(Boolean);

            // Si el usuario creó una fila nueva con "+ Agregar Atributo" y escribió el valor en "Nombre" dejando valores vacíos,
            // y ya existe un atributo principal, interpretarlo como un nuevo valor de ese atributo principal
            if (name !== '' && vals.length === 0 && primaryExistingAttrName && name.toLowerCase() !== primaryExistingAttrName.toLowerCase()) {
                vals = [name];
                name = primaryExistingAttrName;
            } else if (name === '' && vals.length > 0) {
                name = primaryExistingAttrName || 'Variante';
            }

            if (!name || vals.length === 0) return;

            const normKey = name.toLowerCase();
            if (!consolidatedMap.has(normKey)) {
                consolidatedOrder.push(normKey);
                consolidatedMap.set(normKey, {
                    ...opt,
                    name,
                    values: Array.from(new Set(vals))
                });
            } else {
                const existingOpt = consolidatedMap.get(normKey)!;
                existingOpt.values = Array.from(new Set([...existingOpt.values, ...vals]));
            }
        });

        // 4. PRESERVAR TODAS LAS VARIANTES EXISTENTES:
        // Incluir los valores de las variantes que ya están en la tabla para que agregar una nueva NUNCA borre las anteriores
        currentNormalizedVariants.forEach(v => {
            Object.entries(v.selections || {}).forEach(([k, val]) => {
                const cleanK = k.trim();
                const cleanV = String(val || '').trim();
                if (!cleanK || !cleanV) return;
                const normKey = cleanK.toLowerCase();
                if (!consolidatedMap.has(normKey)) {
                    consolidatedOrder.push(normKey);
                    consolidatedMap.set(normKey, {
                        name: cleanK,
                        values: [cleanV],
                        type: 'text'
                    });
                } else {
                    const existingOpt = consolidatedMap.get(normKey)!;
                    if (!existingOpt.values.some(ev => ev.toLowerCase() === cleanV.toLowerCase())) {
                        existingOpt.values = [...existingOpt.values, cleanV];
                    }
                }
            });
        });

        const validOptions = consolidatedOrder.map(k => consolidatedMap.get(k)!).filter(o => o.name !== '' && o.values.length > 0);

        if (validOptions.length === 0) {
            alert('Ingresa al menos un atributo con su nombre y al menos un valor para generar combinaciones.');
            return;
        }

        // Mapa de variantes existentes para preservar datos (precio, oferta, stock, sku, imagen, barcode, id)
        const existingMap = new Map<string, ProductVariant>();
        currentNormalizedVariants.forEach(v => {
            const key = v.combinationKey ?? buildCombinationKey(v.selections);
            existingMap.set(key, v);
            existingMap.set(key.toLowerCase(), v);
        });

        const generate = (
            optIdx: number,
            currentSelections: Record<string, string>
        ): ProductVariant[] => {
            if (optIdx === validOptions.length) {
                const key = buildCombinationKey(currentSelections);
                const existing = existingMap.get(key) || existingMap.get(key.toLowerCase());

                if (existing) {
                    return [{
                        ...existing,
                        combinationKey: key,
                        selections: { ...currentSelections },
                        sku: existing.sku || `${formData.code ? formData.code + '-' : ''}${Object.values(currentSelections).join('-')}`,
                    }];
                }

                return [{
                    id: generateId(),
                    combinationKey: key,
                    sku: `${formData.code ? formData.code + '-' : ''}${Object.values(currentSelections).join('-')}`,
                    selections: { ...currentSelections },
                    price: formData.price,
                    salePrice: formData.salePrice,
                    stock: 0,
                    branchStock: {},
                    image: ''
                }];
            }

            const option = validOptions[optIdx];
            return option.values.reduce<ProductVariant[]>((acc, val) => [
                ...acc,
                ...generate(optIdx + 1, { ...currentSelections, [option.name]: val })
            ], []);
        };

        const generatedVariants = generate(0, {});

        // Garantizar que ninguna variante previa con ID propio se pierda si tenía estructura manual distinta
        const generatedIds = new Set(generatedVariants.map(v => v.id));
        const generatedKeys = new Set(generatedVariants.map(v => (v.combinationKey || buildCombinationKey(v.selections)).toLowerCase()));
        const preservedExtra = currentNormalizedVariants.filter(
            v => !generatedIds.has(v.id) && !generatedKeys.has((v.combinationKey || buildCombinationKey(v.selections)).toLowerCase())
        );

        const finalVariants = [...preservedExtra, ...generatedVariants];
        setFormData(prev => ({
            ...prev,
            variantOptions: validOptions,
            variants: finalVariants
        }));
    };

    const handleAddManualVariant = () => {
        setFormData(prev => {
            const { variants: currentVars, variantOptions: currentOpts } = normalizeAndSyncVariants(prev.variants, prev.variantOptions);
            const nextIndex = currentVars.length + 1;
            const initialSelections: Record<string, string> = {};

            if (currentOpts.length > 0) {
                currentOpts.forEach((opt, idx) => {
                    const attrName = opt.name.trim() || 'Variante';
                    if (idx === 0) {
                        // Generar un valor único para que no colisione con la primera variante existente
                        let candidate = `Opción ${nextIndex}`;
                        let counter = nextIndex;
                        while (opt.values.some(v => v.toLowerCase() === candidate.toLowerCase())) {
                            counter++;
                            candidate = `Opción ${counter}`;
                        }
                        initialSelections[attrName] = candidate;
                    } else {
                        initialSelections[attrName] = opt.values[0] || `Opción ${nextIndex}`;
                    }
                });
            } else {
                initialSelections['Variante'] = `Variante ${nextIndex}`;
            }

            const key = buildCombinationKey(initialSelections);
            const newV: ProductVariant = {
                id: generateId(),
                combinationKey: key,
                sku: `${prev.code ? prev.code + '-' : ''}${Object.values(initialSelections).join('-')}`,
                selections: initialSelections,
                price: prev.price,
                salePrice: prev.salePrice,
                stock: 0,
                branchStock: {},
                image: ''
            };

            const nextVariants = [...currentVars, newV];
            const synced = normalizeAndSyncVariants(nextVariants, currentOpts);
            return {
                ...prev,
                variants: synced.variants,
                variantOptions: synced.variantOptions
            };
        });
    };

    const removeVariant = (idx: number) => {
        if (window.confirm('¿Estás seguro de que deseas eliminar esta variante?')) {
            const remainingVariants = formData.variants.filter((_, i) => i !== idx);

            if (remainingVariants.length === 0) {
                setFormData(prev => ({
                    ...prev,
                    variants: [],
                    variantOptions: []
                }));
                return;
            }

            const updatedOptions = formData.variantOptions
                .map(opt => ({
                    ...opt,
                    values: opt.values.filter(val => remainingVariants.some(v => v.selections && v.selections[opt.name] === val))
                }))
                .filter(opt => opt.values.length > 0);

            setFormData(prev => ({
                ...prev,
                variants: remainingVariants,
                variantOptions: updatedOptions
            }));
        }
    };

    const handleClearAllVariants = () => {
        if (window.confirm('¿Deseas eliminar TODAS las variantes y convertir este producto en un producto simple (sin variantes)?')) {
            setFormData(prev => ({
                ...prev,
                variantOptions: [],
                variants: []
            }));
        }
    };

    const updateVariant = (idx: number, field: keyof ProductVariant, value: any) => {
        const newVariants = [...formData.variants];
        newVariants[idx] = { ...newVariants[idx], [field]: value };
        setFormData(prev => ({ ...prev, variants: newVariants }));
    };

    const hasVariants = formData.variants.length > 0;
    const isGlobalView = currentBranch?.id === 0;
    const isExistingProduct = Boolean(product && product.id);

    const handleStockAdjustmentSuccess = async () => {
        setShowStockAdjustment(false);
        if (product?.id) {
            try {
                const fresh = await api.getProduct(product.id);
                if (fresh) {
                    setFormData(prev => ({
                        ...prev,
                        stock: fresh.stock,
                        globalStock: fresh.globalStock,
                        variants: (prev.variants || []).map(v => {
                            const freshV = fresh.variants?.find(fv => fv.id === v.id);
                            return freshV ? { ...v, stock: freshV.stock } : v;
                        })
                    }));
                }
            } catch (e) {
                console.error("Error recargando producto tras ajuste:", e);
            }
        }
    };

    // --- GESTIÓN ERGONÓMICA DE IMÁGENES ---
    const handleRemoveImage = (indexToRemove: number) => {
        setFormData(prev => ({
            ...prev,
            images: prev.images.filter((_, i) => i !== indexToRemove)
        }));
    };

    const handleSetMainImage = (indexToMain: number) => {
        if (indexToMain === 0) return;
        setFormData(prev => {
            const nextImages = [...prev.images];
            const [selected] = nextImages.splice(indexToMain, 1);
            nextImages.unshift(selected);
            return { ...prev, images: nextImages };
        });
    };

    // --- CROPPER HANDLERS ---
    const handleFileSelect = (file: File, type: 'main' | 'variant', index?: number) => {
        const reader = new FileReader();
        reader.readAsDataURL(file);
        reader.onload = () => {
            setCropImage(reader.result as string);
            setCroppingTarget({ type, index });
        };
    };

    const handleCropComplete = async (croppedBlob: Blob) => {
        if (!croppingTarget) return;

        try {
            const file = new File([croppedBlob], "cropped_image.jpg", { type: "image/jpeg" });
            const url = await api.uploadImage(file);

            if (croppingTarget.type === 'main') {
                setFormData(prev => ({ ...prev, images: [...prev.images, url] }));
            } else if (croppingTarget.type === 'variant' && croppingTarget.index !== undefined) {
                updateVariant(croppingTarget.index, 'image', url);
            }
        } catch (error) {
            console.error("Error uploading cropped image:", error);
            alert("Error al subir la imagen recortada.");
        } finally {
            setCropImage(null);
            setCroppingTarget(null);
        }
    };

    // --- ESCÁNER DE CÓDIGO DE BARRAS DE FÁBRICA ---
    const handleOpenScanner = (target: 'main' | 'variant', index?: number) => {
        setScanningTarget({ type: target, index });
        setScannerOpen(true);
    };

    const handleBarcodeDetected = (scannedCode: string) => {
        if (scanningTarget?.type === 'variant' && scanningTarget.index !== undefined) {
            updateVariant(scanningTarget.index, 'barcodeEan', scannedCode);
        } else {
            setFormData(prev => ({
                ...prev,
                barcodeEan: scannedCode
            }));
        }
        setScannerOpen(false);
        setScanningTarget(null);
    };

    return (
        <div className="fixed inset-0 z-[100] flex sm:items-center sm:justify-center bg-black/75 backdrop-blur-md sm:p-4">
            {/* Backdrop click (solo desktop) */}
            <div className="hidden sm:block absolute inset-0" onClick={onClose} />

            {/* Modal Container: Fullscreen en Móvil, Floating Window en Desktop */}
            <div className="bg-white dark:bg-zinc-900 w-full h-[100dvh] sm:h-auto sm:max-h-[92vh] sm:max-w-4xl sm:rounded-3xl shadow-2xl relative flex flex-col border-0 sm:border sm:border-white/10 overflow-hidden animate-slide-up">

                {/* ── STICKY HEADER ── */}
                <div className="p-4 sm:p-5 border-b border-gray-150 dark:border-white/10 flex justify-between items-center bg-gray-50/80 dark:bg-zinc-950/80 backdrop-blur-md shrink-0 z-20">
                    <div className="min-w-0 pr-3">
                        <div className="flex items-center gap-2">
                            <h3 className="text-lg sm:text-xl font-bold dark:text-white truncate">
                                {product ? 'Editar Producto' : 'Nuevo Producto'}
                            </h3>
                            {formData.barcodeEan && (
                                <span className="hidden sm:inline-flex items-center gap-1 bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 text-[10px] font-bold px-2 py-0.5 rounded-full border border-emerald-500/20">
                                    <Barcode size={11} /> Escaneado
                                </span>
                            )}
                        </div>
                        <p className="text-xs text-gray-500 font-semibold flex items-center gap-1.5 mt-0.5 truncate">
                            <MapPin size={12} className={isGlobalView ? 'text-purple-500 shrink-0' : 'text-orange-500 shrink-0'} />
                            <span className="truncate">
                                {isGlobalView
                                    ? 'Editando Maestro Global (Stock Sumado)'
                                    : `Sede: ${currentBranch?.name || 'Principal'}`}
                            </span>
                        </p>
                    </div>

                    <button
                        onClick={onClose}
                        className="w-10 h-10 flex items-center justify-center text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-white hover:bg-gray-200/60 dark:hover:bg-white/10 rounded-full transition-colors active:scale-90 shrink-0"
                        title="Cerrar modal"
                        aria-label="Cerrar"
                    >
                        <X size={20} />
                    </button>
                </div>

                {/* ── SEGMENTED TABS (Móvil First Touch Friendly) ── */}
                <div className="flex border-b border-gray-150 dark:border-white/10 bg-gray-100/50 dark:bg-black/30 p-1.5 sm:p-2 gap-1.5 shrink-0">
                    <button
                        type="button"
                        onClick={() => setActiveTab('info')}
                        className={`flex-1 py-2.5 px-3 rounded-xl text-xs font-bold transition-all flex items-center justify-center gap-2 select-none active:scale-[0.98] ${
                            activeTab === 'info'
                                ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-sm'
                                : 'text-gray-500 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white'
                        }`}
                    >
                        <Info size={14} />
                        <span>Información General</span>
                        {formData.images.length > 0 && (
                            <span className="bg-gray-200/80 dark:bg-white/10 text-gray-700 dark:text-gray-300 text-[10px] font-black px-1.5 py-0.2 rounded-full">
                                {formData.images.length}
                            </span>
                        )}
                    </button>

                    <button
                        type="button"
                        onClick={() => setActiveTab('variants')}
                        className={`flex-1 py-2.5 px-3 rounded-xl text-xs font-bold transition-all flex items-center justify-center gap-2 select-none active:scale-[0.98] ${
                            activeTab === 'variants'
                                ? 'bg-white dark:bg-zinc-800 text-ios-blue shadow-sm'
                                : 'text-gray-500 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white'
                        }`}
                    >
                        <Layers size={14} />
                        <span>Variantes y Stock</span>
                        {formData.variants.length > 0 && (
                            <span className="bg-ios-blue text-white text-[10px] font-black px-1.5 py-0.2 rounded-full">
                                {formData.variants.length}
                            </span>
                        )}
                    </button>
                </div>

                {/* ── SCROLLABLE CONTENT ── */}
                <div className="flex-1 overflow-y-auto p-4 sm:p-6 bg-gray-50/50 dark:bg-black/20 space-y-5 pb-28 sm:pb-6">
                    {activeTab === 'info' ? (
                        <div className="space-y-5">
                            {/* BLOQUE 1: IDENTIFICACIÓN PRINCIPAL */}
                            <div className="bg-white dark:bg-zinc-900/90 p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-gray-150 dark:border-white/5 shadow-sm space-y-4">
                                <h4 className="text-xs font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500 flex items-center gap-2">
                                    <Tag size={13} /> Datos Principales
                                </h4>

                                <Input
                                    label="Nombre del Producto"
                                    value={formData.title}
                                    onChange={e => setFormData({ ...formData, title: e.target.value })}
                                    placeholder="Ej: Camiseta Básica Algodón"
                                    className="text-base"
                                />

                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                                    <Input
                                        label="Código / SKU"
                                        value={formData.code}
                                        onChange={e => setFormData({ ...formData, code: e.target.value })}
                                        placeholder="Ej: CAM-001"
                                    />

                                    <div>
                                        <label className="text-xs font-semibold text-gray-500 uppercase ml-1 block mb-1.5">
                                            Categoría Principal
                                        </label>
                                        <select
                                            className="w-full bg-gray-50/70 dark:bg-black/30 border border-transparent focus:border-ios-blue/50 rounded-2xl px-4 py-3 outline-none text-sm dark:text-white transition"
                                            value={formData.category}
                                            onChange={e => {
                                                const newPrimary = e.target.value;
                                                setFormData(prev => ({
                                                    ...prev,
                                                    category: newPrimary,
                                                    extraCategories: (prev.extraCategories ?? []).filter(c => c !== newPrimary)
                                                }));
                                            }}
                                        >
                                            {categories.map(c => <option key={c.id} value={c.name}>{c.name}</option>)}
                                        </select>
                                    </div>
                                </div>

                                {/* Multi-Categoría Adicional */}
                                {categories.length > 1 && (
                                    <div className="pt-2">
                                        <label className="text-xs font-semibold text-gray-500 uppercase ml-1 block mb-1.5">
                                            También visible en categorías
                                            {(formData.extraCategories ?? []).length > 0 && (
                                                <span className="ml-2 bg-ios-blue text-white text-[9px] font-black px-2 py-0.5 rounded-full">
                                                    +{(formData.extraCategories ?? []).length}
                                                </span>
                                            )}
                                        </label>
                                        <div className="bg-gray-50 dark:bg-black/30 border border-gray-100 dark:border-white/5 rounded-2xl p-3 space-y-1.5 max-h-36 overflow-y-auto">
                                            {categories
                                                .filter(c => c.name !== formData.category)
                                                .map(c => {
                                                    const isChecked = (formData.extraCategories ?? []).includes(c.name);
                                                    return (
                                                        <label
                                                            key={c.id}
                                                            className={`flex items-center gap-2.5 px-2.5 py-1.5 rounded-xl cursor-pointer transition-colors select-none ${
                                                                isChecked
                                                                    ? 'bg-blue-50 dark:bg-blue-900/30'
                                                                    : 'hover:bg-gray-100 dark:hover:bg-white/5'
                                                            }`}
                                                        >
                                                            <input
                                                                type="checkbox"
                                                                className="w-4 h-4 accent-blue-600 rounded"
                                                                checked={isChecked}
                                                                onChange={e => {
                                                                    const extras = formData.extraCategories ?? [];
                                                                    setFormData(prev => ({
                                                                        ...prev,
                                                                        extraCategories: e.target.checked
                                                                            ? [...extras, c.name]
                                                                            : extras.filter(x => x !== c.name)
                                                                    }));
                                                                }}
                                                            />
                                                            <span className={`text-xs font-medium ${
                                                                isChecked ? 'text-ios-blue dark:text-blue-300 font-bold' : 'dark:text-gray-300'
                                                            }`}>
                                                                {c.name}
                                                            </span>
                                                        </label>
                                                    );
                                                })
                                            }
                                        </div>
                                    </div>
                                )}
                            </div>

                            {/* BLOQUE 2: CÓDIGO DE BARRAS DE FÁBRICA / ESCÁNER CÁMARA */}
                            <div className="bg-white dark:bg-zinc-900/90 p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-gray-150 dark:border-white/5 shadow-sm space-y-3">
                                <div className="flex items-center justify-between flex-wrap gap-2">
                                    <label className="text-xs font-bold uppercase tracking-wider text-gray-500 flex items-center gap-1.5">
                                        <Barcode size={15} /> Código de Barras / Fábrica
                                    </label>
                                    {formData.barcodeEan ? (
                                        <span className="text-[10px] bg-emerald-50 dark:bg-emerald-950/40 text-emerald-600 dark:text-emerald-400 font-bold px-2 py-0.5 rounded-full border border-emerald-200 dark:border-emerald-800 flex items-center gap-1">
                                            <CheckCircle2 size={10} /> Código de Fábrica Asignado
                                        </span>
                                    ) : (
                                        <span className="text-[10px] text-gray-400 font-medium">
                                            Se autogenera EAN-13 si se deja vacío
                                        </span>
                                    )}
                                </div>

                                <div className="flex gap-2">
                                    <div className="relative flex-1">
                                        <input
                                            type="text"
                                            value={formData.barcodeEan || ''}
                                            onChange={e => setFormData({ ...formData, barcodeEan: e.target.value })}
                                            placeholder="Escanea o ingresa el código del empaque..."
                                            className="w-full bg-gray-50/70 dark:bg-black/30 border border-transparent focus:border-ios-blue/50 rounded-2xl px-4 py-3 outline-none text-sm font-mono dark:text-white transition pr-9"
                                        />
                                        {formData.barcodeEan && (
                                            <button
                                                type="button"
                                                onClick={() => setFormData({ ...formData, barcodeEan: '' })}
                                                className="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-red-500 p-1 transition"
                                                title="Limpiar código para usar autogenerado"
                                            >
                                                <X size={15} />
                                            </button>
                                        )}
                                    </div>

                                    {/* BOTÓN ESCANEAR CON CÁMARA */}
                                    <button
                                        type="button"
                                        onClick={() => handleOpenScanner('main')}
                                        className="px-3.5 sm:px-4 py-3 bg-ios-blue hover:bg-blue-600 text-white rounded-2xl transition-all shadow-md shadow-blue-500/20 font-bold text-xs flex items-center gap-1.5 active:scale-95 shrink-0"
                                        title="Escanear código de barras con la cámara del celular"
                                    >
                                        <Camera size={16} />
                                        <span className="hidden xs:inline">Escanear</span>
                                    </button>
                                </div>

                                {/* Preview EAN-13 inline con botón de imprimir */}
                                {ean13 && barcodeSVGPreview && (
                                    <div className="bg-gray-50 dark:bg-black/30 border border-gray-150 dark:border-white/5 rounded-2xl p-3 flex items-center justify-between gap-3">
                                        <div
                                            className="flex-1 overflow-hidden flex items-center justify-center max-w-[220px] sm:max-w-none"
                                            dangerouslySetInnerHTML={{ __html: barcodeSVGPreview }}
                                        />
                                        <div className="flex flex-col items-end gap-1.5 shrink-0">
                                            <span className="text-[10px] font-mono text-gray-500 dark:text-gray-400 tracking-widest font-bold">
                                                {ean13}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => setShowBarcodePrint(true)}
                                                className="flex items-center gap-1.5 text-[11px] font-bold text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/30 px-3 py-1.5 rounded-xl hover:bg-indigo-100 dark:hover:bg-indigo-900/40 transition-colors active:scale-95"
                                            >
                                                <Printer size={12} /> Imprimir
                                            </button>
                                        </div>
                                    </div>
                                )}
                            </div>

                            {/* PLUGIN JOYERÍA: Campos de peso y metal si está activo */}
                            {isJewelryPluginEnabled && (
                                <ProductJewelryFields
                                    formData={formData}
                                    onChange={(updates) => setFormData((prev) => ({ ...prev, ...updates }))}
                                    metalRates={settings?.jewelry_metal_rates}
                                    exchangeRate={activeExchangeRate}
                                    activeCurrencySymbol={activeCurrencySymbol}
                                />
                            )}

                            {/* BLOQUE 3: PRECIOS Y STOCK (Ergonomía Móvil) */}
                            <div className="bg-white dark:bg-zinc-900/90 p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-gray-150 dark:border-white/5 shadow-sm space-y-4">
                                <h4 className="text-xs font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500">
                                    Precios e Inventario
                                </h4>

                                <div className="grid grid-cols-2 sm:grid-cols-3 gap-3">
                                    <div className="col-span-1">
                                        <Input
                                            label={isJewelryPluginEnabled && formData.pricingType === 'by_weight' ? "Precio ($) [Auto]" : "Precio Venta ($)"}
                                            type="number"
                                            value={formData.price}
                                            onChange={e => setFormData({ ...formData, price: parseFloat(e.target.value) || 0 })}
                                            disabled={isJewelryPluginEnabled && formData.pricingType === 'by_weight'}
                                        />
                                    </div>

                                    <div className="col-span-1">
                                        <Input
                                            label="Oferta ($)"
                                            type="number"
                                            value={formData.salePrice || ''}
                                            onChange={e => handleGlobalSalePriceChange(parseFloat(e.target.value))}
                                            placeholder="Opcional"
                                        />
                                    </div>

                                    <div className="col-span-2 sm:col-span-1">
                                        <Input
                                            label="Costo ($)"
                                            type="number"
                                            value={formData.cost}
                                            onChange={e => setFormData({ ...formData, cost: parseFloat(e.target.value) || 0 })}
                                        />
                                    </div>
                                </div>

                                {/* Control de Stock */}
                                <div className={`bg-gray-50 dark:bg-black/30 p-4 rounded-2xl border border-gray-100 dark:border-white/5 ${(hasVariants || isGlobalView) ? 'opacity-90' : ''}`}>
                                    <div className="flex justify-between items-center mb-2">
                                        <label className="text-xs font-bold text-gray-500 uppercase">
                                            Stock {isGlobalView ? 'Total Global' : currentBranch?.name}
                                        </label>
                                        <span className="text-xs font-mono text-gray-400">Unidades</span>
                                    </div>
                                    <div className="flex items-center justify-between gap-3 bg-white dark:bg-zinc-800/80 p-1.5 rounded-2xl border border-gray-200/80 dark:border-white/10 shadow-xs">
                                        <button
                                            type="button"
                                            disabled={hasVariants || isGlobalView}
                                            onClick={() => setFormData(prev => ({ ...prev, stock: Math.max(0, (Number(prev.stock) || 0) - 1) }))}
                                            className="w-12 h-12 sm:w-11 sm:h-11 shrink-0 flex items-center justify-center bg-gray-100 dark:bg-zinc-700 text-gray-700 dark:text-white rounded-xl shadow-xs hover:bg-gray-200 dark:hover:bg-zinc-600 disabled:opacity-40 active:scale-90 transition border border-black/5 dark:border-white/5"
                                            title="Restar 1 unidad"
                                        >
                                            <Minus size={20} className="stroke-[2.5]" />
                                        </button>
                                        <div className="flex-1 min-w-0 flex items-center justify-center">
                                            <input
                                                type="number"
                                                min="0"
                                                disabled={hasVariants || isGlobalView}
                                                className="w-full text-center bg-transparent text-2xl sm:text-3xl font-black outline-none dark:text-white disabled:opacity-50 py-1 [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none"
                                                placeholder="0"
                                                value={formData.stock === 0 ? '0' : formData.stock}
                                                onFocus={e => e.target.select()}
                                                onChange={e => {
                                                    const raw = e.target.value.replace(/^0+(?=\d)/, '');
                                                    const val = raw === '' ? 0 : Math.max(0, parseInt(raw, 10) || 0);
                                                    setFormData(prev => ({ ...prev, stock: val }));
                                                }}
                                            />
                                        </div>
                                        <button
                                            type="button"
                                            disabled={hasVariants || isGlobalView}
                                            onClick={() => setFormData(prev => ({ ...prev, stock: (Number(prev.stock) || 0) + 1 }))}
                                            className="w-12 h-12 sm:w-11 sm:h-11 shrink-0 flex items-center justify-center bg-ios-blue text-white rounded-xl shadow-md shadow-ios-blue/20 hover:bg-blue-600 disabled:opacity-40 active:scale-90 transition"
                                            title="Sumar 1 unidad"
                                        >
                                            <Plus size={20} className="stroke-[2.5]" />
                                        </button>
                                    </div>
                                    {hasVariants && (
                                        <p className="text-[11px] text-ios-blue font-bold mt-2.5 flex items-center gap-1.5 bg-blue-50 dark:bg-blue-900/20 p-2.5 rounded-xl">
                                            <Lock size={13} /> Stock sincronizado automáticamente con la suma de variantes.
                                        </p>
                                    )}
                                    {isExistingProduct && !hasVariants && !isGlobalView && (
                                        <div className="mt-2.5 p-2.5 rounded-xl bg-blue-50/70 dark:bg-blue-950/20 border border-blue-200/50 dark:border-blue-800/40 text-[11px] text-blue-700 dark:text-blue-300 flex items-center justify-between gap-2">
                                            <span className="flex items-center gap-1.5"><Info size={13} /> Modifica directamente o registra un ajuste con motivo.</span>
                                            <button
                                                type="button"
                                                onClick={() => setShowStockAdjustment(true)}
                                                className="px-2.5 py-1 bg-amber-600 hover:bg-amber-700 text-white rounded-lg font-bold text-[10px] shrink-0 active:scale-95 transition flex items-center gap-1 shadow-sm"
                                            >
                                                <SlidersHorizontal size={11} /> Ajustar con Kardex
                                            </button>
                                        </div>
                                    )}
                                    {isGlobalView && (
                                        <p className="text-[11px] text-purple-600 dark:text-purple-400 font-bold mt-2.5 flex items-center gap-1.5 bg-purple-50 dark:bg-purple-900/20 p-2.5 rounded-xl border border-purple-200 dark:border-purple-800/30">
                                            <Globe size={13} /> Vista Global: Stock consolidado de solo lectura. Selecciona una sede para registrar ajustes.
                                        </p>
                                    )}
                                    {product?.globalStock !== undefined && !isGlobalView && (
                                        <p className="text-[11px] text-gray-400 mt-2 flex items-center gap-1">
                                            <Globe size={13} /> Existencia Global en todas las sedes: {product.globalStock} u.
                                        </p>
                                    )}
                                </div>
                            </div>

                            {/* BLOQUE 4: GESTIÓN DE IMÁGENES (MOBILE-FIRST SENIOR) */}
                            <div className="bg-white dark:bg-zinc-900/90 p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-gray-150 dark:border-white/5 shadow-sm space-y-3">
                                <div className="flex items-center justify-between">
                                    <label className="text-xs font-bold uppercase tracking-wider text-gray-500">
                                        Galería de Fotos ({formData.images.length})
                                    </label>
                                    <span className="text-[11px] text-gray-400">
                                        La 1ª foto es la portada
                                    </span>
                                </div>

                                <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-3">
                                    {formData.images.map((img, idx) => (
                                        <div
                                            key={idx}
                                            className={`relative aspect-square rounded-2xl overflow-hidden border-2 transition-all group ${
                                                idx === 0
                                                    ? 'border-ios-blue shadow-md shadow-ios-blue/10 ring-2 ring-ios-blue/20'
                                                    : 'border-gray-200 dark:border-white/10 hover:border-gray-300 dark:hover:border-white/20'
                                            }`}
                                        >
                                            <img
                                                src={img}
                                                alt={`Producto ${idx + 1}`}
                                                className="w-full h-full object-cover"
                                                loading="lazy"
                                            />

                                            {/* Badge Portada */}
                                            {idx === 0 && (
                                                <span className="absolute top-2 left-2 bg-ios-blue text-white text-[10px] font-black px-2 py-0.5 rounded-lg flex items-center gap-1 shadow-md pointer-events-none z-10">
                                                    <Star size={10} className="fill-white" /> Portada
                                                </span>
                                            )}

                                            {/* BOTÓN ELIMINAR FOTO: Siempre visible y táctil en esquina superior derecha */}
                                            <button
                                                type="button"
                                                onClick={(e) => {
                                                    e.stopPropagation();
                                                    handleRemoveImage(idx);
                                                }}
                                                className="absolute top-2 right-2 w-7 h-7 sm:w-8 sm:h-8 rounded-full bg-red-600 hover:bg-red-700 text-white flex items-center justify-center shadow-lg active:scale-90 transition-transform cursor-pointer z-10 border border-white/20"
                                                title="Eliminar imagen"
                                                aria-label="Eliminar imagen"
                                            >
                                                <Trash2 size={14} />
                                            </button>

                                            {/* Botón Convertir en Portada */}
                                            {idx > 0 && (
                                                <button
                                                    type="button"
                                                    onClick={() => handleSetMainImage(idx)}
                                                    className="absolute bottom-2 left-2 bg-black/75 hover:bg-ios-blue text-white text-[10px] font-bold px-2 py-1 rounded-lg backdrop-blur-md transition shadow flex items-center gap-1 active:scale-95 z-10"
                                                    title="Convertir en portada principal"
                                                >
                                                    <Star size={10} /> Portada
                                                </button>
                                            )}
                                        </div>
                                    ))}

                                    {/* Cuadro de Carga de Nueva Foto */}
                                    <div className="aspect-square">
                                        <ImageUploader
                                            value=""
                                            onChange={url => setFormData({ ...formData, images: [...formData.images, url] })}
                                            onFileUpload={(file) => handleFileSelect(file, 'main')}
                                            placeholder={
                                                <div className="flex flex-col items-center justify-center gap-1 text-gray-400 dark:text-zinc-500">
                                                    <Plus size={26} />
                                                    <span className="text-[11px] font-bold">Añadir foto</span>
                                                </div>
                                            }
                                            aspectRatio="square"
                                            className="h-full rounded-2xl"
                                        />
                                    </div>
                                </div>
                            </div>

                            {/* BLOQUE 5: DESCRIPCIÓN Y VISIBILIDAD */}
                            <div className="bg-white dark:bg-zinc-900/90 p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-gray-150 dark:border-white/5 shadow-sm space-y-4">
                                <div className="space-y-1.5">
                                    <label className="text-xs font-semibold text-gray-500 uppercase ml-1">
                                        Descripción del Producto
                                    </label>
                                    <textarea
                                        className="w-full bg-gray-50/70 dark:bg-black/30 border border-transparent focus:border-ios-blue/50 rounded-2xl px-4 py-3 outline-none text-sm dark:text-white min-h-[110px] transition"
                                        value={formData.description}
                                        onChange={e => setFormData({ ...formData, description: e.target.value })}
                                        placeholder="Escribe detalles, materiales, garantía o especificaciones..."
                                    />
                                </div>

                                <div className="flex items-center justify-between bg-gray-50 dark:bg-black/30 p-3.5 rounded-2xl border border-gray-100 dark:border-white/5">
                                    <div>
                                        <span className="text-sm font-bold dark:text-white block">Visible en Tienda Online</span>
                                        <span className="text-xs text-gray-400">Si está desactivado, solo aparecerá en el inventario interno / POS.</span>
                                    </div>
                                    <div
                                        onClick={() => setFormData({ ...formData, isVisible: !formData.isVisible })}
                                        className={`w-13 h-7 rounded-full p-1 cursor-pointer transition-colors shrink-0 ${formData.isVisible ? 'bg-green-500' : 'bg-gray-300 dark:bg-zinc-700'}`}
                                    >
                                        <div className={`w-5 h-5 bg-white rounded-full shadow-md transform transition-transform ${formData.isVisible ? 'translate-x-6' : 'translate-x-0'}`} />
                                    </div>
                                </div>
                            </div>
                        </div>
                    ) : (
                        /* PESTAÑA: VARIANTES Y STOCK */
                        <div className="space-y-5">
                            {/* Generador de Opciones */}
                            <div className="bg-white dark:bg-zinc-900/90 p-4 sm:p-5 rounded-2xl sm:rounded-3xl border border-gray-150 dark:border-white/5 shadow-sm space-y-4">
                                <div className="flex items-center justify-between">
                                    <h4 className="text-xs font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500">
                                        Configuración de Atributos
                                    </h4>
                                    <span className="text-[11px] text-gray-400">
                                        Ej: Talla, Color, Material
                                    </span>
                                </div>

                                {formData.variantOptions.map((opt, idx) => (
                                    <div key={idx} className="flex flex-col sm:flex-row gap-2.5 p-3.5 bg-gray-50 dark:bg-black/30 rounded-2xl border border-gray-100 dark:border-white/5 items-start sm:items-center">
                                        <input
                                            className="bg-transparent font-bold text-sm outline-none w-full sm:w-40 dark:text-white border-b border-gray-200 dark:border-white/10 sm:border-b-0 pb-1 sm:pb-0"
                                            placeholder="Nombre (Ej: Talla, Color)"
                                            value={opt.name}
                                            onChange={e => updateOption(idx, 'name', e.target.value)}
                                        />
                                        <div className="hidden sm:block h-6 w-[1px] bg-gray-300 dark:bg-zinc-700 self-center" />
                                        <OptionValuesTagInput
                                            values={opt.values}
                                            onChange={newVals => updateOption(idx, 'values', newVals)}
                                            draft={optionDrafts[idx] || ''}
                                            onDraftChange={val => setOptionDrafts(prev => ({ ...prev, [idx]: val }))}
                                        />
                                        <button
                                            type="button"
                                            onClick={() => removeOption(idx)}
                                            className="text-red-400 hover:text-red-600 p-2 rounded-xl hover:bg-red-50 dark:hover:bg-red-900/20 self-end sm:self-center transition"
                                            title="Eliminar atributo"
                                        >
                                            <Trash2 size={16} />
                                        </button>
                                    </div>
                                ))}

                                <div className="flex gap-2.5 items-center flex-wrap pt-1">
                                    <Button variant="secondary" onClick={addOption} className="text-xs h-10 px-4">
                                        <Plus size={14} className="mr-1" /> Agregar Atributo
                                    </Button>
                                    <Button onClick={generateVariants} className="text-xs h-10 bg-ios-blue text-white px-4">
                                        {formData.variants.length === 0 ? 'Generar Combinaciones' : 'Actualizar Combinaciones'}
                                    </Button>
                                    <Button variant="secondary" onClick={handleAddManualVariant} className="text-xs h-10 px-3.5 border-dashed border-gray-300 dark:border-zinc-700">
                                        <Plus size={14} className="mr-1" /> Variante Manual
                                    </Button>
                                    {(formData.variants.length > 0 || formData.variantOptions.length > 0) && (
                                        <button
                                            type="button"
                                            onClick={handleClearAllVariants}
                                            className="text-xs h-10 px-3.5 rounded-xl border border-red-200 dark:border-red-900/40 text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-900/20 font-bold flex items-center gap-1.5 transition ml-auto"
                                            title="Eliminar todas las variantes y atributos"
                                        >
                                            <Trash2 size={13} /> Limpiar Todo
                                        </button>
                                    )}
                                </div>
                            </div>

                            {/* LISTADO DE VARIANTES */}
                            {formData.variants.length > 0 && (
                                <>
                                    {/* ── MOBILE CARDS (Variantes en Teléfonos Móviles) ── */}
                                    <div className="md:hidden space-y-3.5">
                                        <div className="p-3 bg-blue-50 dark:bg-blue-900/20 text-xs text-blue-700 dark:text-blue-300 font-medium rounded-2xl flex items-center gap-1.5">
                                            <MapPin size={13} /> Editando inventario de: <b>{currentBranch?.name || 'Sede'}</b>
                                        </div>

                                        {formData.variants.map((v, idx) => (
                                            <div key={idx} className="bg-white dark:bg-zinc-900 p-4 rounded-2xl border border-gray-150 dark:border-white/5 shadow-sm space-y-3 relative">
                                                <div className="flex items-start justify-between gap-2 pr-8">
                                                    <div className="flex flex-wrap gap-1.5 items-center">
                                                        {Object.entries(v.selections).map(([k, val]) => (
                                                            <span key={k} className="inline-flex items-center gap-1 text-xs bg-gray-100 dark:bg-white/10 px-2 py-0.5 rounded-lg text-gray-700 dark:text-gray-200 font-bold border border-black/5 dark:border-white/5">
                                                                <span className="text-[10px] uppercase text-gray-400 font-normal">{k}:</span>
                                                                <input
                                                                    className="bg-transparent outline-none w-auto max-w-[90px] font-bold text-xs text-gray-800 dark:text-white"
                                                                    value={val}
                                                                    onChange={e => {
                                                                        const newVal = e.target.value;
                                                                        const newSelections = { ...v.selections, [k]: newVal };
                                                                        const newKey = buildCombinationKey(newSelections);
                                                                        const updated = [...formData.variants];
                                                                        updated[idx] = { ...v, selections: newSelections, combinationKey: newKey };
                                                                        setFormData(prev => ({ ...prev, variants: updated }));
                                                                    }}
                                                                    onBlur={() => {
                                                                        setFormData(prev => {
                                                                            const synced = normalizeAndSyncVariants(prev.variants, prev.variantOptions);
                                                                            return {
                                                                                ...prev,
                                                                                variants: synced.variants,
                                                                                variantOptions: synced.variantOptions.map(opt => ({
                                                                                    ...opt,
                                                                                    values: opt.values.filter(ov =>
                                                                                        synced.variants.some(sv => sv.selections && sv.selections[opt.name] === ov)
                                                                                    )
                                                                                })).filter(opt => opt.values.length > 0)
                                                                            };
                                                                        });
                                                                    }}
                                                                />
                                                            </span>
                                                        ))}
                                                    </div>
                                                    <button
                                                        type="button"
                                                        onClick={() => removeVariant(idx)}
                                                        className="absolute top-3 right-3 text-red-400 hover:text-red-600 p-2 rounded-xl hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                                                        title="Eliminar variante"
                                                    >
                                                        <Trash2 size={16} />
                                                    </button>
                                                </div>

                                                <div className="flex gap-3">
                                                    <div className="w-16 h-16 rounded-xl overflow-hidden shrink-0 border border-gray-200 dark:border-white/10">
                                                        <ImageUploader
                                                            value={v.image || ''}
                                                            onChange={(url) => updateVariant(idx, 'image', url)}
                                                            onFileUpload={(file) => handleFileSelect(file, 'variant', idx)}
                                                            className="h-full w-full !p-0"
                                                            aspectRatio="square"
                                                            placeholder={<Upload size={14} className="text-gray-400" />}
                                                        />
                                                    </div>

                                                    <div className="flex-1 grid grid-cols-2 gap-2">
                                                        <div className="space-y-1">
                                                            <label className="text-[9px] text-gray-400 uppercase font-bold block">SKU</label>
                                                            <input
                                                                className="text-xs font-mono uppercase bg-transparent w-full outline-none border-b border-gray-200 dark:border-white/10 dark:text-white py-0.5"
                                                                value={v.sku}
                                                                onChange={e => updateVariant(idx, 'sku', e.target.value)}
                                                                placeholder="SKU"
                                                            />
                                                        </div>

                                                        {/* ESCANEAR BARCODE EN VARIANTE MÓVIL */}
                                                        <div className="space-y-1">
                                                            <label className="text-[9px] text-gray-400 uppercase font-bold flex items-center justify-between">
                                                                <span>Barcode</span>
                                                                {v.barcodeEan && <span className="text-emerald-500 font-bold text-[8px]">✓ Fábrica</span>}
                                                            </label>
                                                            <div className="flex items-center gap-1">
                                                                <input
                                                                    className="text-xs font-mono bg-transparent w-full outline-none border-b border-gray-200 dark:border-white/10 dark:text-white py-0.5"
                                                                    value={v.barcodeEan || ''}
                                                                    onChange={e => updateVariant(idx, 'barcodeEan', e.target.value)}
                                                                    placeholder="Auto"
                                                                />
                                                                <button
                                                                    type="button"
                                                                    onClick={() => handleOpenScanner('variant', idx)}
                                                                    className="p-1.5 text-ios-blue hover:bg-blue-50 dark:hover:bg-blue-900/30 rounded-lg transition shrink-0 active:scale-90"
                                                                    title="Escanear con cámara"
                                                                >
                                                                    <Camera size={14} />
                                                                </button>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>

                                                {/* Precios y Stock de la variante (Mobile-First Ergonomía) */}
                                                <div className="grid grid-cols-2 sm:grid-cols-3 gap-2.5 pt-2 border-t border-gray-150 dark:border-white/5 items-end">
                                                    <div>
                                                        <label className="text-[10px] text-gray-400 uppercase font-bold block mb-1">Precio ($)</label>
                                                        <input
                                                            type="number"
                                                            className="w-full bg-gray-50 dark:bg-black/30 rounded-xl p-2.5 text-xs font-bold dark:text-white outline-none [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none border border-gray-150 dark:border-white/5 focus:border-ios-blue"
                                                            value={v.price}
                                                            onFocus={e => e.target.select()}
                                                            onChange={e => updateVariant(idx, 'price', Number(e.target.value))}
                                                        />
                                                    </div>
                                                    <div>
                                                        <label className="text-[10px] text-gray-400 uppercase font-bold block mb-1">Oferta ($)</label>
                                                        <input
                                                            type="number"
                                                            placeholder="-"
                                                            className="w-full bg-gray-50 dark:bg-black/30 rounded-xl p-2.5 text-xs font-bold text-red-500 outline-none [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none border border-gray-150 dark:border-white/5 focus:border-ios-blue placeholder-gray-400"
                                                            value={v.salePrice || ''}
                                                            onFocus={e => e.target.select()}
                                                            onChange={e => updateVariant(idx, 'salePrice', parseFloat(e.target.value))}
                                                        />
                                                    </div>
                                                    <div className="col-span-2 sm:col-span-1">
                                                        <div className="flex justify-between items-center mb-1">
                                                            <label className="text-[10px] text-gray-400 uppercase font-bold block">Stock (Unidades)</label>
                                                            {isExistingProduct && !isGlobalView && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => setShowStockAdjustment(true)}
                                                                    className="text-[10px] text-amber-600 dark:text-amber-400 font-bold hover:underline flex items-center gap-0.5"
                                                                >
                                                                    <SlidersHorizontal size={10} /> Ajustar
                                                                </button>
                                                            )}
                                                        </div>
                                                        <div className={`flex items-center justify-between gap-1.5 bg-gray-50 dark:bg-black/30 rounded-xl p-1 border border-gray-150 dark:border-white/5 ${isGlobalView ? 'opacity-80' : ''}`}>
                                                            <button
                                                                type="button"
                                                                disabled={isGlobalView}
                                                                onClick={() => updateVariant(idx, 'stock', Math.max(0, (Number(v.stock) || 0) - 1))}
                                                                className="w-9 h-9 sm:w-8 sm:h-8 shrink-0 flex items-center justify-center bg-white dark:bg-zinc-800 rounded-lg shadow-sm text-gray-700 dark:text-white hover:bg-gray-100 dark:hover:bg-zinc-700 active:scale-90 transition border border-black/5 dark:border-white/10 disabled:opacity-40"
                                                                title="Restar 1 unidad"
                                                            >
                                                                <Minus size={14} className="stroke-[2.5]" />
                                                            </button>
                                                            <input
                                                                type="number"
                                                                min="0"
                                                                disabled={isGlobalView}
                                                                className="flex-1 w-0 min-w-0 text-center bg-white dark:bg-black/40 border border-gray-200 dark:border-white/10 focus:border-ios-blue rounded-lg text-sm sm:text-xs font-black dark:text-white outline-none [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none py-1.5 disabled:opacity-70 transition-all"
                                                                placeholder="0"
                                                                value={v.stock === 0 ? '0' : v.stock}
                                                                onFocus={e => e.target.select()}
                                                                onChange={e => {
                                                                    const raw = e.target.value.replace(/^0+(?=\d)/, '');
                                                                    const val = raw === '' ? 0 : Math.max(0, parseInt(raw, 10) || 0);
                                                                    updateVariant(idx, 'stock', val);
                                                                }}
                                                            />
                                                            <button
                                                                type="button"
                                                                disabled={isGlobalView}
                                                                onClick={() => updateVariant(idx, 'stock', (Number(v.stock) || 0) + 1)}
                                                                className="w-9 h-9 sm:w-8 sm:h-8 shrink-0 flex items-center justify-center bg-white dark:bg-zinc-800 text-ios-blue dark:text-blue-400 rounded-lg shadow-sm hover:bg-gray-100 dark:hover:bg-zinc-700 active:scale-90 transition border border-black/5 dark:border-white/10 disabled:opacity-40"
                                                                title="Sumar 1 unidad"
                                                            >
                                                                <Plus size={14} className="stroke-[2.5]" />
                                                            </button>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        ))}
                                    </div>

                                    {/* ── DESKTOP TABLE (Variantes en Pantallas Grandes) ── */}
                                    <div className="hidden md:block border border-gray-150 dark:border-white/5 rounded-2xl overflow-hidden bg-white dark:bg-zinc-900 shadow-sm">
                                        <div className="p-3 bg-blue-50 dark:bg-blue-900/20 text-xs text-blue-700 dark:text-blue-300 font-medium flex items-center justify-between gap-2">
                                            <div>
                                                <b>Sede Activa:</b> Estás editando el inventario de <b>{currentBranch?.name || 'Sede Principal'}</b>.
                                                <span className="ml-2 text-gray-500 dark:text-gray-400">
                                                    (Escribe el stock directamente con el teclado o usa los botones +/-).
                                                </span>
                                            </div>
                                            {isExistingProduct && !isGlobalView && (
                                                <button
                                                    type="button"
                                                    onClick={() => setShowStockAdjustment(true)}
                                                    className="px-2.5 py-1 bg-amber-600 hover:bg-amber-700 text-white rounded-lg font-bold text-xs shrink-0 active:scale-95 transition flex items-center gap-1 shadow-sm"
                                                    title="Ajuste formal con motivo o documento"
                                                >
                                                    <SlidersHorizontal size={12} /> Registrar Ajuste Formal
                                                </button>
                                            )}
                                        </div>
                                        <table className="w-full text-left">
                                            <thead className="bg-gray-50 dark:bg-white/5 text-[10px] text-gray-500 uppercase font-bold">
                                                <tr>
                                                    <th className="p-3 w-10 text-center"></th>
                                                    <th className="p-3">Variante</th>
                                                    {isJewelryPluginEnabled && formData.pricingType === 'by_weight' && (
                                                        <th className="p-3 w-20 text-amber-600 dark:text-amber-400">Peso (g)</th>
                                                    )}
                                                    <th className="p-3 w-20">Precio</th>
                                                    <th className="p-3 w-20">Oferta</th>
                                                    <th className="p-3 w-32">Stock Local</th>
                                                    <th className="p-3 w-24">SKU</th>
                                                    <th className="p-3 w-32">Barcode / Fábrica</th>
                                                    <th className="p-3 w-16 text-center">Imagen</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-gray-100 dark:divide-white/5">
                                                {formData.variants.map((v, idx) => (
                                                    <tr key={idx} className="hover:bg-gray-50 dark:hover:bg-white/5 transition-colors">
                                                        <td className="p-3 text-center">
                                                            <button
                                                                type="button"
                                                                onClick={() => removeVariant(idx)}
                                                                className="text-red-400 hover:text-red-600 transition-colors p-1"
                                                            >
                                                                <Trash2 size={16} />
                                                            </button>
                                                        </td>
                                                        <td className="p-3">
                                                            <div className="flex gap-1.5 flex-wrap items-center">
                                                                {Object.entries(v.selections).map(([k, val]) => (
                                                                    <span key={k} className="inline-flex items-center gap-1 text-[11px] bg-gray-100 dark:bg-white/10 px-2 py-0.5 rounded-lg text-gray-700 dark:text-gray-300 font-medium border border-black/5 dark:border-white/5">
                                                                        <span className="text-[9px] uppercase text-gray-400 font-bold">{k}:</span>
                                                                        <input
                                                                            className="bg-transparent outline-none w-auto max-w-[85px] font-bold text-xs text-gray-800 dark:text-white"
                                                                            value={val}
                                                                            onChange={e => {
                                                                                const newVal = e.target.value;
                                                                                const newSelections = { ...v.selections, [k]: newVal };
                                                                                const newKey = buildCombinationKey(newSelections);
                                                                                const updated = [...formData.variants];
                                                                                updated[idx] = { ...v, selections: newSelections, combinationKey: newKey };
                                                                                setFormData(prev => ({ ...prev, variants: updated }));
                                                                            }}
                                                                            onBlur={() => {
                                                                                setFormData(prev => {
                                                                                    const synced = normalizeAndSyncVariants(prev.variants, prev.variantOptions);
                                                                                    return {
                                                                                        ...prev,
                                                                                        variants: synced.variants,
                                                                                        variantOptions: synced.variantOptions.map(opt => ({
                                                                                            ...opt,
                                                                                            values: opt.values.filter(ov =>
                                                                                                synced.variants.some(sv => sv.selections && sv.selections[opt.name] === ov)
                                                                                            )
                                                                                        })).filter(opt => opt.values.length > 0)
                                                                                    };
                                                                                });
                                                                            }}
                                                                        />
                                                                    </span>
                                                                ))}
                                                            </div>
                                                        </td>
                                                        {isJewelryPluginEnabled && formData.pricingType === 'by_weight' && (
                                                            <td className="p-3">
                                                                <input
                                                                    type="number"
                                                                    step="0.01"
                                                                    min="0"
                                                                    placeholder="0.00"
                                                                    className="w-full bg-transparent border-b border-amber-300 dark:border-amber-500/30 focus:border-amber-500 outline-none text-xs py-1 dark:text-white font-mono"
                                                                    value={v.weightGram || ''}
                                                                    onChange={e => {
                                                                        const w = Math.max(0, parseFloat(e.target.value) || 0);
                                                                        const newP = calculateJewelryPrice({
                                                                            weightGram: w,
                                                                            metalType: formData.metalType,
                                                                            rates: settings?.jewelry_metal_rates,
                                                                            makingCost: formData.makingCost,
                                                                            makingCostType: formData.makingCostType
                                                                        });
                                                                        const updated = [...formData.variants];
                                                                        updated[idx] = { ...v, weightGram: w, price: newP };
                                                                        setFormData({ ...formData, variants: updated });
                                                                    }}
                                                                />
                                                            </td>
                                                        )}
                                                        <td className="p-3">
                                                            <input
                                                                type="number"
                                                                disabled={isJewelryPluginEnabled && formData.pricingType === 'by_weight' && (v.weightGram ?? 0) > 0}
                                                                className={`w-full bg-transparent border-b border-gray-200 dark:border-white/10 focus:border-ios-blue outline-none text-xs py-1 dark:text-white font-mono ${isJewelryPluginEnabled && formData.pricingType === 'by_weight' && (v.weightGram ?? 0) > 0 ? 'opacity-70 cursor-not-allowed' : ''}`}
                                                                value={v.price}
                                                                onFocus={e => e.target.select()}
                                                                onChange={e => updateVariant(idx, 'price', Number(e.target.value))}
                                                            />
                                                        </td>
                                                        <td className="p-3">
                                                            <input
                                                                type="number"
                                                                placeholder="-"
                                                                className="w-full bg-transparent border-b border-gray-200 dark:border-white/10 focus:border-ios-blue outline-none text-xs py-1 dark:text-white font-mono text-red-500 placeholder-gray-300"
                                                                value={v.salePrice || ''}
                                                                onFocus={e => e.target.select()}
                                                                onChange={e => updateVariant(idx, 'salePrice', parseFloat(e.target.value))}
                                                            />
                                                        </td>
                                                        <td className="p-3">
                                                            <div className={`flex items-center gap-1.5 bg-gray-50 dark:bg-black/30 rounded-xl p-1 border border-gray-150 dark:border-white/5 ${isGlobalView ? 'opacity-80' : ''}`}>
                                                                <button
                                                                    type="button"
                                                                    disabled={isGlobalView}
                                                                    onClick={() => updateVariant(idx, 'stock', Math.max(0, (Number(v.stock) || 0) - 1))}
                                                                    className="w-7 h-7 shrink-0 rounded-lg bg-white dark:bg-white/10 flex items-center justify-center hover:bg-gray-200 dark:hover:bg-white/20 active:scale-90 transition text-gray-700 dark:text-white disabled:opacity-30 border border-black/5 dark:border-white/5"
                                                                    title="Restar 1 unidad"
                                                                >
                                                                    <Minus size={11} className="stroke-[2.5]" />
                                                                </button>
                                                                <input
                                                                    type="number"
                                                                    min="0"
                                                                    disabled={isGlobalView}
                                                                    className="w-16 text-center bg-white dark:bg-black/40 border border-gray-200 dark:border-white/10 focus:border-ios-blue rounded-lg outline-none text-xs font-black dark:text-white [appearance:textfield] [&::-webkit-outer-spin-button]:appearance-none [&::-webkit-inner-spin-button]:appearance-none py-1 disabled:opacity-70 transition-all"
                                                                    placeholder="0"
                                                                    value={v.stock === 0 ? '0' : v.stock}
                                                                    onFocus={e => e.target.select()}
                                                                    onChange={e => {
                                                                        const raw = e.target.value.replace(/^0+(?=\d)/, '');
                                                                        const val = raw === '' ? 0 : Math.max(0, parseInt(raw, 10) || 0);
                                                                        updateVariant(idx, 'stock', val);
                                                                    }}
                                                                />
                                                                <button
                                                                    type="button"
                                                                    disabled={isGlobalView}
                                                                    onClick={() => updateVariant(idx, 'stock', (Number(v.stock) || 0) + 1)}
                                                                    className="w-7 h-7 shrink-0 rounded-lg bg-white dark:bg-white/10 flex items-center justify-center hover:bg-gray-200 dark:hover:bg-white/20 active:scale-90 transition text-ios-blue dark:text-blue-400 disabled:opacity-30 border border-black/5 dark:border-white/5"
                                                                    title="Sumar 1 unidad"
                                                                >
                                                                    <Plus size={11} className="stroke-[2.5]" />
                                                                </button>
                                                            </div>
                                                        </td>
                                                        <td className="p-3">
                                                            <input
                                                                className="w-full bg-transparent border-b border-gray-200 dark:border-white/10 focus:border-ios-blue outline-none text-xs py-1 dark:text-white font-mono uppercase"
                                                                value={v.sku}
                                                                onChange={e => updateVariant(idx, 'sku', e.target.value)}
                                                            />
                                                        </td>
                                                        <td className="p-3">
                                                            <div className="flex items-center gap-1">
                                                                <input
                                                                    className="w-full bg-transparent border-b border-gray-200 dark:border-white/10 focus:border-ios-blue outline-none text-xs py-1 dark:text-white font-mono"
                                                                    value={v.barcodeEan || ''}
                                                                    placeholder="Auto"
                                                                    onChange={e => updateVariant(idx, 'barcodeEan', e.target.value)}
                                                                />
                                                                <button
                                                                    type="button"
                                                                    onClick={() => handleOpenScanner('variant', idx)}
                                                                    className="p-1 text-ios-blue hover:bg-blue-50 dark:hover:bg-blue-900/20 rounded transition"
                                                                    title="Escanear con cámara"
                                                                >
                                                                    <Camera size={13} />
                                                                </button>
                                                            </div>
                                                        </td>
                                                        <td className="p-3 text-center align-middle">
                                                            <div className="w-10 h-10 mx-auto">
                                                                <ImageUploader
                                                                    value={v.image || ''}
                                                                    onChange={(url) => updateVariant(idx, 'image', url)}
                                                                    onFileUpload={(file) => handleFileSelect(file, 'variant', idx)}
                                                                    className="h-10 w-10 min-h-0 !p-0 rounded-lg overflow-hidden border border-gray-200 dark:border-white/10"
                                                                    aspectRatio="square"
                                                                    placeholder={<Upload size={14} className="text-gray-400" />}
                                                                />
                                                            </div>
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </>
                            )}
                        </div>
                    )}
                </div>

                {/* ── STICKY FOOTER (Siempre visible y al alcance del pulgar) ── */}
                <div className="p-3.5 sm:p-4 border-t border-gray-150 dark:border-white/10 bg-white/95 dark:bg-zinc-900/95 backdrop-blur-md flex items-center justify-between gap-3 shrink-0 z-30">
                    <Button
                        variant="secondary"
                        onClick={onClose}
                        className="px-4 sm:px-6 text-sm h-11 active:scale-95"
                    >
                        Cancelar
                    </Button>
                    <Button
                        onClick={handleSave}
                        className="bg-ios-blue hover:bg-blue-600 text-white shadow-lg shadow-ios-blue/30 px-6 sm:px-8 h-11 gap-2 font-bold flex-1 sm:flex-initial active:scale-95 transition"
                    >
                        <Save size={18} />
                        <span>Guardar</span>
                    </Button>
                </div>
            </div>

            {/* MODAL ESCÁNER DE CÓDIGO DE BARRAS */}
            {scannerOpen && (
                <BarcodeScannerModal
                    isOpen={scannerOpen}
                    onClose={() => {
                        setScannerOpen(false);
                        setScanningTarget(null);
                    }}
                    onScan={handleBarcodeDetected}
                    title={scanningTarget?.type === 'variant' ? 'Escanear Código de Variante' : 'Escanear Código del Producto'}
                    subtitle="Apunta la cámara al código de barras de fábrica"
                />
            )}

            {/* CROPPER MODAL OVERLAY */}
            {cropImage && (
                <ImageCropper
                    imageSrc={cropImage}
                    onCropComplete={handleCropComplete}
                    onCancel={() => { setCropImage(null); setCroppingTarget(null); }}
                    aspectRatio={1}
                />
            )}

            {/* BARCODE PRINT MODAL */}
            {showBarcodePrint && ean13 && (
                <BarcodePrintModal
                    isOpen={showBarcodePrint}
                    onClose={() => setShowBarcodePrint(false)}
                    product={formData as Product}
                />
            )}

            {/* MODAL DE AJUSTE DE STOCK */}
            {showStockAdjustment && product && (
                <StockAdjustmentModal
                    isOpen={showStockAdjustment}
                    product={product}
                    onClose={() => setShowStockAdjustment(false)}
                    onSuccess={handleStockAdjustmentSuccess}
                />
            )}
        </div>
    );
};
