<?php

return [
    // Emisor (Tienda Médica Health Care). Se llena en Dokploy vía Environment.
    'emisor' => [
        'rfc' => env('CFDI_EMISOR_RFC', ''),
        'nombre' => env('CFDI_EMISOR_NOMBRE', 'Tienda Médica Health Care'),
        'regimen' => env('CFDI_EMISOR_REGIMEN', '601'),
        'lugar_expedicion' => env('CFDI_LUGAR_EXPEDICION', '64620'), // CP Vista Hermosa
    ],
    'serie' => env('CFDI_SERIE', 'A'),
    'serie_global' => env('CFDI_SERIE_GLOBAL', 'G'),
    // Claves SAT por defecto cuando el producto no trae las suyas.
    'defaults' => [
        'clave_prod_serv' => env('CFDI_CLAVE_PROD_SERV', '01010101'),
        'clave_unidad' => env('CFDI_CLAVE_UNIDAD', 'H87'), // Pieza
        // Envío por paquetería cobrado al cliente (concepto propio 16%).
        'clave_envio' => env('CFDI_CLAVE_ENVIO', '78102200'),
        'objeto_imp' => '02',
    ],
    // PAC (ÚNICO pendiente del módulo): 'simulado' = no timbra, deja
    // la factura pendiente_timbrar sin UUID. El documento de venta
    // por default es la remisión; factura solo es el CFDI.
    // Opciones reales documentadas en docs/tmhc-mexico.md:
    // facturapi | finkok | ti_sin_problemas
    'pac' => [
        'driver' => env('CFDI_PAC_DRIVER', 'simulado'),
        'sandbox' => env('CFDI_PAC_SANDBOX', true),
        'fake' => ['enabled' => filter_var(env('CFDI_PAC_FAKE_ENABLED', false), FILTER_VALIDATE_BOOL)],
        'facturapi' => [
            'api_key' => env('FACTURAPI_API_KEY', ''),
        ],
        'finkok' => [
            'username' => env('FINKOK_USERNAME', ''),
            'password' => env('FINKOK_PASSWORD', ''),
        ],
        'ti_sin_problemas' => [
            'api_key' => env('TI_SIN_PROBLEMAS_API_KEY', ''),
            'api_secret' => env('TI_SIN_PROBLEMAS_API_SECRET', ''),
        ],
        // CSD del emisor (solo cuando el PAC lo pida; FacturAPI lo guarda en su panel)
        'csd' => [
            'cer_path' => env('CFDI_CSD_CER_PATH', ''),
            'key_path' => env('CFDI_CSD_KEY_PATH', ''),
            'key_password' => env('CFDI_CSD_KEY_PASSWORD', ''),
        ],
    ],
    // Autofactura: días después de la venta en que el cliente puede facturar su ticket.
    'autofactura_dias' => (int) env('CFDI_AUTOFACTURA_DIAS', 30),
];
