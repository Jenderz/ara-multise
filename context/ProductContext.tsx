
import React, { createContext, useContext, useState, useEffect, ReactNode } from 'react';
import { Product, Category, StockMovement } from '../types';
import { api } from '../services/api';
import { useAuth } from './AuthContext';
import { updateProductWithStockSnapshot } from '../utils/stock';

interface ProductContextType {
    products: Product[];
    setProducts: (p: Product[]) => void;
    categories: Category[];
    setCategories: (c: Category[]) => void;
    addProduct: (product: Product) => Promise<any>;
    updateProduct: (product: Product) => Promise<any>;
    updateMultipleProducts: (products: Product[], onProgress?: (percent: number) => void) => Promise<void>;
    deleteProduct: (id: string) => Promise<void>;
    addCategory: (category: Category) => Promise<void>;
    updateCategory: (category: Category) => Promise<void>;
    deleteCategory: (id: string) => Promise<void>;
    resetStoreProducts: () => Promise<void>;
    getProductHistory: (productId: string) => Promise<StockMovement[]>;
    adjustStock: (productId: string, type: 'entry' | 'exit' | 'adjustment' | 'sale', amount: number, reference: string, targetBranchId?: number) => Promise<void>;
    adjustStockLocally: (productId: string, amount: number, variantId?: string) => void;
    bulkUpdatePrices: (updates: Array<{ id: string; price: number; salePrice?: number; variants?: Array<{ id: string; price: number; salePrice?: number }> }>, onProgress?: (percent: number) => void) => Promise<void>;
    applyStockSnapshot: (snapshot: Record<string, number>) => void;
}

const ProductContext = createContext<ProductContextType | undefined>(undefined);

export const ProductProvider: React.FC<{ children: ReactNode }> = ({ children }) => {
    const [products, setProducts] = useState<Product[]>([]);
    const [categories, setCategories] = useState<Category[]>([]);
    const { logActivity, currentUser } = useAuth();

    const addProduct = async (product: Product) => {
        setProducts(prev => [product, ...prev]);
        logActivity('create_product', `Creó producto: ${product.title}`);
        try {
            return await api.saveProduct(product, currentUser?.id, currentUser?.name);
        } catch (error) {
            // Revertir del estado local si el backend rechaza la creación
            setProducts(prev => prev.filter(p => p.id !== product.id));
            console.error('Error al crear producto:', error);
            throw error;
        }
    };

    const updateProduct = async (updatedProduct: Product) => {
        const previousProduct = products.find(p => p.id === updatedProduct.id);
        setProducts(prev => prev.map(p => p.id === updatedProduct.id ? updatedProduct : p));
        logActivity('update_product', `Editó producto: ${updatedProduct.title}`);
        try {
            return await api.saveProduct(updatedProduct, currentUser?.id, currentUser?.name);
        } catch (error) {
            // Revertir cambios optimistas si el servidor rechaza (p. ej. 409 conflicto de stock)
            if (previousProduct) {
                setProducts(prev => prev.map(p => p.id === updatedProduct.id ? previousProduct : p));
            }
            console.error('Error al actualizar producto:', error);
            throw error;
        }
    };

    const bulkUpdatePrices = async (
        updates: Array<{ id: string; price: number; salePrice?: number; variants?: Array<{ id: string; price: number; salePrice?: number }> }>,
        onProgress?: (percent: number) => void
    ) => {
        const updateMap = new Map(updates.map(u => [u.id, u]));
        // 1. Actualización optimista de precios en memoria SIN tocar stocks
        setProducts(prev => prev.map(p => {
            const u = updateMap.get(p.id);
            if (!u) return p;
            const updated = { ...p, price: u.price };
            if (u.salePrice !== undefined) updated.salePrice = u.salePrice;
            if (p.variants && u.variants) {
                const varUpdateMap = new Map(u.variants.map(uv => [uv.id, uv]));
                updated.variants = p.variants.map(v => {
                    const uv = varUpdateMap.get(v.id);
                    if (!uv) return v;
                    return {
                        ...v,
                        price: uv.price,
                        ...(uv.salePrice !== undefined ? { salePrice: uv.salePrice } : {})
                    };
                });
            }
            return updated;
        }));

        logActivity('update_product', `Actualización masiva de precios de ${updates.length} productos`);

        // 2. Enviar actualización limpia de precios al servidor en lotes
        const total = updates.length;
        const chunkSize = 25;
        let processed = 0;

        for (let i = 0; i < total; i += chunkSize) {
            const chunk = updates.slice(i, i + chunkSize);
            await api.bulkUpdatePrices(chunk);
            processed += chunk.length;
            if (onProgress) onProgress(Math.min(100, Math.round((processed / total) * 100)));
            await new Promise(resolve => setTimeout(resolve, 20));
        }
    };

    const applyStockSnapshot = (snapshot: Record<string, number>) => {
        if (!snapshot || Object.keys(snapshot).length === 0) return;
        setProducts(prev => prev.map(p => updateProductWithStockSnapshot(p, snapshot)));
    };

    useEffect(() => {
        const handleSnapshot = (e: any) => {
            if (e.detail?.stockAfter) {
                applyStockSnapshot(e.detail.stockAfter);
            }
        };
        window.addEventListener('lyberate:stock_snapshot', handleSnapshot);
        return () => window.removeEventListener('lyberate:stock_snapshot', handleSnapshot);
    }, []);

    const updateMultipleProducts = async (productsToUpdate: Product[], onProgress?: (percent: number) => void) => {
        // Redirigir a bulkUpdatePrices si solo son precios, o salvar seguro
        setProducts(prev => {
            const map = new Map(productsToUpdate.map(p => [p.id, p]));
            return prev.map(p => map.get(p.id) || p);
        });
        logActivity('update_product', `Actualización masiva de ${productsToUpdate.length} productos`);

        const total = productsToUpdate.length;
        const chunkSize = 5;
        let processed = 0;

        for (let i = 0; i < total; i += chunkSize) {
            const chunk = productsToUpdate.slice(i, i + chunkSize);
            await Promise.all(chunk.map(p => api.saveProduct(p, currentUser?.id, currentUser?.name)));
            processed += chunk.length;
            if (onProgress) onProgress(Math.min(100, Math.round((processed / total) * 100)));
            await new Promise(resolve => setTimeout(resolve, 50));
        }
    };

    // --- LÓGICA DE BORRADO SEGURO DE PRODUCTO (ASÍNCRONA + ROLLBACK) ---
    const deleteProduct = async (id: string): Promise<void> => {
        const deletedIndex = products.findIndex(p => p.id === id);
        const deletedProduct = deletedIndex !== -1 ? products[deletedIndex] : undefined;

        setProducts(prev => prev.filter(p => p.id !== id));

        const imagesToDelete = deletedProduct ? deletedProduct.images : [];
        const productName = deletedProduct ? deletedProduct.title : id;

        try {
            await api.deleteProduct(id, imagesToDelete);
            logActivity('delete_product', `Eliminó producto: ${productName}`);
        } catch (error) {
            // Revertir eliminación optimista si el servidor falla o rechaza
            if (deletedProduct) {
                setProducts(prev => {
                    if (prev.some(p => p.id === deletedProduct.id)) return prev;
                    const next = [...prev];
                    const insertAt = deletedIndex >= 0 && deletedIndex <= next.length ? deletedIndex : 0;
                    next.splice(insertAt, 0, deletedProduct);
                    return next;
                });
            }
            console.error('Error al eliminar producto:', error);
            throw error;
        }
    };

    const addCategory = async (category: Category) => {
        const normalizedName = category.name.trim().toLowerCase();
        if (categories.some(c => c.name.trim().toLowerCase() === normalizedName)) return;

        setCategories(prev => {
            if (prev.some(c => c.name.trim().toLowerCase() === normalizedName)) return prev;
            return [...prev, category];
        });

        try {
            await api.saveCategory(category);
        } catch (e) {
            setCategories(prev => prev.filter(c => c.id !== category.id));
            console.error("Error saving category", e);
            throw e;
        }
    };

    const updateCategory = async (category: Category): Promise<void> => {
        const previousCategory = categories.find(c => c.id === category.id);
        setCategories(prev => prev.map(c => c.id === category.id ? category : c));
        try {
            await api.saveCategory(category);
        } catch (e) {
            if (previousCategory) {
                setCategories(prev => prev.map(c => c.id === category.id ? previousCategory : c));
            }
            console.error("Error updating category", e);
            throw e;
        }
    };

    const deleteCategory = async (id: string): Promise<void> => {
        const deletedIdx = categories.findIndex(c => c.id === id);
        const deletedCat = deletedIdx !== -1 ? categories[deletedIdx] : undefined;
        setCategories(prev => prev.filter(c => c.id !== id));
        try {
            await api.deleteCategory(id);
        } catch (e) {
            if (deletedCat) {
                setCategories(prev => {
                    if (prev.some(c => c.id === deletedCat.id)) return prev;
                    const next = [...prev];
                    const insertAt = deletedIdx >= 0 && deletedIdx <= next.length ? deletedIdx : next.length;
                    next.splice(insertAt, 0, deletedCat);
                    return next;
                });
            }
            console.error("Error deleting category", e);
            throw e;
        }
    };

    /**
     * ACTUALIZACIÓN OPTIMISTA DE STOCK (Sin recarga de API)
     * Permite al POS reflejar la venta inmediatamente.
     */
    const adjustStockLocally = (productId: string, delta: number, variantId?: string) => {
        setProducts(prev => prev.map(p => {
            // Caso 1: El productId recibido coincide con el id del producto padre
            if (p.id === productId) {
                let newVariants = p.variants;
                if (variantId && p.variants && p.variants.length > 0) {
                    newVariants = p.variants.map(v => {
                        if (v.id === variantId) {
                            return { ...v, stock: Math.max(0, v.stock + delta) };
                        }
                        return v;
                    });
                    const sumStock = newVariants.reduce((acc, v) => acc + (Number(v.stock) || 0), 0);
                    return {
                        ...p,
                        stock: sumStock,
                        globalStock: p.globalStock !== undefined ? Math.max(0, p.globalStock + delta) : sumStock,
                        variants: newVariants
                    };
                }

                const newStock = Math.max(0, p.stock + delta);
                return {
                    ...p,
                    stock: newStock,
                    globalStock: p.globalStock !== undefined ? Math.max(0, p.globalStock + delta) : newStock
                };
            }

            // Caso 2: El productId recibido era directamente el id de la variante
            if (p.variants && p.variants.some(v => v.id === productId)) {
                const newVariants = p.variants.map(v => {
                    if (v.id === productId) {
                        return { ...v, stock: Math.max(0, v.stock + delta) };
                    }
                    return v;
                });
                const sumStock = newVariants.reduce((acc, v) => acc + (Number(v.stock) || 0), 0);
                return {
                    ...p,
                    stock: sumStock,
                    globalStock: p.globalStock !== undefined ? Math.max(0, p.globalStock + delta) : sumStock,
                    variants: newVariants
                };
            }

            return p;
        }));
    };

    const resetStoreProducts = async () => {
        const total = products.length;
        for (let i = 0; i < total; i += 5) {
            const batch = products.slice(i, i + 5);
            await Promise.all(batch.map(p => api.deleteProduct(p.id, p.images).catch(console.warn)));
        }
        setProducts([]);
    };

    const getProductHistory = async (productId: string) => {
        try {
            return await api.getProductHistory(productId);
        } catch (e) {
            console.error("Error fetching history", e);
            return [];
        }
    };

    const adjustStock = async (productId: string, type: 'entry' | 'exit' | 'adjustment' | 'sale', amount: number, reference: string, targetBranchId?: number) => {
        const userId = currentUser ? currentUser.id : 'system';
        const userName = currentUser ? currentUser.name : 'Sistema';

        try {
            // Pasamos targetBranchId a la API si existe
            await api.adjustStock(productId, userId, userName, type, amount, reference, targetBranchId);

            // Actualización optimista local del stock:
            const currentBranchId = parseInt(localStorage.getItem('lyberate_branch_id') || '1');
            const isCurrentBranch = !targetBranchId || targetBranchId === currentBranchId;

            if (isCurrentBranch) {
                setProducts(prev => prev.map(p => {
                    const isParentMatch = p.id === productId;
                    const variantMatch = p.variants?.find(v => v.id === productId);

                    if (isParentMatch) {
                        let newStock = p.stock;
                        if (type === 'exit' || type === 'sale') newStock = Math.max(0, p.stock - amount);
                        else if (type === 'entry') newStock = p.stock + amount;
                        else if (type === 'adjustment') newStock = Math.max(0, amount);

                        const delta = newStock - p.stock;
                        return {
                            ...p,
                            stock: newStock,
                            globalStock: p.globalStock !== undefined ? Math.max(0, p.globalStock + delta) : newStock
                        };
                    } else if (variantMatch && p.variants) {
                        const newVariants = p.variants.map(v => {
                            if (v.id === productId) {
                                let vStock = v.stock;
                                if (type === 'exit' || type === 'sale') vStock = Math.max(0, v.stock - amount);
                                else if (type === 'entry') vStock = v.stock + amount;
                                else if (type === 'adjustment') vStock = Math.max(0, amount);
                                return { ...v, stock: vStock };
                            }
                            return v;
                        });
                        const sumStock = newVariants.reduce((acc, v) => acc + (Number(v.stock) || 0), 0);
                        const delta = sumStock - p.stock;
                        return {
                            ...p,
                            stock: sumStock,
                            globalStock: p.globalStock !== undefined ? Math.max(0, p.globalStock + delta) : sumStock,
                            variants: newVariants
                        };
                    }
                    return p;
                }));
            }

            if (type !== 'sale') {
                const product = products.find(p => p.id === productId || p.variants?.some(v => v.id === productId));
                const productName = product ? product.title : 'Producto Desconocido';
                logActivity('update_product', `${type}: ${productName}. Cant: ${amount}. Ref: ${reference}`);
            }
        } catch (e) {
            console.error("Error adjusting stock", e);
            throw e;
        }
    };

    return (
        <ProductContext.Provider value={{
            products, setProducts,
            categories, setCategories,
            addProduct, updateProduct, updateMultipleProducts, bulkUpdatePrices, deleteProduct,
            addCategory, updateCategory, deleteCategory, resetStoreProducts,
            getProductHistory, adjustStock, adjustStockLocally, applyStockSnapshot
        }}>
            {children}
        </ProductContext.Provider>
    );
};

export const useProduct = () => {
    const context = useContext(ProductContext);
    if (!context) throw new Error("useProduct must be used within ProductProvider");
    return context;
};
