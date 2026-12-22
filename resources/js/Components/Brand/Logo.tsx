import { usePage } from "@inertiajs/react";

function useBrand() {
    const { storeProfile } = usePage().props as any;
    return {
        name: storeProfile?.name || "Tienda",
        logo: storeProfile?.logo || null,
        primaryColor: storeProfile?.primaryColor || "#0053E2",
    };
}

export function BrandMark({ size = 32, tone = "brand", className = "" }) {
    const brand = useBrand();
    if (brand.logo) {
        return <img src={brand.logo} alt={brand.name} width={size} height={size} className={`rounded-lg object-cover ${className}`} />;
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

export function BrandLogo({ height = 44, tone = "brand", className = "" }) {
    const brand = useBrand();
    if (brand.logo) {
        return <img src={brand.logo} alt={brand.name} style={{ height }} className={`w-auto object-contain ${className}`} />;
    }
    return (
        <span className={`inline-flex items-center gap-2 ${className}`} role="img" aria-label={brand.name}>
            <BrandMark size={height} tone={tone} />
            <span className={`font-bold ${tone === "white" ? "text-white" : ""}`} style={{ fontSize: height * 0.45 }}>
                {brand.name}
            </span>
        </span>
    );
}
