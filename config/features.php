<?php

return [
    /*
    | TMHC es tienda médica, no restaurante: mesas, dine-in, cocina, menú
    | público QR y modificadores de comida quedan apagados. El código y las
    | migraciones se conservan dormidos; encender solo si algún día se vende
    | comida (FEATURE_RESTAURANT=true).
    */
    'restaurant' => env('FEATURE_RESTAURANT', false),
    /*
    | Módulo Envíos (inteligencia de negocio): entrega local/paquetería con
    | datos completos, costo local no sumado y ranking de destinos.
    | Apagado = domicilio básico (mensajero + costo) sin campos extra.
    */
    'delivery_intel' => env('FEATURE_DELIVERY_INTEL', true),
];
