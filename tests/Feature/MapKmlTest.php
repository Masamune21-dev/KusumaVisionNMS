<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\FtthNode;
use App\Models\Odp;
use App\Models\OnuMapPin;
use App\Models\SnmpOlt;
use App\Models\User;
use App\Support\OdpColors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Ekspor & impor KML Peta ONU.
 *
 * Yang dijaga test ini:
 *  - ekspor memuat pin/ODP + ExtendedData `kv_*` (kunci round-trip importer),
 *  - impor mencocokkan lewat data ekspor, serial, maupun nama saja,
 *  - pratinjau TIDAK menulis apa pun, penerapan hanya memindahkan posisi,
 *  - impor bergerbang admin (penulisan massal) dan menolak DOCTYPE (XXE).
 */
class MapKmlTest extends TestCase
{
    use RefreshDatabase;

    private function makeOlt(string $name = 'OLT-C320-UJI', string $ip = '198.51.100.14', array $onus = []): SnmpOlt
    {
        return SnmpOlt::create([
            'name' => $name,
            'vendor' => 'ZTE C320',
            'ip' => $ip,
            'snmp_port' => 161,
            'snmp_read_community' => 'public',
            'snmp_version' => 'v2c',
            'last_test_result' => [
                'ok' => true,
                'system' => ['sys_descr' => 'ZTE ZXA10 C320'],
                'port_onus' => ['1_1' => ['slot' => 1, 'port' => 1, 'onus' => $onus]],
            ],
        ]);
    }

    private function onuRow(int $onuId, string $serial, string $name): array
    {
        return [
            'onu_id' => $onuId,
            'slot' => 1,
            'port' => 1,
            'serial_number' => $serial,
            'name' => $name,
            'online' => true,
            'interface' => 'gpon-onu_1/1/1:'.$onuId,
        ];
    }

    private function kml(string $placemarks): string
    {
        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <kml xmlns="http://www.opengis.net/kml/2.2">
          <Document>
            <name>Uji</name>
            {$placemarks}
          </Document>
        </kml>
        XML;
    }

    private function placemark(string $name, float $lat, float $lng, array $data = []): string
    {
        $extended = '';
        foreach ($data as $key => $value) {
            $extended .= '<Data name="'.e($key).'"><value>'.e((string) $value).'</value></Data>';
        }

        return <<<XML
        <Placemark>
          <name>{$name}</name>
          <ExtendedData>{$extended}</ExtendedData>
          <Point><coordinates>{$lng},{$lat},0</coordinates></Point>
        </Placemark>
        XML;
    }

    private function import(User $user, string $kml, array $extra = [], string $route = 'map.kml.import')
    {
        return $this->actingAs($user)->post(route($route), [
            'file' => UploadedFile::fake()->createWithContent('peta.kml', $kml),
            ...$extra,
        ]);
    }

    public function test_export_contains_pins_odp_and_roundtrip_data(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt(onus: [$this->onuRow(5, 'ZTEG00000005', 'PELANGGAN A')]);

        $odp = Odp::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-01',
            'slot' => 1,
            'port' => 1,
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);

        OnuMapPin::create([
            'snmp_olt_id' => $olt->id,
            'slot' => 1,
            'port' => 1,
            'onu_id' => 5,
            'serial_number' => 'ZTEG00000005',
            'latitude' => -6.7,
            'longitude' => 111.0,
        ]);

        // Ekspor bawaan = KMZ; asersi isi KML di sini memakai format eksplisit.
        $response = $this->actingAs($admin)->get(route('map.export.kml', ['format' => 'kml']));

        $response->assertOk();
        $this->assertStringContainsString('application/vnd.google-earth.kml+xml', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));

        $kml = $response->getContent();
        $this->assertStringContainsString('<Placemark>', $kml);
        // KML hanya sah dengan SATU elemen <Document> (Style & Folder harus di dalamnya).
        $this->assertSame(1, substr_count($kml, '<Document>'));
        $this->assertStringContainsString('<Folder>', $kml);
        // Ikon pin milik sendiri (teardrop), BUKAN bulatan bawaan Google Earth.
        $this->assertStringContainsString('/kml-icons/pin-online.png', $kml);
        $this->assertStringContainsString('/kml-icons/pin-offline.png', $kml);
        $this->assertStringNotContainsString('placemark_circle', $kml);
        $this->assertStringNotContainsString('kml/paddle', $kml);
        // Ikon sudah berwarna → tanpa tint; tanpa hotSpot ujung pin meleset dari koordinat.
        $this->assertStringContainsString('<color>ffffffff</color>', $kml);
        $this->assertStringContainsString('<hotSpot x="0.5" y="0.91"', $kml);
        $this->assertStringContainsString('name="kv_type"', $kml);
        $this->assertStringContainsString('name="kv_serial"', $kml);
        $this->assertStringContainsString('ZTEG00000005', $kml);
        // Koordinat KML selalu lon,lat.
        $this->assertStringContainsString('111.0000000,-6.7000000,0', $kml);
        $this->assertStringContainsString((string) $odp->name, $kml);
    }

    public function test_export_can_be_limited_to_one_olt(): void
    {
        $admin = User::factory()->admin()->create();
        $first = $this->makeOlt('OLT-A', '198.51.100.14', [$this->onuRow(1, 'ZTEG00000001', 'PELANGGAN A')]);
        $second = $this->makeOlt('OLT-B', '198.51.100.15', [$this->onuRow(2, 'ZTEG00000002', 'PELANGGAN B')]);

        foreach ([[$first, 1, 'ZTEG00000001'], [$second, 2, 'ZTEG00000002']] as [$olt, $onuId, $serial]) {
            OnuMapPin::create([
                'snmp_olt_id' => $olt->id,
                'slot' => 1,
                'port' => 1,
                'onu_id' => $onuId,
                'serial_number' => $serial,
                'latitude' => -6.7,
                'longitude' => 111.0,
            ]);
        }

        $kml = $this->actingAs($admin)
            ->get(route('map.export.kml', ['olt' => $second->id, 'format' => 'kml']))
            ->getContent();

        $this->assertStringContainsString('ZTEG00000002', $kml);
        $this->assertStringNotContainsString('ZTEG00000001', $kml);
    }

    /**
     * OTB/ODC memakai ikon kotak berlabel (bukan teardrop) dan ditumpu di TENGAH ikon,
     * sedangkan pin ONU/ODP ditumpu di ujung bawah — kalau tertukar, pin bergeser dari titiknya.
     */
    public function test_export_uses_box_icon_for_nodes(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        FtthNode::create([
            'type' => FtthNode::TYPE_ODC,
            'snmp_olt_id' => $olt->id,
            'name' => 'ODC-UJI',
            'port_count' => 8,
            'latitude' => -6.76,
            'longitude' => 111.04,
        ]);

        $kml = $this->actingAs($admin)->get(route('map.export.kml', ['format' => 'kml']))->getContent();

        $this->assertStringContainsString('/kml-icons/odc-6366f1.png', $kml);
        $this->assertStringContainsString('<hotSpot x="0.5" y="0.5"', $kml);
    }

    /**
     * Bawaan ekspor = KMZ: ikon pin ikut di dalam arsip dan href-nya relatif, sehingga
     * Google Earth tak perlu mengambil gambar dari server (gagal bila diblokir Cloudflare).
     */
    public function test_export_returns_kmz_with_bundled_icons(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt(onus: [$this->onuRow(5, 'ZTEG00000005', 'PELANGGAN A')]);

        OnuMapPin::create([
            'snmp_olt_id' => $olt->id,
            'slot' => 1,
            'port' => 1,
            'onu_id' => 5,
            'latitude' => -6.7,
            'longitude' => 111.0,
        ]);
        Odp::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-01',
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);

        $response = $this->actingAs($admin)->get(route('map.export.kml'));

        $response->assertOk();
        $this->assertSame('application/vnd.google-earth.kmz', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.kmz"', (string) $response->headers->get('Content-Disposition'));

        $path = tempnam(sys_get_temp_dir(), 'kv-test-kmz-');
        file_put_contents($path, $response->getContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true, 'Isi respons harus arsip zip yang sah.');

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }

        $this->assertContains('doc.kml', $names);
        $this->assertContains('files/pin-online.png', $names);
        // ODP memakai warna bawaan (amber) → ikon pin amber ikut dibundel.
        $this->assertContains('files/pin-'.ltrim(OdpColors::DEFAULT, '#').'.png', $names);

        $kml = (string) $zip->getFromName('doc.kml');
        $zip->close();
        @unlink($path);

        // href relatif, bukan URL absolut.
        $this->assertStringContainsString('<href>files/pin-online.png</href>', $kml);
        $this->assertStringNotContainsString('https://', $kml);
    }

    /**
     * `?format=kml` tetap menyediakan KML polos (ikon lewat URL absolut) untuk yang butuh teks.
     */
    public function test_export_kml_format_keeps_absolute_icon_urls(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        OnuMapPin::create([
            'snmp_olt_id' => $olt->id,
            'slot' => 1,
            'port' => 1,
            'onu_id' => 5,
            'latitude' => -6.7,
            'longitude' => 111.0,
        ]);

        $response = $this->actingAs($admin)->get(route('map.export.kml', ['format' => 'kml']));

        $response->assertOk();
        $this->assertStringContainsString('kml+xml', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('/kml-icons/pin-online.png', $response->getContent());
    }

    /**
     * KML polos juga menghormati `?media=1`: fotonya dirujuk lewat URL bertanda tangan
     * (bukan dibundel seperti KMZ), karena Google Earth hanya menerima gambar eksternal
     * di dalam `<description>`.
     */
    public function test_export_kml_format_includes_photo_urls_when_requested(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        $odp = Odp::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-KML-FOTO',
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
        $path = 'odp-photos/'.$odp->id.'/uji.png';
        Storage::disk('local')->put($path, $png);
        $odp->forceFill(['photo_path' => $path])->save();

        // Tanpa `media` → balon tanpa <img>.
        $plain = $this->actingAs($admin)->get(route('map.export.kml', ['format' => 'kml']))->getContent();
        $this->assertStringNotContainsString('<img', $plain);

        $withMedia = $this->actingAs($admin)
            ->get(route('map.export.kml', ['format' => 'kml', 'media' => 1]))
            ->getContent();
        $this->assertMatchesRegularExpression(
            '#<img src="https?://[^"]*\/map\/kml\/foto\/odp\/'.$odp->id.'\?[^"]*signature=[^"]*"#',
            $withMedia,
        );

        Storage::disk('local')->delete($path);
    }

    public function test_preview_plans_changes_without_writing(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $pin = OnuMapPin::create([
            'snmp_olt_id' => $olt->id,
            'slot' => 1,
            'port' => 1,
            'onu_id' => 5,
            'customer_name' => 'BUDI UJI',
            'latitude' => -6.7,
            'longitude' => 111.0,
        ]);

        $kml = $this->kml($this->placemark('BUDI UJI', -6.71, 111.01));

        $this->import($admin, $kml, route: 'map.kml.preview')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('dry_run', true)
            ->assertJsonPath('summary.update', 1)
            ->assertJsonPath('rows.0.action', 'update');

        // Pratinjau tidak boleh menggeser pin.
        $this->assertSame(-6.7, $pin->fresh()->latitude);
    }

    public function test_import_moves_pin_by_customer_name_and_keeps_customer_fields(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $pin = OnuMapPin::create([
            'snmp_olt_id' => $olt->id,
            'slot' => 1,
            'port' => 1,
            'onu_id' => 5,
            'customer_name' => 'BUDI UJI',
            'address' => 'Jl. Uji 1',
            'phone' => '0800000001',
            'latitude' => -6.7,
            'longitude' => 111.0,
        ]);

        $kml = $this->kml($this->placemark('BUDI UJI', -6.71, 111.01));

        $this->import($admin, $kml)
            ->assertOk()
            ->assertJsonPath('summary.update', 1)
            ->assertJsonPath('rows.0.moved', true);

        $pin->refresh();
        $this->assertSame(-6.71, $pin->latitude);
        $this->assertSame(111.01, $pin->longitude);
        // Impor hanya memindahkan posisi.
        $this->assertSame('BUDI UJI', $pin->customer_name);
        $this->assertSame('Jl. Uji 1', $pin->address);
        $this->assertSame('0800000001', $pin->phone);
    }

    public function test_import_moves_pin_from_our_own_export_data(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();
        $pin = OnuMapPin::create([
            'snmp_olt_id' => $olt->id,
            'slot' => 1,
            'port' => 1,
            'onu_id' => 5,
            'latitude' => -6.7,
            'longitude' => 111.0,
        ]);

        $kml = $this->kml($this->placemark('Pin lama', -6.72, 111.02, [
            'kv_type' => 'onu',
            'kv_pin_id' => $pin->id,
            'kv_olt_id' => $olt->id,
            'kv_slot' => 1,
            'kv_port' => 1,
            'kv_onu_id' => 5,
        ]));

        $this->import($admin, $kml)->assertOk()->assertJsonPath('summary.update', 1);

        $this->assertSame(-6.72, $pin->fresh()->latitude);
    }

    public function test_import_creates_pin_for_known_onu(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt(onus: [$this->onuRow(7, 'ZTEG00000007', 'PELANGGAN BARU')]);

        $kml = $this->kml($this->placemark('PELANGGAN BARU', -6.73, 111.04, [
            'kv_type' => 'onu',
            'kv_olt_id' => $olt->id,
            'kv_slot' => 1,
            'kv_port' => 1,
            'kv_onu_id' => 7,
        ]));

        $this->import($admin, $kml)->assertOk()->assertJsonPath('summary.create', 1);

        $pin = OnuMapPin::query()->where('onu_id', 7)->first();
        $this->assertNotNull($pin);
        $this->assertSame('ZTEG00000007', $pin->serial_number);
        $this->assertTrue((bool) $pin->locked, 'Pin hasil impor harus terkunci.');
    }

    public function test_import_does_not_create_pin_when_disabled(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt(onus: [$this->onuRow(7, 'ZTEG00000007', 'PELANGGAN BARU')]);

        $kml = $this->kml($this->placemark('PELANGGAN BARU', -6.73, 111.04, [
            'kv_type' => 'onu',
            'kv_olt_id' => $olt->id,
            'kv_slot' => 1,
            'kv_port' => 1,
            'kv_onu_id' => 7,
        ]));

        $this->import($admin, $kml, ['create_pins' => '0'])
            ->assertOk()
            ->assertJsonPath('summary.skip', 1)
            ->assertJsonPath('rows.0.reason', 'create_disabled');

        $this->assertSame(0, OnuMapPin::query()->count());
    }

    public function test_import_creates_odp_from_plain_kml_with_default_olt(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        $kml = $this->kml($this->placemark('ODP-BARU-09', -6.74, 111.05));

        $this->import($admin, $kml, ['default_olt_id' => $olt->id])
            ->assertOk()
            ->assertJsonPath('summary.create', 1);

        $node = FtthNode::query()->where('name', 'ODP-BARU-09')->first();
        $this->assertNotNull($node);
        $this->assertSame(FtthNode::TYPE_ODP, $node->type);
        $this->assertSame($olt->id, (int) $node->snmp_olt_id);
        $this->assertSame(-6.74, $node->latitude);
    }

    public function test_import_skips_odp_without_target_olt(): void
    {
        $admin = User::factory()->admin()->create();
        $this->makeOlt();

        $kml = $this->kml($this->placemark('ODP-TANPA-OLT', -6.74, 111.05));

        $this->import($admin, $kml)
            ->assertOk()
            ->assertJsonPath('rows.0.reason', 'no_olt');

        $this->assertSame(0, FtthNode::query()->count());
    }

    public function test_import_skips_ambiguous_name(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        foreach ([1, 2] as $onuId) {
            OnuMapPin::create([
                'snmp_olt_id' => $olt->id,
                'slot' => 1,
                'port' => 1,
                'onu_id' => $onuId,
                'customer_name' => 'NAMA KEMBAR',
                'latitude' => -6.7,
                'longitude' => 111.0,
            ]);
        }

        $kml = $this->kml($this->placemark('NAMA KEMBAR', -6.75, 111.06));

        $this->import($admin, $kml)
            ->assertOk()
            ->assertJsonPath('summary.skip', 1)
            ->assertJsonPath('rows.0.reason', 'ambiguous');

        $this->assertSame(-6.7, OnuMapPin::query()->where('onu_id', 1)->first()->latitude);
    }

    public function test_import_is_admin_only(): void
    {
        $operator = User::factory()->create(['role' => UserRole::Operator]);
        $kml = $this->kml($this->placemark('ODP-X', -6.7, 111.0));

        $this->import($operator, $kml)->assertForbidden();
        $this->import($operator, $kml, route: 'map.kml.preview')->assertForbidden();
    }

    public function test_import_rejects_doctype(): void
    {
        $admin = User::factory()->admin()->create();

        $kml = <<<'XML'
        <?xml version="1.0"?>
        <!DOCTYPE kml [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>
        <kml xmlns="http://www.opengis.net/kml/2.2"><Document><Placemark><name>&xxe;</name></Placemark></Document></kml>
        XML;

        $this->import($admin, $kml)
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('error', 'doctype');
    }

    public function test_import_rejects_invalid_xml(): void
    {
        $admin = User::factory()->admin()->create();

        $this->import($admin, 'bukan xml sama sekali')
            ->assertStatus(422)
            ->assertJsonPath('error', 'invalid_xml');
    }

    /**
     * Balon Placemark harus `<description><![CDATA[…]]></description>` — CDATA telanjang di
     * dalam `<Placemark>` diabaikan Google Earth sehingga balon tampil kosong.
     */
    public function test_placemark_description_is_wrapped_for_google_earth(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        Odp::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-01',
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);

        $kml = $this->actingAs($admin)
            ->get(route('map.export.kml', ['format' => 'kml']))
            ->getContent();

        $this->assertStringContainsString('<description><![CDATA[', $kml);
        $this->assertStringContainsString('<b>ONU terhubung:</b>', $kml);
        $this->assertStringNotContainsString('</name><![CDATA[', $kml);
    }

    /**
     * Foto dokumentasi ikut dibundel HANYA bila diminta (`?media=1`): fotonya masuk
     * `files/foto/…` dan balon Placemark memuat `<img src="files/foto/…">`.
     */
    public function test_export_bundles_photos_only_when_requested(): void
    {
        $admin = User::factory()->admin()->create();
        $olt = $this->makeOlt();

        $odp = Odp::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-FOTO',
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);

        // PNG 1×1 sah — cukup untuk `getimagesize`/cwebp, tanpa perlu GD di test.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
        $path = 'odp-photos/'.$odp->id.'/uji.png';
        Storage::disk('local')->put($path, $png);
        $odp->forceFill(['photo_path' => $path])->save();

        // Tanpa `media` → tak ada foto di arsip.
        $plain = $this->readKmz($this->actingAs($admin)->get(route('map.export.kml'))->getContent());
        $this->assertSame([], array_values(array_filter($plain['names'], fn (string $n) => str_starts_with($n, 'files/foto/'))));
        $this->assertStringNotContainsString('<img', $plain['kml']);

        // Dengan `media=1` → foto dirujuk lewat URL ABSOLUT bertanda tangan: Google Earth
        // menolak gambar relatif di dalam <description>.
        $withMedia = $this->readKmz(
            $this->actingAs($admin)->get(route('map.export.kml', ['media' => 1]))->getContent(),
        );
        $this->assertSame([], array_values(array_filter($withMedia['names'], fn (string $n) => str_starts_with($n, 'files/foto/'))));
        $this->assertMatchesRegularExpression('#<img src="https?://[^"]*\/map\/kml\/foto\/odp\/'.$odp->id.'\?[^"]*signature=[^"]*"#', $withMedia['kml']);
        $this->assertStringNotContainsString('<img src="files/', $withMedia['kml']);

        Storage::disk('local')->delete($path);
    }

    /**
     * Rute foto bertanda tangan: bisa dibuka tanpa login (Google Earth tak bawa cookie),
     * tapi tanda tangan palsu/kedaluwarsa ditolak.
     */
    public function test_signed_photo_route_serves_thumbnail_without_login(): void
    {
        $olt = $this->makeOlt();
        $odp = Odp::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-FOTO',
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');
        $path = 'odp-photos/'.$odp->id.'/uji.png';
        Storage::disk('local')->put($path, $png);
        $odp->forceFill(['photo_path' => $path])->save();

        $url = URL::temporarySignedRoute(
            'map.kml.photo',
            now()->addDay(),
            ['kind' => 'odp', 'id' => $odp->id],
        );

        // Tanpa `actingAs`: Google Earth tidak membawa sesi.
        $response = $this->get($url);
        $response->assertOk();
        $this->assertSame('image/webp', $response->headers->get('Content-Type'));

        // Tanda tangan dirusak → ditolak.
        $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();

        // Tanpa tanda tangan sama sekali → ditolak.
        $this->get(route('map.kml.photo', ['kind' => 'odp', 'id' => $odp->id]))->assertForbidden();

        Storage::disk('local')->delete($path);
    }

    /**
     * @return array{names: list<string>, kml: string}
     */
    private function readKmz(string $contents): array
    {
        $path = tempnam(sys_get_temp_dir(), 'kv-test-kmz-');
        file_put_contents($path, $contents);

        $zip = new \ZipArchive;
        $zip->open($path);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $kml = (string) $zip->getFromName('doc.kml');
        $zip->close();
        @unlink($path);

        return ['names' => $names, 'kml' => $kml];
    }
}
