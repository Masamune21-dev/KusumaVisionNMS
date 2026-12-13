/**
 * Metadata tampilan perangkat FTTH (OTB/ODC/ODP).
 *
 * Warna di sini hanya nilai bawaan: warna tersimpan di kolom `color` (sama seperti ODP)
 * dan dipakai peta bila ada. Jangan menyalin daftar warna palet — sumbernya
 * `App\Support\OdpColors` yang dikirim server.
 */
export const FTTH_TYPE_META = {
    otb: { label: 'OTB', color: '#06b6d4' },
    odc: { label: 'ODC', color: '#6366f1' },
    odp: { label: 'ODP', color: '#f59e0b' },
};

/** Jenis jalur port (kontrak `App\Models\FtthPort::SERVICES`); label: `ftthnode.service_{key}`. */
export const FTTH_SERVICES = ['ftth', 'ptp', 'tv', 'partner', 'backbone', 'other'];

/** Kelas pil per jenis jalur (warna lencana konsisten di semua halaman FTTH). */
export const FTTH_SERVICE_PILL = {
    ftth: 'kv-pill-info',
    ptp: 'kv-pill-warning',
    tv: 'kv-pill-success',
    partner: 'kv-pill-major',
    backbone: 'kv-pill-muted',
    other: 'kv-pill-muted',
};

/** Jenis jalur efektif: isian operator, atau `ftth` bila port meneruskan ke ODC/ODP. */
export const portService = (port) =>
    port?.service || ((port?.children ?? []).some((child) => child.type !== 'otb') ? 'ftth' : null);

/** Label tombol/judul "Kelola …" per tipe: OTB → ODC/ODP/ONU, ODC → ODP/ONU, ODP → ONU. */
export const manageChildrenLabel = (t, type) =>
    type === 'odp' ? t('ftthnode.manage_onu') : t(type === 'odc' ? 'ftthnode.manage_children_odc' : 'ftthnode.manage_children_otb');

export const ftthColor = (node) => node?.color || FTTH_TYPE_META[node?.type]?.color || '#94a3b8';

export const ftthTypeLabel = (node) => node?.type_label || FTTH_TYPE_META[node?.type]?.label || '—';

/** Rasio pemakaian port (0–100); null bila kapasitas belum dicatat. */
export const portUsagePercent = (used, total) => {
    const t = Number(total) || 0;
    if (t < 1) return null;
    return Math.min(100, Math.round((Number(used) / t) * 100));
};

/**
 * Label sumber port: PON OLT, port perangkat lain, atau teks bebas (switch/interkoneksi).
 * Null bila sumber kosong. Dipakai bersama NodeShow dan ChildNodeManager
 * supaya formatnya tidak menjauh antar halaman.
 */
export const ftthSourceText = (source) => {
    if (!source) return null;
    if (source.kind === 'olt_pon') return `${source.olt_name || 'OLT'} · ${source.slot}/${source.port}`;
    if (source.kind === 'node_port') {
        return `${source.node_name || '—'}${source.node_port_no ? ` · Port ${source.node_port_no}` : ''}`;
    }
    if (source.kind === 'label') return source.label || null;

    return null;
};
