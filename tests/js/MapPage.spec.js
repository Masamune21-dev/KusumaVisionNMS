import { beforeEach, describe, expect, it, vi } from "vitest";
import { flushPromises, mount } from "@vue/test-utils";
import { nextTick } from "vue";

vi.mock("@inertiajs/vue3", () => ({
    Head: { template: "<div />" },
    Link: { props: ["href"], template: "<a :href=\"href\"><slot /></a>" },
    router: { put: vi.fn(), post: vi.fn(), delete: vi.fn(), reload: vi.fn(), get: vi.fn() },
    usePage: () => ({ props: { flash: {} } }),
    useForm: (data) => ({
        ...data,
        errors: {},
        processing: false,
        reset: vi.fn(),
        clearErrors: vi.fn(),
        transform: vi.fn(),
        put: vi.fn(),
        post: vi.fn(),
    }),
}));
vi.mock("vue-i18n", async (importOriginal) => ({
    ...(await importOriginal()),
    useI18n: () => ({ t: (key) => key, locale: { value: "id" } }),
}));
vi.mock("@/Layouts/AuthenticatedLayout.vue", () => ({ default: { template: "<main><slot name=\"header\" /><slot /></main>" } }));

// Leaflet diganti komponen ringan yang hanya merekam prop yang diterimanya, sehingga
// saringan peta bisa diuji tanpa membuat peta sungguhan.
vi.mock("@/Components/Map/OnuMap.vue", () => ({
    // `__esModule` wajib: halaman memuat peta lewat defineAsyncComponent(import(...)),
    // dan Vue hanya melepas `.default` bila penanda modul ini ada.
    __esModule: true,
    default: {
        name: "OnuMapStub",
        props: [
            "pins", "odps", "ftthRecords", "ftthNodes", "ftthNodeLinks", "center", "addMode",
            "selectedId", "selectedOdpId", "selectedFtthId", "selectedNodeId", "draft",
        ],
        template: '<div class="onu-map-stub" />',
    },
}));

import MapPage from "@/Pages/Map/Index.vue";

const olts = [
    { id: 1, name: "OLT-A", ip: "198.51.100.10" },
    { id: 2, name: "OLT-B", ip: "198.51.100.11" },
];

const pins = [
    { id: 1, snmp_olt_id: 1, customer_name: "PELANGGAN A", interface: "gpon-onu_1/1/1:1", online: true, has_live: true, latitude: -6.75, longitude: 111.03, locked: true },
    { id: 2, snmp_olt_id: 1, customer_name: "PELANGGAN B", interface: "gpon-onu_1/1/1:2", online: false, has_live: true, latitude: -6.751, longitude: 111.031, locked: true },
    { id: 3, snmp_olt_id: 2, customer_name: "PELANGGAN C", interface: "gpon-onu_1/1/2:1", online: false, has_live: true, latitude: -6.76, longitude: 111.04, locked: true },
];

const odps = [
    {
        id: 10,
        snmp_olt_id: 1,
        name: "ODP-SEHAT",
        latitude: -6.75,
        longitude: 111.03,
        locked: true,
        onus: [
            { snmp_olt_id: 1, slot: 1, port: 1, onu_id: 1, online: true, latitude: -6.75, longitude: 111.03 },
            { snmp_olt_id: 1, slot: 1, port: 1, onu_id: 2, online: false, latitude: -6.751, longitude: 111.031 },
        ],
    },
    {
        id: 11,
        snmp_olt_id: 2,
        name: "ODP-LAIN",
        latitude: -6.76,
        longitude: 111.04,
        locked: true,
        onus: [{ snmp_olt_id: 2, slot: 1, port: 2, onu_id: 1, online: false, latitude: -6.76, longitude: 111.04 }],
    },
];

const ftthNodes = [
    { id: 20, type: "otb", type_label: "OTB", snmp_olt_id: 1, name: "OTB-PTI-01", latitude: -6.75, longitude: 111.03, locked: true, used_ports_count: 2 },
    { id: 21, type: "odc", type_label: "ODC", snmp_olt_id: 1, name: "ODC-C1", latitude: -6.7505, longitude: 111.0305, locked: true, used_ports_count: 1 },
];

const ftthRecords = [
    { id: 30, title: "Tarik kabel feeder", category: "tarik_kabel", snmp_olt_id: 1, latitude: -6.75, longitude: 111.031, locked: true },
];

const baseProps = {
    pins,
    odps,
    ftth_records: ftthRecords,
    ftth_nodes: ftthNodes,
    ftth_node_links: [{ from_node_id: 20, to_node_id: 21 }],
    olts,
    onus: [],
    default_center: { lat: -6.75, lng: 111.03, zoom: 13 },
    odp_color_palette: [],
};

const mountPage = () => mount(MapPage, {
    props: baseProps,
    global: {
        mocks: {
            $t: (key, params) => (params ? `${key}:${JSON.stringify(params)}` : key),
            route: (name, params) => (params ? `/__${name}/${JSON.stringify(params)}` : `/__${name}`),
        },
        stubs: { teleport: true },
    },
    attachTo: document.body,
});

const mapStub = (wrapper) => wrapper.findComponent({ name: "OnuMapStub" });

const clickFilter = async (wrapper, key) => {
    const button = wrapper.findAll('button[role="tab"]').find((b) => b.text().includes(key));
    expect(button, `tombol saringan ${key}`).toBeTruthy();
    await button.trigger("click");
    await nextTick();
};

beforeEach(() => {
    globalThis.route = (name, params) => (params ? `/__${name}/${JSON.stringify(params)}` : `/__${name}`);
    // Map/Index memasang ResizeObserver di onMounted; jsdom belum menyediakannya.
    globalThis.ResizeObserver = class {
        observe() {}
        unobserve() {}
        disconnect() {}
    };
});

describe("Saringan Peta ONU", () => {
    it("bawaan menampilkan seluruh pin, ODP, perangkat, dan catatan penjaluran", async () => {
        const wrapper = mountPage();
        await flushPromises();

        const map = mapStub(wrapper);
        expect(map.props("pins")).toHaveLength(3);
        expect(map.props("odps")).toHaveLength(2);
        expect(map.props("ftthNodes")).toHaveLength(2);
        expect(map.props("ftthRecords")).toHaveLength(1);

        wrapper.unmount();
    });

    it("saringan Gangguan hanya menyisakan ONU offline dan ODP yang memilikinya", async () => {
        const wrapper = mountPage();
        await flushPromises();

        await clickFilter(wrapper, "map.filter_problems");

        const map = mapStub(wrapper);
        expect(map.props("pins").map((p) => p.id)).toEqual([2, 3]);
        expect(map.props("odps").map((o) => o.id)).toEqual([10, 11]);
        // Perangkat OTB/ODC dan catatan penjaluran tidak termasuk saringan gangguan.
        expect(map.props("ftthNodes")).toHaveLength(0);
        expect(map.props("ftthRecords")).toHaveLength(0);

        wrapper.unmount();
    });

    it("saringan ODP / ONU / OTB / ODC / Penjaluran menampilkan satu jenis titik saja", async () => {
        const wrapper = mountPage();
        await flushPromises();

        await clickFilter(wrapper, "map.filter_odp");
        expect(mapStub(wrapper).props("pins")).toHaveLength(0);
        expect(mapStub(wrapper).props("odps")).toHaveLength(2);
        expect(mapStub(wrapper).props("ftthNodes")).toHaveLength(0);

        await clickFilter(wrapper, "map.filter_onu");
        expect(mapStub(wrapper).props("pins")).toHaveLength(3);
        expect(mapStub(wrapper).props("odps")).toHaveLength(0);

        // OTB dan ODC berbagi payload `ftth_nodes` — saringan memisahkannya per tipe.
        await clickFilter(wrapper, "map.filter_otb");
        expect(mapStub(wrapper).props("ftthNodes").map((n) => n.type)).toEqual(["otb"]);
        expect(mapStub(wrapper).props("pins")).toHaveLength(0);

        await clickFilter(wrapper, "map.filter_odc");
        expect(mapStub(wrapper).props("ftthNodes").map((n) => n.type)).toEqual(["odc"]);

        await clickFilter(wrapper, "map.filter_ftth");
        expect(mapStub(wrapper).props("ftthRecords")).toHaveLength(1);
        expect(mapStub(wrapper).props("ftthNodes")).toHaveLength(0);

        wrapper.unmount();
    });

    it("urutan tombol saringan: Semua, Gangguan, OTB, ODC, ODP, ONU, Penjaluran", async () => {
        const wrapper = mountPage();
        await flushPromises();

        // Label tombol diikuti angka jumlah titik (mis. "map.filter_otb1") — ambil labelnya saja.
        const keys = wrapper.findAll('button[role="tab"]').map((b) => b.text().replace(/\d+$/, ""));

        expect(keys).toEqual([
            "map.filter_all",
            "map.filter_problems",
            "map.filter_otb",
            "map.filter_odc",
            "map.filter_odp",
            "map.filter_onu",
            "map.filter_cable",
            "map.filter_ftth",
        ]);

        wrapper.unmount();
    });

    it("saringan OLT membatasi titik, dan OTB tanpa OLT tetap tampil", async () => {
        const wrapper = mount(MapPage, {
            props: {
                ...baseProps,
                // OTB berdiri sendiri (tanpa OLT) tidak boleh hilang saat OLT disaring.
                ftth_nodes: [...ftthNodes, { id: 22, type: "otb", type_label: "OTB", snmp_olt_id: null, name: "OTB-PUSAT", latitude: -6.7, longitude: 111.0, locked: true }],
            },
            global: {
                mocks: {
                    $t: (key, params) => (params ? `${key}:${JSON.stringify(params)}` : key),
                    route: (name, params) => (params ? `/__${name}/${JSON.stringify(params)}` : `/__${name}`),
                },
                stubs: { teleport: true },
            },
            attachTo: document.body,
        });
        await flushPromises();

        await wrapper.find('select[aria-label="map.filter_olt"]').setValue("2");
        await nextTick();

        expect(mapStub(wrapper).props("pins").map((p) => p.id)).toEqual([3]);
        expect(mapStub(wrapper).props("odps").map((o) => o.id)).toEqual([11]);
        expect(mapStub(wrapper).props("ftthNodes").map((n) => n.name)).toEqual(["OTB-PUSAT"]);

        wrapper.unmount();
    });

    it("saringan kosong menampilkan ajakan mengembalikan tampilan", async () => {
        const wrapper = mount(MapPage, {
            props: { ...baseProps, ftth_nodes: [], ftth_records: [] },
            global: {
                mocks: {
                    $t: (key, params) => (params ? `${key}:${JSON.stringify(params)}` : key),
                    route: (name, params) => (params ? `/__${name}/${JSON.stringify(params)}` : `/__${name}`),
                },
                stubs: { teleport: true },
            },
            attachTo: document.body,
        });
        await flushPromises();

        await clickFilter(wrapper, "map.filter_otb");

        expect(wrapper.text()).toContain("map.filter_empty");
        expect(wrapper.text()).toContain("map.filter_reset");

        wrapper.unmount();
    });
});
