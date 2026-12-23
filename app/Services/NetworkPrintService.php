<?php

namespace App\Services;

use App\Models\CashRegister;
use App\Models\Outlet;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;

/**
 * Sends ESC/POS receipt text to a network (TCP/IP) thermal printer.
 *
 * Browser-side escpos.ts covers WebUSB (Chromium). Network mode lets any browser — including
 * Firefox/Safari and Windows machines without a USB printer driver — print by opening a raw
 * TCP socket to the printer's host:port (usually 9100) and writing ESC/POS-wrapped bytes.
 */
class NetworkPrintService
{
    private const ESC = "\x1b";

    private const GS = "\x1d";

    /**
     * Whether a network printer is configured and reachable for the given outlet.
     */
    public function isConfigured(?Outlet $outlet = null, ?CashRegister $register = null): bool
    {
        return $this->mode($outlet, $register) === 'network'
            && filled($this->host($outlet, $register))
            && $this->port($outlet, $register) > 0;
    }

    /** Modo/host/puerto: los de la caja si los trae, si no los de la sucursal. */
    public function mode(?Outlet $outlet = null, ?CashRegister $register = null): string
    {
        $mode = $register?->printer_mode ?: Setting::getForOutlet('printer_mode', $outlet, 'usb');

        return $mode === 'network' ? 'network' : 'usb';
    }

    public function host(?Outlet $outlet = null, ?CashRegister $register = null): ?string
    {
        $host = $register?->printer_host ?: Setting::getForOutlet('printer_host', $outlet);

        return filled($host) ? trim((string) $host) : null;
    }

    public function port(?Outlet $outlet = null, ?CashRegister $register = null): int
    {
        return (int) ($register?->printer_port ?: Setting::getForOutlet('printer_port', $outlet, 9100));
    }

    /**
     * Send receipt text to the network printer. Returns true on success.
     *
     * @throws \RuntimeException when the printer is unreachable or the write fails.
     */
    /**
     * $options: auto_cut (bool, default true), open_drawer (bool).
     */
    public function send(string $text, ?Outlet $outlet = null, int $timeout = 5, array $options = [], ?CashRegister $register = null): bool
    {
        $host = $this->host($outlet, $register);
        $port = $this->port($outlet, $register);

        if (! $host || $port <= 0) {
            throw new \RuntimeException('La impresora de red aún no está configurada (host/puerto vacío).');
        }

        $socket = @fsockopen($host, $port, $errno, $errstr, $timeout);

        if ($socket === false) {
            Log::warning('network_print.connect_failed', [
                'host' => $host,
                'port' => $port,
                'errno' => $errno,
                'error' => $errstr,
            ]);

            throw new \RuntimeException(
                "No se pudo conectar a la impresora {$host}:{$port} ({$errstr})."
            );
        }

        stream_set_timeout($socket, $timeout);
        $payload = $this->payload($text, $options);

        $written = 0;
        $length = strlen($payload);

        while ($written < $length) {
            $result = @fwrite($socket, substr($payload, $written));

            if ($result === false || $result === 0) {
                fclose($socket);

                throw new \RuntimeException("No se pudieron enviar los datos a la impresora {$host}:{$port}.");
            }

            $written += $result;
        }

        fclose($socket);

        return true;
    }

    /**
     * Kick the cash drawer through the network printer (ESC p pulse).
     */
    public function kickDrawer(?Outlet $outlet = null, int $timeout = 5, ?CashRegister $register = null): bool
    {
        $host = $this->host($outlet, $register);
        $port = $this->port($outlet, $register);

        if (! $host || $port <= 0) {
            return false;
        }

        $socket = @fsockopen($host, $port, $errno, $errstr, $timeout);

        if ($socket === false) {
            return false;
        }

        stream_set_timeout($socket, $timeout);
        @fwrite($socket, self::drawerBytes());
        fclose($socket);

        return true;
    }

    /** Bytes ESC/POS puros, verificables sin impresora física. */
    public function payload(string $text, array $options = []): string
    {
        $copy = ! empty($options['copy']);
        $body = ($copy ? "*** COPIA ***\n" : '').$text;
        // CP850 (ESC t 2): acentos/ñ del español en térmicas comunes.
        $encoded = iconv('UTF-8', 'CP850//TRANSLIT//IGNORE', $body);
        $payload = self::ESC.'@'.self::ESC."t\x02".($encoded === false ? $body : $encoded)."\n\n";
        // Una copia nunca abre cajón, aunque el caller lo pida.
        if (! $copy && ! empty($options['open_drawer'])) {
            $payload .= self::drawerBytes();
        }
        if ($options['auto_cut'] ?? true) {
            $payload .= self::GS."V B\x00";
        }

        return $payload;
    }

    public static function drawerBytes(): string
    {
        return self::ESC."p\x00\x19\xfa";
    }
}
