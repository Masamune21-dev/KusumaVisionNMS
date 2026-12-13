import { describe, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";

/**
 * Uji asap halaman Kabel (`/kabel`).
 *
 * Latar belakang: halaman ini pernah tampil **blank putih** di produksi karena `watch()`
 * dipakai di `<script setup>` tetapi tidak diimpor dari `vue` — ReferenceError saat setup,
 * dan `npm run build` tidak bisa menangkapnya (nama itu dianggap variabel global). Test ini
 * memasang halaman sungguhan, jadi simbol yang lupa diimpor langsung gagal di sini.
 */

vi.mock("@inertiajs/vue3", () => ({
    Head: { template: "<div />" },
    Link: { props: ["href"], template: "<a :href=\"href\"><slot /></a>" },
    router: { visit: vi.fn(), reload: vi.fn(), delete: vi.fn(), put: vi.fn(), post: vi.fn(), get: vi.fn() },
    usePage: () => ({ props: { flash: {} } }),
    useForm: (data) => ({ ...data, errors: {}, processing: false, reset: vi.fn(), clearErrors: vi.fn() }),
}));

vi.mock("vue-i18n", async (importOriginal) => ({
    ...(await importOriginal()),
    useI18n: () => ({ t: (key) => key, locale: { value: "id" } }),
}));

vi.mock("@/Layouts/AuthenticatedLayout.vue", () => ({
    default: { template: "<main><slot name=\"header\" /><slot /></main>" },
}));

// Komponen berat (Leaflet/modal) diganti stub ringan — yang diuji adalah setup & render halaman.
vi.mock("@/Components/Map/CableModal.vue", () => ({ default: { props: ["show"], template: "<div />" } }));
vi.mock("@/Components/Map/CableTraceModal.vue", () => ({ default: { props: ["show"], template: "<div />" } }));
vi.mock("@/Components/Map/SpliceModal.vue", () => ({ default: { props: ["show"], template: "<div />" } }));
vi.mock("@/Components/Map/CableCoreGrid.vue", () => ({ default: { props: ["cores"], template: "<div class=\"core-grid-stub\" />" } }));

// `route()` disediakan global oleh Ziggy di aplikasi; di test cukup mengembalikan URL apa pun.
globalThis.route = (name, params) => `/r/${name}${params ? "/" + Object.values(params).join("/") : ""}`;
globalThis.axios = { get: vi.fn(() => Promise.resolve({ data: {} })), post: vi.fn(), put: vi.fn(), delete: vi.fn() };

import CablePage from "@/Pages/Cable/Index.vue";

const mountPage = (overrides = {}) => mount(CablePage, {
    props: { ...props, ...overrides },
    global: {
        mocks: {
            $t: (key, params) => (params ? `${key}:${JSON.stringify(params)}` : key),
            route: (name, params) => (params ? `/__${name}/${JSON.stringify(params)}` : `/__${name}`),
        },
        stubs: { teleport: true },
    },
});

const cables = [
    {
        id: 1,
        code: "FEED-01",
        name: "Feeder Uji A–B",
        kind: "feeder",
        kind_label: "Feeder",
        core_count: 12,
        used_cores: 2,
        fiber_type: "G.652D",
        status: "active",
        status_label: "Aktif",
        color: "#f59e0b",
        length_m: 1100,
        slack_percent: 5,
        notes: null,
        snmp_olt_id: 1,
        olt_name: "OLT-C320-UJI",
        from_node: "OTB-PTI-01",
        to_node: "ODC-C1",
        points: 3,
        geometry: [[111.0, -6.7], [111.01, -6.7], [111.01, -6.71]],
    },
];

const props = {
    cables,
    olts: [{ id: 1, name: "OLT-C320-UJI" }],
    kinds: [{ value: "feeder", label: "Feeder" }],
    statuses: [{ value: "active", label: "Aktif" }],
    fiber_palette: [{ key: "blue", hex: "#2563eb", core: 1 }],
    nodes: [{ id: 5, name: "ODC-C1", type: "odc", type_label: "ODC", code: null, port_count: 8 }],
    splice_kinds: [{ value: "splice", label: "Sambungan" }],
    can_edit: true,
};

describe("Halaman Kabel", () => {
    it("terpasang tanpa galat (tidak blank) dan menampilkan kabel", () => {
        const error = vi.spyOn(console, "error").mockImplementation(() => {});

        const wrapper = mountPage();

        expect(wrapper.exists()).toBe(true);
        expect(error).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain("FEED-01");
        expect(wrapper.text()).toContain("Feeder Uji A–B");

        error.mockRestore();
    });

    it("menampilkan keadaan kosong saat belum ada kabel", () => {
        const error = vi.spyOn(console, "error").mockImplementation(() => {});
        const wrapper = mountPage({ cables: [] });

        expect(error).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain("map.cables_empty_title");

        error.mockRestore();
    });
});
