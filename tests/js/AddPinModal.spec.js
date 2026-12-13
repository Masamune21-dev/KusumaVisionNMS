import { beforeEach, describe, expect, it, vi } from "vitest";
import { mount } from "@vue/test-utils";
import { reactive } from "vue";

// `post`/`put` dicatat supaya test bisa memeriksa URL rute & isi payload yang dikirim.
const posts = [];

vi.mock("@inertiajs/vue3", () => ({
    useForm: (data) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            clearErrors: vi.fn(),
            reset: vi.fn(),
        });
        form.transform = vi.fn((fn) => {
            form.__transform = fn;
            return form;
        });
        form.post = vi.fn((url, options) => {
            posts.push({ url, data: form.__transform ? form.__transform({ ...form }) : { ...form }, options });
        });

        return form;
    },
}));
vi.mock("vue-i18n", async (importOriginal) => ({
    ...(await importOriginal()),
    useI18n: () => ({ t: (key) => key }),
}));

import AddPinModal from "@/Components/Map/AddPinModal.vue";

const olts = [{ id: 1, name: "OLT-A" }];

const mountModal = async (props = {}) => {
    const wrapper = mount(AddPinModal, {
        props: {
            show: false,
            olts,
            onus: [
                { olt_id: 1, slot: 1, port: 2, onu_id: 5, interface: "gpon-onu_1/1/2:5", serial_number: "ZTEG5", online: true },
            ],
            nodes: [{ id: 9, name: "ODC-C1", type: "odc", type_label: "ODC" }],
            coords: { lat: -6.75, lng: 111.03 },
            ...props,
        },
        global: {
            mocks: {
                $t: (key) => key,
                route: (name) => `/__${name}`,
            },
            stubs: { teleport: true },
        },
        attachTo: document.body,
    });

    // Modal mengisi koordinat di watcher `show` — buka lewat setProps seperti pemakaian nyata.
    await wrapper.setProps({ show: true });

    return wrapper;
};

const clickType = async (wrapper, key) => {
    const button = wrapper.findAll("button").find((b) => b.text() === key);
    expect(button, `tombol jenis ${key}`).toBeTruthy();
    await button.trigger("click");
};

const setValue = async (wrapper, selector, value) => {
    await wrapper.find(selector).setValue(value);
};

beforeEach(() => {
    posts.length = 0;
    // Komponen memanggil helper global Ziggy `route(...)` di dalam <script setup>.
    globalThis.route = (name) => `/__${name}`;
    HTMLDialogElement.prototype.showModal = vi.fn();
    HTMLDialogElement.prototype.close = vi.fn();
});

describe("Modal Tambah Pin — jenis perangkat & penjaluran", () => {
    it("menawarkan ONU, ODP, OTB, ODC, dan Penjaluran", async () => {
        const wrapper = await mountModal();

        const labels = wrapper.findAll("button").map((b) => b.text());
        expect(labels).toEqual(expect.arrayContaining(["map.type_onu", "map.type_odp", "map.type_otb", "map.type_odc", "map.type_ftth"]));

        wrapper.unmount();
    });

    it("OTB boleh tanpa OLT: kirim ke otb.store dengan from_map", async () => {
        const wrapper = await mountModal();
        await clickType(wrapper, "map.type_otb");

        const inputs = wrapper.findAll("input");
        // Nama perangkat & kapasitas port adalah dua isian pertama setelah pilihan OLT/port.
        await wrapper.find('input[maxlength="128"]').setValue("OTB-BARU");
        await wrapper.find('input[type="number"][min="1"]').setValue("8");

        const save = wrapper.findAll("button").find((b) => b.text() === "map.save_otb");
        await save.trigger("click");

        expect(posts).toHaveLength(1);
        expect(posts[0].url).toBe("/__otb.store");
        expect(posts[0].data.name).toBe("OTB-BARU");
        // v-model pada <input type="number"> mengubah isian jadi angka; server menerima keduanya.
        expect(Number(posts[0].data.port_count)).toBe(8);
        expect(posts[0].data.from_map).toBe(true);
        expect(posts[0].data.snmp_olt_id).toBe("");
        expect(inputs.length).toBeGreaterThan(0);

        wrapper.unmount();
    });

    it("ODC wajib OLT + PON port sebelum bisa disimpan", async () => {
        const wrapper = await mountModal();
        await clickType(wrapper, "map.type_odc");

        await wrapper.find('input[maxlength="128"]').setValue("ODC-BARU");
        await wrapper.find('input[type="number"][min="1"]').setValue("8");

        let save = wrapper.findAll("button").find((b) => b.text() === "map.save_odc");
        expect(save.attributes("disabled")).toBeDefined();

        // Isi OLT lalu PON port.
        const selects = wrapper.findAll("select");
        await selects[0].setValue("1");
        await wrapper.vm.$nextTick();
        await wrapper.findAll("select")[1].setValue("1/2");

        save = wrapper.findAll("button").find((b) => b.text() === "map.save_odc");
        expect(save.attributes("disabled")).toBeUndefined();

        await save.trigger("click");
        expect(posts[0].url).toBe("/__odc.store");
        expect(posts[0].data.slot).toBe(1);
        expect(posts[0].data.port).toBe(2);
        expect(posts[0].data.from_map).toBe(true);

        wrapper.unmount();
    });

    it("Penjaluran mengirim judul, kategori, dan tautan perangkat", async () => {
        const wrapper = await mountModal();
        await clickType(wrapper, "map.type_ftth");

        await wrapper.find('input[maxlength="200"]').setValue("Tarik kabel feeder");
        await wrapper.find("select").setValue("sambungan");
        const nodeSelect = wrapper.findAll("select")[1];
        await nodeSelect.setValue("9");

        const save = wrapper.findAll("button").find((b) => b.text() === "map.save_ftth");
        await save.trigger("click");

        expect(posts[0].url).toBe("/__ftth-records.store");
        expect(posts[0].data.title).toBe("Tarik kabel feeder");
        expect(posts[0].data.category).toBe("sambungan");
        expect(posts[0].data.ftth_node_id).toBe(9);
        expect(posts[0].data.latitude).toBe("-6.7500000");
        expect(posts[0].data.from_map).toBe(true);

        wrapper.unmount();
    });

    it("peran tanpa izin tulis perangkat tidak melihat OTB/ODC", async () => {
        const wrapper = await mountModal({ canAddNode: false });

        const labels = wrapper.findAll("button").map((b) => b.text());
        expect(labels).not.toContain("map.type_otb");
        expect(labels).not.toContain("map.type_odc");
        expect(labels).toContain("map.type_ftth");

        wrapper.unmount();
    });
});
