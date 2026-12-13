<?php

namespace Tests\Feature;

use App\Models\FtthCable;
use App\Models\FtthNode;
use App\Models\FtthRecord;
use App\Models\FtthSplice;
use App\Models\SnmpOlt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Titik temu fiber (splice closure / patch / splitter).
 *
 * Yang dijaga test ini:
 *  - kabel ↔ kabel dan kabel ↔ port perangkat tersimpan dengan core yang benar,
 *  - koordinat titik temu diturunkan bila tidak dikirim (port perangkat / titik terdekat dua rute),
 *  - satu core hanya boleh punya dua sambungan, pasangan yang sama tak boleh dobel,
 *  - opsi «buat catatan FTTH» membuat catatan kategori sambungan di titik itu dan tertaut,
 *  - konektivitas kabel menampilkan ujung lain + warna core, dan partner tak melihat data lain.
 */
class FtthSpliceTest extends TestCase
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

    private function makeCable(SnmpOlt $olt, string $code, array $geometry = [[111.0, -6.70], [111.01, -6.70]], int $cores = 12): FtthCable
    {
        return FtthCable::create([
            'snmp_olt_id' => $olt->id,
            'code' => $code,
            'kind' => 'distribution',
            'core_count' => $cores,
            'geometry' => $geometry,
            'length_m' => 1000,
            'status' => 'active',
        ]);
    }

    public function test_splice_two_cables_with_cores(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $a = $this->makeCable($olt, 'FEED-01');
        $b = $this->makeCable($olt, 'DIST-01', [[111.01, -6.70], [111.02, -6.70]]);

        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'kind' => 'splice',
            'closure_name' => 'JC-PTI-01',
            'loss_db' => 0.12,
            'a' => ['cable_id' => $a->id, 'core_no' => 3],
            'b' => ['cable_id' => $b->id, 'core_no' => 7],
        ])->assertCreated()->assertJsonPath('ok', true);

        $splice = FtthSplice::query()->firstOrFail();
        $this->assertSame('JC-PTI-01', $splice->closure_name);
        $this->assertSame(0.12, $splice->loss_db);
        // Titik temu diturunkan dari pasangan simpul terdekat kedua rute (x=111.01).
        $this->assertEqualsWithDelta(111.01, $splice->longitude, 0.0001);
        $this->assertEqualsWithDelta(-6.70, $splice->latitude, 0.0001);
    }

    public function test_splice_cable_to_device_port_uses_node_coordinates(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt, 'DIST-02');
        $odc = FtthNode::create([
            'type' => FtthNode::TYPE_ODC,
            'snmp_olt_id' => $olt->id,
            'name' => 'ODC-C1',
            'port_count' => 8,
            'latitude' => -6.705,
            'longitude' => 111.015,
        ]);

        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'kind' => 'patch',
            'a' => ['cable_id' => $cable->id, 'core_no' => 2],
            'b' => ['node_id' => $odc->id, 'node_port_no' => 4],
        ])->assertCreated();

        $splice = FtthSplice::query()->firstOrFail();
        $this->assertSame($odc->id, $splice->b_node_id);
        $this->assertSame(4, $splice->b_node_port_no);
        $this->assertSame(-6.705, $splice->latitude);
        $this->assertSame(111.015, $splice->longitude);
        $this->assertSame($olt->id, $splice->snmp_olt_id);
    }

    public function test_duplicate_pair_and_same_end_are_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $a = $this->makeCable($olt, 'FEED-01');
        $b = $this->makeCable($olt, 'DIST-01');

        $payload = [
            'a' => ['cable_id' => $a->id, 'core_no' => 1],
            'b' => ['cable_id' => $b->id, 'core_no' => 1],
        ];

        $this->actingAs($admin)->postJson(route('map.splices.store'), $payload)->assertCreated();

        // Pasangan yang sama (walau dibalik) ditolak.
        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'a' => $payload['b'],
            'b' => $payload['a'],
        ])->assertStatus(422)->assertJsonPath('error', 'splice_duplicate');

        // Ujung yang sama di kedua sisi ditolak.
        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'a' => ['cable_id' => $a->id, 'core_no' => 5],
            'b' => ['cable_id' => $a->id, 'core_no' => 5],
        ])->assertStatus(422)->assertJsonPath('error', 'splice_same_end');
    }

    public function test_core_can_only_have_two_splices(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $a = $this->makeCable($olt, 'FEED-01');
        $b = $this->makeCable($olt, 'DIST-01');
        $c = $this->makeCable($olt, 'DROP-01');
        $d = $this->makeCable($olt, 'DROP-02');

        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'a' => ['cable_id' => $a->id, 'core_no' => 1],
            'b' => ['cable_id' => $b->id, 'core_no' => 1],
        ])->assertCreated();

        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'a' => ['cable_id' => $a->id, 'core_no' => 1],
            'b' => ['cable_id' => $c->id, 'core_no' => 1],
        ])->assertCreated();

        // Sambungan ketiga pada core yang sama ditolak (hanya dua ujung fisik).
        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'a' => ['cable_id' => $a->id, 'core_no' => 1],
            'b' => ['cable_id' => $d->id, 'core_no' => 1],
        ])->assertStatus(422)->assertJsonPath('error', 'splice_core_full');
    }

    /**
     * Kasus paling umum di lapangan: core biru (1) feeder disambung ke core biru (1)
     * distribution. Nomor core yang SAMA di kabel BERBEDA harus diterima — larangan hanya
     * berlaku untuk ujung yang benar-benar sama (kabel sama + core sama).
     */
    public function test_same_core_number_on_different_cables_is_allowed(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $feeder = $this->makeCable($olt, 'FEED-01');
        $dist = $this->makeCable($olt, 'DIST-01');

        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'kind' => 'splice',
            'a' => ['cable_id' => $feeder->id, 'core_no' => 1],
            'b' => ['cable_id' => $dist->id, 'core_no' => 1],
        ])->assertCreated()->assertJsonPath('ok', true);

        $this->assertSame(1, FtthSplice::query()->count());
    }

    public function test_splice_can_create_linked_ftth_record(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $a = $this->makeCable($olt, 'FEED-01');
        $b = $this->makeCable($olt, 'DIST-01');

        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'a' => ['cable_id' => $a->id, 'core_no' => 4],
            'b' => ['cable_id' => $b->id, 'core_no' => 4],
            'latitude' => -6.71,
            'longitude' => 111.02,
            'create_record' => true,
            'record_title' => 'Sambungan core 4 di JC-PTI-01',
            'record_description' => 'Fusion OK, redaman 0,1 dB',
        ])->assertCreated();

        $splice = FtthSplice::query()->firstOrFail();
        $record = FtthRecord::query()->firstOrFail();

        $this->assertSame($record->id, $splice->record_id);
        $this->assertSame(FtthRecord::CATEGORY_SAMBUNGAN, $record->category);
        $this->assertSame('Sambungan core 4 di JC-PTI-01', $record->title);
        $this->assertEqualsWithDelta(-6.71, $record->latitude, 0.0001);
    }

    public function test_connectivity_lists_splice_targets_and_core_colors(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $a = $this->makeCable($olt, 'FEED-01');
        $b = $this->makeCable($olt, 'DIST-01');
        $odp = FtthNode::create([
            'type' => FtthNode::TYPE_ODP,
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-023',
            'latitude' => -6.72,
            'longitude' => 111.03,
        ]);

        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'a' => ['cable_id' => $a->id, 'core_no' => 3],
            'b' => ['cable_id' => $b->id, 'core_no' => 7],
        ])->assertCreated();

        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'a' => ['cable_id' => $b->id, 'core_no' => 9],
            'b' => ['node_id' => $odp->id],
        ])->assertCreated();

        $data = $this->actingAs($admin)->getJson(route('map.cables.connectivity', $a->id))->json();

        $this->assertSame('FEED-01', $data['cable']['code']);
        $this->assertCount(1, $data['splices']);

        $splice = $data['splices'][0];
        $this->assertSame(3, $splice['core']);
        // Core 3 = hijau (TIA-598) dan target menunjuk kabel DIST-01 core 7 (merah).
        $this->assertSame('#16a34a', $splice['color']);
        $this->assertSame('cable', $splice['target']['type']);
        $this->assertSame('DIST-01', $splice['target']['code']);
        $this->assertSame(7, $splice['target']['core']);
        $this->assertSame('#dc2626', $splice['target']['color']);

        // Dari sisi DIST-01, kedua sambungan terlihat (ke FEED-01 dan ke ODP).
        $other = $this->actingAs($admin)->getJson(route('map.cables.connectivity', $b->id))->json();
        $this->assertCount(2, $other['splices']);
        $types = collect($other['splices'])->pluck('target.type')->sort()->values()->all();
        $this->assertSame(['cable', 'node'], $types);
    }

    public function test_partner_cannot_see_other_partner_splices(): void
    {
        $owner = User::factory()->partner()->create();
        $other = User::factory()->partner()->create();

        $oltOwner = SnmpOlt::create([
            'name' => 'OLT-PARTNER-A', 'vendor' => 'ZTE C320', 'ip' => '198.51.100.16',
            'snmp_port' => 161, 'snmp_read_community' => 'public', 'snmp_version' => 'v2c',
            'last_test_result' => ['ok' => true],
        ]);
        $oltOwner->forceFill(['owner_user_id' => $owner->id])->save();
        $oltOther = SnmpOlt::create([
            'name' => 'OLT-PARTNER-B', 'vendor' => 'ZTE C320', 'ip' => '198.51.100.17',
            'snmp_port' => 161, 'snmp_read_community' => 'public', 'snmp_version' => 'v2c',
            'last_test_result' => ['ok' => true],
        ]);
        $oltOther->forceFill(['owner_user_id' => $other->id])->save();

        $a = $this->makeCable($oltOwner, 'A-01');
        $b = $this->makeCable($oltOwner, 'A-02');
        FtthSplice::query()->create([
            'snmp_olt_id' => $oltOwner->id,
            'owner_user_id' => $owner->id,
            'kind' => 'splice',
            'a_cable_id' => $a->id,
            'a_core_no' => 1,
            'b_cable_id' => $b->id,
            'b_core_no' => 2,
        ]);

        $this->assertSame(1, FtthSplice::query()->count());
        $this->actingAs($other)->getJson(route('map.cables.connectivity', $a->id))->assertNotFound();
    }

    public function test_map_page_payload_contains_splices(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $a = $this->makeCable($olt, 'FEED-01');
        $b = $this->makeCable($olt, 'DIST-01');

        $this->actingAs($admin)->postJson(route('map.splices.store'), [
            'a' => ['cable_id' => $a->id, 'core_no' => 1],
            'b' => ['cable_id' => $b->id, 'core_no' => 1],
            'closure_name' => 'JC-01',
            'latitude' => -6.70,
            'longitude' => 111.0,
        ])->assertCreated();

        $props = $this->actingAs($admin)->get(route('map.index'))->viewData('page')['props'];

        $this->assertCount(1, $props['ftth_splices']);
        $this->assertSame('JC-01', $props['ftth_splices'][0]['closure_name']);
        $this->assertSame('FEED-01 #1', $props['ftth_splices'][0]['a_label']);
        // Nomor core wajib ikut — kartu closure memakainya untuk chip warna serat.
        $this->assertSame(1, $props['ftth_splices'][0]['a_core_no']);
        $this->assertSame(1, $props['ftth_splices'][0]['b_core_no']);
    }
}
