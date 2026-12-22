<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Descripciones del registro de auditoría
    |--------------------------------------------------------------------------
    */
    'products' => [
        'created' => 'Producto nuevo creado',
        'updated' => 'Datos del producto actualizados',
        'deleted' => 'Producto eliminado',
    ],
    'categories' => [
        'created' => 'Categoría nueva creada',
        'updated' => 'Categoría actualizada',
        'deleted' => 'Categoría eliminada',
    ],
    'customers' => [
        'created' => 'Cliente nuevo creado',
        'updated' => 'Datos del cliente actualizados',
        'deleted' => 'Cliente eliminado',
    ],
    'suppliers' => [
        'created' => 'Proveedor nuevo creado',
        'updated' => 'Datos del proveedor actualizados',
        'deleted' => 'Proveedor eliminado',
    ],
    'transactions' => [
        'created' => 'Transacción nueva creada',
        'updated' => 'Transacción actualizada',
        'voided' => 'Transacción cancelada',
        'payment_confirmed' => 'Pago de la transacción confirmado',
    ],
    'cashier_shifts' => [
        'opened' => 'Turno de caja abierto',
        'closed' => 'Turno de caja cerrado',
        'force_closed' => 'Turno de caja cerrado forzadamente',
    ],
    'stock' => [
        'adjusted' => 'Existencia ajustada',
        'transferred' => 'Existencia traspasada',
        'opname_finalized' => 'Inventario físico finalizado',
    ],
    'purchase_orders' => [
        'created' => 'Orden de compra creada',
        'placed' => 'Orden de compra realizada',
        'cancelled' => 'Orden de compra cancelada',
    ],
    'users' => [
        'created' => 'Usuario nuevo creado',
        'updated' => 'Datos del usuario actualizados',
        'deleted' => 'Usuario eliminado',
        'role_changed' => 'Rol del usuario cambiado',
    ],
    'roles' => [
        'created' => 'Rol nuevo creado',
        'updated' => 'Rol actualizado',
        'deleted' => 'Rol eliminado',
        'permission_changed' => 'Permiso del rol cambiado',
    ],
    'settings' => [
        'updated' => 'Configuración actualizada',
    ],
    'bank_accounts' => [
        'created' => 'Cuenta bancaria agregada',
        'updated' => 'Cuenta bancaria actualizada',
        'deleted' => 'Cuenta bancaria eliminada',
    ],
    'payment_settings' => [
        'updated' => 'Configuración de pagos actualizada',
    ],
];
