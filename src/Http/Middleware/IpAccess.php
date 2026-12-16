<?php

declare(strict_types=1);

namespace Nos\Yookassa\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class IpAccess
{
    public function handle(Request $request, Closure $next): mixed
    {
        $ips = [
            '185.71.76.0/27',
            '185.71.77.0/27',
            '77.75.153.0/25',
            '77.75.156.11',
            '77.75.156.35',
            '77.75.154.128/25',
            '2a02:5180::/32'
        ];
        if (app()->isProduction()) {
            $result = false;
            foreach ($ips as $ip) {
                if ($this->ipInRange($request->ip(), $ip)) {
                    $result = true;
                    break;
                }
            }
            abort_if(!$result, 404, 'Not found!');
        }

        return $next($request);
    }

    private function ipInRange(string $ip, string $range): bool
    {
        if (!str_contains($range, '/')) {
            $range .= str_contains($range, ':') ? '/128' : '/32';
        }
        [$range, $netmask] = explode('/', $range, 2);
        $netmask = (int) $netmask;

        $ipBinary = inet_pton($ip);
        $rangeBinary = inet_pton($range);

        if ($ipBinary === false || $rangeBinary === false) {
            return false;
        }

        if (strlen($ipBinary) !== strlen($rangeBinary)) {
            return false;
        }

        $addressLength = strlen($ipBinary);
        $bits = $addressLength * 8;

        if ($netmask < 0 || $netmask > $bits) {
            return false;
        }

        $fullBytes = intdiv($netmask, 8);
        $remainingBits = $netmask % 8;

        if (substr($ipBinary, 0, $fullBytes) !== substr($rangeBinary, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits > 0 && $fullBytes < $addressLength) {
            $mask = 0xFF << (8 - $remainingBits);
            if ((ord($ipBinary[$fullBytes]) & $mask) !== (ord($rangeBinary[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }
}
