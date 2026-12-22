<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Etiquetas PDF - Comunes
    |--------------------------------------------------------------------------
    */
    'common' => [
        'no' => 'N.º',
        'date' => 'Fecha',
        'time' => 'Hora',
        'status' => 'Estatus',
        'action' => 'Acción',
        'total' => 'Total',
        'subtotal' => 'Subtotal',
        'tax' => 'IVA',
        'discount' => 'Descuento',
        'payment' => 'Pago',
        'paid' => 'Pagado',
        'unpaid' => 'Sin pagar',
        'partial' => 'Parcial',
        'due_date' => 'Fecha de vencimiento',
        'customer' => 'Cliente',
        'cashier' => 'Cajero',
        'cash' => 'Efectivo',
        'change' => 'Cambio',
        'note' => 'Nota',
        'thank_you' => '¡Gracias!',
        'thank_you_message' => 'Gracias por tu confianza.',
        'phone' => 'Teléfono',
        'email' => 'Correo electrónico',
        'address' => 'Dirección',
    ],

    /*
    |--------------------------------------------------------------------------
    | Etiquetas PDF - Remisión (documento de venta; factura solo CFDI)
    |--------------------------------------------------------------------------
    */
    'invoice' => [
        'title' => 'REMISIÓN',
        'invoice_number' => 'Remisión n.º',
        'invoice_date' => 'Fecha de remisión',
        'due_date' => 'Fecha de vencimiento',
        'payment_status' => 'Estatus del pago',
        'payment_method' => 'Método de pago',
        'product_name' => 'Nombre del producto',
        'quantity' => 'Cant.',
        'unit_price' => 'Precio unitario',
        'subtotal_col' => 'Subtotal',
        'grand_total' => 'TOTAL',
        'tax_amount' => 'Monto del IVA',
        'shipping_cost' => 'Costo de envío',
        'promo_discount' => 'Descuento de promoción',
        'manual_discount' => 'Descuento manual',
        'voucher_discount' => 'Cupón',
        'redeem_points' => 'Canje de puntos',
        'loyalty_discount' => 'Descuento de lealtad',
        'balance_due' => 'Saldo por pagar',
        'amount_paid' => 'Monto pagado',
        'customer_npwp' => 'RFC del cliente',
    ],

    /*
    |--------------------------------------------------------------------------
    | Etiquetas PDF - Ticket
    |--------------------------------------------------------------------------
    */
    'receipt' => [
        'title' => 'REMISIÓN',
        'transaction_no' => 'Remisión n.º',
        'transaction_date' => 'Fecha',
        'shift' => 'Turno',
        'warehouse' => 'Almacén',
        'customer_type' => 'General',
        'member' => 'Miembro',
        'barcode' => 'Código de barras',
        'product' => 'Producto',
        'unit' => 'Unidad',
        'price' => 'Precio',
        'qty' => 'Cant.',
        'subtotal_col' => 'Subtotal',
        'promo' => 'Promoción',
        'items_total' => 'Total de artículos',
        'total_discount' => 'Descuento total',
        'before_tax' => 'Antes de IVA',
        'tax_rate' => 'IVA :rate%',
        'grand_total' => 'TOTAL',
        'payment_method' => 'Pago por',
        'cash_payment' => 'Efectivo',
        'card_payment' => 'Tarjeta',
        'amount_tendered' => 'Recibido',
        'change_col' => 'Cambio',
        'points_earned' => 'Puntos acumulados',
        'points_redeemed' => 'Puntos canjeados',
        'voucher_used' => 'Cupón',
        'footer' => 'La mercancía comprada no se puede devolver.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Etiquetas PDF - Etiqueta de envío
    |--------------------------------------------------------------------------
    */
    'shipping' => [
        'title' => 'ETIQUETA DE ENVÍO',
        'ship_from' => 'Remitente',
        'ship_to' => 'Destinatario',
        'weight' => 'Peso',
        'dimensions' => 'Dimensiones',
        'shipping_method' => 'Método de envío',
        'tracking_number' => 'Número de rastreo',
    ],

    /*
    |--------------------------------------------------------------------------
    | Etiquetas PDF - Cuenta por cobrar
    |--------------------------------------------------------------------------
    */
    'receivable' => [
        'title' => 'REMISIÓN DE CUENTA POR COBRAR',
        'original_amount' => 'Monto original',
        'amount_paid' => 'Monto pagado',
        'remaining_balance' => 'Saldo restante',
        'overdue_days' => 'Días de atraso',
        'payment_history' => 'Historial de pagos',
        'payment_date' => 'Fecha de pago',
        'payment_amount' => 'Monto del pago',
        'collector_notes' => 'Notas de cobranza',
    ],

    /*
    |--------------------------------------------------------------------------
    | Etiquetas PDF - Cuenta por pagar
    |--------------------------------------------------------------------------
    */
    'payable' => [
        'title' => 'CUENTA POR PAGAR',
        'supplier' => 'Proveedor',
        'original_amount' => 'Monto original',
        'amount_paid' => 'Monto pagado',
        'remaining_balance' => 'Saldo restante',
        'overdue_days' => 'Días de atraso',
        'payment_history' => 'Historial de pagos',
    ],

    /*
    |--------------------------------------------------------------------------
    | Etiquetas PDF - Estatus
    |--------------------------------------------------------------------------
    */
    'status' => [
        'pending' => 'Pendiente',
        'processing' => 'Procesando',
        'completed' => 'Completado',
        'cancelled' => 'Cancelado',
        'paid' => 'Pagado',
        'partial' => 'Parcial',
        'overdue' => 'Vencido',
    ],
];
