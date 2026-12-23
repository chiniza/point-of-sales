<?php

return [
    /*
    | Módulos de la personalización TMHC, activables por tienda.
    | Apagado oculta rutas (404), menú y UI; los datos quedan dormidos
    | en BD, nada se borra. Encender revive todo tal cual.
    | TMHC: todo encendido salvo restaurante y HR (futuro).
    */
    'delivery_intel' => env('FEATURE_DELIVERY_INTEL', true),
    'cfdi' => env('FEATURE_CFDI', true),
    'commissions' => env('FEATURE_COMMISSIONS', true),
    'quotations' => env('FEATURE_QUOTATIONS', true),
    'price_lists' => env('FEATURE_PRICE_LISTS', true),
    'seller_targets' => env('FEATURE_SELLER_TARGETS', true),
    // HR futuro: empleados, asistencia, horarios, vacaciones, nómina
    // simple reutilizando metas + comisiones. Solo flag/base por ahora.
    'rentals' => env('FEATURE_RENTALS', true),
    // Restaurante (mesas/cocina/QR): apagado en TMHC. La clave debe
    // existir para que props compartidas/menú lo lean como false y no
    // como "ausente = encendido".
    'restaurant' => env('FEATURE_RESTAURANT', false),
    'hr' => env('FEATURE_HR', false),
    // Magic link temporal de acceso (solo dev, apagado por defecto).
    'magic_login' => env('FEATURE_MAGIC_LOGIN', false),
];
