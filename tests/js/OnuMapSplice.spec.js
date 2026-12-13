import { describe, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";
import { nextTick } from "vue";

/**
 * Uji asap `OnuMap.vue` dengan Leaflet dipalsukan.
 *
 * Latar belakang: panggilan seperti `renderSplices()` di `onMounted` pernah masuk tanpa
 * definisinya, dan karena test PHP tidak menyentuh JS, peta baru rusak saat dibuka pengguna
 * (ReferenceError). Test ini memasang komponennya sungguhan, jadi fungsi yang dipanggil tapi
 * tak didefinisikan langsung gagal di sini.
 */

const chain = () => {
    const target = {
        addTo: () => target,
        on: () => target,
        off: () => target,
        clearLayers: () => target,
        removeLayer: () => target,
        remove: () => target,
        setIcon: () => target,
        setLatLng: () => target,
        getLatLng: () => ({ lat: -6.7, lng: 111.0 }),
        getElement: () => document.createElement("div"),
        setView: () => target,
        flyTo: () => target,
        panBy: () => target,
        invalidateSize: () => target,
        getZoom: () => 12,
        getBounds: () => ({ pad: () => ({ contains: () => true }) }),
        latLngToContainerPoint: () => ({ x: 10, y: 10, distanceTo: () => 5 }),
        project: () => ({ subtract: () => ({ x: 0, y: 0 }) }),
        unproject: () => ({ lat: -6.7, lng: 111.0 }),
        createPane: () => ({ style: {} }),
        addControl: () => target,
        removeControl: () => target,
        doubleClickZoom: { disable: () => {}, enable: () => {} },
        options: {},
        dragging: { enable: () => {}, disable: () => {} },
    };

    return target;
};

// Rekaman argumen `L.canvas()`/`L.polyline()` supaya opsi renderer garis kabel bisa diuji
// (kabel harus memakai kanvas interaktif yang sama dengan titik mode-ribuan).
const captured = vi.hoisted(() => ({ canvases: [], polylines: [] }));

vi.mock("leaflet", () => {
    const L = new Proxy({}, {
        get: (_target, prop) => {
            if (prop === "DomEvent") {
                return { preventDefault: vi.fn(), stopPropagation: vi.fn() };
            }
            if (prop === "latLng") {
                return (lat, lng) => ({ lat, lng });
            }
            if (prop === "divIcon") {
                return (options) => ({ options });
            }
            if (prop === "canvas") {
                return (options) => {
                    const renderer = chain();
                    captured.canvases.push({ options, renderer });

                    return renderer;
                };
            }
            if (prop === "polyline") {
                return (points, options) => {
                    const line = chain();
                    captured.polylines.push({ points, options, line });

                    return line;
                };
            }
            if (prop === "control") {
                return Object.assign(() => ({ onAdd: null, addTo: () => chain() }), {
                    layers: () => ({ addTo: () => chain() }),
                });
            }

            return (..._args) => chain();
        },
    });

    return { default: L };
});

vi.mock("leaflet/dist/leaflet.css", () => ({}));

vi.mock("vue-i18n", async (importOriginal) => ({
    ...(await importOriginal()),
    useI18n: () => ({ t: (key) => key, locale: { value: "id" } }),
}));

import OnuMap from "@/Components/Map/OnuMap.vue";

const baseProps = {
    pins: [],
    odps: [],
    ftthRecords: [],
    ftthNodes: [],
    ftthNodeLinks: [],
    ftthCables: [],
    ftthSplices: [],
    center: { lat: -6.7, lng: 111.0, zoom: 12 },
};

describe("OnuMap — pemasangan dasar", () => {
    it("terpasang tanpa galat walau ada kabel & titik temu", () => {
        const error = vi.spyOn(console, "error").mockImplementation(() => {});

        const wrapper = mount(OnuMap, {
            props: {
                ...baseProps,
                ftthCables: [
                    { id: 1, code: "FEED-01", kind: "feeder", status: "active", geometry: [[111.0, -6.7], [111.01, -6.7]] },
                ],
                ftthSplices: [
                    {
                        id: 9,
                        kind: "splice",
                        kind_label: "Sambungan",
                        closure_name: "JC-01",
                        latitude: -6.7,
                        longitude: 111.0,
                        a_label: "FEED-01 #1",
                        b_label: "DIST-01 #2",
                    },
                ],
            },
        });

        expect(wrapper.exists()).toBe(true);
        // Tidak ada galat Vue ("is not defined", render gagal, dsb.).
        expect(error).not.toHaveBeenCalled();
        error.mockRestore();
    });

    it("menerima prop titik temu & kabel tanpa memicu galat saat data diganti", async () => {
        const error = vi.spyOn(console, "error").mockImplementation(() => {});
        const wrapper = mount(OnuMap, { props: baseProps });

        await wrapper.setProps({
            ftthSplices: [
                {
                    id: 5,
                    kind: "splitter",
                    closure_name: null,
                    latitude: -6.71,
                    longitude: 111.02,
                    a_label: "A #1",
                    b_label: "B #2",
                },
            ],
            selectedSpliceId: 5,
        });

        expect(error).not.toHaveBeenCalled();
        error.mockRestore();
    });
});

/**
 * Regresi klik garis kabel:
 *  - garis kabel sempat digambar di kanvas `lineRenderer` (pane overlayPane, z 400) sementara
 *    titik mode-ribuan memakai kanvas `kvDots` (z 450) yang menutupi seluruh peta → klik garis
 *    "tembus" ke peta dan kartu kabel tak pernah terbuka;
 *  - posisi kartu juga tak dikirim saat `selectedCableId` berubah, jadi walau klik terdeteksi
 *    kartunya tetap tak dirender.
 */
describe("OnuMap — garis kabel bisa diklik", () => {
    const cable = {
        id: 42,
        code: "FEED-01",
        kind: "feeder",
        status: "active",
        geometry: [[111.0, -6.7], [111.01, -6.7]],
    };

    it("memakai kanvas interaktif yang sama dengan titik (pane kvDots)", () => {
        captured.canvases.length = 0;
        captured.polylines.length = 0;

        const wrapper = mount(OnuMap, { props: { ...baseProps, ftthCables: [cable] } });

        const dotsCanvas = captured.canvases.find((entry) => entry.options?.pane === "kvDots");
        expect(dotsCanvas).toBeTruthy();

        const line = captured.polylines.find((entry) => entry.options?.weight > 3);
        expect(line, "garis kabel feeder harus digambar").toBeTruthy();
        expect(line.options.renderer).toBe(dotsCanvas.renderer);

        wrapper.unmount();
    });

    it("mengirim posisi kartu (cable-position) saat kabel dipilih", async () => {
        const wrapper = mount(OnuMap, { props: { ...baseProps, ftthCables: [cable] } });

        await wrapper.setProps({ selectedCableId: 42 });
        await nextTick();

        const events = wrapper.emitted("cable-position");
        expect(events.at(-1)[0]).toEqual({ id: 42, x: 10, y: 10 });

        wrapper.unmount();
    });
});
