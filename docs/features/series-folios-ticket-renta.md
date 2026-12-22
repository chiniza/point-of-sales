# Series/folios por sucursal y ticket de renta

## Series y folios

Configuración en **Configuración → Series y folios**
(`/settings/document-series`, permiso `store-settings-access` /
`store-settings-update`) y por API:

- `GET /api/v1/settings/document-series?warehouse_id=` (ability
  `store-settings-access`)
- `PUT /api/v1/settings/document-series/{warehouse}/{type}` con
  `{prefix, next_number}` (ability `store-settings-update`)

La sucursal es el **warehouse** (así cuelgan venta, renta, cotización e
inventario de su sucursal). Tipos y prefijos por defecto:

| Tipo | Documento | Prefijo |
|---|---|---|
| `venta` | Ticket de venta (`transactions.invoice`) | `TRX-` |
| `renta` | Renta (`rentals.folio`) | `REN-` |
| `cotizacion` | Cotización (`quotations.folio`) | `COT-` |
| `devolucion` | Devolución de venta (`sales_returns.code`) | `DEV-` |
| `entrada` | Recepción de mercancía | `ENT-` |
| `salida` | Devolución a proveedor | `SAL-` |
| `traspaso` | Traspaso (serie de la sucursal origen) | `TRA-` |
| `opname` | Conteo físico | `OPN-` |
| `orden_compra` | Orden de compra | `OC-` |

Formato: `prefijo + número con 6 dígitos` (ej. `REN-VH-000010`).

### Garantías anti-duplicado

- Asignación atómica: `lockForUpdate` sobre la fila de la serie dentro
  de la transacción del documento (un rollback no quema el folio; la
  venta offline recibe su folio al sincronizar, en el servidor).
- Bitácora `document_folio_allocations` con únicos por
  sucursal+tipo+prefijo+número y por folio completo.
- Si dos sucursales comparten prefijo, nunca sale el mismo folio: la
  segunda salta al siguiente número libre. Para secuencias limpias por
  sucursal, prefijo distinto (`REN-VH-`, `REN-CT-`).
- Se saltan folios históricos ya existentes en la tabla del documento.
- Al configurar, el siguiente número debe ser mayor que el último
  usado con ese prefijo en la sucursal y el folio candidato no puede
  existir. El prefijo no puede terminar en número.

### No migrado (a propósito)

- **CFDI**: serie/folio fiscal sigue su propio flujo (`CfdiInvoiceService`);
  no se mezcla con series de caja.
- Documentos **sin sucursal** (`warehouse_id` nulo: cotización/orden/
  salida sin almacén) conservan su folio legado; no se inventa una
  serie global. En cuanto el documento trae sucursal, usa la serie.
- `document_number` capturado a mano en orden de compra/traspaso se
  respeta tal cual (no consume serie), como antes.
- Cupones de cliente y cuentas por pagar (`INV-` aleatorio) no son
  documentos de sucursal; quedan fuera.

## Ticket de renta

Al crear y al devolver una renta en **Rentas de equipo** se abre el
ticket (checkbox «Imprimir ticket al guardar», activo por defecto) con
auto-impresión; cada renta tiene botón **Ticket** para reimprimir.
Contenido: folio, sucursal, cliente, equipo/serie, fechas de entrega/
vencimiento/devolución, renta, depósito, mora/daño, depósito a regresar
y total a cobrar.

- Web/térmica: `GET /rentals/{id}/ticket?print=1` (80mm, imprimible;
  botón «Térmica de red» incluido).
- Red: `POST /rentals/{id}/ticket/network` (impresora de red de la
  sucursal de salida; 502 con mensaje si no está configurada).
- API: `GET /api/v1/rentals/{id}/ticket?paper_size=58mm|80mm` devuelve
  datos + texto térmico; `POST /api/v1/rentals/{id}/ticket/network`
  imprime. Ability `rentals-access`.

## Cobro de la renta (cuenta por cobrar)

Cada renta nueva nace con una cuenta por cobrar (`rentals.receivable_id`)
por **renta + depósito**, vencida a la entrega y scopeada a la sucursal
de salida (`receivables.warehouse_id`). El cobro se registra en
**Cuentas por cobrar** con el flujo normal (método, cuenta bancaria,
usuario y aprobación por monto); no se crea movimiento de caja
automático porque la renta no captura turno ni método de pago, y el
pago de receivables tampoco entra hoy al efectivo esperado del turno
(igual que el crédito de ventas).

- Al **devolver**: el total se ajusta a renta + mora + daño. Si se pagó
  renta + depósito, el excedente pagado es el depósito a regresar.
- Al **cancelar**: el total queda solo en la mora acumulada; lo pagado
  de más (renta + depósito menos mora) se regresa al cliente.
- Rentas creadas antes de esta receivable no se rellenan: pudieron
  cobrarse fuera del sistema y crearles deuda sería inventarla.
