<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Jobs\PollOltJob;
use App\Models\SmartOltOnuRegistration;
use App\Models\SnmpOlt;
use App\Models\User;
use App\Services\AlarmEvaluator;
use App\Services\Snmp\OltSnmpClient;
use App\Services\Zte\Epon\ZteEponSnmpReader;
use App\Services\ZteCliProvisioningExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Kartu EPON ZTE C300/C320 (App\Support\ZteEpon) — poll lewat SNMP atau CLI, aksi per port, registrasi.
 * Keluaran CLI tiruan mengikuti fixture asli di tests/Unit/ZteEponCliParserTest.php; walk SNMP tiruan
 * mengikuti bentuk keluaran C300 V2.1 berkartu ETGO ({@see eponSnmpWalks()}). Bawaan setiap test: SNMP
 * EPON tak terbaca, jadi test lama tetap menguji jalur CLI.
 */
class ZteEponTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> awalan perintah → keluaran tiruan */
    private array $responses = [];

    private ?object $executor = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();

        $this->responses = [
            'show card' => "  1    1     1    GTGO    GTGOG    8     V1.0.0  V2.1.0          INSERVICE\n"
                ."  1    1     3    ETGO    ETGOD    8     V1.0.0  V2.1.0          INSERVICE\n"
                .'  1    1     4    SMXA    SMXA     3     V1.0.0  V2.1.0          INSERVICE',
            'show epon onu state' => "OnuIndex               OnlineStatus  OamStatus   RegMac\n"
                ."--------------------------------------------------------------------\n"
                ."epon-onu_1/3/1:1       Online       complete     1c87.7912.0c39\n"
                ."epon-onu_1/3/1:2       Offline      idle         0000.0000.0000\n"
                .'ONU Number: 1/2',
            'show running-config interface epon-olt_1/3/1' => "interface epon-olt_1/3/1\n"
                ."  onu 1 type ALL-EPON mac 1c87.7912.0c39 ip-cfg static\n"
                ."  onu 2 type ALL-EPON mac c07e.405b.1dde ip-cfg static\n!",
            'show running-config interface epon-olt_' => '',
            'show pon power onu-rx epon-olt_1/3/1' => 'epon-onu_1/3/1:1      -21.250(dbm)',
            'show pon power onu-rx' => '',
            'show running-config interface epon-onu_1/3/1:1' => "interface epon-onu_1/3/1:1\n  property description \$\$Pelanggan Uji\$\$Jl. Contoh\n  sla-profile EPON-20M vport 1\n  service-port 1 vport 1 user-vlan 110 vlan 110\n!",
            'show running-config interface epon-onu_1/3/1:2' => "interface epon-onu_1/3/1:2\n  property description \$\$Pelanggan Dua\$\$\n!",
            'show onu unauthentication epon-olt_1/3/1' => "Onu Interface    : epon-onu_1/3/1:1\nOnu Model        : RL-4W\nMAC Address      : 1c18.4a0d.d30f\nOnline State     : authentication deny",
        ];

        $this->snmpWalks([]);
    }

    public function test_poll_reads_epon_over_snmp_without_cli(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $this->snmpWalks($this->eponSnmpWalks());
        $olt = $this->makeOlt(['polling_enabled' => true, 'cli_username' => '']);

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $snapshot = $olt->fresh()->last_test_result;
        $this->assertSame([], $executor->scripts);
        $epon = array_values(array_filter($snapshot['ports'], fn ($p) => ($p['pon_type'] ?? null) === 'epon'));
        $this->assertSame(['epon-olt_1/3/1', 'epon-olt_1/3/2'], array_column($epon, 'name'));
        $this->assertSame(['up', 'down'], array_column($epon, 'oper_status'));
        $this->assertSame('epon_1/3/1', $epon[0]['if_name']);
        $this->assertSame([['slot' => 3, 'cfg_type' => 'ETGO', 'real_type' => null, 'ports' => 2, 'status' => null, 'status_code' => 1]], $snapshot['epon']['cards']);
        $this->assertSame('snmp', $snapshot['epon']['source']);

        $onus = $snapshot['port_onus']['3_1']['onus'];
        $this->assertSame([1, 2], array_column($onus, 'onu_id'));
        $this->assertSame('1C:87:79:12:0C:39', $onus[0]['serial_number']);
        $this->assertSame('F663', $onus[0]['type_name']);
        $this->assertSame('F663', $onus[0]['model']);
        $this->assertNull($onus[0]['onu_type']);
        $this->assertTrue($onus[0]['online']);
        $this->assertFalse($onus[1]['online']);
        $this->assertSame('C0:7E:40:5B:1D:DE', $onus[1]['serial_number']);
        // Tanpa CLI, RX tak dicoba — bukan galat.
        $this->assertNull($snapshot['port_onus']['3_1']['rx_power']['error']);
        $this->assertSame([], $snapshot['port_onus']['3_2']['onus']);
        $this->assertSame('ZTEG08000001', $snapshot['port_onus']['1_1']['onus'][0]['serial_number']);
    }

    public function test_poll_over_snmp_reads_rx_and_onu_type_from_cli_when_due(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $this->snmpWalks($this->eponSnmpWalks());
        $olt = $this->makeOlt(['polling_enabled' => true]);

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        // Satu sesi untuk port yang ber-ONU saja — tanpa `show card`/`show epon onu state`.
        $this->assertSame(
            ["terminal length 0\nshow running-config interface epon-olt_1/3/1\nshow pon power onu-rx epon-olt_1/3/1"],
            $executor->scripts,
        );
        $onus = $olt->fresh()->last_test_result['port_onus']['3_1']['onus'];
        $this->assertSame(-21.25, $onus[0]['rx_power_dbm']);
        $this->assertSame('cli', $onus[0]['rx_power_source']);
        $this->assertSame('ALL-EPON', $onus[0]['onu_type']);
        $this->assertSame('F663', $onus[0]['type_name']);
    }

    public function test_snmp_without_epon_cards_sends_no_cli(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $walks = $this->eponSnmpWalks();
        $walks['1.3.6.1.4.1.3902.1015.2.1.1.3.1.4'] = ['1.3.6.1.4.1.3902.1015.2.1.1.3.1.4.1.1.1' => 'GTGO'];
        $this->snmpWalks($walks);
        $olt = $this->makeOlt(['polling_enabled' => true]);

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $snapshot = $olt->fresh()->last_test_result;
        $this->assertSame([], $executor->scripts);
        $this->assertSame([], $snapshot['epon']['cards']);
        $this->assertSame('snmp', $snapshot['epon']['source']);
        $this->assertSame(['gpon-olt_1/1/1'], array_column($snapshot['ports'], 'name'));
    }

    public function test_snmp_empty_state_table_keeps_previous_onus(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $this->fakeExecutor();
        $walks = $this->eponSnmpWalks();
        $walks['1.3.6.1.4.1.3902.1015.1010.1.2.1.1.1'] = [];
        $this->snmpWalks($walks);
        $olt = $this->makeOlt(['polling_enabled' => true], $this->eponSnapshot());

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $snapshot = $olt->fresh()->last_test_result;
        $this->assertFalse($snapshot['epon']['ok']);
        $onus = $snapshot['port_onus']['3_1']['onus'];
        $this->assertCount(2, $onus);
        $this->assertTrue($onus[0]['online']);
    }

    public function test_card_with_more_than_eight_ports_falls_back_to_cli(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $walks = $this->eponSnmpWalks();
        for ($p = 3; $p <= 16; $p++) {
            $walks['1.3.6.1.2.1.31.1.1.1.1']['1.3.6.1.2.1.31.1.1.1.1.'.(0x11010300 + $p)] = "epon_1/3/{$p}";
        }
        $this->snmpWalks($walks);
        $olt = $this->makeOlt(['polling_enabled' => true]);

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $this->assertStringContainsString('show card', $executor->scripts[0]);
        $this->assertArrayNotHasKey('source', $olt->fresh()->last_test_result['epon']);
    }

    public function test_port_refresh_over_snmp_adds_names_and_onu_type_from_cli(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $this->snmpWalks($this->eponSnmpWalks());
        $olt = $this->makeOlt([], $this->eponSnapshot());

        $this->actingAs($this->admin())
            ->post(route('smartolt.port-onus.refresh', [$olt, 3, 1]))
            ->assertRedirect();

        $this->assertCount(2, $executor->scripts);
        $this->assertStringNotContainsString('show epon onu state', $executor->scripts[0]);
        $this->assertStringContainsString('show running-config interface epon-onu_1/3/1:2', $executor->scripts[1]);
        $onus = $olt->fresh()->last_test_result['port_onus']['3_1']['onus'];
        $this->assertSame('Pelanggan Uji', $onus[0]['name']);
        $this->assertSame('F663', $onus[0]['type_name']);
        $this->assertSame('ALL-EPON', $onus[0]['onu_type']);
        $this->assertSame(-21.25, $onus[0]['rx_power_dbm']);
        $this->assertFalse($onus[1]['online']);

        // Saran onu-type form registrasi memakai onu-type running-config, bukan model SNMP.
        $this->actingAs($this->admin())
            ->get(route('smartolt.register', ['olt' => $olt, 'slot' => 3, 'port' => 1]))
            ->assertInertia(fn ($page) => $page->where('suggestions.onu_types', ['ALL-EPON']));
    }

    public function test_port_refresh_over_snmp_survives_cli_failure(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $this->fakeExecutor(fail: true);
        $this->snmpWalks($this->eponSnmpWalks());
        $olt = $this->makeOlt([], $this->eponSnapshot());

        $this->actingAs($this->admin())
            ->post(route('smartolt.port-onus.refresh', [$olt, 3, 1]))
            ->assertRedirect();

        $entry = $olt->fresh()->last_test_result['port_onus']['3_1'];
        $this->assertTrue($entry['ok']);
        $this->assertSame('F663', $entry['onus'][0]['type_name']);
        // Nama lama dibawa (MAC sama).
        $this->assertSame('Pelanggan Lama', $entry['onus'][0]['name']);
        $this->assertNotNull($entry['rx_power']['error']);
    }

    public function test_poll_with_switch_off_sends_no_cli_and_keeps_gpon_snapshot(): void
    {
        $executor = $this->fakeExecutor();
        $olt = $this->makeOlt(['polling_enabled' => true]);

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $snapshot = $olt->fresh()->last_test_result;
        $this->assertSame([], $executor->scripts);
        $this->assertSame(['gpon-olt_1/1/1'], array_column($snapshot['ports'], 'name'));
        $this->assertArrayNotHasKey('epon', $snapshot);
    }

    public function test_poll_adds_epon_ports_and_onus_from_cli(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $olt = $this->makeOlt(['polling_enabled' => true]);

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $snapshot = $olt->fresh()->last_test_result;
        $epon = array_values(array_filter($snapshot['ports'], fn ($p) => ($p['pon_type'] ?? null) === 'epon'));
        $this->assertCount(8, $epon);
        $this->assertSame('epon-olt_1/3/1', $epon[0]['name']);
        $this->assertSame('up', $epon[0]['oper_status']);
        $this->assertSame('unknown', $epon[1]['oper_status']);

        $onus = $snapshot['port_onus']['3_1']['onus'];
        $this->assertCount(2, $onus);
        $this->assertSame('epon-onu_1/3/1:1', $onus[0]['interface']);
        $this->assertSame('1C:87:79:12:0C:39', $onus[0]['serial_number']);
        $this->assertTrue($onus[0]['online']);
        $this->assertFalse($onus[1]['online']);
        // Data GPON tetap utuh.
        $this->assertSame('ZTEG08000001', $snapshot['port_onus']['1_1']['onus'][0]['serial_number']);
        // Poll pertama belum tahu port EPON → tanpa running-config per port.
        $this->assertStringNotContainsString('show running-config', $executor->scripts[0]);
    }

    public function test_second_poll_reads_running_config_for_stable_mac_and_carries_names(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $olt = $this->makeOlt(['polling_enabled' => true]);

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);
        $snapshot = $olt->fresh()->last_test_result;
        $snapshot['port_onus']['3_1']['onus'][0]['name'] = 'Pelanggan Uji';
        $olt->forceFill(['last_test_result' => $snapshot, 'last_polled_at' => null])->save();

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $this->assertStringContainsString('show running-config interface epon-olt_1/3/1', $executor->scripts[1]);
        $onus = $olt->fresh()->last_test_result['port_onus']['3_1']['onus'];
        $this->assertSame('C0:7E:40:5B:1D:DE', $onus[1]['serial_number']);
        $this->assertSame('ALL-EPON', $onus[1]['type_name']);
        $this->assertSame('Pelanggan Uji', $onus[0]['name']);
    }

    public function test_poll_cli_failure_keeps_previous_epon_data(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $olt = $this->makeOlt(['polling_enabled' => true], $this->eponSnapshot());
        $this->fakeExecutor(fail: true);

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $snapshot = $olt->fresh()->last_test_result;
        $this->assertContains('epon-olt_1/3/1', array_column($snapshot['ports'], 'name'));
        $this->assertCount(2, $snapshot['port_onus']['3_1']['onus']);
        $this->assertFalse($snapshot['epon']['ok']);
    }

    public function test_empty_onu_state_does_not_mark_everything_offline(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $olt = $this->makeOlt(['polling_enabled' => true], $this->eponSnapshot());
        $this->responses['show epon onu state'] = '%Error 20200: Invalid input detected';
        $this->fakeExecutor();

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $onus = $olt->fresh()->last_test_result['port_onus']['3_1']['onus'];
        $this->assertTrue($onus[0]['online']);
    }

    public function test_gpon_only_olt_is_rechecked_at_most_every_six_hours(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $this->responses['show card'] = '  1    1     1    GTGO    GTGOG    8     V1.0.0  V2.1.0          INSERVICE';
        $executor = $this->fakeExecutor();
        $olt = $this->makeOlt(['polling_enabled' => true]);

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);
        $olt->forceFill(['last_polled_at' => null])->save();
        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $this->assertCount(1, $executor->scripts);
        $this->assertSame([], $olt->fresh()->last_test_result['epon']['cards']);
    }

    public function test_switching_off_strips_epon_from_snapshot_on_next_poll(): void
    {
        $olt = $this->makeOlt(['polling_enabled' => true], $this->eponSnapshot());
        $this->fakeExecutor();

        (new PollOltJob($olt->id))->handle($this->fakeClient(), new AlarmEvaluator);

        $snapshot = $olt->fresh()->last_test_result;
        $this->assertArrayNotHasKey('3_1', $snapshot['port_onus']);
        $this->assertNotContains('epon-olt_1/3/1', array_column($snapshot['ports'], 'name'));
    }

    public function test_port_page_uses_epon_capabilities(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $olt = $this->makeOlt([], $this->eponSnapshot());

        $this->actingAs($this->admin())
            ->get(route('smartolt.port-onus', [$olt, 3, 1]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('SmartOlt/PortOnus')
                ->where('pon_type', 'epon')
                ->where('olt.capabilities.is_epon_port', true)
                ->where('olt.capabilities.supports_onu_toggle', false)
                ->where('olt.capabilities.supports_reboot', true));

        $this->actingAs($this->admin())
            ->get(route('smartolt.port-onus', [$olt, 1, 1]))
            ->assertInertia(fn ($page) => $page
                ->where('pon_type', 'gpon')
                ->where('olt.capabilities.supports_onu_toggle', true));
    }

    public function test_port_refresh_reads_names_in_second_session(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $olt = $this->makeOlt([], $this->eponSnapshot());

        $this->actingAs($this->admin())
            ->post(route('smartolt.port-onus.refresh', [$olt, 3, 1]))
            ->assertRedirect();

        $this->assertCount(2, $executor->scripts);
        $this->assertStringContainsString('show running-config interface epon-onu_1/3/1:2', $executor->scripts[1]);
        $onus = $olt->fresh()->last_test_result['port_onus']['3_1']['onus'];
        $this->assertSame('Pelanggan Uji', $onus[0]['name']);
        $this->assertSame('Jl. Contoh', $onus[0]['description']);
        $this->assertSame('EPON-20M', $onus[0]['sla_profile']);
        $this->assertSame([110], $onus[0]['vlans']);
        $this->assertSame(-21.25, $onus[0]['rx_power_dbm']);
        $this->assertSame('Pelanggan Dua', $onus[1]['name']);
    }

    public function test_reboot_delete_and_rename_use_epon_interfaces(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $olt = $this->makeOlt([], $this->eponSnapshot());
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('smartolt.onu.reboot', [$olt, 3, 1, 1]))->assertRedirect();
        $this->assertStringContainsString("pon-onu-mng epon-onu_1/3/1:1\nreboot", $executor->scripts[0]);

        $this->actingAs($admin)->post(route('smartolt.onu.info', [$olt, 3, 1, 1]), ['name' => 'Nama Baru'])->assertRedirect();
        $this->assertStringContainsString("interface epon-onu_1/3/1:1\nproperty description \$\$Nama Baru\$\$Desk Lama", $executor->scripts[1]);
        $this->assertSame('Nama Baru', $olt->fresh()->last_test_result['port_onus']['3_1']['onus'][0]['name']);

        $this->actingAs($admin)->post(route('smartolt.onu.delete', [$olt, 3, 1, 2]))->assertRedirect();
        $this->assertStringContainsString("interface epon-olt_1/3/1\nno onu 2", $executor->scripts[2]);
    }

    public function test_gpon_only_actions_are_refused_on_epon_port(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $olt = $this->makeOlt([], $this->eponSnapshot());
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('smartolt.onu.state', [$olt, 3, 1, 1]), ['active' => false])->assertForbidden();
        $this->actingAs($admin)->get(route('smartolt.onu.detail', [$olt, 3, 1, 1]))->assertForbidden();
        $this->actingAs($admin)->postJson(route('smartolt.port.admin-state', $olt), ['slot' => 3, 'port' => 1, 'enabled' => false])->assertForbidden();
        $this->actingAs($admin)->post(route('smartolt.register.store', $olt), $this->gponRegistration(3, 1))->assertStatus(422);

        $this->assertSame([], $executor->scripts);
    }

    public function test_register_form_switches_to_epon_page(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $olt = $this->makeOlt([], $this->eponSnapshot());

        $this->actingAs($this->admin())
            ->get(route('smartolt.register', ['olt' => $olt, 'slot' => 3, 'port' => 1, 'sn' => '1C:18:4A:0D:D3:0F']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('SmartOlt/RegisterEponOnu')
                ->where('defaults.mac', '1C:18:4A:0D:D3:0F')
                ->where('defaults.onu_id', 3)
                ->where('defaults.service_style', 'service-port')
                ->where('suggestions.onu_types.0', 'ALL-EPON'));
    }

    public function test_register_epon_generate_preview_and_execute(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $olt = $this->makeOlt([], $this->eponSnapshot());
        $admin = $this->admin();
        $payload = [
            'slot' => 3, 'port' => 1, 'onu_id' => 3, 'mac' => '1c18.4a0d.d30f', 'onu_type' => 'ALL-EPON',
            'customer_name' => 'Pelanggan Baru', 'description' => '', 'sla_profile' => 'EPON-20M', 'vlan' => 110,
            'service_style' => 'service-port', 'onu_vlan_mode' => 'none',
        ];

        $this->actingAs($admin)
            ->postJson(route('smartolt.register-epon.preview', $olt), $payload)
            ->assertOk()
            ->assertJsonPath('script', fn (string $script) => str_contains($script, 'onu 3 type ALL-EPON mac 1c18.4a0d.d30f'));

        $this->actingAs($admin)->post(route('smartolt.register-epon.store', $olt), $payload)->assertRedirect();
        $generated = SmartOltOnuRegistration::sole();
        $this->assertSame('generated', $generated->status);
        $this->assertSame('1C:18:4A:0D:D3:0F', $generated->serial_number);
        $this->assertSame('epon-onu_1/3/1:3', $generated->pon_port);
        $this->assertSame([], $executor->scripts);

        $this->actingAs($admin)->post(route('smartolt.register-epon.store', $olt), [...$payload, 'execute' => true])->assertRedirect();
        $this->assertSame('executed', SmartOltOnuRegistration::latest('id')->first()->status);
        $this->assertStringContainsString('service-port 1 vport 1 user-vlan 110 vlan 110', $executor->scripts[0]);
    }

    public function test_register_epon_rejects_gpon_port_and_bad_mac(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $olt = $this->makeOlt([], $this->eponSnapshot());
        $admin = $this->admin();
        $payload = [
            'slot' => 1, 'port' => 1, 'onu_id' => 3, 'mac' => '1c18.4a0d.d30f', 'onu_type' => 'ALL-EPON',
            'customer_name' => 'X', 'vlan' => 110, 'service_style' => 'service-port', 'onu_vlan_mode' => 'none',
        ];

        $this->actingAs($admin)->post(route('smartolt.register-epon.store', $olt), $payload)->assertStatus(422);
        $this->actingAs($admin)
            ->post(route('smartolt.register-epon.store', $olt), [...$payload, 'slot' => 3, 'mac' => 'ZTEGC1234567'])
            ->assertSessionHasErrors('mac');
        $this->assertSame(0, SmartOltOnuRegistration::count());
    }

    public function test_unconfigured_refresh_appends_epon_rows(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $this->fakeExecutor();
        $this->app->instance(OltSnmpClient::class, $this->fakeClient());
        $olt = $this->makeOlt([], $this->eponSnapshot());

        $this->actingAs($this->admin())->post(route('smartolt.unconfigured.refresh', $olt))->assertRedirect();

        $rows = $olt->fresh()->last_test_result['unconfigured_onus']['onus'];
        $this->assertCount(1, $rows);
        $this->assertSame('1C:18:4A:0D:D3:0F', $rows[0]['serial_number']);
        $this->assertSame('epon', $rows[0]['pon_type']);
        $this->assertSame(3, $rows[0]['suggested_onu_id']);

        $olt->refresh();
        $snapshot = $olt->last_test_result;
        $snapshot['port_onus']['3_1']['onus'][0]['serial_number'] = strtolower($rows[0]['serial_number']);
        $olt->update(['last_test_result' => $snapshot]);

        $this->get(route('smartolt.unconfigured', $olt))->assertOk()->assertInertia(fn ($page) => $page
            ->where('snapshot.onus.0.registered', true));
    }

    public function test_api_rename_and_register_on_epon_port(): void
    {
        config(['services.zte_epon.enabled' => true]);
        $executor = $this->fakeExecutor();
        $olt = $this->makeOlt([], $this->eponSnapshot());
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/olts/{$olt->id}/onus/3/1/1/name", ['description' => 'Desk Baru'])
            ->assertOk();
        $this->assertStringContainsString('property description $$Pelanggan Lama$$Desk Baru', $executor->scripts[0]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/olts/{$olt->id}/register/preview", $this->gponRegistration(3, 1))
            ->assertStatus(422);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    /**
     * @return array<string, mixed>
     */
    private function gponRegistration(int $slot, int $port): array
    {
        return [
            'serial_number' => 'ZTEGC0800001', 'slot' => $slot, 'port' => $port, 'onu_id' => 3,
            'customer_name' => 'Uji', 'onu_type' => 'ALL-ONT', 'tcont_profile' => 'SERVER', 'vlan' => 100,
            'vlan_profile' => 'ServiceName', 'service_name' => 'ServiceName', 'service_mode' => 'vlanpri',
            'wan_mode' => 'bridge',
        ];
    }

    /**
     * Snapshot OLT C320 dengan satu port GPON 1/1 dan satu port EPON 3/1 (2 ONU).
     *
     * @return array<string, mixed>
     */
    private function eponSnapshot(): array
    {
        $now = now()->toIso8601String();
        $eponOnu = fn (int $id, bool $online, string $mac, ?string $name, ?string $desc) => [
            'if_index' => null, 'onu_id' => $id, 'slot' => 3, 'port' => 1, 'interface' => "epon-onu_1/3/1:{$id}",
            'type_name' => 'ALL-EPON', 'name' => $name, 'description' => $desc, 'serial_number' => $mac, 'mac' => $mac,
            'phase_state' => $online ? 'Online' : 'Offline', 'online' => $online, 'last_down_cause' => null,
            'rx_power_dbm' => null, 'pon_type' => 'epon',
        ];

        return [
            'ok' => true,
            'system' => ['sys_descr' => 'ZXA10 C320 Software Version V2.1.0'],
            'ports' => [
                ['if_index' => 268501248, 'name' => 'gpon-olt_1/1/1', 'slot' => 1, 'port' => 1, 'oper_status' => 'up'],
                ['if_index' => null, 'name' => 'epon-olt_1/3/1', 'slot' => 3, 'port' => 1, 'oper_status' => 'up', 'pon_type' => 'epon'],
            ],
            'port_onus' => [
                '1_1' => ['ok' => true, 'slot' => 1, 'port' => 1, 'count' => 1, 'refreshed_at' => $now, 'onus' => [[
                    'if_index' => 268501248, 'onu_id' => 1, 'slot' => 1, 'port' => 1, 'interface' => 'gpon-onu_1/1/1:1',
                    'serial_number' => 'ZTEG08000001', 'online' => true, 'phase_state' => 'Working', 'admin_state' => 'active',
                ]]],
                '3_1' => ['ok' => true, 'slot' => 3, 'port' => 1, 'count' => 2, 'refreshed_at' => $now, 'pon_type' => 'epon', 'onus' => [
                    $eponOnu(1, true, '1C:87:79:12:0C:39', 'Pelanggan Lama', 'Desk Lama'),
                    $eponOnu(2, false, 'C0:7E:40:5B:1D:DE', null, null),
                ]],
            ],
            'epon' => ['ok' => true, 'error' => null, 'checked_at' => $now, 'cards' => [['slot' => 3, 'cfg_type' => 'ETGO', 'real_type' => 'ETGOD', 'ports' => 8, 'status' => 'INSERVICE']]],
        ];
    }

    /**
     * Pasang klien SNMP tiruan untuk {@see ZteEponSnmpReader}. OID yang tak ada di `$walks`
     * melempar seperti walk gagal.
     *
     * @param  array<string, array<string, string>>  $walks  OID dasar → hasil walk (OID penuh → nilai)
     */
    private function snmpWalks(array $walks): void
    {
        $client = new class($walks) extends OltSnmpClient
        {
            /** @param array<string, array<string, string>> $walks */
            public function __construct(private array $walks) {}

            public function walk(SnmpOlt $olt, string $oid, bool $plain = false): array
            {
                if (! array_key_exists($oid, $this->walks)) {
                    throw new RuntimeException("SNMP walk failed for {$oid}");
                }

                return $this->walks[$oid];
            }
        };

        $this->app->instance(ZteEponSnmpReader::class, new ZteEponSnmpReader($client));
    }

    /**
     * Walk SNMP berbentuk keluaran C300 V2.1 berkartu ETGO (OLT penguji, 24 Okt 2026): kartu ETGO di
     * slot 3 (2 port), ifName `epon_1/3/p` (ifIndex 0x1101SSPP), dua ONU di port 1 (online & offline),
     * MAC 6 byte mentah. MAC = fixture forum di setUp.
     *
     * @return array<string, array<string, string>>
     */
    private function eponSnmpWalks(): array
    {
        $board = '1.3.6.1.4.1.3902.1015.2.1.1.3.1';
        $onu = '1.3.6.1.4.1.3902.1015.1010';
        $i1 = ZteEponSnmpReader::encodeOnuIndex(3, 1, 1);
        $i2 = ZteEponSnmpReader::encodeOnuIndex(3, 1, 2);
        $if = fn (int $slot, int $port): int => 0x11010000 | ($slot << 8) | $port;

        return [
            "{$board}.4" => ["{$board}.4.1.1.1" => 'GTGO', "{$board}.4.1.1.3" => 'ETGO', "{$board}.4.1.1.10" => 'SCXN'],
            "{$board}.5" => ["{$board}.5.1.1.1" => '1', "{$board}.5.1.1.3" => '1', "{$board}.5.1.1.10" => '1'],
            '1.3.6.1.2.1.31.1.1.1.1' => [
                '1.3.6.1.2.1.31.1.1.1.1.'.$if(1, 1) => 'gpon_1/1/1',
                '1.3.6.1.2.1.31.1.1.1.1.'.$if(3, 1) => 'epon_1/3/1',
                '1.3.6.1.2.1.31.1.1.1.1.'.$if(3, 2) => 'epon_1/3/2',
                '1.3.6.1.2.1.31.1.1.1.1.'.$if(10, 1) => 'gei_1/10/1',
            ],
            '1.3.6.1.2.1.2.2.1.8' => [
                '1.3.6.1.2.1.2.2.1.8.'.$if(1, 1) => '1',
                '1.3.6.1.2.1.2.2.1.8.'.$if(3, 1) => '1',
                '1.3.6.1.2.1.2.2.1.8.'.$if(3, 2) => '2',
            ],
            "{$onu}.1.2.1.1.1" => ["{$onu}.1.2.1.1.1.{$i1}" => '1', "{$onu}.1.2.1.1.1.{$i2}" => '2'],
            "{$onu}.1.1.1.1.1.4" => ["{$onu}.1.1.1.1.1.4.{$i1}" => hex2bin('1c8779120c39'), "{$onu}.1.1.1.1.1.4.{$i2}" => hex2bin('c07e405b1dde')],
            "{$onu}.1.1.1.1.1.3" => ["{$onu}.1.1.1.1.1.3.{$i1}" => 'F663', "{$onu}.1.1.1.1.1.3.{$i2}" => 'F663'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>|null  $snapshot
     */
    private function makeOlt(array $overrides = [], ?array $snapshot = null): SnmpOlt
    {
        return SnmpOlt::create([
            'name' => 'OLT-UJI-C320',
            'vendor' => 'ZTE C320',
            'ip' => '10.30.0.'.random_int(2, 250),
            'snmp_port' => 161,
            'snmp_read_community' => 'public',
            'snmp_version' => 'v2c',
            'cli_transport' => 'telnet',
            'cli_port' => 23,
            'cli_username' => 'admin',
            'cli_password' => 'secret',
            'last_test_result' => $snapshot,
            ...$overrides,
        ]);
    }

    private function fakeClient(): OltSnmpClient
    {
        return new class extends OltSnmpClient
        {
            public function __construct() {}

            public function snapshot(SnmpOlt $olt): array
            {
                return [
                    'ok' => true,
                    'driver' => 'zte',
                    'latency_ms' => 10,
                    'system' => ['sys_name' => 'OLT-UJI', 'sys_descr' => 'ZXA10 C320 Software Version V2.1.0'],
                    'ports' => [
                        ['if_index' => 268501248, 'name' => 'gpon-olt_1/1/1', 'slot' => 1, 'port' => 1, 'oper_status_code' => 1, 'oper_status' => 'up'],
                    ],
                    'error' => null,
                ];
            }

            public function registeredOnus(SnmpOlt $olt, ?array $ports = null, ?string $scope = null): array
            {
                return [[
                    'if_index' => 268501248, 'onu_id' => 1, 'slot' => 1, 'port' => 1,
                    'interface' => 'gpon-onu_1/1/1:1', 'type_name' => 'F660', 'name' => 'GPON',
                    'description' => '', 'serial_number' => 'ZTEG08000001',
                    'admin_state_code' => 1, 'admin_state' => 'active',
                    'phase_state_code' => 3, 'phase_state' => 'Working', 'online' => true,
                    'last_down_cause_code' => 0, 'last_down_cause' => 'Normal',
                ]];
            }

            public function onuRxPowers(SnmpOlt $olt, ?string $scope = null): array
            {
                return [];
            }

            public function unconfiguredOnusSnapshot(SnmpOlt $olt): array
            {
                return ['ok' => true, 'count' => 0, 'onus' => [], 'latency_ms' => 1, 'error' => null];
            }
        };
    }

    private function fakeExecutor(bool $fail = false): object
    {
        $test = $this;
        $executor = new class($test, $fail) extends ZteCliProvisioningExecutor
        {
            /** @var list<string> */
            public array $scripts = [];

            public function __construct(private ZteEponTest $test, private bool $fail) {}

            public function execute(SnmpOlt $olt, string $script, bool $largeOutput = false): array
            {
                return $this->run($script);
            }

            public function executeConfirmable(SnmpOlt $olt, string $script): array
            {
                return $this->run($script);
            }

            public function executeScan(SnmpOlt $olt, string $script): array
            {
                return $this->run($script);
            }

            /**
             * @return array{ok:bool, output:string, error:string|null}
             */
            private function run(string $script): array
            {
                $this->scripts[] = $script;

                if ($this->fail) {
                    throw new RuntimeException('Telnet 10.30.0.1:23 tidak bisa dihubungi');
                }

                $output = 'OLT-UJI#';
                foreach (explode("\n", $script) as $command) {
                    $output .= "\n> {$command}\n".$this->test->respond($command)."\nOLT-UJI#";
                }

                return ['ok' => true, 'output' => $output, 'error' => null];
            }
        };

        $this->app->instance(ZteCliProvisioningExecutor::class, $executor);
        $this->executor = $executor;

        return $executor;
    }

    /**
     * Keluaran tiruan untuk satu perintah: awalan terpanjang yang cocok.
     */
    public function respond(string $command): string
    {
        $best = '';
        $output = '';
        foreach ($this->responses as $prefix => $text) {
            if (str_starts_with($command, $prefix) && strlen($prefix) > strlen($best)) {
                $best = $prefix;
                $output = $text;
            }
        }

        return $output;
    }
}
