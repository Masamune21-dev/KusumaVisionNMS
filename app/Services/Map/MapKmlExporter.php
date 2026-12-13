<?php

namespace App\Services\Map;

use App\Models\FtthCable;
use App\Models\FtthNode;
use App\Models\FtthRecord;
use App\Models\Odp;
use App\Models\SnmpOlt;
use App\Support\OdpColors;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use ZipArchive;

/**
 * Ekspor Peta ONU ke KML (Google Earth / My Maps).
 *
 * Sumber data = {@see OnuMapPayloadService} — perakit payload yang sama dipakai halaman
 * peta dan REST API, jadi isi KML tak pernah menyimpang dari yang terlihat di layar.
 *
 * Setiap Placemark membawa `ExtendedData` berawalan `kv_` (id, kunci ONU, serial, warna).
 * Itulah yang membuat {@see MapKmlImporter} bisa mencocokkan kembali hasil ekspor tanpa
 * menebak dari nama — round-trip "ekspor → geser di Google Earth → impor" tetap presisi.
 */
class MapKmlExporter
{
    private const NS = 'http://www.opengis.net/kml/2.2';

    /**
     * Ikon pin dibuat sendiri (`bin/make-kml-icons.php` → `public/kml-icons/`) supaya di Google
     * Earth bentuknya SAMA dengan peta: teardrop untuk ONU/ODP/catatan, kotak berlabel untuk
     * OTB/ODC. Ikon bawaan Google (`shapes/placemark_circle.png`, `paddle/*`) tampil sebagai
     * bulatan polos — itu yang dikeluhkan pemilik 21 Nov 2026.
     *
     * Berkasnya statis & publik (hanya gambar pin berwarna, tanpa data), karena Google Earth
     * mengambil ikon tanpa sesi login.
     */
    private const ICON_DIR = 'kml-icons';

    /** Warna bawaan bila warna pin/ODP tak punya berkas ikon (mis. hex bebas dari pemilih warna). */
    private const FALLBACK_COLOR = '#f59e0b';

    /** Warna bawaan pin OTB/ODC — sama dengan `OTB_COLOR`/`ODC_COLOR` di `Components/Map/OnuMap.vue`. */
    private const NODE_DEFAULT_COLOR = ['otb' => '#06b6d4', 'odc' => '#6366f1'];

    /** Titik tumpu ikon: ujung bawah teardrop (48×48, ujung pin di y≈43,6). */
    private const HOTSPOT_PIN = ['x' => 0.5, 'y' => 0.91];

    /** Masa berlaku URL foto bertanda tangan di balon Placemark (hari). */
    private const PHOTO_URL_DAYS = 30;

    /** Kotak OTB/ODC ditumpu di tengah. */
    private const HOTSPOT_BOX = ['x' => 0.5, 'y' => 0.5];

    /** @var array<string, string> id gaya → sudah dibuat (hindari duplikasi Style) */
    private array $styles = [];

    /** @var array<string, bool> nama ikon → berkasnya ada (memo, hindari stat berulang) */
    private array $iconCache = [];

    /** @var array<string, true> nama ikon yang benar-benar dipakai (untuk dibundel ke KMZ) */
    private array $usedIcons = [];

    /** @var array<string, string> kunci `<jenis>-<id>` → `photo_path` relatif di disk privat */
    private array $photoPaths = [];

    /** true = href ikon relatif (`files/…`) karena ikonnya ikut di dalam KMZ. */
    private bool $relativeIcons = false;

    /** true = foto dokumentasi ikut dibundel & ditampilkan di balon Placemark. */
    private bool $withPhotos = false;

    public function __construct(
        private readonly OnuMapPayloadService $payload,
        private readonly KmlPhotoBundler $photos,
    ) {}

    /**
     * KML sebagai teks. Ikon dirujuk lewat URL absolut — berkasnya harus bisa diambil
     * Google Earth dari server ini.
     *
     * @param  Collection<int, SnmpOlt>  $olts  OLT yang ikut diekspor (sudah ter-scope & tersaring)
     * @param  bool  $withPhotos  ikutkan foto dokumentasi sebagai URL bertanda tangan (bukan bundel)
     */
    public function export(Collection $olts, ?int $oltId = null, bool $withPhotos = false): string
    {
        $this->relativeIcons = false;
        $this->withPhotos = $withPhotos;

        return $this->build($olts, $oltId);
    }

    /**
     * KMZ = zip berisi `doc.kml` + folder `files/` dengan ikon pin di dalamnya.
     *
     * Ini jalur yang dipakai tombol Ekspor (bawaan) karena **tidak butuh jaringan**:
     * Google Earth Pro gagal mengambil ikon lewat HTTPS dari balik Cloudflare (dilaporkan
     * pemilik 21 Nov 2026: "element references an image … could not be fetched"), padahal
     * berkasnya bisa diakses dari browser. Dengan ikon di dalam arsip, masalah itu hilang
     * sekaligus berkasnya tetap satu untuk dibagikan.
     *
     * @param  Collection<int, SnmpOlt>  $olts
     * @param  bool  $withPhotos  ikutkan foto dokumentasi ODP/OTB/ODC & catatan (arsip jadi besar)
     */
    public function exportKmz(Collection $olts, ?int $oltId = null, bool $withPhotos = false): string
    {
        $this->relativeIcons = true;
        $this->withPhotos = $withPhotos;
        $kml = $this->build($olts, $oltId);

        $path = tempnam(sys_get_temp_dir(), 'kv-kmz-');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            throw new RuntimeException('Gagal membuat arsip KMZ.');
        }

        $zip->addFromString('doc.kml', $kml);
        foreach (array_keys($this->usedIcons) as $name) {
            $file = public_path(self::ICON_DIR.'/'.$name.'.png');
            if (is_file($file)) {
                $zip->addFile($file, 'files/'.$name.'.png');
            }
        }
        $zip->close();

        $contents = (string) file_get_contents($path);
        @unlink($path);

        return $contents;
    }

    /**
     * @param  Collection<int, SnmpOlt>  $olts
     */
    private function build(Collection $olts, ?int $oltId = null): string
    {
        $this->styles = [];
        $this->usedIcons = [];
        $this->photoPaths = [];

        $pins = $this->payload->pins($olts);

        $odps = Odp::query()
            ->whereIn('snmp_olt_id', $olts->pluck('id')->all())
            ->orderBy('name')
            ->get();
        $odpsPayload = $this->payload->odps($odps, $olts);

        // Foto dokumentasi: `photo_path` (disk privat) dibaca dari model, bukan dari payload —
        // payload hanya membawa `photo_url` ber-auth yang tak berguna di dalam KMZ.
        foreach ($odps as $odp) {
            if ($odp->photo_path !== null) {
                $this->photoPaths['odp-'.$odp->id] = $odp->photo_path;
            }
        }

        $nodesQuery = FtthNode::query()
            ->whereIn('type', [FtthNode::TYPE_OTB, FtthNode::TYPE_ODC])
            ->orderBy('name');
        if ($oltId !== null) {
            $nodesQuery->where('snmp_olt_id', $oltId);
        }
        $nodes = $nodesQuery->get();
        $nodesPayload = $this->payload->nodes($nodes, $olts);

        foreach ($nodes as $node) {
            if ($node->photo_path !== null) {
                $this->photoPaths[$node->type.'-'.$node->id] = $node->photo_path;
            }
        }

        $records = $this->payload->ftthRecords($olts);

        // Kabel fisik bergeometri — hanya yang punya rute. Kabel tanpa OLT tetap ikut
        // (sama seperti node OTB standalone), tapi `?olt=` menyaring yang ber-OLT lain.
        $cables = collect($this->payload->cables($olts))
            ->filter(fn (array $cable) => is_array($cable['geometry']) && count($cable['geometry']) >= 2)
            ->filter(fn (array $cable) => $oltId === null
                || $cable['snmp_olt_id'] === null
                || (int) $cable['snmp_olt_id'] === $oltId)
            ->values();

        // Foto catatan penjaluran hanya diambil bila memang akan dibundel (satu query kecil).
        if ($this->withPhotos) {
            foreach (FtthRecord::query()->whereNotNull('photo_path')->get(['id', 'photo_path']) as $record) {
                $this->photoPaths['catatan-'.$record->id] = $record->photo_path;
            }

            // Perkecil semua foto SEKALI di depan, paralel — jauh lebih cepat daripada
            // satu-per-satu di tengah penulisan Placemark (lihat KmlPhotoBundler).
            $this->photos->warm(array_values($this->photoPaths));
        }

        // Garis jalur hanya yang kedua ujungnya ikut diekspor (penting saat `?olt=` dipakai).
        $exportedIds = $odps->pluck('id')->merge($nodes->pluck('id'))->map(fn ($id) => (int) $id)->all();
        $links = collect($this->payload->nodeLinks($nodes))
            ->filter(fn (array $link) => in_array((int) $link['from_node_id'], $exportedIds, true)
                && in_array((int) $link['to_node_id'], $exportedIds, true))
            ->values();

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $kml = $doc->createElementNS(self::NS, 'kml');
        $doc->appendChild($kml);
        $document = $doc->createElement('Document');
        $kml->appendChild($document);

        $this->appendText($doc, $document, 'name', sprintf(
            'Peta ONU KusumaVision — %s%s',
            now()->format('d/m/Y H:i'),
            $oltId !== null ? ' · '.($olts->first()?->name ?? 'OLT #'.$oltId) : '',
        ));
        $this->appendText($doc, $document, 'description', implode("\n", [
            'Ekspor pin ONU, ODP, OTB/ODC, dan catatan penjaluran FTTH dari NMS KusumaVision.',
            'Placemark membawa data kv_* (ExtendedData) — impor balik lewat Peta ONU agar cocok presisi.',
            'Jumlah: '.$pins->count().' pin ONU · '.$odpsPayload->count().' ODP · '.$nodesPayload->count().' OTB/ODC · '.$cables->count().' kabel · '.$records->count().' catatan.',
        ]));

        // Gaya dipasang lebih dulu (satu Document saja) supaya semua Folder bisa merujuk styleUrl-nya.
        $stylesElement = $document;
        $this->registerPinStyle($doc, $stylesElement, 'kv-onu-online', 'pin-online');
        $this->registerPinStyle($doc, $stylesElement, 'kv-onu-offline', 'pin-offline');
        $this->registerPinStyle($doc, $stylesElement, 'kv-ftth', 'pin-ftth');
        $this->registerLineStyle($doc, $stylesElement, 'kv-line-odp', '#06b6d4', '2');
        $this->registerLineStyle($doc, $stylesElement, 'kv-line-node', '#6366f1', '3');

        foreach ($odpsPayload as $odp) {
            $this->registerPinStyle($doc, $stylesElement, $this->odpStyleId($odp['color']), $this->pinIcon($odp['color']));
        }
        foreach ($nodesPayload as $node) {
            $this->registerPinStyle(
                $doc,
                $stylesElement,
                $this->nodeStyleId($node['type'], $node['color']),
                $this->nodeIcon($node['type'], $node['color']),
                self::HOTSPOT_BOX,
            );
        }

        // Gaya garis kabel: warna mengikuti kabel (bawaan per jenis), lebar per jenis,
        // dan kabel «rencana» dibuat separuh transparan agar tak tertukar dengan yang aktif.
        foreach ($cables as $cable) {
            $this->registerLineStyle(
                $doc,
                $stylesElement,
                $this->cableStyleId($cable),
                $this->cableColor($cable),
                $this->cableWidth($cable),
                $cable['status'] === 'planned' ? '99' : 'ff',
            );
        }

        // --- Folder ONU ---
        $onuFolder = $this->folder($doc, $document, 'ONU');
        foreach ($pins as $pin) {
            $label = $pin['customer_name'] ?: ($pin['serial_number'] ?: $pin['interface'] ?: 'ONU');
            $description = $this->lineBlock([
                'OLT' => $pin['olt_name'],
                'Interface' => $pin['interface'],
                'Serial' => $pin['serial_number'],
                'Status' => $pin['online'] ? 'Online' : 'Offline',
                'RX' => $pin['rx_power_label'],
                'Alamat' => $pin['address'],
                'Telepon' => $pin['phone'],
                'Catatan' => $pin['notes'],
            ]);

            $this->placemark(
                $doc,
                $onuFolder,
                (string) $label,
                $description,
                $pin['online'] ? 'kv-onu-online' : 'kv-onu-offline',
                [
                    'kv_type' => 'onu',
                    'kv_pin_id' => $pin['id'],
                    'kv_olt_id' => $pin['snmp_olt_id'],
                    'kv_olt_name' => $pin['olt_name'],
                    'kv_slot' => $pin['slot'],
                    'kv_port' => $pin['port'],
                    'kv_onu_id' => $pin['onu_id'],
                    'kv_serial' => $pin['serial_number'],
                    'kv_interface' => $pin['interface'],
                    'kv_customer' => $pin['customer_name'],
                    'kv_address' => $pin['address'],
                    'kv_phone' => $pin['phone'],
                    'kv_online' => $pin['online'] ? '1' : '0',
                    'kv_rx' => $pin['rx_power_label'],
                ],
                (float) $pin['latitude'],
                (float) $pin['longitude'],
            );
        }

        // --- Folder ODP ---
        $odpFolder = $this->folder($doc, $document, 'ODP');
        foreach ($odpsPayload as $odp) {
            $this->placemark(
                $doc,
                $odpFolder,
                (string) $odp['name'],
                $this->lineBlock([
                    'OLT' => $odp['olt_name'],
                    'PON port' => $odp['slot'] !== null && $odp['port'] !== null ? $odp['slot'].'/'.$odp['port'] : null,
                    'ONU terhubung' => (string) count($odp['onus']),
                    'Catatan' => $odp['notes'],
                ], $this->photoTag('odp', (int) $odp['id'])),
                $this->odpStyleId($odp['color']),
                [
                    'kv_type' => 'odp',
                    'kv_node_id' => $odp['id'],
                    'kv_olt_id' => $odp['snmp_olt_id'],
                    'kv_olt_name' => $odp['olt_name'],
                    'kv_name' => $odp['name'],
                    'kv_slot' => $odp['slot'],
                    'kv_port' => $odp['port'],
                    'kv_color' => $odp['color'],
                    'kv_notes' => $odp['notes'],
                ],
                (float) $odp['latitude'],
                (float) $odp['longitude'],
            );
        }

        // --- Folder OTB/ODC ---
        $nodeFolder = $this->folder($doc, $document, 'OTB & ODC');
        foreach ($nodesPayload as $node) {
            $this->placemark(
                $doc,
                $nodeFolder,
                (string) $node['name'],
                $this->lineBlock([
                    'Jenis' => $node['type_label'],
                    'Kode' => $node['code'],
                    'OLT' => $node['olt_name'],
                    'Port terpakai' => ($node['used_ports_count'] ?? 0).' / '.($node['port_count'] ?? '—'),
                    'Catatan' => $node['notes'],
                ], $this->photoTag($node['type'], (int) $node['id'])),
                $this->nodeStyleId($node['type'], $node['color']),
                [
                    'kv_type' => $node['type'],
                    'kv_node_id' => $node['id'],
                    'kv_olt_id' => $node['snmp_olt_id'],
                    'kv_olt_name' => $node['olt_name'],
                    'kv_name' => $node['name'],
                    'kv_code' => $node['code'],
                    'kv_slot' => $node['slot'],
                    'kv_port' => $node['port'],
                    'kv_color' => $node['color'],
                    'kv_ports' => $node['port_count'],
                    'kv_notes' => $node['notes'],
                ],
                (float) $node['latitude'],
                (float) $node['longitude'],
            );
        }

        // --- Folder catatan penjaluran ---
        $recordFolder = $this->folder($doc, $document, 'Catatan FTTH');
        foreach ($records as $record) {
            $this->placemark(
                $doc,
                $recordFolder,
                (string) ($record['title'] ?: 'Catatan FTTH'),
                $this->lineBlock([
                    'Kategori' => $record['category_label'],
                    'Penulis' => $record['author_name'],
                    'OLT' => $record['olt_name'],
                    'ODP' => $record['odp_name'],
                    'Alamat' => $record['address'],
                    'Keterangan' => $record['description'],
                ], $this->photoTag('catatan', (int) $record['id'])),
                'kv-ftth',
                [
                    'kv_type' => 'ftth',
                    'kv_record_id' => $record['id'],
                    'kv_title' => $record['title'],
                    'kv_category' => $record['category'],
                    'kv_olt_id' => $record['snmp_olt_id'],
                    'kv_odp_id' => $record['odp_id'],
                ],
                (float) $record['latitude'],
                (float) $record['longitude'],
            );
        }

        // --- Folder kabel fisik (rute nyata) ---
        $cableFolder = $this->folder($doc, $document, 'Kabel');
        foreach ($cables as $cable) {
            $this->cablePlacemark($doc, $cableFolder, $cable);
        }

        // --- Folder jalur kabel ---
        $points = [];
        foreach ($odpsPayload as $odp) {
            $points[(int) $odp['id']] = [(float) $odp['latitude'], (float) $odp['longitude']];
        }
        foreach ($nodesPayload as $node) {
            $points[(int) $node['id']] = [(float) $node['latitude'], (float) $node['longitude']];
        }

        $lineFolder = $this->folder($doc, $document, 'Jalur');
        foreach ($odpsPayload as $odp) {
            $from = $points[(int) $odp['id']] ?? null;
            if ($from === null) {
                continue;
            }
            foreach ($odp['onus'] as $onu) {
                if ($onu['latitude'] === null || $onu['longitude'] === null) {
                    continue;
                }
                $this->line(
                    $doc,
                    $lineFolder,
                    'ODP '.$odp['name'].' → '.($onu['name'] ?: $onu['interface'] ?: 'ONU'),
                    'kv-line-odp',
                    [$from, [(float) $onu['latitude'], (float) $onu['longitude']]],
                );
            }
        }
        foreach ($links as $link) {
            $from = $points[(int) $link['from_node_id']] ?? null;
            $to = $points[(int) $link['to_node_id']] ?? null;
            if ($from === null || $to === null) {
                continue;
            }
            $this->line($doc, $lineFolder, ucfirst((string) $link['kind']).' jalur #'.$link['id'], 'kv-line-node', [$from, $to]);
        }

        return (string) $doc->saveXML();
    }

    /**
     * Gaya pin ODP — satu Style per warna (id stabil `kv-odp-<hex>`), dipakai importer
     * balik lewat `kv_color` supaya warna pin tetap sama setelah round-trip.
     */
    private function odpStyleId(?string $color): string
    {
        $hex = OdpColors::normalize($color) ?? OdpColors::DEFAULT;

        return 'kv-odp-'.ltrim($hex, '#');
    }

    private function nodeStyleId(string $type, ?string $color): string
    {
        $fallback = self::NODE_DEFAULT_COLOR[$type] ?? OdpColors::DEFAULT;
        $hex = OdpColors::normalize($color) ?? $fallback;

        return 'kv-node-'.$type.'-'.ltrim($hex, '#');
    }

    /**
     * Gaya pin memakai ikon PNG milik kita (`public/kml-icons/`). `IconStyle/color` sengaja
     * `ffffffff` (putih = tanpa perubahan): ikonnya sudah berwarna, menint ulang membuat
     * warnanya bertumpuk dan jadi gelap.
     *
     * @param  array{x: float, y: float}  $hotSpot  titik tumpu ikon (fraksi lebar/tinggi)
     */
    private function registerPinStyle(
        DOMDocument $doc,
        DOMElement $parent,
        string $id,
        string $iconName,
        array $hotSpot = self::HOTSPOT_PIN,
    ): void {
        if (isset($this->styles[$id])) {
            return;
        }
        $this->styles[$id] = $id;
        $this->usedIcons[$iconName] = true;

        $style = $doc->createElement('Style');
        $style->setAttribute('id', $id);
        $iconStyle = $doc->createElement('IconStyle');
        $this->appendText($doc, $iconStyle, 'color', 'ffffffff');
        // Ikon dibuat 48 px; tanpa pembesaran (1.0) ukurannya setara pin di halaman peta.
        $this->appendText($doc, $iconStyle, 'scale', '1');
        $icon = $doc->createElement('Icon');
        // Di dalam KMZ ikonnya ikut dibundel → href relatif, tanpa jaringan sama sekali.
        $this->appendText(
            $doc,
            $icon,
            'href',
            $this->relativeIcons
                ? 'files/'.$iconName.'.png'
                : url(self::ICON_DIR.'/'.$iconName.'.png'),
        );
        $iconStyle->appendChild($icon);

        // Tanpa hotSpot, Google Earth menaruh TENGAH ikon di koordinat — ujung pin jadi meleset.
        $spot = $doc->createElement('hotSpot');
        $spot->setAttribute('x', (string) $hotSpot['x']);
        $spot->setAttribute('y', (string) $hotSpot['y']);
        $spot->setAttribute('xunits', 'fraction');
        $spot->setAttribute('yunits', 'fraction');
        $iconStyle->appendChild($spot);

        $style->appendChild($iconStyle);
        $parent->appendChild($style);
    }

    /**
     * Nama berkas ikon teardrop untuk sebuah warna. Warna di luar set yang dibuat
     * `bin/make-kml-icons.php` (mis. hex bebas dari pemilih warna) jatuh ke warna bawaan —
     * lebih baik pin sewarna bawaan daripada ikon 404 (Google Earth lalu menggambar bulatan).
     */
    private function pinIcon(?string $color): string
    {
        $name = 'pin-'.ltrim(OdpColors::normalize($color) ?? self::FALLBACK_COLOR, '#');

        return $this->iconExists($name) ? $name : 'pin-'.ltrim(self::FALLBACK_COLOR, '#');
    }

    private function nodeIcon(string $type, ?string $color): string
    {
        $fallback = self::NODE_DEFAULT_COLOR[$type] ?? OdpColors::DEFAULT;
        $name = $type.'-'.ltrim(OdpColors::normalize($color) ?? $fallback, '#');

        return $this->iconExists($name) ? $name : $type.'-'.ltrim($fallback, '#');
    }

    private function iconExists(string $name): bool
    {
        return $this->iconCache[$name] ??= is_file(public_path(self::ICON_DIR.'/'.$name.'.png'));
    }

    private function registerLineStyle(DOMDocument $doc, DOMElement $parent, string $id, string $hex, string $width, string $alpha = 'ff'): void
    {
        if (isset($this->styles[$id])) {
            return;
        }
        $this->styles[$id] = $id;

        $style = $doc->createElement('Style');
        $style->setAttribute('id', $id);
        $lineStyle = $doc->createElement('LineStyle');
        $this->appendText($doc, $lineStyle, 'color', $this->kmlColor($hex, $alpha));
        $this->appendText($doc, $lineStyle, 'width', $width);
        $style->appendChild($lineStyle);
        $parent->appendChild($style);
    }

    private function cableStyleId(array $cable): string
    {
        $hex = OdpColors::normalize($this->cableColor($cable)) ?? '#22d3ee';

        return 'kv-cable-'.($cable['kind'] ?? 'distribution').'-'.ltrim($hex, '#');
    }

    private function cableColor(array $cable): string
    {
        return OdpColors::normalize($cable['color'] ?? null)
            ?? (FtthCable::DEFAULT_COLORS[$cable['kind'] ?? 'distribution'] ?? '#22d3ee');
    }

    /** Lebar garis per jenis kabel (satuan KML, kira-kira piksel di Google Earth). */
    private function cableWidth(array $cable): string
    {
        return match ($cable['kind'] ?? 'distribution') {
            'feeder' => '4.5',
            'drop' => '1.5',
            'patch', 'internal' => '2',
            default => '3',
        };
    }

    /**
     * Placemark `LineString` untuk kabel fisik. Koordinat disimpan apa adanya (setiap simpul
     * rute), jadi impor balik memulihkan belokan kabel — bukan garis lurus antar ujung.
     *
     * @param  array<string, mixed>  $cable
     */
    private function cablePlacemark(DOMDocument $doc, DOMElement $parent, array $cable): void
    {
        $geometry = is_array($cable['geometry']) ? $cable['geometry'] : [];
        if (count($geometry) < 2) {
            return;
        }

        $label = (string) ($cable['code'] ?: ($cable['name'] ?: 'Kabel'));
        if (! empty($cable['name']) && $cable['name'] !== $cable['code']) {
            $label .= ' · '.$cable['name'];
        }

        $placemark = $doc->createElement('Placemark');
        $this->appendText($doc, $placemark, 'name', $label);

        $description = $this->lineBlock([
            'Jenis' => $cable['kind_label'] ?? $cable['kind'],
            'Core' => $cable['core_count'] !== null ? $cable['core_count'].' core' : null,
            'Serat' => $cable['fiber_type'],
            'Status' => FtthCable::STATUSES[$cable['status']] ?? $cable['status'],
            'Panjang' => $cable['length_m'] !== null
                ? number_format((float) $cable['length_m'], 0, ',', '.').' m (slack '.rtrim(rtrim((string) $cable['slack_percent'], '0'), '.').'%)'
                : null,
            'OLT' => $cable['olt_name'],
            'Catatan' => $cable['notes'],
        ]);
        if ($description !== '') {
            $element = $doc->createElement('description');
            $element->appendChild($doc->createCDATASection(str_replace(']]>', ']] >', $description)));
            $placemark->appendChild($element);
        }

        $this->appendText($doc, $placemark, 'styleUrl', '#'.$this->cableStyleId($cable));

        $extended = $doc->createElement('ExtendedData');
        $data = [
            'kv_type' => 'cable',
            'kv_cable_id' => $cable['id'],
            'kv_code' => $cable['code'],
            'kv_kind' => $cable['kind'],
            'kv_core_count' => $cable['core_count'],
            'kv_status' => $cable['status'],
            'kv_color' => $cable['color'],
            'kv_length_m' => $cable['length_m'],
            'kv_olt_id' => $cable['snmp_olt_id'],
            'kv_olt_name' => $cable['olt_name'],
            'kv_from_node_id' => $cable['from_node_id'],
            'kv_to_node_id' => $cable['to_node_id'],
            'kv_notes' => $cable['notes'],
        ];
        foreach ($data as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $datum = $doc->createElement('Data');
            $datum->setAttribute('name', $key);
            $this->appendText($doc, $datum, 'value', (string) $value);
            $extended->appendChild($datum);
        }
        $placemark->appendChild($extended);

        $lineString = $doc->createElement('LineString');
        $this->appendText($doc, $lineString, 'tessellate', '1');
        $coordinates = $doc->createElement('coordinates');
        $coordinates->appendChild($doc->createTextNode(implode(' ', array_map(
            fn (array $point) => $this->coordText((float) ($point[1] ?? 0), (float) ($point[0] ?? 0)),
            $geometry,
        ))));
        $lineString->appendChild($coordinates);
        $placemark->appendChild($lineString);

        $parent->appendChild($placemark);
    }

    private function folder(DOMDocument $doc, DOMElement $parent, string $name): DOMElement
    {
        $folder = $doc->createElement('Folder');
        $this->appendText($doc, $folder, 'name', $name);
        $parent->appendChild($folder);

        return $folder;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function placemark(
        DOMDocument $doc,
        DOMElement $parent,
        string $name,
        ?string $description,
        string $styleId,
        array $data,
        float $latitude,
        float $longitude,
    ): void {
        $placemark = $doc->createElement('Placemark');
        $this->appendText($doc, $placemark, 'name', $name);
        if ($description !== null && $description !== '') {
            // Wajib dibungkus <description> — CDATA telanjang di dalam <Placemark> diabaikan
            // Google Earth, sehingga balon pin tampil kosong.
            $element = $doc->createElement('description');
            $element->appendChild($doc->createCDATASection(str_replace(']]>', ']] >', $description)));
            $placemark->appendChild($element);
        }
        $this->appendText($doc, $placemark, 'styleUrl', '#'.$styleId);

        $extended = $doc->createElement('ExtendedData');
        foreach ($data as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $datum = $doc->createElement('Data');
            $datum->setAttribute('name', $key);
            $this->appendText($doc, $datum, 'value', is_bool($value) ? ($value ? '1' : '0') : (string) $value);
            $extended->appendChild($datum);
        }
        $placemark->appendChild($extended);

        $point = $doc->createElement('Point');
        $coordinates = $doc->createElement('coordinates');
        $coordinates->appendChild($doc->createTextNode($this->coordText($latitude, $longitude)));
        $point->appendChild($coordinates);
        $placemark->appendChild($point);

        $parent->appendChild($placemark);
    }

    /**
     * @param  list<array{0: float, 1: float}>  $points
     */
    private function line(DOMDocument $doc, DOMElement $parent, string $name, string $styleId, array $points): void
    {
        $placemark = $doc->createElement('Placemark');
        $this->appendText($doc, $placemark, 'name', $name);
        $this->appendText($doc, $placemark, 'styleUrl', '#'.$styleId);
        $lineString = $doc->createElement('LineString');
        $this->appendText($doc, $lineString, 'tessellate', '1');
        $coordinates = $doc->createElement('coordinates');
        $coordinates->appendChild($doc->createTextNode(implode(' ', array_map(
            fn (array $p) => $this->coordText($p[0], $p[1]),
            $points,
        ))));
        $lineString->appendChild($coordinates);
        $placemark->appendChild($lineString);
        $parent->appendChild($placemark);
    }

    private function coordText(float $latitude, float $longitude): string
    {
        // KML selalu lon,lat,alt (WGS84).
        return sprintf('%.7F,%.7F,0', $longitude, $latitude);
    }

    /**
     * KML memakai urutan warna aabbggrr (alpha, biru, hijau, merah).
     */
    private function kmlColor(string $hex, string $alpha = 'ff'): string
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6) {
            $hex = ltrim(OdpColors::DEFAULT, '#');
        }

        return strtolower($alpha).strtolower(substr($hex, 4, 2).substr($hex, 2, 2).substr($hex, 0, 2));
    }

    private function appendText(DOMDocument $doc, DOMElement $parent, string $tag, string $value): DOMElement
    {
        $element = $doc->createElement($tag);
        $element->appendChild($doc->createTextNode($value));
        $parent->appendChild($element);

        return $element;
    }

    /**
     * Isi balon Placemark. KML merender `description` sebagai HTML, jadi dipakai `<br/>` —
     * teks polos ber-newline akan menyatu jadi satu paragraf di Google Earth.
     *
     * @param  array<string, mixed>  $rows
     * @param  string  $photo  potongan HTML foto (kosong bila tak ada)
     */
    private function lineBlock(array $rows, string $photo = ''): string
    {
        $lines = [];
        foreach ($rows as $label => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $lines[] = '<b>'.e($label).':</b> '.e((string) $value).'<br/>';
        }

        if ($photo !== '') {
            $lines[] = $photo;
        }

        return implode('', $lines);
    }

    /**
     * Tag `<img>` untuk foto dokumentasi. URL-nya **absolut & bertanda tangan** karena Google
     * Earth hanya menerima gambar eksternal di dalam `<description>` — path relatif di dalam
     * KMZ ditolak («Only external images are currently supported in feature descriptions»).
     *
     * Foto asli tersimpan di disk privat ber-auth dan berukuran ±200 KB, jadi yang disajikan
     * rute `map.kml.photo` adalah thumbnail 640 px dari {@see KmlPhotoBundler} (cache).
     * Tanda tangannya kedaluwarsa ({@see PHOTO_URL_DAYS}); ekspor ulang memperbaruinya.
     */
    private function photoTag(string $kind, int $id): string
    {
        if (! $this->withPhotos) {
            return '';
        }

        $source = $this->photoPaths[$kind.'-'.$id] ?? null;
        if ($source === null) {
            return '';
        }

        // Thumbnail disiapkan `warm()` di awal; panggilan ini hanya membaca cache.
        if ($this->photos->thumbnail($source) === null) {
            return '';
        }

        $url = URL::temporarySignedRoute(
            'map.kml.photo',
            now()->addDays(self::PHOTO_URL_DAYS),
            ['kind' => $kind, 'id' => $id],
        );

        // Tautan cadangan: kalau gambar diblokir (Cloudflare/klien), foto tetap bisa dibuka.
        return '<br/><img src="'.e($url).'" width="320" alt="Foto dokumentasi"/>'
            .'<br/><a href="'.e($url).'">Buka foto</a>';
    }
}
