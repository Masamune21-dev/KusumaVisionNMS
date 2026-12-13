import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { flushPromises, mount } from "@vue/test-utils";
import { reactive } from "vue";

vi.mock("@inertiajs/vue3", () => ({
    Head: { template: "<div />" },
    Link: { props: ["href"], template: "<a :href=\"href\"><slot /></a>" },
    router: { post: vi.fn(), put: vi.fn(), delete: vi.fn(), reload: vi.fn() },
    usePage: () => ({ props: { flash: {} } }),
    useForm: (data) => reactive({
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
    useI18n: () => ({ t: (key) => key }),
}));
vi.mock("@/Layouts/AuthenticatedLayout.vue", () => ({ default: { template: "<main><slot name=\"header\" /><slot /></main>" } }));

import NodeShow from "@/Pages/Ftth/NodeShow.vue";
import PortEditorModal from "@/Components/Ftth/PortEditorModal.vue";
import NodeIndex from "@/Pages/Ftth/NodeIndex.vue";
import OtbIndex from "@/Pages/Ftth/OtbIndex.vue";

const node = {
    id: 4,
    type: "otb",
    type_label: "OTB",
    name: "OTB-PTI-01",
    code: "OTB-PTI-01",
    snmp_olt_id: 1,
    olt_name: "OLT-A",
    slot: 1,
    port: 2,
    port_label: "1/2",
    upstream_kind: "olt_pon",
    upstream_label: null,
    port_count: 8,
    ports_count: 8,
    used_ports_count: 3,
    splitter_ratio: null,
    connector_type: "SC/UPC",
    status: "active",
    status_label: "Aktif",
    latitude: -6.75,
    longitude: 111.03,
    address: null,
    color: null,
    photo_url: null,
    locked: true,
    notes: null,
    parent: { id: 9, name: "OTB-HULU", type_label: "OTB", port_no: 5 },
    children_count: 2,
    onu_total: 12,
};

const olts = [{ id: 1, name: "OLT-A", ports: [{ slot: 1, port: 2, label: "PON 1/2" }] }];

beforeEach(() => {
    globalThis.route = (name, params) => (params ? `/__${name}/${JSON.stringify(params)}` : `/__${name}`);
    HTMLDialogElement.prototype.showModal = vi.fn();
    HTMLDialogElement.prototype.close = vi.fn();
});
afterEach(() => {
    document.body.innerHTML = "";
});

describe("Halaman OTB/ODC", () => {
    // OTB punya halaman sendiri (tampilan lama); ODC mengikuti halaman ODP.
    const mountPage = (type = "otb") => mount(type === "otb" ? OtbIndex : NodeIndex, {
        props: {
            type,
            type_label: type.toUpperCase(),
            nodes: [node],
            olts,
            parent_candidates: [],
            port_presets: [8, 12, 16, 24, 48],
            splitter_ratios: ["1:8"],
            connector_types: ["SC/UPC"],
            upstream_kinds: [{ value: "olt_pon", label: "PON OLT" }],
            link_kinds: [{ value: "distribution", label: "Distribution" }],
        },
        global: {
            mocks: {
                $t: (key, params) => (params ? `${key}:${JSON.stringify(params)}` : key),
                route: (...args) => globalThis.route(...args),
            },
            stubs: { teleport: true },
        },
        attachTo: document.body,
    });

    it("OTB tetap memakai tabel lamanya: kapasitas, induk, dan jumlah ONU keturunan", () => {
        const wrapper = mountPage("otb");

        expect(wrapper.text()).toContain("OTB-PTI-01");
        expect(wrapper.text()).toContain("3/8");
        expect(wrapper.text()).toContain("OTB-HULU");
        expect(wrapper.text()).toContain("12");
        wrapper.unmount();
    });

    it("tabel ODC mengikuti halaman ODP: nama, OLT, port, jumlah ODP, jumlah ONU, koordinat", () => {
        const wrapper = mountPage("odc");
        const headers = wrapper.findAll(".kv-table-desktop th").map((th) => th.text());

        expect(headers).toEqual([
            'ftthnode.f_name_typed:{"type":"ODC"}',
            "odp.col_olt",
            "odp.col_port",
            "ftthnode.col_odp_count",
            "odp.col_onu_count",
            "odp.col_coords",
            "common.actions",
        ]);
        wrapper.unmount();
    });

    it("membuka form tambah saat tombol tambah ditekan", async () => {
        const wrapper = mountPage();

        await wrapper.findAll("button").find((b) => b.text().includes("ftthnode.add_otb")).trigger("click");
        await flushPromises();

        expect(wrapper.text()).toContain("ftthnode.form_title_create");
        wrapper.unmount();
    });
});

describe("Detail OTB", () => {
    const otb = {
        id: 5, type: "otb", type_label: "OTB", name: "OTB-PTI-01", status: "active", status_label: "Aktif",
        code: null, snmp_olt_id: null, source_count: 1, latitude: null, longitude: null, photo_url: null, notes: null,
    };
    const ports = [
        { id: 1, port_no: 1, label: null, description: null, status: "used", status_label: "Terpakai", service: null, target_label: null,
          source: { kind: "olt_pon", olt_id: 1, olt_name: "OLT-A", slot: 1, port: 2 },
          children: [
              { id: 9, link_id: 1, name: "ODC-01", type: "odc", type_label: "ODC", children_count: 3, onu_count: 40 },
              { id: 10, link_id: 2, name: "ODC-02", type: "odc", type_label: "ODC", children_count: 1, onu_count: 8 },
          ] },
        { id: 2, port_no: 2, label: null, description: null, status: "used", status_label: "Terpakai", service: "ptp", target_label: "SW-POP-2 Gi0/3", source: null, children: [] },
        { id: 3, port_no: 3, label: null, description: null, status: "free", status_label: "Kosong", service: null, target_label: null, source: null, children: [] },
    ];

    const mountShow = () => mount(NodeShow, {
        props: { node: otb, ports, olts, outbound: [], trace: [] },
        global: {
            mocks: {
                $t: (key, params) => (params ? `${key}:${JSON.stringify(params)}` : key),
                route: (...args) => globalThis.route(...args),
            },
            stubs: { teleport: true },
        },
        attachTo: document.body,
    });

    it("status port & jenis jalur dari kunci terjemahan, bukan teks Indonesia server", () => {
        const wrapper = mountShow();
        const table = wrapper.find(".kv-table-desktop").text();

        expect(table).toContain("ftthnode.port_status_free");
        expect(table).not.toContain("Kosong");
        // Port yang diteruskan ke ODC otomatis berjenis FTTH; port PTP menampilkan tujuan bebasnya.
        expect(table).toContain("ftthnode.service_ftth");
        expect(table).toContain("ftthnode.service_ptp");
        expect(table).toContain("SW-POP-2 Gi0/3");
        // Satu port OTB membawa dua ODC sekaligus.
        expect(table).toContain("ODC · ODC-01");
        expect(table).toContain("ODC · ODC-02");
        wrapper.unmount();
    });

    it("OTB hanya punya tab Port & Catatan", () => {
        const wrapper = mountShow();
        const tabs = wrapper.findAll('[role="tab"]').map((tab) => tab.text());

        expect(tabs).toEqual(["ftthnode.tab_ports", "ftthnode.tab_notes"]);
        wrapper.unmount();
    });
});

describe("Editor port", () => {
    const mountEditor = (port) => mount(PortEditorModal, {
        props: { show: false, node: { id: 5, type: "otb", name: "OTB-A" }, port },
        global: {
            mocks: { $t: (key) => key, route: (...args) => globalThis.route(...args) },
            stubs: { teleport: true, ChildNodePanel: { name: "ChildNodePanel", props: ["portNo", "node", "active"], template: "<div class='panel-stub' />" } },
        },
        attachTo: document.body,
    });

    it("jalur FTTH menampilkan panel ODC/ODP/ONU terkunci ke port itu, jalur lain isian tujuan", async () => {
        const port = { id: 2, port_no: 2, status: "used", service: "ptp", target_label: "SW-1", children: [], source: null };
        const wrapper = mountEditor(port);
        await wrapper.setProps({ show: true });

        expect(wrapper.find("#port-target").exists()).toBe(true);
        expect(wrapper.findComponent({ name: "ChildNodePanel" }).exists()).toBe(false);

        await wrapper.find("#port-service").setValue("ftth");

        expect(wrapper.find("#port-target").exists()).toBe(false);
        expect(wrapper.findComponent({ name: "ChildNodePanel" }).props("portNo")).toBe(2);
        wrapper.unmount();
    });
});
