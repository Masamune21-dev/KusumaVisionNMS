<?php

namespace Tests\Feature;

use App\Models\FtthCable;
use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\FtthSplice;
use App\Models\OnuOdpLink;
use App\Models\SnmpOlt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Telusur jalur core + foto/jenis titik closure.
 *
 * Yang dijaga test ini:
 *  - rantai hulu mengikuti sambungan → perangkat → tautan topologi sampai PON OLT,
 *  - rantai hilir berhenti di ODP dan mendaftar ONU-nya,
 *  - data melingkar tidak membuat penelusuran berputar tanpa henti,
 *  - foto closure tersimpan di disk privat & bisa diganti/dihapus,
 *  - jenis titik (handhole/rak/…) tersimpan dan tampil di payload peta.
 */
class FtthPathTraceTest extends TestCase
{
    use RefreshDatabase;

    private function makeOlt(): SnmpOlt
    {
        return SnmpOlt::create([
            'name' => 'OLT-C320-UJI',
            'vendor' => 'ZTE C320',
            'ip' => '198.51.100.14',
            'snmp_port' => 161,
            'snmp_read_community' => 'public',
            'snmp_version' => 'v2c',
            'last_test_result' => ['ok' => true, 'system' => ['sys_descr' => 'ZTE ZXA10 C320']],
        ]);
    }

    private function makeCable(SnmpOlt $olt, string $code, array $overrides = []): FtthCable
    {
        return FtthCable::create([
            'snmp_olt_id' => $olt->id,
            'code' => $code,
            'kind' => $overrides['kind'] ?? 'distribution',
            'core_count' => $overrides['core_count'] ?? 12,
            'geometry' => [[111.0, -6.70], [111.01, -6.70]],
            'length_m' => 1000,
            'status' => 'active',
            ...$overrides,
        ]);
    }

    public function test_trace_follows_splices_and_topology_to_olt_and_odp(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        $otb = FtthNode::create([
            'type' => FtthNode::TYPE_OTB,
            'snmp_olt_id' => $olt->id,
            'name' => 'OTB-PTI-01',
            'port_count' => 24,
            'latitude' => -6.69,
            'longitude' => 111.0,
        ]);
        $odp = FtthNode::create([
            'type' => FtthNode::TYPE_ODP,
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-023',
            'latitude' => -6.72,
            'longitude' => 111.02,
        ]);

        // OLT PON 1/2/3 → OTB port 5
        FtthLink::create([
            'kind' => 'feeder',
            'from_kind' => 'olt_pon',
            'from_olt_id' => $olt->id,
            'from_slot' => 1,
            'from_port' => 2,
            'to_node_id' => $otb->id,
            'to_port_no' => 5,
        ]);
        // OTB → ODC → ODP (anak)
        $odc = FtthNode::create([
            'type' => FtthNode::TYPE_ODC,
            'snmp_olt_id' => $olt->id,
            'name' => 'ODC-C1',
            'port_count' => 8,
            'latitude' => -6.70,
            'longitude' => 111.01,
        ]);
        FtthLink::create([
            'kind' => 'distribution',
            'from_kind' => 'node_port',
            'from_node_id' => $otb->id,
            'from_port_no' => 5,
            'to_node_id' => $odc->id,
        ]);
        FtthLink::create([
            'kind' => 'distribution',
            'from_kind' => 'node_port',
            'from_node_id' => $odc->id,
            'from_port_no' => 7,
            'to_node_id' => $odp->id,
        ]);

        // Kabel feeder OTB↔ODC dan distribution ODC↔ODP, disambung di core 3 ↔ core 3.
        $feeder = $this->makeCable($olt, 'FEED-01', ['kind' => 'feeder', 'from_node_id' => $otb->id, 'to_node_id' => $odc->id]);
        $dist = $this->makeCable($olt, 'DIST-01', ['from_node_id' => $odc->id, 'to_node_id' => $odp->id]);

        FtthSplice::query()->create([
            'snmp_olt_id' => $olt->id,
            'kind' => 'splice',
            'closure_name' => 'JC-PTI-01',
            'point_kind' => 'handhole',
            'loss_db' => 0.15,
            'a_cable_id' => $feeder->id,
            'a_core_no' => 3,
            'b_cable_id' => $dist->id,
            'b_core_no' => 3,
        ]);

        $data = $this->actingAs($admin)
            ->getJson(route('map.cables.trace', $feeder->id).'?core=3')
            ->assertOk()
            ->json();

        $this->assertSame(3, $data['core']['core']);

        // Hilir: core 3 di DIST-01, lalu perangkat ujung (ODP) lewat topologi.
        $downLabels = collect($data['downstream'])->pluck('label')->all();
        $this->assertContains('DIST-01 · core 3', $downLabels);

        // Hulu: menembus perangkat sampai PON OLT 1/2.
        $upLabels = collect($data['upstream'])->pluck('label')->all();
        $this->assertNotEmpty($upLabels);
        $this->assertStringContainsString('PON 1/2', implode(' | ', $upLabels));

        // Closure yang dilewati ikut tercatat (nama + redaman).
        $via = collect($data['downstream'])->firstWhere('label', 'DIST-01 · core 3')['via'] ?? null;
        $this->assertSame('JC-PTI-01', $via['closure_name']);
        $this->assertSame(0.15, $via['loss_db']);
    }

    public function test_trace_reports_onus_at_end_odp(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $odp = FtthNode::create([
            'type' => FtthNode::TYPE_ODP,
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-END',
            'latitude' => -6.72,
            'longitude' => 111.02,
        ]);

        $cable = $this->makeCable($olt, 'DROP-01', ['kind' => 'drop']);

        FtthSplice::query()->create([
            'snmp_olt_id' => $olt->id,
            'kind' => 'patch',
            'a_cable_id' => $cable->id,
            'a_core_no' => 1,
            'b_node_id' => $odp->id,
        ]);

        OnuOdpLink::create([
            'odp_id' => $odp->id,
            'snmp_olt_id' => $olt->id,
            'slot' => 1,
            'port' => 1,
            'onu_id' => 7,
            'serial_number' => 'ZTEG00000007',
        ]);

        $data = $this->actingAs($admin)->getJson(route('map.cables.trace', $cable->id).'?core=1')->json();

        $this->assertCount(1, $data['onus']);
        $this->assertSame(7, $data['onus'][0]['onu_id']);
    }

    public function test_trace_does_not_loop_on_circular_data(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $a = $this->makeCable($olt, 'A-01');
        $b = $this->makeCable($olt, 'B-01');

        // Dua sambungan yang saling menunjuk (core 1 A↔B dan core 2 A↔B) membentuk lingkaran.
        FtthSplice::query()->create([
            'snmp_olt_id' => $olt->id, 'kind' => 'splice',
            'a_cable_id' => $a->id, 'a_core_no' => 1, 'b_cable_id' => $b->id, 'b_core_no' => 1,
        ]);
        FtthSplice::query()->create([
            'snmp_olt_id' => $olt->id, 'kind' => 'splice',
            'a_cable_id' => $a->id, 'a_core_no' => 1, 'b_cable_id' => $b->id, 'b_core_no' => 2,
        ]);

        $response = $this->actingAs($admin)->getJson(route('map.cables.trace', $a->id).'?core=1');

        $response->assertOk();
        $data = $response->json();
        // Kunjungan terbatas: tidak ada label yang berulang tanpa henti.
        $this->assertLessThanOrEqual(24, count($data['upstream']) + count($data['downstream']));
        $this->assertGreaterThanOrEqual(1, $data['branches']);
    }

    public function test_trace_rejects_core_beyond_capacity(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt, 'FEED-01', ['core_count' => 12]);

        $this->actingAs($admin)
            ->getJson(route('map.cables.trace', $cable->id).'?core=13')
            ->assertStatus(422)
            ->assertJsonPath('error', 'core_out_of_range');
    }

    public function test_splice_photo_can_be_uploaded_replaced_and_deleted(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $a = $this->makeCable($olt, 'FEED-01');
        $b = $this->makeCable($olt, 'DIST-01');

        $splice = FtthSplice::query()->create([
            'snmp_olt_id' => $olt->id, 'kind' => 'splice', 'point_kind' => 'rack',
            'a_cable_id' => $a->id, 'a_core_no' => 1, 'b_cable_id' => $b->id, 'b_core_no' => 1,
        ]);

        $this->actingAs($admin)->postJson(route('map.splices.photo.store', $splice->id), [
            'photo' => UploadedFile::fake()->image('closure.jpg', 400, 300),
        ])->assertOk()->assertJsonPath('ok', true);

        $splice->refresh();
        $this->assertNotNull($splice->photo_path);
        Storage::disk('local')->assertExists($splice->photo_path);

        // Foto lama diganti, berkas lama dibuang.
        $first = $splice->photo_path;
        $this->actingAs($admin)->postJson(route('map.splices.photo.store', $splice->id), [
            'photo' => UploadedFile::fake()->image('closure-2.jpg', 400, 300),
        ])->assertOk();
        $this->assertNotSame($first, $splice->fresh()->photo_path);
        Storage::disk('local')->assertMissing($first);

        // Rute foto ber-auth menyajikan berkasnya.
        $this->actingAs($admin)->get(route('map.splices.photo', $splice->id))->assertOk();

        $this->actingAs($admin)->deleteJson(route('map.splices.photo.destroy', $splice->id))->assertOk();
        $this->assertNull($splice->fresh()->photo_path);
    }

    public function test_point_kind_is_saved_and_exposed_on_map_payload(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $a = $this->makeCable($olt, 'FEED-01');
        $b = $this->makeCable($olt, 'DIST-01');

        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'kind' => 'splice',
            'point_kind' => 'splitter_box',
            'closure_name' => 'SB-01',
            'a' => ['cable_id' => $a->id, 'core_no' => 1],
            'b' => ['cable_id' => $b->id, 'core_no' => 1],
            'latitude' => -6.70,
            'longitude' => 111.0,
        ])->assertCreated();

        $props = $this->actingAs($admin)->get(route('map.index'))->viewData('page')['props'];

        $this->assertSame('splitter_box', $props['ftth_splices'][0]['point_kind']);
        $this->assertSame('Kotak splitter', $props['ftth_splices'][0]['point_kind_label']);
    }
}
