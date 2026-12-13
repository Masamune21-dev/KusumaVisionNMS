<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\FtthCable;
use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\SnmpOlt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Penandaan core terpakai secara manual (warna serat TIA-598).
 *
 * Yang dijaga test ini:
 *  - klik chip menandai core terpakai / booking / mengosongkannya kembali,
 *  - core yang sudah tersambung lewat topologi TIDAK bisa diubah dari penanda manual (409),
 *  - nomor core di luar kapasitas ditolak,
 *  - angka "core terpakai" di halaman Kabel menghitung penanda manual + sambungan topologi.
 */
class CableCoreMarkTest extends TestCase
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

    private function makeCable(SnmpOlt $olt, int $cores = 12): FtthCable
    {
        return FtthCable::create([
            'snmp_olt_id' => $olt->id,
            'code' => 'FEED-01',
            'kind' => 'feeder',
            'core_count' => $cores,
            'geometry' => [[111.0, -6.70], [111.01, -6.70]],
            'length_m' => 1100.0,
            'status' => 'active',
        ]);
    }

    public function test_mark_core_used_then_reserved_then_free(): void
    {
        $admin = User::factory()->admin()->create();
        $cable = $this->makeCable($this->makeOlt());

        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 3,
            'status' => 'used',
            'label' => 'Pelanggan Jl. Melati',
        ])->assertOk()->assertJsonPath('ok', true);

        $cores = $this->actingAs($admin)->getJson(route('map.cables.show', $cable->id))->json('cores');
        $this->assertSame('used', $cores[2]['status']);
        $this->assertSame('manual', $cores[2]['source']);
        $this->assertSame('Pelanggan Jl. Melati', $cores[2]['label']);
        // Warna tetap mengikuti kode serat standar (core 3 = hijau).
        $this->assertSame('#16a34a', $cores[2]['color']);

        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 3,
            'status' => 'reserved',
        ])->assertOk();

        $this->assertSame('reserved', $cable->fresh()->core_marks['3']['status']);

        // `free` menghapus penandanya (bukan menyimpan status "free").
        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 3,
            'status' => 'free',
        ])->assertOk();

        $this->assertNull($cable->fresh()->core_marks);
    }

    public function test_core_out_of_range_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $cable = $this->makeCable($this->makeOlt(), 12);

        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 13,
            'status' => 'used',
        ])->assertStatus(422)->assertJsonPath('error', 'core_out_of_range');

        $this->assertNull($cable->fresh()->core_marks);
    }

    public function test_connected_core_cannot_be_marked_manually(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt);

        $node = FtthNode::create([
            'type' => FtthNode::TYPE_ODC,
            'snmp_olt_id' => $olt->id,
            'name' => 'ODC-C1',
            'port_count' => 8,
            'latitude' => -6.70,
            'longitude' => 111.01,
        ]);
        FtthLink::create([
            'kind' => 'feeder',
            'from_kind' => 'olt_pon',
            'from_olt_id' => $olt->id,
            'from_slot' => 1,
            'from_port' => 1,
            'to_node_id' => $node->id,
            'cable_id' => $cable->id,
            'core_no' => 2,
        ]);

        // Core 2 tersambung → penanda manual ditolak, dan tampil sebagai 'link'.
        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 2,
            'status' => 'reserved',
        ])->assertStatus(409)->assertJsonPath('error', 'core_connected');

        $cores = $this->actingAs($admin)->getJson(route('map.cables.show', $cable->id))->json('cores');
        $this->assertSame('link', $cores[1]['source']);
        $this->assertSame('used', $cores[1]['status']);
        $this->assertSame('ODC-C1', $cores[1]['to_node']);
    }

    public function test_page_counts_manual_marks_and_topology_links(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt);

        $node = FtthNode::create([
            'type' => FtthNode::TYPE_ODC,
            'snmp_olt_id' => $olt->id,
            'name' => 'ODC-C1',
            'port_count' => 8,
            'latitude' => -6.70,
            'longitude' => 111.01,
        ]);
        FtthLink::create([
            'kind' => 'feeder',
            'from_kind' => 'olt_pon',
            'from_olt_id' => $olt->id,
            'from_slot' => 1,
            'from_port' => 1,
            'to_node_id' => $node->id,
            'cable_id' => $cable->id,
            'core_no' => 1,
        ]);

        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 5,
            'status' => 'used',
        ])->assertOk();
        $this->actingAs($admin)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 6,
            'status' => 'reserved',
        ])->assertOk();

        $cables = $this->actingAs($admin)->get(route('cables.index'))->viewData('page')['props']['cables'];
        // 1 sambungan topologi + 2 penanda manual.
        $this->assertSame(3, $cables[0]['used_cores']);
    }

    public function test_demo_user_cannot_mark_cores(): void
    {
        $demo = User::factory()->create(['role' => UserRole::Demo]);
        // Kabel demo tanpa OLT: satu-satunya bentuk yang TERLIHAT oleh akun demo
        // (kabel produksi sudah tersaring `PartnerOltScope` → 404, bukan 403).
        $cable = FtthCable::create([
            'code' => 'DEMO-01',
            'is_demo' => true,
            'kind' => 'feeder',
            'core_count' => 12,
            'geometry' => [[111.0, -6.70], [111.01, -6.70]],
            'length_m' => 1100.0,
        ]);

        $this->actingAs($demo)->postJson(route('map.cables.cores.mark', $cable->id), [
            'core' => 1,
            'status' => 'used',
        ])->assertForbidden();

        $this->assertNull($cable->fresh()->core_marks);
    }
}
