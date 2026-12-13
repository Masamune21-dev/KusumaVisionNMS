<?php

namespace Tests\Feature;

use App\Models\FtthCable;
use App\Models\FtthNode;
use App\Models\FtthRecord;
use App\Models\OnuMapPin;
use App\Models\OnuOdpLink;
use App\Models\SnmpOlt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Tautan core → pelanggan (ONU) dan foto pekerjaan pada catatan FTTH dari titik temu.
 *
 * Yang dijaga test ini:
 *  - core bisa ditautkan ke ONU nyata, dan tautannya bertahan saat status/keterangan diubah,
 *  - tautan hanya bisa dilepas dengan `clear_onu` (bukan diam-diam hilang),
 *  - ONU dari OLT di luar cakupan pengguna ditolak,
 *  - kandidat pelanggan diambil dari ODP ujung kabel + pin peta,
 *  - foto pekerjaan menempel ke catatan FTTH yang dibuat bersama sambungan.
 */
class CableCoreCustomerTest extends TestCase
{
    use RefreshDatabase;

    private function makeOlt(string $ip = '198.51.100.14', ?int $ownerId = null): SnmpOlt
    {
        $olt = SnmpOlt::create([
            'name' => 'OLT-C320-UJI',
            'vendor' => 'ZTE C320',
            'ip' => $ip,
            'snmp_port' => 161,
            'snmp_read_community' => 'public',
            'snmp_version' => 'v2c',
            'last_test_result' => ['ok' => true, 'system' => ['sys_descr' => 'ZTE ZXA10 C320']],
        ]);

        if ($ownerId !== null) {
            $olt->forceFill(['owner_user_id' => $ownerId])->save();
        }

        return $olt;
    }

    private function makeCable(SnmpOlt $olt, array $overrides = []): FtthCable
    {
        return FtthCable::create([
            'snmp_olt_id' => $olt->id,
            'code' => 'DROP-01',
            'kind' => 'drop',
            'core_count' => 4,
            'geometry' => [[111.0, -6.70], [111.01, -6.70]],
            'length_m' => 200,
            'status' => 'active',
            ...$overrides,
        ]);
    }

    private function onuPayload(array $overrides = []): array
    {
        return [
            'snmp_olt_id' => $overrides['snmp_olt_id'],
            'slot' => 1,
            'port' => 1,
            'onu_id' => 7,
            'serial_number' => 'ZTEG00000007',
            'customer_name' => 'PELANGGAN UJI',
            'interface' => 'gpon-onu_1/1/1:7',
            ...$overrides,
        ];
    }

    public function test_core_can_be_linked_to_a_customer_and_survives_status_change(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt);

        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 2,
            'status' => 'used',
            'onu' => $this->onuPayload(['snmp_olt_id' => $olt->id]),
        ])->assertOk();

        $cores = $this->actingAs($admin)->getJson(route('map.cables.show', $cable->id))->json('cores');
        $this->assertSame('PELANGGAN UJI', $cores[1]['onu']['customer_name']);
        $this->assertSame('ZTEG00000007', $cores[1]['onu']['serial_number']);
        $this->assertSame('PELANGGAN UJI', $cores[1]['onu']['label']);

        // Ubah status/keterangan tanpa mengirim `onu` → tautan pelanggan harus bertahan.
        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 2,
            'status' => 'used',
            'label' => 'catatan baru',
        ])->assertOk();

        $cores = $this->actingAs($admin)->getJson(route('map.cables.show', $cable->id))->json('cores');
        $this->assertSame('PELANGGAN UJI', $cores[1]['onu']['customer_name']);
        $this->assertSame('catatan baru', $cores[1]['label']);
    }

    public function test_linking_a_customer_forces_used_status_and_unlink_clears_it(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt);

        // Booking + pelanggan → status dinaikkan ke terpakai (audit core tak boleh ambigu).
        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 1,
            'status' => 'reserved',
            'onu' => $this->onuPayload(['snmp_olt_id' => $olt->id]),
        ])->assertOk();

        $cores = $this->actingAs($admin)->getJson(route('map.cables.show', $cable->id))->json('cores');
        $this->assertSame('used', $cores[0]['status']);

        // Lepas tautan tanpa mengubah status.
        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 1,
            'status' => 'used',
            'clear_onu' => true,
        ])->assertOk();

        $cores = $this->actingAs($admin)->getJson(route('map.cables.show', $cable->id))->json('cores');
        $this->assertNull($cores[0]['onu']);
        $this->assertSame('used', $cores[0]['status']);
    }

    public function test_cannot_link_customer_from_another_partner_olt(): void
    {
        $partner = User::factory()->partner()->create();
        $other = User::factory()->partner()->create();

        $ownOlt = $this->makeOlt('198.51.100.12', $partner->id);
        $otherOlt = $this->makeOlt('198.51.100.13', $other->id);
        $cable = $this->makeCable($ownOlt);

        $this->actingAs($partner)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 1,
            'status' => 'used',
            'onu' => $this->onuPayload(['snmp_olt_id' => $otherOlt->id]),
        ])->assertNotFound();

        $this->assertNull($cable->fresh()->core_marks);
    }

    public function test_customer_options_include_end_odp_onus_and_matching_pins(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $odp = FtthNode::create([
            'type' => FtthNode::TYPE_ODP,
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-023',
            'latitude' => -6.72,
            'longitude' => 111.02,
        ]);
        $cable = $this->makeCable($olt, ['to_node_id' => $odp->id]);

        OnuOdpLink::create([
            'odp_id' => $odp->id,
            'snmp_olt_id' => $olt->id,
            'slot' => 1,
            'port' => 1,
            'onu_id' => 3,
            'serial_number' => 'ZTEG00000003',
        ]);

        OnuMapPin::create([
            'snmp_olt_id' => $olt->id,
            'slot' => 2,
            'port' => 1,
            'onu_id' => 9,
            'serial_number' => 'ZTEG00000009',
            'customer_name' => 'BUDI UJI',
            'latitude' => -6.73,
            'longitude' => 111.03,
        ]);

        $all = $this->actingAs($admin)
            ->getJson(route('map.cables.customers', $cable->id))
            ->assertOk()
            ->json('customers');

        $interfaces = collect($all)->pluck('interface')->all();
        $this->assertContains('gpon-onu_1/1/1:3', $interfaces);
        // Format interface ZTE: gpon-onu_1/{slot}/{port}:{onu}.
        $this->assertContains('gpon-onu_1/2/1:9', $interfaces);

        // Kata kunci menyaring kedua sumber.
        $filtered = $this->actingAs($admin)
            ->getJson(route('map.cables.customers', $cable->id).'?q=budi')
            ->json('customers');

        $this->assertCount(1, $filtered);
        $this->assertSame('BUDI UJI', $filtered[0]['customer_name']);
    }

    public function test_splice_can_attach_work_photo_to_created_record(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $a = $this->makeCable($olt, ['code' => 'FEED-01', 'kind' => 'feeder']);
        $b = $this->makeCable($olt, ['code' => 'DIST-01']);

        $this->actingAs($admin)->post(route('map.splices.store'), [
            'kind' => 'splice',
            'closure_name' => 'JC-01',
            'a' => ['cable_id' => $a->id, 'core_no' => 1],
            'b' => ['cable_id' => $b->id, 'core_no' => 1],
            'latitude' => -6.70,
            'longitude' => 111.0,
            'create_record' => 1,
            'record_title' => 'Sambungan core 1',
            'record_photo' => UploadedFile::fake()->image('kerja.jpg', 400, 300),
        ], ['Accept' => 'application/json'])->assertCreated();

        $record = FtthRecord::query()->firstOrFail();
        $this->assertNotNull($record->photo_path);
        Storage::disk('local')->assertExists($record->photo_path);
        $this->assertSame('Sambungan core 1', $record->title);

        // Foto catatan juga tersedia lewat rute foto catatan FTTH.
        $this->actingAs($admin)->get(route('ftth-records.photo', $record->id))->assertOk();
    }
}
