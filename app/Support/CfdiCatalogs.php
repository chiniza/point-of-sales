<?php

namespace App\Support;

/** Catálogos SAT CFDI 4.0 (subconjuntos usados por TMHC). */
class CfdiCatalogs
{
    public const REGIMENES = [
        '601' => 'General de Ley Personas Morales',
        '603' => 'Personas Morales con Fines no Lucrativos',
        '605' => 'Sueldos y Salarios e Ingresos Asimilados a Salarios',
        '606' => 'Arrendamiento',
        '608' => 'Demás ingresos',
        '610' => 'Residentes en el Extranjero sin Establecimiento Permanente en México',
        '611' => 'Ingresos por Dividendos (socios y accionistas)',
        '612' => 'Personas Físicas con Actividades Empresariales y Profesionales',
        '614' => 'Ingresos por intereses',
        '615' => 'Régimen de los ingresos por obtención de premios',
        '616' => 'Sin obligaciones fiscales',
        '620' => 'Sociedades Cooperativas de Producción que optan por diferir sus ingresos',
        '621' => 'Incorporación Fiscal',
        '622' => 'Actividades Agrícolas, Ganaderas, Silvícolas y Pesqueras',
        '623' => 'Opcional para Grupos de Sociedades',
        '624' => 'Coordinados',
        '625' => 'Régimen de las Actividades Empresariales con Ingresos a través de Plataformas Tecnológicas',
        '626' => 'Régimen Simplificado de Confianza',
    ];

    /**
     * Tipo de persona por régimen (catálogo SAT c_RegimenFiscal):
     * 'M' moral, 'F' física, 'MF' ambas. Un régimen que no corresponde
     * al RFC (12 caracteres = moral, 13 = física) lo rechaza el PAC.
     */
    public const REGIMEN_TIPO = [
        '601' => 'M', '603' => 'M', '605' => 'F', '606' => 'F',
        '608' => 'F', '610' => 'MF', '611' => 'F', '612' => 'F',
        '614' => 'F', '615' => 'F', '616' => 'MF', '620' => 'M',
        '621' => 'F', '622' => 'M', '623' => 'M', '624' => 'M',
        '625' => 'F', '626' => 'MF',
    ];

    public const RFC_GENERICOS = ['XAXX010101000', 'XEXX010101000'];

    public const USOS_CFDI = [
        'G01' => 'Adquisición de mercancías',
        'G02' => 'Devoluciones, descuentos o bonificaciones',
        'G03' => 'Gastos en general',
        'I01' => 'Construcciones',
        'I02' => 'Mobiliario y equipo de oficina por inversiones',
        'I03' => 'Equipo de transporte',
        'I04' => 'Equipo de cómputo y accesorios',
        'I08' => 'Otra maquinaria y equipo',
        'D01' => 'Honorarios médicos, dentales y gastos hospitalarios',
        'D02' => 'Gastos médicos por incapacidad o discapacidad',
        'D07' => 'Primas por seguros de gastos médicos',
        'D10' => 'Pagos por servicios educativos (colegiaturas)',
        'S01' => 'Sin efectos fiscales',
        'CP01' => 'Pagos',
    ];

    public const FORMAS_PAGO = [
        '01' => 'Efectivo',
        '02' => 'Cheque nominativo',
        '03' => 'Transferencia electrónica de fondos',
        '04' => 'Tarjeta de crédito',
        '05' => 'Monedero electrónico',
        '06' => 'Dinero electrónico',
        '08' => 'Vales de despensa',
        '12' => 'Dación en pago',
        '13' => 'Pago por subrogación',
        '14' => 'Pago por consignación',
        '15' => 'Condonación',
        '17' => 'Compensación',
        '23' => 'Novación',
        '24' => 'Confusión',
        '25' => 'Remisión de deuda',
        '26' => 'Prescripción o caducidad',
        '27' => 'A satisfacción del acreedor',
        '28' => 'Tarjeta de débito',
        '29' => 'Tarjeta de servicios',
        '30' => 'Aplicación de anticipos',
        '31' => 'Intermediario pagos',
        '99' => 'Por definir',
    ];

    public const METODOS_PAGO = [
        'PUE' => 'Pago en una sola exhibición',
        'PPD' => 'Pago en parcialidades o diferido',
    ];

    public const MOTIVOS_CANCELACION = [
        '01' => 'Comprobante emitido con errores con relación',
        '02' => 'Comprobante emitido con errores sin relación',
        '03' => 'No se llevó a cabo la operación',
        '04' => 'Operación nominativa relacionada en una factura global',
    ];

    public const PERIODICIDADES_GLOBAL = [
        '01' => 'Diario',
        '02' => 'Semanal',
        '03' => 'Quincenal',
        '04' => 'Mensual',
        '05' => 'Bimestral',
    ];

    /** Forma de pago SAT según el método del POS. */
    public static function formaPagoDesdePos(?string $paymentMethod): string
    {
        return match (strtolower((string) $paymentMethod)) {
            'cash', 'efectivo' => '01',
            'card', 'credit_card', 'tarjeta', 'tarjeta_credito' => '04',
            'debit_card', 'tarjeta_debito' => '28',
            'transfer', 'bank_transfer', 'transferencia' => '03',
            default => '99',
        };
    }

    public const USO_POR_REGIMEN = [
        '601'=>['G01','G02','G03','I01','I02','I03','I04','I08','S01'],
        '603'=>['G01','G02','G03','I01','I02','I03','I04','I08','S01'],
        '605'=>['D01','D02','D07','D10','S01'], '606'=>['G03','S01'],
        '608'=>['G03','S01'], '610'=>['G03','S01'], '611'=>['G03','S01'],
        '612'=>['G01','G02','G03','I01','I02','I03','I04','I08','D01','D02','D07','D10','S01'],
        '614'=>['G03','S01'], '615'=>['G03','S01'], '616'=>['S01'],
        '620'=>['G01','G02','G03','S01'], '621'=>['G01','G02','G03','S01'],
        '622'=>['G01','G02','G03','S01'], '623'=>['G01','G02','G03','S01'],
        '624'=>['G01','G02','G03','S01'], '625'=>['G01','G02','G03','S01'],
        '626'=>['G01','G02','G03','I01','I02','I03','I04','I08','S01'],
    ];
    public static function regimenesParaPersona(string $tipo): array {
        return array_filter(self::REGIMENES, fn($k)=>in_array(self::REGIMEN_TIPO[$k]??'',[$tipo,'MF'],true), ARRAY_FILTER_USE_KEY);
    }
    public static function usosParaRegimen(string $regimen): array {
        return array_intersect_key(self::USOS_CFDI, array_flip(self::USO_POR_REGIMEN[$regimen] ?? ['S01']));
    }
    public static function rfcValido(string $rfc): bool
    {
        $rfc = strtoupper(trim($rfc));
        if (in_array($rfc, self::RFC_GENERICOS, true)) {
            return true;
        }

        return (bool) preg_match('/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/u', $rfc);
    }

    public static function esRfcGenerico(?string $rfc): bool
    {
        return in_array(strtoupper(trim((string) $rfc)), self::RFC_GENERICOS, true);
    }

    /** ¿El régimen corresponde al tipo de persona del RFC? */
    public static function regimenCorrespondeARfc(string $regimen, string $rfc): bool
    {
        $tipo = self::REGIMEN_TIPO[$regimen] ?? null;
        if ($tipo === null || self::esRfcGenerico($rfc)) {
            return $tipo !== null;
        }
        $esMoral = mb_strlen(strtoupper(trim($rfc))) === 12;

        return $tipo === 'MF' || ($esMoral && $tipo === 'M') || (! $esMoral && $tipo === 'F');
    }
}
