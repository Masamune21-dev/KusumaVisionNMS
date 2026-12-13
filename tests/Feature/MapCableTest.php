<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\FtthCable;
use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\SnmpOlt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Kabel FTTH bergeometri (fase A): CRUD + panjang otomatis + ekspor/impor KML.
 *
 * Yang dijaga test ini:
 *  - rute tersimpan sebagai GeoJSON `[lng, lat]` dan panjangnya dihitung (haversine + slack),
 *  - rute `[lat, lng]` dari Leaflet maupun `[lng, lat]` dari KML sama-sama diterima,
 *  - kabel muncul di payload peta dan di ekspor KML sebagai LineString ber-`kv_cable_id`,
 *  - impor KML memulihkan rute (bukan hanya menggeser satu titik),
 *  - menulis kabel = peran lapangan, akun demo ditolak.
 */
class MapCableTest extends TestCase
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

    /** Kabel contoh: rute lurus sekitar 1,1 km. */
    private function makeCable(SnmpOlt $olt, array $overrides = []): FtthCable
    {
        return FtthCable::create([
            'snmp_olt_id' => $olt->id,
            'code' => 'FEED-01',
            'kind' => 'feeder',
            'core_count' => 12,
            'geometry' => [[111.0, -6.70], [111.01, -6.70]],
            'length_m' => 1100.0,
            'status' => 'active',
            ...$overrides,
        ]);
    }

    public function test_store_creates_cable_and_computes_length(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        // Klien peta mengirim {lat, lng}; server menyimpannya sebagai GeoJSON [lng, lat].
        $this->actingAs($admin)->post(route('map.cables.store'), [
            'snmp_olt_id' => $olt->id,
            'code' => 'DIST-C1-01',
            'kind' => 'distribution',
            'core_count' => 24,
            'slack_percent' => 10,
            'geometry' => [
                ['lat' => -6.70, 'lng' => 111.0],
                ['lat' => -6.70, 'lng' => 111.01],
            ],
        ])->assertRedirect();

        $cable = FtthCable::query()->where('code', 'DIST-C1-01')->firstOrFail();

        $this->assertEquals([[111.0, -6.7], [111.01, -6.7]], $cable->geometry);
        // ±1,11 km × 1,10 (slack 10 %) ≈ 1.222 m.
        $this->assertGreaterThan(1150, $cable->length_m);
        $this->assertLessThan(1300, $cable->length_m);
        // Warna bawaan per jenis diisi otomatis.
        $this->assertSame(FtthCable::DEFAULT_COLORS['distribution'], $cable->color);
    }

    public function test_update_geometry_recomputes_length(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt);

        $this->actingAs($admin)->put(route('map.cables.update', $cable->id), [
            'geometry' => [
                ['lat' => -6.70, 'lng' => 111.0],
                ['lat' => -6.70, 'lng' => 111.005],
                ['lat' => -6.705, 'lng' => 111.005],
            ],
        ])->assertRedirect();

        $cable->refresh();
        $this->assertCount(3, $cable->geometry);
        $this->assertNotSame(1100.0, $cable->length_m);
        $this->assertGreaterThan(500, $cable->length_m);
    }

    public function test_partner_cable_remains_private_when_detached_or_connected_to_a_private_node(): void
    {
        $admin = User::factory()->admin()->create();
        $partner = User::factory()->partner()->create();
        $olt = $this->makeOlt();
        $partner->partnerOlts()->attach($olt->id);
        $node = FtthNode::create(['type' => 'otb', 'name' => 'OTB Uji Privat', 'owner_user_id' => $partner->id]);
        $payload = [
            'kind' => 'feeder', 'core_count' => 12,
            'geometry' => [[106.84, -6.20], [106.841, -6.201]],
        ];

        $this->actingAs($admin)->post(route('map.cables.store'), $payload + ['code' => 'KABEL-UJI-01'])
            ->assertSessionHasNoErrors();

        $this->actingAs($partner)->post(route('map.cables.store'), $payload + ['code' => 'KABEL-UJI-01'])
            ->assertSessionHasNoErrors();
        $standalone = FtthCable::query()->where('code', 'KABEL-UJI-01')->sole();
        $this->assertSame($partner->id, $standalone->owner_user_id);

        $this->post(route('map.cables.store'), $payload + [
            'code' => 'KABEL-UJI-02', 'snmp_olt_id' => $olt->id, 'from_node_id' => $node->id,
        ])->assertSessionHasNoErrors();
        $attached = FtthCable::query()->where('code', 'KABEL-UJI-02')->sole();

        $this->actingAs($admin)->getJson(route('map.cables.show', $standalone))->assertNotFound();
        $this->getJson(route('map.cables.show', $attached))->assertNotFound();
        $this->actingAs($partner)->getJson(route('map.cables.show', $attached))->assertOk();
        $this->put(route('map.cables.update', $attached), ['snmp_olt_id' => null])->assertSessionHasNoErrors();
        $this->assertSame($partner->id, $attached->fresh()->owner_user_id);
    }

    public function test_geometry_rejects_single_point_and_out_of_range(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        $this->actingAs($admin)->post(route('map.cables.store'), [
            'snmp_olt_id' => $olt->id,
            'code' => 'X-1',
            'geometry' => [['lat' => -6.7, 'lng' => 111.0]],
        ])->assertSessionHasErrors('geometry');

        // Tertukar lat/lng (lat 111) harus ditolak, bukan menggambar kabel di kutub.
        $this->actingAs($admin)->post(route('map.cables.store'), [
            'snmp_olt_id' => $olt->id,
            'code' => 'X-2',
            'geometry' => [['lat' => 111.0, 'lng' => -6.7], ['lat' => 111.01, 'lng' => -6.7]],
        ])->assertSessionHasErrors('geometry');

        $this->assertSame(0, FtthCable::query()->count());
    }

    public function test_map_page_payload_contains_cables(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $this->makeCable($olt);

        $response = $this->actingAs($admin)->get(route('map.index'));

        $response->assertOk();
        $cables = $response->viewData('page')['props']['ftth_cables'];
        $this->assertCount(1, $cables);
        $this->assertSame('FEED-01', $cables[0]['code']);
        $this->assertCount(2, $cables[0]['geometry']);
        $this->assertTrue($cables[0]['locked']);
    }

    public function test_demo_and_guest_cannot_write_cables(): void
    {
        $olt = $this->makeOlt();
        $demo = User::factory()->create(['role' => UserRole::Demo]);

        $this->actingAs($demo)->post(route('map.cables.store'), [
            'snmp_olt_id' => $olt->id,
            'code' => 'DEMO-1',
            'geometry' => [['lat' => -6.7, 'lng' => 111.0], ['lat' => -6.71, 'lng' => 111.0]],
        ])->assertForbidden();

        $this->assertSame(0, FtthCable::query()->count());
    }

    public function test_destroy_keeps_logical_links_but_clears_cable_id(): void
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
        $link = FtthLink::create([
            'kind' => 'feeder',
            'from_kind' => 'olt_pon',
            'from_olt_id' => $olt->id,
            'from_slot' => 1,
            'from_port' => 1,
            'to_node_id' => $node->id,
            'cable_id' => $cable->id,
            'core_no' => 3,
        ]);

        $this->actingAs($admin)->delete(route('map.cables.destroy', $cable->id))->assertRedirect();

        $this->assertNull($cable->fresh());
        // Tautan logis tetap ada; hanya kaitan ke kabel yang dilepas.
        $this->assertNull($link->fresh()->cable_id);
    }

    public function test_export_contains_cable_line_string(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt, ['name' => 'Feeder Uji A–B']);

        $kml = $this->actingAs($admin)->get(route('map.export.kml', ['format' => 'kml']))->getContent();

        $this->assertStringContainsString('<name>Kabel</name>', $kml);
        $this->assertStringContainsString('<LineString>', $kml);
        $this->assertStringContainsString('name="kv_type"', $kml);
        $this->assertStringContainsString('name="kv_cable_id"', $kml);
        $this->assertStringContainsString((string) $cable->id, $kml);
        // Rute utuh (dua simpul) memakai urutan KML lon,lat.
        $this->assertStringContainsString('111.0000000,-6.7000000,0', $kml);
    }

    public function test_import_restores_cable_route_from_line_string(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $cable = $this->makeCable($olt);

        $kml = <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <kml xmlns="http://www.opengis.net/kml/2.2"><Document>
          <Placemark>
            <name>FEED-01</name>
            <ExtendedData>
              <Data name="kv_type"><value>cable</value></Data>
              <Data name="kv_cable_id"><value>{$cable->id}</value></Data>
            </ExtendedData>
            <LineString><coordinates>111.0,-6.70,0 111.02,-6.70,0 111.02,-6.72,0</coordinates></LineString>
          </Placemark>
        </Document></kml>
        XML;

        $response = $this->actingAs($admin)->post(route('map.kml.import'), [
            'file' => UploadedFile::fake()->createWithContent('kabel.kml', $kml),
        ]);

        $response->assertOk()
            ->assertJsonPath('summary.update', 1)
            ->assertJsonPath('rows.0.type', 'cable')
            ->assertJsonPath('rows.0.moved', true);

        $cable->refresh();
        $this->assertCount(3, $cable->geometry);
        $this->assertSame([111.02, -6.72], $cable->geometry[2]);
        $this->assertGreaterThan(2000, $cable->length_m);
    }

    public function test_import_can_create_cable_from_plain_line_string(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        $kml = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <kml xmlns="http://www.opengis.net/kml/2.2"><Document>
          <Placemark>
            <name>KABEL-BARU</name>
            <LineString><coordinates>111.0,-6.70,0 111.01,-6.70,0 111.01,-6.71,0</coordinates></LineString>
          </Placemark>
        </Document></kml>
        XML;

        $this->actingAs($admin)->post(route('map.kml.import'), [
            'file' => UploadedFile::fake()->createWithContent('kabel.kml', $kml),
            'default_olt_id' => $olt->id,
        ])->assertOk()
            ->assertJsonPath('summary.create', 1)
            ->assertJsonPath('rows.0.type', 'cable');

        $cable = FtthCable::query()->where('code', 'KABEL-BARU')->firstOrFail();
        $this->assertSame($olt->id, $cable->snmp_olt_id);
        $this->assertCount(3, $cable->geometry);
    }
}
