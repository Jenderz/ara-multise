export interface VersionFeatureItem {
    id: string;
    title: string;
    description: string;
    tag: 'NUEVO' | 'MEJORA' | 'OPTIMIZACIÓN';
    tagColor: 'blue' | 'emerald' | 'amber' | 'purple' | 'rose';
    iconName: string;
    highlight?: string;
}

export interface VersionRelease {
    version: string;
    releaseDate: string;
    title: string;
    welcomeMessage: string;
    subtitle: string;
    features: VersionFeatureItem[];
}

export const CURRENT_SYSTEM_VERSION = '2.3';

export const LATEST_RELEASE: VersionRelease = {
    version: CURRENT_SYSTEM_VERSION,
    releaseDate: 'Noviembre 2026',
    title: 'Notas de la versión ARA v2.3',
    welcomeMessage: 'Resumen de cambios incorporados en la versión 2.3:',
    subtitle: 'Estadísticas BI avanzadas, eliminación directa de inventario y control transaccional.',
    features: [
        {
            id: 'advanced-bi-stats',
            title: 'Estadísticas avanzadas (BI)',
            description: 'P&L completo, comparativa vs período anterior, vista de 1 año (12 meses) y rango personalizado, proyección de mes, ABC de productos, RFM de clientes, mapa de calor y plan de reposición, con exportación a Excel.',
            tag: 'NUEVO',
            tagColor: 'blue',
            iconName: 'Layers',
            highlight: 'Panel ejecutivo + reporte Excel multi-hoja'
        },
        {
            id: 'delete-fix',
            title: 'Eliminación de productos corregida',
            description: 'Ya no es necesario borrar dos veces: el sistema espera la confirmación del servidor antes de refrescar el inventario.',
            tag: 'MEJORA',
            tagColor: 'emerald',
            iconName: 'CheckCircle2',
            highlight: 'Borrado inmediato en un solo paso'
        },
        {
            id: 'inventory-shield-audit',
            title: 'Control transaccional de inventario y Kardex',
            description: 'Descuento autoritativo en servidor para ventas POS y web, recálculo atómico de stock padre-variante, transacciones estrictas y preservación inmutable del historial de movimientos.',
            tag: 'NUEVO',
            tagColor: 'emerald',
            iconName: 'ShieldCheck',
            highlight: 'Descuento garantizado y Kardex inmutable'
        },
        {
            id: 'health-reconciliation-tab',
            title: 'Conciliación y auditoría de stock',
            description: 'Herramienta en Analítica para auditar pedidos históricos sin descontar, contrastar stock físico contra base de datos y conciliar en lote sin duplicar movimientos.',
            tag: 'NUEVO',
            tagColor: 'blue',
            iconName: 'CheckCircle2',
            highlight: 'Auditoría y conciliación por lotes'
        },
        {
            id: 'variant-creation-fix',
            title: 'Edición aditiva de variantes y opciones',
            description: 'Al añadir nuevas opciones en un producto se conservan las variantes existentes, manteniendo sincronización entre formulario y base de datos.',
            tag: 'MEJORA',
            tagColor: 'blue',
            iconName: 'Layers',
            highlight: 'Creación no destructiva de variantes'
        },
        {
            id: 'optimistic-locking-concurrency',
            title: 'Bloqueo optimista al guardar productos',
            description: 'Detecta ventas concurrentes entre la apertura del formulario y el guardado para evitar sobrescribir el inventario real con valores anteriores.',
            tag: 'OPTIMIZACIÓN',
            tagColor: 'amber',
            iconName: 'Lock',
            highlight: 'Protección ante ediciones simultáneas'
        },
        {
            id: 'stagnant-stock-module',
            title: 'Reporte de stock sin rotación',
            description: 'Identifica productos con días acumulados sin ventas, calcula capital retenido por sede o global y permite aplicar ofertas respetando el costo mínimo.',
            tag: 'MEJORA',
            tagColor: 'amber',
            iconName: 'Boxes',
            highlight: 'Capital retenido y ofertas con piso de costo'
        },
        {
            id: 'mobile-floating-nav',
            title: 'Navegación móvil compacta',
            description: 'Barra de navegación optimizada para pantallas móviles con adaptación al desplazamiento y contador de lista de deseos.',
            tag: 'NUEVO',
            tagColor: 'blue',
            iconName: 'Compass',
            highlight: 'Mejor aprovechamiento de pantalla'
        },
        {
            id: 'ios-pwa-bottom-sheet',
            title: 'Guía de instalación PWA en iOS',
            description: 'Instrucciones paso a paso para Safari en iPhone y iPad al añadir la tienda a la pantalla de inicio.',
            tag: 'MEJORA',
            tagColor: 'blue',
            iconName: 'Smartphone',
            highlight: 'Instalación guiada en Safari'
        },
        {
            id: 'thermal-receipt-oklch',
            title: 'Generación de comprobantes térmicos',
            description: 'Renderizado actualizado con html2canvas-pro para exportar y compartir recibos por WhatsApp o menú del sistema sin distorsiones de color.',
            tag: 'OPTIMIZACIÓN',
            tagColor: 'emerald',
            iconName: 'Printer',
            highlight: 'Exportación estable en móvil y escritorio'
        },
        {
            id: 'customers-module-cedula',
            title: 'Ficha de clientes con cédula y contacto rápido',
            description: 'Visualización directa de cédula/RIF con copiado en un toque y accesos directos a llamada y WhatsApp.',
            tag: 'MEJORA',
            tagColor: 'blue',
            iconName: 'Store',
            highlight: 'Acceso rápido a datos del cliente'
        },
        {
            id: 'nginx-vps-migration',
            title: 'Infraestructura compartida en CloudPanel',
            description: 'Núcleo único bajo Nginx con HTTP/2, compresión Gzip, control de caché para Service Worker y pre-renderizado SEO.',
            tag: 'OPTIMIZACIÓN',
            tagColor: 'emerald',
            iconName: 'Zap',
            highlight: 'Despliegues centralizados'
        },
        {
            id: 'mobile-form-controls',
            title: 'Controles táctiles en edición de catálogo',
            description: 'Botones visibles en móvil para eliminar imágenes o asignar portada en productos y categorías sin depender de hover.',
            tag: 'MEJORA',
            tagColor: 'blue',
            iconName: 'SlidersHorizontal',
            highlight: 'Uso directo en móvil y tablet'
        }
    ]
};
