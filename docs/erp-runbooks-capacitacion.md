# ERP TMHC — runbooks, capacitación y soporte

## Capacitación
- Simulador guiado → sucursal práctica en dev (serie CAP-, reset auditado, PIN propio) → operación real acompañada.
- Certificación por flujo liga permiso real; error crítico reprueba: descuento sin autorización, compartir PIN, conteo no ciego, resolver excepción propia.
- Módulos en orden de turno: apertura/caja ciega, POS, devolución, renta, crédito/CxC, CFDI, conteo jueves con trampas rotadas, traspaso contado, cierre día, excepciones.

## Soporte
- N0 guion en caja, N1 supervisor sucursal, N2 Admin, N3 Michell/Muse técnico-owner.
- S1: no vende, diferencia inexplicada, folio duplicado, PIN compartido. Papel prefoliado en ≤10 min.
- Prohibido resolver editando saldos o prestando PIN. Ticket con folio/monto/evidencia; cierre revisado.
- Hipercare: piloto 10 días revisión diaria; D1 dos quincenas; D2 un mes + quincena comisiones. Freeze salvo S1/S2.

## Runbooks mínimos
1. POS no cobra: verificar turno/caja/almacén fuente, idempotency, no recobrar a ciegas.
2. Impresora muerta: print job queda pending, copia marcada COPY sin abrir cajón.
3. Diferencia caja: excepción cash, conteo denominaciones, otra persona resuelve.
4. Trampa conteo falla: conteo inválido, recontar otra persona, trampas rotan sin repetir recientes.
5. Traspaso incompleto: no cierra, tránsito valuado, revisión origen mismo día, pérdida con folio/cargo.
6. CFDI no timbra: PAC agnóstico, no inventar UUID, reintento idempotente.
7. Integración duplicada: external_refs (sistema, external_id), mismo payload regresa original, distinto conflicto.
8. Cierre bloqueado: excepciones vencidas primero; reapertura solo con motivo y nueva versión snapshot.
9. Backup: verificar hash fuera del VPS y restore drill antes de declarar listo.
10. Cutover: saldos apertura firmados por dos personas, inmutables; ajuste posterior con documento, nunca editar apertura.

## Tema único, rendimiento, accesibilidad
- Destino Modern como sistema visual único; Classic congelado hasta captura lado a lado aprobada por Michell. No borrar Classic sin esa aprobación.
- Presupuesto POS en config/erp_ui.php: delta carrito ≤5 KB, cobro ≤10 KB, búsqueda paginada.
- WCAG 2.2 AA: targets ≥44px, dinero ≥13px, total ≥28px, zoom libre, foco visible, scanner beep+flash, aria-live en total/cambio.
