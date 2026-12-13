<?php

namespace App\Services\Zte;

use App\Models\SnmpOlt;
use App\Services\Snmp\OltSnmpClient;
use App\Services\Zte\Epon\ZteEponInventoryService;
use App\Services\ZteOnuDetailService;
use App\Support\SmartOltSupport;
use Carbon\CarbonInterface;

/**
 * Refresh Discovery ONU unconfigured (ZTE) + waktu "pertama terlihat" per SN.
 *
 * OLT C300/C320 tidak menyimpan kapan ONU unconfigured muncul (tabel SNMP
 * `1012.3.13.3.1` kolom `.7` selalu nol di C300 live, CLI `show gpon onu uncfg` tanpa
 * waktu), jadi NMS mencatatnya sendiri di `last_test_result.unconfigured_seen` (peta
 * SN → {at, baseline}). Waktunya = Refresh Discovery pertama yang melihat SN itu. SN yang
 * hilang dari daftar dilupakan (muncul lagi = dihitung baru); refresh gagal tak menyentuh
 * peta. `baseline` = sudah ada saat pencatatan dimulai, waktu aslinya tak diketahui.
 * Dipakai web (`smartolt.unconfigured.refresh`) dan API (`api.olts.unconfigured.refresh`).
 */
class UnconfiguredOnuDiscovery
{
    public const SEEN_KEY = 'unconfigured_seen';

    public function __construct(
        private readonly OltSnmpClient $client,
        private readonly ?ZteEponInventoryService $epon = null,
        private readonly ?ZteOnuDetailService $details = null,
    ) {}

    /**
     * @return array<string, mixed> snapshot yang disimpan di `last_test_result.unconfigured_onus`
     */
    public function refresh(SnmpOlt $olt): array
    {
        $now = now();
        $result = $this->client->unconfiguredOnusSnapshot($olt);
        $result = $this->withEpon($olt, $result);
        $result['refreshed_at'] = $now->toIso8601String();

        $snapshot = $olt->last_test_result ?? [];
        $model = implode(' ', [$olt->vendor, data_get($snapshot, 'system.sys_descr'), $olt->name]);
        if (($result['ok'] ?? false) && ! $olt->is_demo && $olt->cli_transport === 'telnet' && $olt->cli_username && $olt->cli_password
            && SmartOltSupport::isC300OrC320($model) && ! SmartOltSupport::isC600($olt, $snapshot)) {
            // Pada C300, SNMP bisa melaporkan enable untuk ONU berkonfigurasi shutdown.
            $registrations = self::matchingRegistrations($result['onus'] ?? [], $snapshot['port_onus'] ?? []);
            $result['cli_admin_states'] = ($this->details ?? app(ZteOnuDetailService::class))
                ->adminStates($olt, array_merge(...array_values($registrations)));
        }

        // Baca snapshot lagi setelah I/O perangkat agar tidak menulis balik inventaris awal.
        $olt->refresh();
        $snapshot = $olt->last_test_result ?? [];
        [$result, $seen] = self::stamp($result, $snapshot[self::SEEN_KEY] ?? null, $now);

        data_set($snapshot, 'unconfigured_onus', $result);
        if ($seen !== null) {
            $snapshot[self::SEEN_KEY] = $seen;
        }

        $olt->forceFill(['last_test_result' => $snapshot])->save();

        return $result;
    }

    /**
     * @param  array<int, array<string, mixed>>  $discovered
     * @param  array<string, array<string, mixed>>  $ports
     * @return array<string, array<int, array{slot:int, port:int, onu_id:int, admin_state:string}>>
     */
    public static function matchingRegistrations(array $discovered, array $ports, string $ponType = 'gpon'): array
    {
        $matches = [];
        foreach ($discovered as $row) {
            $serial = OnuPreregisterService::normalizeSerial((string) ($row['serial_number'] ?? ''));
            if ($serial !== '' && ($row['pon_type'] ?? 'gpon') === $ponType) {
                $matches[$serial] = [];
            }
        }

        if ($matches === []) {
            return [];
        }

        foreach ($ports as $key => $entry) {
            [$keySlot, $keyPort] = array_pad(explode('_', (string) $key, 2), 2, null);
            $slot = (int) ($entry['slot'] ?? $keySlot);
            $port = (int) ($entry['port'] ?? $keyPort);

            foreach ($entry['onus'] ?? [] as $registered) {
                if (($registered['pon_type'] ?? $entry['pon_type'] ?? 'gpon') !== $ponType) {
                    continue;
                }

                $serial = OnuPreregisterService::normalizeSerial((string) ($registered['serial_number'] ?? ''));
                $onuId = (int) ($registered['onu_id'] ?? 0);
                if (isset($matches[$serial]) && $slot > 0 && $port > 0 && $onuId > 0) {
                    $matches[$serial][] = [
                        'slot' => $slot,
                        'port' => $port,
                        'onu_id' => $onuId,
                        'admin_state' => $registered['admin_state'] ?? 'unknown',
                    ];
                }
            }
        }

        return $matches;
    }

    /**
     * ONU EPON belum terdaftar (CLI `show onu unauthentication`, port kartu ETG) ditempel ke daftar
     * GPON dari SNMP. No-op tanpa port EPON / saklar ZTE_EPON_ENABLED mati. Gagal baca EPON tak
     * menggagalkan daftar GPON — dicatat di `epon_error`.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function withEpon(SnmpOlt $olt, array $result): array
    {
        $epon = ($this->epon ?? app(ZteEponInventoryService::class))->unconfigured($olt);

        if ($epon['onus'] !== []) {
            $result['onus'] = [...($result['onus'] ?? []), ...$epon['onus']];
            $result['count'] = count($result['onus']);
        }

        if ($epon['error'] !== null) {
            $result['epon_error'] = $epon['error'];
        }

        return $result;
    }

    /**
     * Tempel `first_seen_at`/`first_seen_baseline` ke tiap baris dan urutkan terbaru di atas.
     *
     * @param  array<string, mixed>  $result  hasil `OltSnmpClient::unconfiguredOnusSnapshot()`
     * @param  array<string, array<string, mixed>>|null  $seen  peta sebelumnya; null = OLT belum pernah dicatat
     * @return array{0: array<string, mixed>, 1: array<string, array{at: string, baseline: bool}>|null}
     */
    public static function stamp(array $result, ?array $seen, CarbonInterface $now): array
    {
        if (! ($result['ok'] ?? false)) {
            return [$result, $seen];
        }

        $baseline = $seen === null;
        $next = [];
        $rows = [];

        foreach ($result['onus'] ?? [] as $row) {
            $serial = (string) ($row['serial_number'] ?? '');
            $previous = $seen[$serial] ?? null;
            $entry = is_array($previous) && isset($previous['at'])
                ? ['at' => (string) $previous['at'], 'baseline' => (bool) ($previous['baseline'] ?? false)]
                : ['at' => $now->toIso8601String(), 'baseline' => $baseline];

            $next[$serial] = $entry;
            $rows[] = [...$row, 'first_seen_at' => $entry['at'], 'first_seen_baseline' => $entry['baseline']];
        }

        // Terbaru di atas; yang terlihat bersamaan tetap urut slot/port/SN bawaan (usort stabil).
        usort($rows, fn (array $a, array $b): int => strtotime($b['first_seen_at']) <=> strtotime($a['first_seen_at']));
        $result['onus'] = $rows;

        return [$result, $next];
    }
}
