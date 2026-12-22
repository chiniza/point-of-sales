# Módulos TMHC (flags)

Personalizaciones como módulos activables por tienda (`config/features.php`,
middleware `feature:<nombre>` → 404 si apagado, menú/UI condicionados por
`features` en props compartidas). Apagar **no borra datos**: quedan dormidos
y encender revive rutas, menú y permisos tal cual.

| Flag | Default TMHC | Qué apaga |
|---|---|---|
| `FEATURE_CFDI` | true | CFDI, autofactura web/API, sección SAT en producto |
| `FEATURE_COMMISSIONS` | true | Reporte/API comisiones; ventas nuevas sin snapshot |
| `FEATURE_QUOTATIONS` | true | Cotizaciones web/API y botón Cotizar en POS |
| `FEATURE_PRICE_LISTS` | true | Listas web/API, precios por lista en producto; POS cae a precio base |
| `FEATURE_SELLER_TARGETS` | true | Metas por vendedor (config, API, dashboard) |
| `FEATURE_DELIVERY_INTEL` | true | Envíos local/paquetería (ya existía) |
| `FEATURE_RESTAURANT` | false | Mesas/cocina/QR (ya existía) |
| `FEATURE_HR` | false | Futuro: empleados, asistencia, horarios, vacaciones, nómina simple sobre metas+comisiones. Solo flag/base. |

Comisiones: cada lista de precios puede tener `% comisión` propio
(`price_lists.commission_rate`, en blanco = % del vendedor); la venta guarda
snapshot. Reparto entre vendedores suma 100% y la venta se marca
`commission_is_shared`; % ajustable por venta en reporte y API.
