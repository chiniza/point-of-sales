<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Autenticación
    |--------------------------------------------------------------------------
    */
    'auth' => [
        'login' => 'Iniciaste sesión correctamente.',
        'logout' => 'Cerraste sesión correctamente.',
        'failed' => 'Correo o contraseña no válidos.',
        'throttle' => 'Demasiados intentos de inicio de sesión. Inténtalo de nuevo en :seconds segundos.',
        'password_reset_link_sent' => 'El enlace para restablecer la contraseña se envió a tu correo.',
        'reset' => 'Tu contraseña fue restablecida.',
        'confirm_password' => 'La contraseña que escribiste es incorrecta.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Generales
    |--------------------------------------------------------------------------
    */
    'general' => [
        'created' => 'Datos creados correctamente.',
        'updated' => 'Datos actualizados correctamente.',
        'deleted' => 'Datos eliminados correctamente.',
        'saved' => 'Datos guardados correctamente.',
        'error' => 'Ocurrió un error. Inténtalo de nuevo.',
        'not_found' => 'Datos no encontrados.',
        'required' => 'Este campo es obligatorio.',
        'success' => 'Operación exitosa.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Productos
    |--------------------------------------------------------------------------
    */
    'products' => [
        'created' => 'Producto nuevo agregado correctamente.',
        'updated' => 'Datos del producto actualizados correctamente.',
        'deleted' => 'Producto eliminado correctamente.',
        'not_found' => 'Producto no encontrado.',
        'import_success' => 'Importación de productos exitosa. :count productos importados.',
        'import_error' => 'No se pudieron importar los productos. Revisa el formato del archivo.',
        'export_success' => 'Exportación de productos exitosa.',
        'barcode_generated' => 'Código de barras generado correctamente.',
        'stock_insufficient' => 'Existencia insuficiente.',
        'min_stock_reached' => 'Se alcanzó la existencia mínima.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Categorías
    |--------------------------------------------------------------------------
    */
    'categories' => [
        'created' => 'Categoría agregada correctamente.',
        'updated' => 'Categoría actualizada correctamente.',
        'deleted' => 'Categoría eliminada correctamente.',
        'not_found' => 'Categoría no encontrada.',
        'has_products' => 'La categoría no se puede eliminar porque aún tiene productos.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Clientes
    |--------------------------------------------------------------------------
    */
    'customers' => [
        'created' => 'Cliente agregado correctamente.',
        'updated' => 'Datos del cliente actualizados correctamente.',
        'deleted' => 'Cliente eliminado correctamente.',
        'not_found' => 'Cliente no encontrado.',
        'import_success' => 'Importación de clientes exitosa.',
        'import_error' => 'No se pudieron importar los clientes.',
        'segments_synced' => 'Segmentos manuales del cliente actualizados correctamente.',
        'upgraded_to_member' => 'Cliente convertido en miembro correctamente.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Proveedores
    |--------------------------------------------------------------------------
    */
    'suppliers' => [
        'created' => 'Proveedor agregado correctamente.',
        'updated' => 'Datos del proveedor actualizados correctamente.',
        'deleted' => 'Proveedor eliminado correctamente.',
        'not_found' => 'Proveedor no encontrado.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Transacciones
    |--------------------------------------------------------------------------
    */
    'transactions' => [
        'created' => 'Transacción guardada correctamente.',
        'product_added' => 'Producto agregado correctamente.',
        'product_not_found' => 'Producto no encontrado.',
        'stock_insufficient' => 'Existencia insuficiente.',
        'cart_empty' => 'El carrito está vacío.',
        'hold_success' => 'Transacción en espera: :label',
        'resume_success' => 'Transacción retomada.',
        'hold_cleared' => 'Transacción en espera eliminada correctamente.',
        'hold_not_found' => 'Transacción en espera no encontrada.',
        'active_cart_exists' => 'Primero completa o pon en espera la transacción activa.',
        'pending_approval' => 'Transacción esperando aprobación del supervisor.',
        'payment_confirmed' => 'Pago confirmado correctamente.',
        'already_paid' => 'La transacción ya está pagada.',
        'share_success' => 'Transacción compartida correctamente.',
        'print_success' => 'Ticket listo para imprimir.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Devoluciones de venta
    |--------------------------------------------------------------------------
    */
    'sales_returns' => [
        'created' => 'Devolución de venta creada correctamente.',
        'updated' => 'Devolución de venta actualizada correctamente.',
        'completed' => 'Devolución de venta completada correctamente.',
        'not_found' => 'Devolución no encontrada.',
        'qty_exceeded' => 'La cantidad a devolver supera la cantidad comprada.',
        'already_completed' => 'La devolución ya fue procesada.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Turnos de caja
    |--------------------------------------------------------------------------
    */
    'cashier_shifts' => [
        'opened' => 'Turno abierto correctamente.',
        'closed' => 'Turno cerrado correctamente.',
        'force_closed' => 'Turno cerrado forzadamente.',
        'not_found' => 'Turno no encontrado.',
        'already_open' => 'Ya tienes un turno activo.',
        'already_closed' => 'El turno ya está cerrado.',
        'no_active_shift' => 'Sin turno activo. Primero abre un turno.',
        'has_held_carts' => 'Hay transacciones en espera. Complétalas primero.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Operaciones de existencia
    |--------------------------------------------------------------------------
    */
    'stock' => [
        'opname_created' => 'Inventario físico creado correctamente.',
        'opname_finalized' => 'Inventario físico finalizado correctamente.',
        'opname_updated' => 'Artículo del inventario físico actualizado correctamente.',
        'transfer_created' => 'Traspaso de existencia creado correctamente.',
        'transfer_sent' => 'Traspaso de existencia enviado correctamente.',
        'transfer_received' => 'Traspaso de existencia recibido correctamente.',
        'transfer_cancelled' => 'Traspaso de existencia cancelado correctamente.',
        'mutation_logged' => 'Movimiento de existencia registrado correctamente.',
        'insufficient_stock' => 'Existencia insuficiente para esta operación.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Órdenes de compra
    |--------------------------------------------------------------------------
    */
    'purchase_orders' => [
        'created' => 'Orden de compra creada correctamente.',
        'placed' => 'Orden de compra realizada correctamente.',
        'cancelled' => 'Orden de compra cancelada correctamente.',
        'not_found' => 'Orden de compra no encontrada.',
        'cannot_cancel' => 'La orden de compra no se puede cancelar en este estatus.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Recepción de mercancía
    |--------------------------------------------------------------------------
    */
    'goods_receivings' => [
        'created' => 'Recepción de mercancía registrada correctamente.',
        'not_found' => 'Recepción de mercancía no encontrada.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Devoluciones a proveedores
    |--------------------------------------------------------------------------
    */
    'supplier_returns' => [
        'created' => 'Devolución a proveedor creada correctamente.',
        'completed' => 'Devolución a proveedor completada correctamente.',
        'cancelled' => 'Devolución a proveedor cancelada correctamente.',
        'not_found' => 'Devolución a proveedor no encontrada.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Cuentas por cobrar
    |--------------------------------------------------------------------------
    */
    'receivables' => [
        'payment_recorded' => 'Pago de cuenta por cobrar registrado correctamente.',
        'partial_payment' => 'Pago parcial exitoso.',
        'fully_paid' => 'Cuenta por cobrar pagada por completo.',
        'not_found' => 'Cuenta por cobrar no encontrada.',
        'collection_note_updated' => 'Nota de cobranza actualizada correctamente.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Cuentas por pagar
    |--------------------------------------------------------------------------
    */
    'payables' => [
        'created' => 'Cuenta por pagar al proveedor registrada correctamente.',
        'payment_recorded' => 'Pago de cuenta por pagar registrado correctamente.',
        'not_found' => 'Cuenta por pagar no encontrada.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Reglas de precios
    |--------------------------------------------------------------------------
    */
    'pricing_rules' => [
        'created' => 'Regla de precios creada correctamente.',
        'updated' => 'Regla de precios actualizada correctamente.',
        'deleted' => 'Regla de precios eliminada correctamente.',
        'not_found' => 'Regla de precios no encontrada.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Listas de precios
    |--------------------------------------------------------------------------
    */
    'price_lists' => [
        'created' => 'Lista de precios creada correctamente.',
        'updated' => 'Lista de precios actualizada correctamente.',
        'deleted' => 'Lista de precios eliminada correctamente.',
        'not_found' => 'Lista de precios no encontrada.',
        'item_added' => 'Artículo de la lista de precios agregado correctamente.',
        'item_removed' => 'Artículo de la lista de precios quitado correctamente.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Cupones de clientes
    |--------------------------------------------------------------------------
    */
    'vouchers' => [
        'created' => 'Cupón creado correctamente.',
        'updated' => 'Cupón actualizado correctamente.',
        'deleted' => 'Cupón eliminado correctamente.',
        'redeemed' => 'Cupón canjeado correctamente.',
        'not_found' => 'Cupón no encontrado.',
        'expired' => 'El cupón venció.',
        'already_used' => 'El cupón ya fue usado.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Segmentos de clientes
    |--------------------------------------------------------------------------
    */
    'segments' => [
        'created' => 'Segmento creado correctamente.',
        'updated' => 'Segmento actualizado correctamente.',
        'deleted' => 'Segmento eliminado correctamente.',
        'member_added' => 'Cliente agregado al segmento correctamente.',
        'member_removed' => 'Cliente quitado del segmento correctamente.',
        'not_found' => 'Segmento no encontrado.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Campañas de CRM
    |--------------------------------------------------------------------------
    */
    'campaigns' => [
        'created' => 'Campaña creada correctamente.',
        'updated' => 'Campaña actualizada correctamente.',
        'deleted' => 'Campaña eliminada correctamente.',
        'processed' => 'La campaña se está procesando.',
        'cancelled' => 'Campaña cancelada correctamente.',
        'mark_sent' => 'Registro de campaña marcado como enviado correctamente.',
        'skip' => 'Registro de campaña omitido correctamente.',
        'not_found' => 'Campaña no encontrada.',
        'process_failed' => 'No se pudo procesar la campaña.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Aprobaciones de descuentos
    |--------------------------------------------------------------------------
    */
    'discount_approvals' => [
        'approved' => 'Descuento aprobado correctamente.',
        'denied' => 'Descuento rechazado correctamente.',
        'not_found' => 'Solicitud no encontrada.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Cuentas bancarias
    |--------------------------------------------------------------------------
    */
    'bank_accounts' => [
        'created' => 'Cuenta bancaria agregada correctamente.',
        'updated' => 'Cuenta bancaria actualizada correctamente.',
        'deleted' => 'Cuenta bancaria eliminada correctamente.',
        'toggled' => 'Estatus de la cuenta bancaria actualizado correctamente.',
        'order_updated' => 'Orden de la cuenta bancaria actualizado correctamente.',
        'not_found' => 'Cuenta bancaria no encontrada.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Almacenes
    |--------------------------------------------------------------------------
    */
    'warehouses' => [
        'created' => 'Almacén agregado correctamente.',
        'updated' => 'Almacén actualizado correctamente.',
        'deleted' => 'Almacén eliminado correctamente.',
        'not_found' => 'Almacén no encontrado.',
        'has_transactions' => 'El almacén no se puede eliminar porque tiene transacciones.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Configuración
    |--------------------------------------------------------------------------
    */
    'settings' => [
        'saved' => 'Configuración guardada correctamente.',
        'payment_updated' => 'Configuración de pagos actualizada correctamente.',
        'store_updated' => 'Perfil de la tienda actualizado correctamente.',
        'printer_updated' => 'Configuración de impresora guardada correctamente.',
        'loyalty_updated' => 'Configuración de lealtad actualizada correctamente.',
        'target_updated' => 'Meta de ventas actualizada correctamente.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - WhatsApp
    |--------------------------------------------------------------------------
    */
    'whatsapp' => [
        'test_sent' => 'Mensaje de prueba enviado correctamente.',
        'test_failed' => 'No se pudo enviar el mensaje de prueba.',
        'connected' => 'WhatsApp conectado correctamente.',
        'disconnected' => 'WhatsApp desconectado correctamente.',
        'qr_generated' => 'Código QR generado correctamente.',
        'start_failed' => 'No se pudo iniciar el servicio de WhatsApp.',
        'not_connected' => 'WhatsApp no está conectado.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Usuarios y roles
    |--------------------------------------------------------------------------
    */
    'users' => [
        'created' => 'Usuario creado correctamente.',
        'updated' => 'Usuario actualizado correctamente.',
        'deleted' => 'Usuario eliminado correctamente.',
        'password_changed' => 'Contraseña cambiada correctamente.',
        'not_found' => 'Usuario no encontrado.',
        'cannot_delete_self' => 'No puedes eliminar tu propia cuenta.',
    ],

    'roles' => [
        'created' => 'Rol creado correctamente.',
        'updated' => 'Rol actualizado correctamente.',
        'deleted' => 'Rol eliminado correctamente.',
        'not_found' => 'Rol no encontrado.',
        'cannot_delete_system' => 'El rol del sistema no se puede eliminar.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Registros de auditoría
    |--------------------------------------------------------------------------
    */
    'audit_logs' => [
        'access_denied' => 'No tienes permiso para ver los registros de auditoría.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes flash - Idioma
    |--------------------------------------------------------------------------
    */
    'language' => [
        'changed' => 'Idioma cambiado correctamente.',
        'not_found' => 'Idioma no encontrado.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Mensajes de validación
    |--------------------------------------------------------------------------
    */
    'validation' => [
        'required' => 'El campo :attribute es obligatorio.',
        'email' => 'El campo :attribute debe ser un correo electrónico válido.',
        'min' => 'El campo :attribute debe tener al menos :min caracteres.',
        'max' => 'El campo :attribute no debe superar los :max caracteres.',
        'numeric' => 'El campo :attribute debe ser un número.',
        'unique' => 'El campo :attribute ya está en uso.',
        'exists' => 'El campo :attribute seleccionado no es válido.',
        'date' => 'El campo :attribute no es una fecha válida.',
        'integer' => 'El campo :attribute debe ser un número entero.',
        'positive' => 'El campo :attribute debe ser un número positivo.',
    ],
    'commissions' => [
        'targets_saved' => 'Metas por vendedor guardadas.',
        'shares_must_sum_100' => 'Las participaciones deben sumar 100%.',
        'shared_required_for_split' => 'Marca la comisión como compartida para repartirla entre varios vendedores.',
        'sale_saved' => 'Comisión de la venta guardada.',
        'rates_saved' => 'Porcentajes de comisión guardados.',
    ],
];
