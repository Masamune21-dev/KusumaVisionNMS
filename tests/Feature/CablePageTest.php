<?php

namespace Tests\Feature;

use App\Models\FtthCable;
use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\SnmpOlt;
use App\Models\User;
use App\Support\FiberColors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Halaman daftar Kabel FTTH (`/kabel`) + kode warna serat standar.
 *
 * Yang dijaga test ini:
 *  - daftar kabel memuat panjang, core terpakai, dan warna garis,
 *  - partner hanya melihat kabel miliknya (termasuk kabel tanpa OLT di workspace-nya),
 *  - isi core memakai warna TIA-598 dan berulang tiap 12 core,
 *  - peta menerima palet serat + penanda «langsung gambar» dari halaman Kabel.
 */
class CablePageTest extends TestCase
{
    use RefreshDatabase;

    private function makeOlt(?int $ownerId = null, string $ip = '198.51.100.14'): SnmpOlt
    {
        // `owner_user_id` sengaja tidak `$fillable` (kepemilikan OLT diatur rute khusus),
        // jadi OLT milik partner di test harus diisi lewat forceFill.
        $olt = SnmpOlt::create([
            'name' => 'OLT-C320-UJI',
            'vendor' => 'ZTE C320',
            'ip' => $ip,
            'snmp_port' => 161,
            'snmp_read_community' => 'public',
            'snmp_version' => 'v2c',
            'owner_user_id' => $ownerId,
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
            'code' => 'FEED-01',
            'name' => 'Feeder Uji A–B',
            'kind' => 'feeder',
            'core_count' => 12,
            'geometry' => [[111.0, -6.70], [111.01, -6.70]],
            'length_m' => 1100.0,
            'status' => 'active',
            ...$overrides,
        ]);
    }

    public function test_page_lists_cables_with_length_and_used_cores(): void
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
            'core_no' => 4,
        ]);

        $response = $this->actingAs($admin)->get(route('cables.index'));

        $response->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertCount(1, $props['cables']);
        $this->assertSame('FEED-01', $props['cables'][0]['code']);
        $this->assertSame(1, $props['cables'][0]['used_cores']);
        $this->assertSame(12, $props['cables'][0]['core_count']);
        $this->assertSame(1100.0, $props['cables'][0]['length_m']);
        $this->assertSame('#f59e0b', $props['cables'][0]['color']);
        $this->assertSame(2, $props['cables'][0]['points']);
        $this->assertTrue($props['can_edit']);
        // 12 warna serat standar dikirim dari server (bukan diduplikasi di klien).
        $this->assertCount(12, $props['fiber_palette']);
        $this->assertSame('#2563eb', $props['fiber_palette'][0]['hex']);
    }

    public function test_partner_only_sees_own_cables(): void
    {
        $partner = User::factory()->partner()->create();
        $other = User::factory()->partner()->create();

        $ownOlt = $this->makeOlt($partner->id, '198.51.100.12');
        $otherOlt = $this->makeOlt($other->id, '198.51.100.13');
        $own = $this->makeCable($ownOlt, ['code' => 'MILIK-SAYA']);
        $this->makeCable($otherOlt, ['code' => 'MILIK-ORANG']);

        // Kabel tanpa OLT milik workspace partner juga harus terlihat olehnya.
        FtthCable::create([
            'code' => 'ANTAR-POP',
            'owner_user_id' => $partner->id,
            'kind' => 'feeder',
            'geometry' => [[111.0, -6.70], [111.02, -6.70]],
            'length_m' => 2200,
        ]);

        $response = $this->actingAs($partner)->get(route('cables.index'));
        $response->assertOk();

        $codes = collect($response->viewData('page')['props']['cables'])->pluck('code')->sort()->values()->all();
        $this->assertSame(['ANTAR-POP', 'MILIK-SAYA'], $codes);
        $this->assertNotNull($own->fresh());
    }

    public function test_cores_use_standard_fiber_colors_and_repeat_every_twelve(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt, ['core_count' => 24]);

        $response = $this->actingAs($admin)->getJson(route('map.cables.show', $cable->id));

        $response->assertOk()->assertJsonCount(24, 'cores');
        $cores = $response->json('cores');

        $this->assertSame('#2563eb', $cores[0]['color']);   // core 1 biru
        $this->assertSame('blue', $cores[0]['color_key']);
        $this->assertSame('#dc2626', $cores[6]['color']);   // core 7 merah
        // Core 13 kembali ke warna pertama (TIA-598 berulang tiap 12 core).
        $this->assertSame($cores[0]['color'], $cores[12]['color']);
        $this->assertSame(13, $cores[12]['core']);
    }

    public function test_map_page_receives_fiber_palette_and_draw_flag(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt);

        $props = $this->actingAs($admin)
            ->get(route('map.index', ['draw_cable' => 1, 'focus_cable_id' => $cable->id]))
            ->viewData('page')['props'];

        $this->assertTrue($props['start_cable_draw']);
        $this->assertSame($cable->id, $props['focus_cable_id']);
        $this->assertCount(12, $props['fiber_palette']);
        $this->assertSame(FiberColors::hexForCore(3), $props['fiber_palette'][2]['hex']);
    }

    public function test_guest_cannot_open_cable_page(): void
    {
        $this->get(route('cables.index'))->assertRedirect(route('login'));
    }
}
