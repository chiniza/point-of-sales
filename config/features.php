<?php

return [
    /*
    | TMHC es tienda médica, no restaurante: mesas, dine-in, cocina, menú
    | público QR y modificadores de comida quedan apagados. El código y las
    | migraciones se conservan dormidos; encender solo si algún día se vende
    | comida (FEATURE_RESTAURANT=true).
    */
    'restaurant' => env('FEATURE_RESTAURANT', false),
];
