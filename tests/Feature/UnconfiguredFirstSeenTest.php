<?php

namespace Tests\Feature;

use App\Models\SnmpOlt;
use App\Models\User;
use App\Services\Snmp\OltSnmpClient;
use App\Services\ZteCliProvisioningExecutor;
use App\Services\ZteRemoteOnuService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnconfiguredFirstSeenTest extends TestCase
{
    use RefreshDatabase;

    public function test_unconfigured_pages_identify_registrations_from_the_selected_olt(): void
    {
        $user = User::factory()->create();
        $olt = $this->makeOlt();
        $this->fakeDiscovery(['ZTEG0800AAAA', 'ZTEG0800BBBB', 'ZTEG0800CCCC']);

        $ports = [
            '3_2' => ['onus' => [
                ['serial_number' => ' zteg0800aaaa ', 'onu_id' => 7, 'admin_state' => 'disabled'],
                ['serial_number' => 'ZTEG0800BBBB', 'onu_id' => 8, 'admin_state' => 'active', 'online' => false],
            ]],
            '4_1' => ['slot' => 4, 'port' => 1, 'onus' => [
                ['serial_number' => 'ZTEG0800AAAA', 'onu_id' => 9, 'admin_state' => 'disabled'],
            ]],
        ];
        $olt->update(['last_test_result' => ['port_onus' => $ports]]);
        $otherOlt = $olt->replicate();
        $otherOlt->ip = '192.0.2.2';
        $otherOlt->last_test_result = ['port_onus' => [
            '3_1' => ['onus' => [
                ['serial_number' => 'ZTEG0800CCCC', 'onu_id' => 1, 'admin_state' => 'disabled'],
            ]],
        ]];
        $otherOlt->save();

        $this->actingAs($user)->post(route('smartolt.unconfigured.refresh', $olt))->assertRedirect();

        foreach ([route('smartolt.unconfigured', $olt), route('smartolt.unconfigured-all', ['olt_id' => $olt->id])] as $url) {
            $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
                ->where('snapshot.count', 3)
                ->where('snapshot.onus.0.serial_number', 'ZTEG0800AAAA')
                ->where('snapshot.onus.0.port', 1)
                ->where('snapshot.onus.0.registered', true)
                ->where('snapshot.onus.0.disabled_registrations', [
                    ['slot' => 3, 'port' => 2, 'onu_id' => 7],
                    ['slot' => 4, 'port' => 1, 'onu_id' => 9],
                ])
                ->where('snapshot.onus.1.registered', true)
                ->where('snapshot.onus.1.disabled_registrations', [])
                ->where('snapshot.onus.2.registered', false)
                ->where('snapshot.onus.2.disabled_registrations', []));
        }

        // Polling berikutnya bisa mengubah status tanpa Refresh Discovery lagi.
        $ports['3_2']['onus'][0]['admin_state'] = 'active';
        unset($ports['4_1']);
        $olt->refresh()->update(['last_test_result' => [...$olt->last_test_result, 'port_onus' => $ports]]);

        $this->get(route('smartolt.unconfigured', $olt))->assertOk()->assertInertia(fn ($page) => $page
            ->where('snapshot.onus.0.registered', true)
            ->where('snapshot.onus.0.disabled_registrations', []));
    }

    public function test_web_refresh_records_first_seen_and_puts_the_newest_onu_on_top(): void
    {
        $user = User::factory()->create();
        $olt = $this->makeOlt();

        $this->fakeDiscovery(['ZTEG0800AAAA'], ['ZTEG0800AAAA', 'ZTEG0800BBBB']);

        $this->travelTo(now()->setDateTime(2026, 9, 30, 8, 0));
        $this->actingAs($user)->post(route('smartolt.unconfigured.refresh', $olt))->assertRedirect();

        $this->travelTo(now()->setDateTime(2026, 9, 30, 10, 30));
        $this->actingAs($user)->post(route('smartolt.unconfigured.refresh', $olt))->assertRedirect();

        $this->actingAs($user)
            ->get(route('smartolt.unconfigured-all', ['olt_id' => $olt->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('snapshot.onus.0.serial_number', 'ZTEG0800BBBB')
                ->where('snapshot.onus.0.first_seen_baseline', false)
                ->where('snapshot.onus.0.first_seen_at', fn ($at) => str_starts_with($at, '2026-09-30T10:30'))
                ->where('snapshot.onus.1.serial_number', 'ZTEG0800AAAA')
                ->where('snapshot.onus.1.first_seen_baseline', true)
                ->where('snapshot.onus.1.first_seen_at', fn ($at) => str_starts_with($at, '2026-09-30T08:00')));
    }

    public function test_discovery_uses_cli_admin_state_when_c300_snmp_reports_enable_for_a_disabled_onu(): void
    {
        $user = User::factory()->create();
        $olt = $this->makeOlt();
        $olt->update([
            'cli_transport' => 'telnet',
            'cli_username' => 'operator-uji',
            'cli_password' => 'sandi-fiktif',
            'last_test_result' => ['port_onus' => [
                '3_1' => ['onus' => [
                    ['serial_number' => 'ZTEG0800AAAA', 'onu_id' => 7, 'admin_state' => 'active'],
                    ['serial_number' => 'ZTEG0800BBBB', 'onu_id' => 8, 'admin_state' => 'disabled'],
                    ['serial_number' => 'ZTEG0800CCCC', 'onu_id' => 9, 'admin_state' => 'disabled'],
                ]],
            ]],
        ]);
        $this->fakeDiscovery(['ZTEG0800AAAA', 'ZTEG0800BBBB', 'ZTEG0800CCCC', 'ZTEG0800EEEE']);

        $this->mock(ZteCliProvisioningExecutor::class)
            ->shouldReceive('execute')
            ->once()
            ->withArgs(fn (SnmpOlt $target, string $script) => $target->is($olt) && $script === implode("\n", [
                'terminal length 0',
                'show gpon onu detail-info gpon-onu_1/3/1:7',
                'show gpon onu detail-info gpon-onu_1/3/1:8',
                'show gpon onu detail-info gpon-onu_1/3/1:9',
            ]))
            ->andReturn(['ok' => true, 'error' => null, 'output' => <<<'CLI'
                > show gpon onu detail-info gpon-onu_1/3/1:7
                Admin state:         disable
                Phase state:         OffLine
                Serial number:       ZTEG0800AAAA
                > show gpon onu detail-info gpon-onu_1/3/1:8
                Admin state:         enable
                Phase state:         OffLine
                Serial number:       ZTEG0800BBBB
                > show gpon onu detail-info gpon-onu_1/3/1:9
                Admin state:         disable
                Phase state:         OffLine
                Serial number:       ZTEG0800DDDD
                CLI]);

        $this->actingAs($user)->post(route('smartolt.unconfigured.refresh', $olt))->assertRedirect();
        $this->get(route('smartolt.unconfigured-all', ['olt_id' => $olt->id]))->assertOk()->assertInertia(fn ($page) => $page
            ->where('snapshot.onus.0.registered', true)
            ->where('snapshot.onus.0.disabled_registrations', [['slot' => 3, 'port' => 1, 'onu_id' => 7]])
            ->where('snapshot.onus.1.registered', true)
            ->where('snapshot.onus.1.disabled_registrations', [])
            ->where('snapshot.onus.2.registered', false)
            ->where('snapshot.onus.2.disabled_registrations', [])
            ->where('snapshot.onus.3.registered', false)
            ->where('snapshot.onus.3.disabled_registrations', []));

        // Kolom Admin di halaman port menggunakan bukti yang sama untuk SN yang cocok.
        $this->get(route('smartolt.port-onus', [$olt, 3, 1]))->assertOk()->assertInertia(fn ($page) => $page
            ->where('snapshot.onus.0.admin_state', 'disabled')
            ->where('snapshot.onus.0.admin_state_code', 2));

        $api = "/api/v1/olts/{$olt->id}";
        $this->actingAs($user, 'sanctum')
            ->getJson("$api/unconfigured")->assertOk()
            ->assertJsonPath('data.0.registered', true)
            ->assertJsonPath('data.0.disabled_registrations.0.onu_id', 7)
            ->assertJsonPath('data.2.registered', false);
        $this->getJson("$api/ports/3/1/onus")->assertOk()->assertJsonPath('data.0.admin_state', 'disabled');
        $this->getJson("$api/onus/3/1/7")->assertOk()->assertJsonPath('data.admin_state', 'disabled');

        $this->actingAs($user, 'web');
        $olt->refresh();
        $snapshot = $olt->last_test_result;
        $snapshot['port_onus']['3_1']['onus'][0]['serial_number'] = 'ZTEG0800FFFF';
        $olt->update(['last_test_result' => $snapshot]);

        $this->get(route('smartolt.port-onus', [$olt, 3, 1]))->assertOk()->assertInertia(fn ($page) => $page
            ->where('snapshot.onus.0.admin_state', 'active'));

        $snapshot['port_onus']['3_1']['onus'][0]['serial_number'] = 'ZTEG0800AAAA';
        $olt->update(['last_test_result' => $snapshot]);
        $this->mock(ZteRemoteOnuService::class)->shouldReceive('setActiveState')->once()->andReturn(true);
        $this->post(route('smartolt.onu.state', [$olt, 3, 1, 7]), ['active' => true, 'if_index' => 268632320])
            ->assertSessionHas('success');
        $this->get(route('smartolt.port-onus', [$olt, 3, 1]))->assertOk()->assertInertia(fn ($page) => $page
            ->where('snapshot.onus.0.admin_state', 'active'));
    }

    public function test_api_refresh_shares_the_same_first_seen_record(): void
    {
        $user = User::factory()->create();
        $olt = $this->makeOlt();

        $this->fakeDiscovery(['ZTEG0800AAAA'], ['ZTEG0800AAAA', 'ZTEG0800BBBB']);

        $this->travelTo(now()->setDateTime(2026, 9, 30, 8, 0));
        $this->actingAs($user)->post(route('smartolt.unconfigured.refresh', $olt))->assertRedirect();

        $this->travelTo(now()->setDateTime(2026, 9, 30, 10, 30));
        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/olts/{$olt->id}/unconfigured/refresh")
            ->assertOk()
            ->assertJsonPath('data.onus.0.serial_number', 'ZTEG0800BBBB')
            ->assertJsonPath('data.onus.0.registered', false)
            ->assertJsonPath('data.onus.1.first_seen_baseline', true);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/olts/{$olt->id}/unconfigured")
            ->assertOk()
            ->assertJsonPath('data.0.first_seen_baseline', false);
    }

    /**
     * Tiap panggilan discovery mengembalikan daftar SN berikutnya.
     */
    private function fakeDiscovery(array ...$rounds): void
    {
        $snapshots = array_map(fn (array $serials) => [
            'ok' => true,
            'count' => count($serials),
            'onus' => array_map(fn (string $sn) => [
                'serial_number' => $sn,
                'slot' => 3,
                'port' => 1,
                'oid_index' => '268632320.1',
                'suggested_onu_id' => 1,
            ], $serials),
            'latency_ms' => 12,
            'error' => null,
        ], $rounds);

        $this->mock(OltSnmpClient::class)
            ->shouldReceive('unconfiguredOnusSnapshot')
            ->andReturn(...$snapshots);
    }

    private function makeOlt(): SnmpOlt
    {
        return SnmpOlt::create([
            'name' => 'OLT-UJI',
            'vendor' => 'ZTE C300',
            'ip' => '192.0.2.1',
            'snmp_port' => 161,
            'snmp_read_community' => 'public',
            'snmp_version' => 'v2c',
        ]);
    }
}
