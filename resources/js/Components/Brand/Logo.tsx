import { usePage } from "@inertiajs/react";

function useBrand() {
    const { storeProfile } = usePage().props as any;
    return {
        name: storeProfile?.name || "Tienda",
        logo: storeProfile?.logo || null,
        icon: storeProfile?.icon || storeProfile?.favicon || null,
        primaryColor: storeProfile?.primaryColor || "#0053E2",
    };
}

/** Icono (sidebar colapsado): proporción original, sin recorte. */
export function BrandMark({ size = 32, tone = "brand", className = "" }) {
    const brand = useBrand();
    const src = brand.icon || brand.logo;
    if (src) {
        return (
            <img
                src={src}
                alt={brand.name}
                style={{ maxWidth: size, maxHeight: size }}
                className={`h-auto w-auto object-contain ${className}`}
            />
        );
    }
    return (
        <span
            role="img"
            aria-label={brand.name}
            className={`inline-flex items-center justify-center rounded-lg font-bold text-white ${className}`}
            style={{ width: size, height: size, backgroundColor: brand.primaryColor, fontSize: size * 0.5 }}
        >
            {brand.name.charAt(0).toUpperCase()}
        </span>
    );
}

/** Logo completo (expandido/login): proporción original, sin recorte. */
export function BrandLogo({ height = 44, tone = "brand", className = "" }) {
    const brand = useBrand();
    if (brand.logo) {
        return (
            <img
                src={brand.logo}
                alt={brand.name}
                style={{ maxHeight: height }}
                className={`h-auto w-auto max-w-full object-contain ${className}`}
            />
        );
    }
    return (
        <span className={`inline-flex max-w-full items-center gap-2 ${className}`} role="img" aria-label={brand.name}>
            <BrandMark size={height} tone={tone} />
            <span className={`truncate font-bold ${tone === "white" ? "text-white" : ""}`} style={{ fontSize: height * 0.45 }}>
                {brand.name}
            </span>
        </span>
    );
}
