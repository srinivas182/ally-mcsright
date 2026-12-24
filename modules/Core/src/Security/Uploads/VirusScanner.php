<?php

declare(strict_types=1);

namespace Modules\Core\Security\Uploads;

/**
 * Virus scanning for every uploaded file (SEC1, Dec 2026). The ClamAV daemon (clamd) runs beside the app (compose
 * profile "clamav"); files are streamed to it with INSTREAM — never written anywhere it can reach first.
 *
 * Off by default on laptops and in tests (CORE_VIRUS_SCAN=off). In production set CORE_VIRUS_SCAN=clamav; when the
 * scanner can't be reached, CORE_VIRUS_SCAN_UNAVAILABLE decides: "block" (default, safest) or "allow" (uploads go
 * through and Watchtower/the log flags it).
 *
 * Not final: tests stand a fake scanner in its place (no clamd in CI).
 */
class VirusScanner
{
    public const CLEAN = 'clean';

    public const INFECTED = 'infected';

    public const UNAVAILABLE = 'unavailable';

    public function enabled(): bool
    {
        return config('core.virus_scan.driver') === 'clamav';
    }

    /**
     * @return array{result: string, signature: string|null}
     */
    public function scan(string $path): array
    {
        if (! $this->enabled()) {
            return ['result' => self::CLEAN, 'signature' => null];
        }
        $socket = $this->connect();
        if ($socket === null) {
            return ['result' => self::UNAVAILABLE, 'signature' => null];
        }
        try {
            $file = @fopen($path, 'rb');
            if ($file === false) {
                return ['result' => self::UNAVAILABLE, 'signature' => null];
            }
            fwrite($socket, "zINSTREAM\0");
            while (! feof($file)) {
                $chunk = (string) fread($file, 8192);
                if ($chunk === '') {
                    break;
                }
                fwrite($socket, pack('N', strlen($chunk)).$chunk);
            }
            fclose($file);
            fwrite($socket, pack('N', 0));
            $reply = trim((string) stream_get_contents($socket), "\0 \n");
        } finally {
            fclose($socket);
        }

        return self::read($reply);
    }

    /**
     * clamd's answer: "stream: OK", "stream: Eicar-Test-Signature FOUND", or "… ERROR".
     *
     * @return array{result: string, signature: string|null}
     */
    public static function read(string $reply): array
    {
        if (str_ends_with($reply, 'FOUND')) {
            return ['result' => self::INFECTED, 'signature' => trim(substr($reply, strpos($reply, ':') !== false ? (int) strpos($reply, ':') + 1 : 0, -5))];
        }

        return str_ends_with($reply, 'OK') ? ['result' => self::CLEAN, 'signature' => null] : ['result' => self::UNAVAILABLE, 'signature' => null];
    }

    /** Whether clamd answers PING now (HQ → Security shows it). */
    public function reachable(): bool
    {
        $socket = $this->enabled() ? $this->connect() : null;
        if ($socket === null) {
            return false;
        }
        fwrite($socket, "zPING\0");
        $ok = trim((string) fread($socket, 16), "\0 \n") === 'PONG';
        fclose($socket);

        return $ok;
    }

    /** @return resource|null */
    private function connect()
    {
        $timeout = (float) config('core.virus_scan.timeout', 30);
        $address = (string) config('core.virus_scan.socket') !== ''
            ? 'unix://'.config('core.virus_scan.socket')
            : 'tcp://'.config('core.virus_scan.host', 'clamav').':'.(int) config('core.virus_scan.port', 3310);
        $socket = @stream_socket_client($address, $errno, $error, min($timeout, 5.0));
        if ($socket === false) {
            return null;
        }
        stream_set_timeout($socket, (int) ceil($timeout));

        return $socket;
    }
}
