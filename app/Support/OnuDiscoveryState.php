<?php

namespace App\Support;

use App\Services\Zte\OnuPreregisterService;
use App\Services\Zte\UnconfiguredOnuDiscovery;

final class OnuDiscoveryState
{
    /**
     * Pakai hasil CLI untuk ONU GPON offline bila serial dan posisinya masih cocok.
     *
     * @param  array<string, mixed>  $onu
     * @param  array<string, array{serial_number:string, admin_state:string}>  $cliAdminStates
     * @return array<string, mixed>
     */
    public static function verifiedAdminState(array $onu, int $slot, int $port, array $cliAdminStates, bool $isEpon = false): array
    {
        if ($cliAdminStates === [] || $isEpon || ($onu['pon_type'] ?? null) === 'epon' || ($onu['online'] ?? false)) {
            return $onu;
        }

        $interface = SmartOltSupport::onuInterfaceId($slot, $port, (int) ($onu['onu_id'] ?? 0));
        $verified = $cliAdminStates[$interface] ?? null;
        if (($verified['admin_state'] ?? null) === 'disabled'
            && $verified['serial_number'] === OnuPreregisterService::normalizeSerial((string) ($onu['serial_number'] ?? ''))) {
            $onu['admin_state'] = 'disabled';
            $onu['admin_state_code'] = 2;
        }

        return $onu;
    }

    /**
     * Cocokkan SN discovery dengan registrasi ONU pada OLT ini serta tandai posisi yang disable.
     * Satu SN bisa punya beberapa posisi setelah operasi Salin ONU.
     *
     * @param  array<int, array<string, mixed>>  $discovered
     * @param  array<string, array<string, mixed>>  $ports
     * @param  array<string, array{serial_number:string, admin_state:string}>  $cliAdminStates
     * @return array<int, array<string, mixed>>
     */
    public static function withRegistrations(array $discovered, array $ports, array $cliAdminStates): array
    {
        $gpon = UnconfiguredOnuDiscovery::matchingRegistrations($discovered, $ports);
        $epon = UnconfiguredOnuDiscovery::matchingRegistrations($discovered, $ports, 'epon');

        foreach ($discovered as &$onu) {
            $serial = OnuPreregisterService::normalizeSerial((string) ($onu['serial_number'] ?? ''));
            $onu['registered'] = false;
            $onu['disabled_registrations'] = [];
            if (($onu['pon_type'] ?? null) === 'epon') {
                $onu['registered'] = ! empty($epon[$serial]);

                continue;
            }

            foreach ($gpon[$serial] ?? [] as $entry) {
                $iface = SmartOltSupport::onuInterfaceId($entry['slot'], $entry['port'], $entry['onu_id']);
                $live = $cliAdminStates[$iface] ?? null;
                if ($live !== null && $live['serial_number'] !== $serial) {
                    continue;
                }

                $onu['registered'] = true;
                $state = $live['admin_state'] ?? $entry['admin_state'];
                if ($state === 'disabled') {
                    unset($entry['admin_state']);
                    $onu['disabled_registrations'][] = $entry;
                }
            }
        }

        return $discovered;
    }
}
