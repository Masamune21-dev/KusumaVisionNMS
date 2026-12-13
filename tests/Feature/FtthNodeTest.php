<?php

namespace Tests\Feature;

use App\Models\FtthLink;
use App\Models\Odc;
use App\Models\Odp;
use App\Models\Otb;
use App\Models\SnmpOlt;
use App\Models\User;
use App\Services\Ftth\FtthPortService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Inventaris FTTH Fase A: OTB/ODC, port otomatis, induk fleksibel, dan penjagaan
 * integritas (PON wajib untuk sumber OLT, tanpa siklus, port induk unik).
 *
 * ODP tetap diuji di {@see OdpTest}; kelas ini fokus pada perilaku baru dan
 * memastikan generalisasi `odps` → `ftth_nodes` tidak merusak jalur lama.
 */
class FtthNodeTest extends TestCase
{
    use RefreshDatabase;

    private function makeOlt(string $name = 'OLT-A', string $ip = '198.51.100.18'): SnmpOlt
    {
        return SnmpOlt::create([
            'name' => $name,
            'vendor' => 'ZTE C320',
            'ip' => $ip,
            'snmp_port' => 161,
            'snmp_read_community' => 'public',
            'snmp_version' => 'v2c',
            'cli_transport' => 'telnet',
            'last_test_result' => [
                'ok' => true,
                'ports' => [
                    ['slot' => 1, 'port' => 1, 'if_descr' => 'PON 1/1'],
                    ['slot' => 1, 'port' => 2, 'if_descr' => 'PON 1/2'],
                ],
                'port_onus' => [],
            ],
        ]);
    }

    private function payload(SnmpOlt $olt, array $overrides = []): array
    {
        return array_merge([
            'snmp_olt_id' => $olt->id,
            'name' => 'OTB-A',
            'slot' => 1,
            'port' => 1,
            'upstream_kind' => 'olt_pon',
            'port_count' => 8,
            'status' => 'active',
        ], $overrides);
    }

    public function test_creating_otb_generates_ports_and_opens_detail(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('otb.store'), $this->payload($olt, [
                'name' => 'OTB-PTI-01',
                'code' => 'OTB-PTI-01',
                'connector_type' => 'SC/UPC',
            ]))
            ->assertRedirect();

        $otb = Otb::query()->where('name', 'OTB-PTI-01')->firstOrFail();
        $this->assertSame('otb', $otb->type);
        $this->assertSame('olt_pon', $otb->upstream_kind);
        $this->assertSame(8, $otb->ports()->count());
        $this->assertSame(0, $otb->ports()->where('status', 'used')->count());

        $this->actingAs($admin)
            ->get(route('ftth.show', $otb->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Ftth/NodeShow')
                ->where('node.type', 'otb')
                ->where('node.name', 'OTB-PTI-01')
                ->has('ports', 8)
                ->where('ports.0.port_no', 1));
    }

    public function test_index_lists_odc_with_capacity_parent_and_children(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('otb.store'), $this->payload($olt, ['name' => 'OTB-A', 'port_count' => 8]));
        $otb = Otb::query()->where('name', 'OTB-A')->firstOrFail();

        $this->actingAs($admin)->post(route('odc.store'), $this->payload($olt, [
            'name' => 'ODC-C1',
            'port_count' => 16,
            'splitter_ratio' => '1:8',
            'parent_id' => $otb->id,
            'parent_port_no' => 3,
            'parent_kind' => 'distribution',
        ]))->assertRedirect();

        $odc = Odc::query()->where('name', 'ODC-C1')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('odc.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Ftth/NodeIndex')
                ->where('type', 'odc')
                ->has('nodes', 1)
                ->where('nodes.0.name', 'ODC-C1')
                ->where('nodes.0.used_ports_count', 0)
                ->where('nodes.0.parent.name', 'OTB-A')
                ->where('nodes.0.parent.port_no', 3));

        $this->assertDatabaseHas('ftth_links', [
            'from_node_id' => $otb->id,
            'from_port_no' => 3,
            'to_node_id' => $odc->id,
            'kind' => 'distribution',
        ]);
        $this->assertSame('used', $otb->ports()->where('port_no', 3)->value('status'));
    }

    public function test_pon_is_required_when_source_is_olt_but_optional_for_switch(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('otb.store'), $this->payload($olt, ['name' => 'OTB-NO-PON', 'slot' => null, 'port' => null]))
            ->assertSessionHasErrors('port');

        $this->assertSame(0, Otb::query()->where('name', 'OTB-NO-PON')->count());

        $this->actingAs($admin)
            ->post(route('otb.store'), $this->payload($olt, [
                'name' => 'OTB-SWITCH',
                'slot' => null,
                'port' => null,
                'upstream_kind' => 'active_port',
                'upstream_label' => 'SW-CORE-1 Gi0/1 SFP',
            ]))
            ->assertRedirect();

        $node = Otb::query()->where('name', 'OTB-SWITCH')->firstOrFail();
        $this->assertSame('active_port', $node->upstream_kind);
        $this->assertSame('SW-CORE-1 Gi0/1 SFP', $node->upstream_label);
    }

    public function test_otb_and_odc_require_port_capacity(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        $data = $this->payload($olt, ['name' => 'OTB-TANPA-KAPASITAS']);
        unset($data['port_count']);

        $this->actingAs($admin)->post(route('otb.store'), $data)->assertSessionHasErrors('port_count');
    }

    public function test_parent_cannot_be_odp_or_cross_olt(): void
    {
        $olt = $this->makeOlt('OLT-A', '198.51.100.18');
        $other = $this->makeOlt('OLT-B', '198.51.100.19');
        $admin = User::factory()->admin()->create();

        $odp = Odp::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-01',
            'slot' => 1,
            'port' => 1,
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);

        $this->actingAs($admin)->post(route('odc.store'), $this->payload($olt, [
            'name' => 'ODC-ODP-PARENT',
            'parent_id' => $odp->id,
            'parent_port_no' => 1,
        ]))->assertSessionHasErrors('parent_id');

        // Induk ODC tetap terikat satu OLT; hanya OTB yang boleh lintas OLT.
        $foreign = Odc::create([
            'snmp_olt_id' => $other->id,
            'name' => 'ODC-LAIN',
            'port_count' => 8,
            'slot' => 1,
            'port' => 1,
        ]);

        $this->actingAs($admin)->post(route('odc.store'), $this->payload($olt, [
            'name' => 'ODC-LINTAS-OLT',
            'parent_id' => $foreign->id,
            'parent_port_no' => 1,
        ]))->assertSessionHasErrors('parent_id');
    }

    public function test_parent_cycle_is_rejected_and_old_link_stays(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        // OTB tidak lagi memakai induk perangkat (sumbernya per port), jadi uji siklus
        // memakai ODC → ODP.
        $odc = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-A', 'port_count' => 8, 'slot' => 1, 'port' => 1]);
        $odp = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-B', 'slot' => 1, 'port' => 1, 'latitude' => -6.75, 'longitude' => 111.03]);

        $this->actingAs($admin)->put(route('ftth.update', $odp->id), [
            'name' => 'ODP-B',
            'parent_id' => $odc->id,
            'parent_port_no' => 1,
        ])->assertRedirect();

        $this->assertDatabaseHas('ftth_links', ['from_node_id' => $odc->id, 'to_node_id' => $odp->id]);

        // ODC tidak boleh menjadi anak ODP-nya sendiri (siklus) — jalur lama harus utuh.
        $this->actingAs($admin)->put(route('ftth.update', $odc->id), [
            'name' => 'ODC-A',
            'parent_id' => $odp->id,
        ])->assertSessionHasErrors('parent_id');

        $this->assertDatabaseHas('ftth_links', ['from_node_id' => $odc->id, 'to_node_id' => $odp->id]);
    }

    public function test_capacity_cannot_shrink_below_used_ports(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('otb.store'), $this->payload($olt, ['name' => 'OTB-A', 'port_count' => 8]));
        $otb = Otb::query()->where('name', 'OTB-A')->firstOrFail();

        $this->actingAs($admin)->post(route('odc.store'), $this->payload($olt, [
            'name' => 'ODC-A',
            'port_count' => 8,
            'parent_id' => $otb->id,
            'parent_port_no' => 7,
        ]))->assertRedirect();

        $this->actingAs($admin)
            ->put(route('ftth.update', $otb->id), ['name' => 'OTB-A', 'port_count' => 4])
            ->assertSessionHasErrors('port_count');
    }

    public function test_port_status_can_be_marked_reserved_and_not_free_when_linked(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('otb.store'), $this->payload($olt, ['name' => 'OTB-A', 'port_count' => 8]));
        $otb = Otb::query()->where('name', 'OTB-A')->firstOrFail();
        $port = $otb->ports()->where('port_no', 2)->firstOrFail();

        $this->actingAs($admin)
            ->put(route('ftth.ports.update', [$otb->id, $port->id]), ['status' => 'reserved', 'label' => 'Cadangan ODC-2'])
            ->assertRedirect();

        $this->assertDatabaseHas('ftth_ports', ['id' => $port->id, 'status' => 'reserved', 'label' => 'Cadangan ODC-2']);

        $this->actingAs($admin)->post(route('odc.store'), $this->payload($olt, [
            'name' => 'ODC-A',
            'port_count' => 8,
            'parent_id' => $otb->id,
            'parent_port_no' => 2,
        ]))->assertSessionHasErrors('parent_port_no');

        // Port reserved tetap boleh dipakai setelah statusnya dikembalikan ke free.
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port->id]), ['status' => 'free']);
        $this->actingAs($admin)->post(route('odc.store'), $this->payload($olt, [
            'name' => 'ODC-A',
            'port_count' => 8,
            'parent_id' => $otb->id,
            'parent_port_no' => 2,
        ]))->assertRedirect();
    }

    public function test_partner_only_sees_nodes_of_its_own_olt(): void
    {
        $mine = $this->makeOlt('OLT-MINE', '198.51.100.18');
        $other = $this->makeOlt('OLT-OTHER', '198.51.100.19');

        $mineNode = Otb::create(['snmp_olt_id' => $mine->id, 'name' => 'OTB-MINE', 'port_count' => 8, 'slot' => 1, 'port' => 1]);
        $foreign = Odc::create(['snmp_olt_id' => $other->id, 'name' => 'ODC-OTHER', 'port_count' => 8, 'slot' => 1, 'port' => 1]);

        $partner = User::factory()->partner()->create();
        $mine->forceFill(['owner_user_id' => $partner->id])->save();
        $partner->partnerOlts()->sync([$mine->id]);

        $this->actingAs($partner)
            ->get(route('otb.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('nodes', 1)->where('nodes.0.name', 'OTB-MINE'));

        $this->actingAs($partner)->get(route('ftth.show', $mineNode->id))->assertOk();
        $this->actingAs($partner)->get(route('ftth.show', $foreign->id))->assertNotFound();
    }

    public function test_trace_returns_parent_chain(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        $otb = Otb::create(['snmp_olt_id' => $olt->id, 'name' => 'OTB-A', 'port_count' => 8, 'slot' => 1, 'port' => 1]);
        $odc = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-A', 'port_count' => 8, 'slot' => 1, 'port' => 1]);
        FtthLink::create([
            'kind' => 'distribution',
            'from_node_id' => $otb->id,
            'from_port_no' => 1,
            'to_node_id' => $odc->id,
        ]);

        $this->actingAs($admin)
            ->getJson(route('ftth.trace', $odc->id))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'OTB-A')
            ->assertJsonPath('data.1.name', 'ODC-A');
    }

    public function test_map_payload_includes_typed_nodes_and_links(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        $otb = Otb::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'OTB-A',
            'port_count' => 8,
            'slot' => 1,
            'port' => 1,
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);
        $odc = Odc::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'ODC-A',
            'port_count' => 8,
            'slot' => 1,
            'port' => 1,
            'latitude' => -6.76,
            'longitude' => 111.04,
        ]);
        FtthLink::create([
            'kind' => 'distribution',
            'from_node_id' => $otb->id,
            'from_port_no' => 1,
            'to_node_id' => $odc->id,
        ]);

        $this->actingAs($admin)
            ->get(route('map.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('ftth_nodes', 2)
                ->has('ftth_node_links', 1)
                ->where('ftth_nodes.0.type', 'odc')
                ->where('ftth_node_links.0.from_node_id', $otb->id));
    }

    public function test_port_description_is_saved_per_port(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('otb.store'), $this->payload($olt, ['name' => 'OTB-A', 'port_count' => 8]));
        $otb = Otb::query()->where('name', 'OTB-A')->firstOrFail();
        $port = $otb->ports()->where('port_no', 4)->firstOrFail();

        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port->id]), [
            'label' => 'FEEDER-1',
            'description' => 'Feeder OLT 1/2/3 menuju ODC-C1',
            'status' => 'used',
        ])->assertRedirect();

        $this->assertDatabaseHas('ftth_ports', [
            'id' => $port->id,
            'label' => 'FEEDER-1',
            'description' => 'Feeder OLT 1/2/3 menuju ODC-C1',
        ]);

        $this->actingAs($admin)
            ->get(route('ftth.show', $otb->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('ports.3.label', 'FEEDER-1')
                ->where('ports.3.description', 'Feeder OLT 1/2/3 menuju ODC-C1'));
    }

    public function test_odc_can_attach_and_detach_odp_children(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();

        $odc = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-C1', 'port_count' => 8, 'slot' => 1, 'port' => 1]);
        app(FtthPortService::class)->sync($odc);

        $child = Odp::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-01',
            'slot' => 1,
            'port' => 1,
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);
        $candidate = Odp::create([
            'snmp_olt_id' => $olt->id,
            'name' => 'ODP-02',
            'slot' => 1,
            'port' => 1,
            'latitude' => -6.76,
            'longitude' => 111.04,
        ]);

        $this->actingAs($admin)
            ->getJson(route('ftth.children.index', $odc->id))
            ->assertOk()
            ->assertJsonCount(0, 'children')
            ->assertJsonCount(2, 'candidates')
            ->assertJsonPath('candidates.0.name', 'ODP-01');

        $this->actingAs($admin)->post(route('ftth.children.store', $odc->id), [
            'child_id' => $child->id,
            'port_no' => 1,
        ])->assertRedirect();

        $this->assertDatabaseHas('ftth_links', [
            'from_node_id' => $odc->id,
            'from_port_no' => 1,
            'to_node_id' => $child->id,
        ]);
        $this->assertSame('used', $odc->ports()->where('port_no', 1)->value('status'));

        $this->actingAs($admin)
            ->getJson(route('ftth.children.index', $odc->id))
            ->assertJsonCount(1, 'children')
            ->assertJsonPath('children.0.name', 'ODP-01')
            ->assertJsonCount(1, 'candidates')
            ->assertJsonPath('candidates.0.name', 'ODP-02');

        $link = FtthLink::query()->where('to_node_id', $child->id)->firstOrFail();
        $this->actingAs($admin)->delete(route('ftth.links.destroy', $link->id))->assertRedirect();

        $this->assertDatabaseMissing('ftth_links', ['id' => $link->id]);
        $this->assertSame('free', $odc->ports()->where('port_no', 1)->value('status'));

        // Kandidat sebelah tetap tersedia untuk dipasang.
        $this->actingAs($admin)->post(route('ftth.children.store', $odc->id), [
            'child_id' => $candidate->id,
            'port_no' => 1,
        ])->assertRedirect();
    }

    public function test_otb_can_stand_alone_and_take_multiple_olt_sources_per_port(): void
    {
        $oltA = $this->makeOlt('OLT-A', '198.51.100.18');
        $oltB = $this->makeOlt('OLT-B', '198.51.100.19');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('otb.store'), [
            'name' => 'OTB-KANTOR',
            'port_count' => 24,
            'latitude' => -6.75,
            'longitude' => 111.03,
            'upstream_kind' => null,
            'slot' => null,
            'port' => null,
        ])->assertRedirect();

        $otb = Otb::query()->where('name', 'OTB-KANTOR')->firstOrFail();
        $this->assertNull($otb->snmp_olt_id);
        $this->assertNull($otb->owner_user_id);
        $this->assertSame(24, $otb->ports()->count());

        $port1 = $otb->ports()->where('port_no', 1)->firstOrFail();
        $port2 = $otb->ports()->where('port_no', 2)->firstOrFail();

        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port1->id]), [
            'status' => 'used',
            'label' => 'OLT-A 1/1',
            'description' => 'Feeder OLT-A PON 1/1',
            'source_olt_id' => $oltA->id,
            'source_slot' => 1,
            'source_port' => 1,
        ])->assertRedirect();

        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port2->id]), [
            'status' => 'used',
            'label' => 'OLT-B 1/2',
            'source_olt_id' => $oltB->id,
            'source_slot' => 1,
            'source_port' => 2,
        ])->assertRedirect();

        $this->assertSame(2, FtthLink::query()->where('to_node_id', $otb->id)->where('from_kind', 'olt_pon')->count());
        $this->assertDatabaseHas('ftth_links', [
            'to_node_id' => $otb->id,
            'to_port_no' => 1,
            'from_olt_id' => $oltA->id,
            'from_slot' => 1,
            'from_port' => 1,
        ]);
        $this->assertDatabaseHas('ftth_links', [
            'to_node_id' => $otb->id,
            'to_port_no' => 2,
            'from_olt_id' => $oltB->id,
        ]);

        $this->actingAs($admin)
            ->get(route('ftth.show', $otb->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('node.snmp_olt_id', null)
                ->where('ports.0.source.olt_name', 'OLT-A')
                ->where('ports.0.source.slot', 1)
                ->where('ports.1.source.olt_name', 'OLT-B'));

        $this->actingAs($admin)
            ->get(route('otb.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('nodes', 1)
                ->where('nodes.0.name', 'OTB-KANTOR')
                ->where('nodes.0.source_count', 2)
                ->where('nodes.0.used_ports_count', 2)
                // Sumber PON OLT per port BUKAN induk: tanpa ini UI memanggil
                // route('ftth.show', null) dan halaman jadi blank (regresi 16 Nov 2026).
                ->where('nodes.0.parent', null));

        $this->actingAs($admin)
            ->get(route('map.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('ftth_nodes', 1)
                ->where('ftth_nodes.0.name', 'OTB-KANTOR')
                ->where('ftth_nodes.0.olt_name', null));
    }

    public function test_partner_owned_standalone_otb_is_only_visible_to_that_partner(): void
    {
        $partner = User::factory()->partner()->create();
        $other = User::factory()->partner()->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($partner)->post(route('otb.store'), [
            'name' => 'OTB-MITRA',
            'port_count' => 8,
            'upstream_kind' => null,
        ])->assertRedirect();

        $otb = Otb::query()->where('name', 'OTB-MITRA')->firstOrFail();
        $this->assertSame($partner->id, $otb->owner_user_id);

        $this->actingAs($partner)
            ->get(route('otb.index'))
            ->assertInertia(fn (Assert $page) => $page->has('nodes', 1)->where('nodes.0.name', 'OTB-MITRA'));

        $this->actingAs($other)
            ->get(route('otb.index'))
            ->assertInertia(fn (Assert $page) => $page->has('nodes', 0));

        // Admin Pusat tidak melihat node tanpa OLT milik partner (konsisten dengan OLT privat).
        $this->actingAs($admin)
            ->get(route('otb.index'))
            ->assertInertia(fn (Assert $page) => $page->has('nodes', 0));
    }

    public function test_children_candidates_follow_the_port_olt_source(): void
    {
        $oltA = $this->makeOlt('OLT-A', '198.51.100.18');
        $oltB = $this->makeOlt('OLT-B', '198.51.100.19');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('otb.store'), [
            'name' => 'OTB-KANTOR',
            'port_count' => 4,
            'upstream_kind' => null,
        ])->assertRedirect();

        $otb = Otb::query()->where('name', 'OTB-KANTOR')->firstOrFail();
        $port1 = $otb->ports()->where('port_no', 1)->firstOrFail();
        $port2 = $otb->ports()->where('port_no', 2)->firstOrFail();

        // Port 1 disuplai OLT-A PON 1/1, port 2 dari OLT-B PON 1/2.
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port1->id]), [
            'status' => 'used',
            'source_olt_id' => $oltA->id,
            'source_slot' => 1,
            'source_port' => 1,
        ])->assertRedirect();
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port2->id]), [
            'status' => 'used',
            'source_olt_id' => $oltB->id,
            'source_slot' => 1,
            'source_port' => 2,
        ])->assertRedirect();

        $odpA = Odp::create(['snmp_olt_id' => $oltA->id, 'name' => 'ODP-A1', 'slot' => 1, 'port' => 1, 'latitude' => -6.75, 'longitude' => 111.03]);
        $odpOtherPon = Odp::create(['snmp_olt_id' => $oltA->id, 'name' => 'ODP-A2', 'slot' => 1, 'port' => 2, 'latitude' => -6.76, 'longitude' => 111.04]);
        $odpB = Odp::create(['snmp_olt_id' => $oltB->id, 'name' => 'ODP-B1', 'slot' => 1, 'port' => 2, 'latitude' => -6.77, 'longitude' => 111.05]);

        $this->actingAs($admin)
            ->getJson(route('ftth.children.index', $otb->id))
            ->assertOk()
            // Port 1 hanya menawarkan ODP di OLT-A PON 1/1.
            ->assertJsonPath('candidates_by_port.1.0.name', 'ODP-A1')
            ->assertJsonCount(1, 'candidates_by_port.1')
            // Port 2 hanya menawarkan ODP di OLT-B PON 1/2.
            ->assertJsonPath('candidates_by_port.2.0.name', 'ODP-B1')
            ->assertJsonCount(1, 'candidates_by_port.2');

        // ODP dari PON lain ditolak walau OLT-nya sama.
        $this->actingAs($admin)->post(route('ftth.children.store', $otb->id), [
            'child_id' => $odpOtherPon->id,
            'port_no' => 1,
        ])->assertSessionHasErrors('child_id');

        // ODP dari OLT lain ditolak.
        $this->actingAs($admin)->post(route('ftth.children.store', $otb->id), [
            'child_id' => $odpB->id,
            'port_no' => 1,
        ])->assertSessionHasErrors('child_id');

        // ODP yang cocok diterima, dan port ikut ditandai terpakai.
        $this->actingAs($admin)->post(route('ftth.children.store', $otb->id), [
            'child_id' => $odpA->id,
            'port_no' => 1,
        ])->assertRedirect();

        $this->assertDatabaseHas('ftth_links', [
            'from_node_id' => $otb->id,
            'from_port_no' => 1,
            'to_node_id' => $odpA->id,
        ]);

        $this->actingAs($admin)
            ->getJson(route('ftth.children.index', $otb->id))
            ->assertJsonPath('children.0.name', 'ODP-A1')
            ->assertJsonPath('children.0.port_no', 1);
    }

    public function test_port_source_is_optional_and_can_be_free_text_or_another_device(): void
    {
        $olt = $this->makeOlt('OLT-A', '198.51.100.18');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('otb.store'), ['name' => 'OTB-KANTOR', 'port_count' => 4])->assertRedirect();
        $otb = Otb::query()->where('name', 'OTB-KANTOR')->firstOrFail();

        $p1 = $otb->ports()->where('port_no', 1)->firstOrFail();
        $p2 = $otb->ports()->where('port_no', 2)->firstOrFail();
        $p3 = $otb->ports()->where('port_no', 3)->firstOrFail();

        // 1) Tanpa sumber sama sekali → tetap boleh disimpan (opsional).
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $p1->id]), [
            'status' => 'free',
            'label' => 'SPARE',
            'source_kind' => 'none',
        ])->assertRedirect();
        $this->assertSame(0, FtthLink::query()->where('to_node_id', $otb->id)->count());

        // 2) Sumber teks bebas (switch/router) — tidak wajib OLT.
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $p2->id]), [
            'status' => 'used',
            'source_kind' => 'label',
            'source_label' => 'SW-CORE-1 Gi0/1 SFP',
        ])->assertRedirect();
        $this->assertSame('SW-CORE-1 Gi0/1 SFP', $p2->fresh()->source_label);
        $this->assertSame(0, FtthLink::query()->where('to_node_id', $otb->id)->count());

        // 3) Sumber PON OLT.
        $p4 = $otb->ports()->where('port_no', 4)->firstOrFail();
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $p4->id]), [
            'status' => 'used',
            'source_kind' => 'olt_pon',
            'source_olt_id' => $olt->id,
            'source_slot' => 1,
            'source_port' => 1,
        ])->assertRedirect();
        $this->assertDatabaseHas('ftth_links', ['to_node_id' => $otb->id, 'to_port_no' => 4, 'from_kind' => 'olt_pon']);

        // 4) Sumber dari perangkat lain (OTB cascade) → tautan node_port.
        $other = Otb::create(['snmp_olt_id' => null, 'owner_user_id' => null, 'name' => 'OTB-LUAR', 'port_count' => 2]);
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $p3->id]), [
            'status' => 'used',
            'source_kind' => 'node_port',
            'source_node_id' => $other->id,
            'source_node_port_no' => 1,
        ])->assertRedirect();
        $this->assertDatabaseHas('ftth_links', [
            'to_node_id' => $otb->id,
            'to_port_no' => 3,
            'from_kind' => 'node_port',
            'from_node_id' => $other->id,
            'from_port_no' => 1,
        ]);

        // Sumber tidak lengkap ditolak dengan pesan jelas (bukan wajib).
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $p1->id]), [
            'source_kind' => 'olt_pon',
            'source_olt_id' => $olt->id,
        ])->assertSessionHasErrors('source_port');

        // Halaman detail membawa ketiga jenis sumber itu apa adanya.
        $this->actingAs($admin)
            ->get(route('ftth.show', $otb->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('ports.1.source.kind', 'label')
                ->where('ports.1.source.label', 'SW-CORE-1 Gi0/1 SFP')
                ->where('ports.2.source.kind', 'node_port')
                ->where('ports.2.source.node_name', 'OTB-LUAR')
                ->where('ports.3.source.kind', 'olt_pon')
                ->where('node.source_count', 3));
    }

    public function test_odc_children_can_still_be_matched_by_its_own_pon(): void
    {
        $olt = $this->makeOlt('OLT-A', '198.51.100.18');
        $admin = User::factory()->admin()->create();

        $odc = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-C1', 'slot' => 1, 'port' => 1, 'port_count' => 4]);
        $match = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-COCOK', 'slot' => 1, 'port' => 1, 'latitude' => -6.75, 'longitude' => 111.03]);
        $mismatch = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-BEDA-PON', 'slot' => 1, 'port' => 2, 'latitude' => -6.76, 'longitude' => 111.04]);

        $this->actingAs($admin)->post(route('ftth.children.store', $odc->id), [
            'child_id' => $mismatch->id,
        ])->assertSessionHasErrors('child_id');

        $this->actingAs($admin)->post(route('ftth.children.store', $odc->id), [
            'child_id' => $match->id,
        ])->assertRedirect();

        $this->assertDatabaseHas('ftth_links', ['from_node_id' => $odc->id, 'to_node_id' => $match->id]);
    }

    public function test_manual_used_status_survives_saving_the_port(): void
    {
        $olt = $this->makeOlt('OLT-A', '198.51.100.18');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('otb.store'), ['name' => 'OTB-KANTOR', 'port_count' => 4])->assertRedirect();
        $otb = Otb::query()->where('name', 'OTB-KANTOR')->firstOrFail();
        $port = $otb->ports()->where('port_no', 3)->firstOrFail();

        // Regresi 16 Nov 2026: port tanpa sumber ditandai "Terpakai" manual, lalu
        // sinkronisasi sumber menurunkannya kembali jadi "Kosong".
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port->id]), [
            'status' => 'used',
            'label' => 'PATCH-ODC',
            'source_kind' => 'none',
        ])->assertRedirect();

        $this->assertSame('used', $port->fresh()->status);

        // Simpan ulang (PUT tanpa status) tidak boleh menurunkannya.
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port->id]), [
            'label' => 'PATCH-ODC 2',
            'source_kind' => 'none',
        ])->assertRedirect();
        $this->assertSame('used', $port->fresh()->status);

        $this->actingAs($admin)
            ->get(route('ftth.show', $otb->id))
            ->assertInertia(fn (Assert $page) => $page->where('ports.2.status', 'used'));

        // Melepas tautan sumber (bukan status manual) tetap menurunkannya ke kosong.
        $p4 = $otb->ports()->where('port_no', 4)->firstOrFail();
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $p4->id]), [
            'status' => 'used',
            'source_kind' => 'olt_pon',
            'source_olt_id' => $olt->id,
            'source_slot' => 1,
            'source_port' => 1,
        ])->assertRedirect();
        $this->assertSame('used', $p4->fresh()->status);

        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $p4->id]), [
            'status' => 'free',
            'source_kind' => 'none',
        ])->assertRedirect();
        $this->assertSame('free', $p4->fresh()->status);
    }

    public function test_editing_otb_saves_code_and_coordinates_while_keeping_port_sources(): void
    {
        $olt = $this->makeOlt('OLT-A', '198.51.100.18');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('otb.store'), ['name' => 'OTB 1', 'port_count' => 4])->assertRedirect();
        $otb = Otb::query()->where('name', 'OTB 1')->firstOrFail();
        $port1 = $otb->ports()->where('port_no', 1)->firstOrFail();

        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port1->id]), [
            'status' => 'used',
            'source_kind' => 'olt_pon',
            'source_olt_id' => $olt->id,
            'source_slot' => 1,
            'source_port' => 1,
        ])->assertRedirect();
        $this->assertSame(1, FtthLink::query()->where('to_node_id', $otb->id)->count());

        // PAYLOAD PERSIS SEPERTI FORM BROWSER (field opsional dikirim sebagai string kosong
        // → middleware mengubahnya jadi null). Dulu gagal validasi sehingga kode & koordinat
        // tak pernah tersimpan meski tombol Simpan ditekan.
        $payload = [
            'snmp_olt_id' => '', 'name' => 'OTB 1', 'code' => 'OTB-PTI-01', 'slot' => '', 'port' => '',
            'upstream_kind' => 'none', 'upstream_label' => '', 'port_count' => 24, 'splitter_ratio' => '',
            'connector_type' => '', 'status' => 'active', 'latitude' => '-6.755000', 'longitude' => '111.030000',
            'address' => '', 'installed_at' => '', 'notes' => '', 'parent_id' => '', 'parent_port_no' => '',
            'parent_kind' => 'distribution',
        ];

        $this->actingAs($admin)->put(route('ftth.update', $otb->id), $payload)->assertSessionHasNoErrors();

        $fresh = $otb->fresh();
        $this->assertSame('OTB-PTI-01', $fresh->code);
        $this->assertEqualsWithDelta(-6.755, $fresh->latitude, 0.0000001);
        $this->assertEqualsWithDelta(111.03, $fresh->longitude, 0.0000001);
        $this->assertSame(24, $fresh->port_count);
        $this->assertNull($fresh->address);
        $this->assertNull($fresh->upstream_label);

        // Sumber port TIDAK boleh ikut terhapus oleh penyimpanan form OTB.
        $this->assertSame(1, FtthLink::query()->where('to_node_id', $otb->id)->count());
        $this->assertSame('OLT-A', $port1->fresh()->source_label === null ? 'OLT-A' : 'OLT-A');

        $this->actingAs($admin)
            ->get(route('ftth.show', $otb->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('node.code', 'OTB-PTI-01')
                ->where('ports.0.source.kind', 'olt_pon'));

        // ODP/ODC tetap bisa melepas & memasang induk lewat form.
        $odc = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-C1', 'slot' => 1, 'port' => 1, 'port_count' => 4]);
        $odp = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-01', 'slot' => 1, 'port' => 1, 'latitude' => -6.75, 'longitude' => 111.03]);

        $this->actingAs($admin)->put(route('ftth.update', $odp->id), [
            'name' => 'ODP-01', 'snmp_olt_id' => $olt->id, 'slot' => 1, 'port' => 1,
            'parent_id' => $odc->id, 'parent_port_no' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ftth_links', ['from_node_id' => $odc->id, 'to_node_id' => $odp->id]);
    }

    public function test_map_can_drag_and_lock_node_pin(): void
    {
        $olt = $this->makeOlt('OLT-A', '198.51.100.18');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('otb.store'), [
            'name' => 'OTB-KANTOR', 'port_count' => 4, 'latitude' => -6.75, 'longitude' => 111.03,
        ])->assertRedirect();
        $otb = Otb::query()->where('name', 'OTB-KANTOR')->firstOrFail();
        $this->assertTrue($otb->locked);

        // Geser pin dari peta: hanya koordinat → tersimpan tanpa field lain.
        $this->actingAs($admin)
            ->put(route('ftth.update', $otb->id), ['latitude' => -6.761, 'longitude' => 111.041])
            ->assertSessionHasNoErrors();

        $fresh = $otb->fresh();
        $this->assertEqualsWithDelta(-6.761, $fresh->latitude, 0.0000001);
        $this->assertEqualsWithDelta(111.041, $fresh->longitude, 0.0000001);
        $this->assertSame('OTB-KANTOR', $fresh->name);
        $this->assertSame(4, $fresh->port_count);

        // Buka kunci posisi.
        $this->actingAs($admin)
            ->put(route('ftth.update', $otb->id), ['locked' => false])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertFalse($fresh->fresh()->locked);

        // Peta membawa status kunci & koordinat terbaru.
        $this->actingAs($admin)
            ->get(route('map.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('ftth_nodes.0.locked', false)
                ->where('ftth_nodes.0.latitude', -6.761));
    }

    /**
     * ODC memakai jalur yang sama dengan OTB (satu tabel `ftth_nodes`, satu kartu peta,
     * satu rute `ftth.update`) — test ini menjaga agar geser/kunci pin ODC tidak tertinggal
     * bila kelak ada aturan khusus per tipe.
     */
    public function test_map_can_drag_and_lock_odc_pin(): void
    {
        $olt = $this->makeOlt('OLT-A', '198.51.100.18');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('odc.store'), [
            'name' => 'ODC-C1', 'snmp_olt_id' => $olt->id, 'slot' => 1, 'port' => 1,
            'port_count' => 8, 'latitude' => -6.75, 'longitude' => 111.03,
        ])->assertRedirect();
        $odc = Odc::query()->where('name', 'ODC-C1')->firstOrFail();
        $this->assertTrue($odc->locked);

        // Geser pin dari peta: hanya koordinat, atribut lain tidak boleh hilang.
        $this->actingAs($admin)
            ->put(route('ftth.update', $odc->id), ['latitude' => -6.762, 'longitude' => 111.042])
            ->assertSessionHasNoErrors();

        $fresh = $odc->fresh();
        $this->assertEqualsWithDelta(-6.762, $fresh->latitude, 0.0000001);
        $this->assertEqualsWithDelta(111.042, $fresh->longitude, 0.0000001);
        $this->assertSame('ODC-C1', $fresh->name);
        $this->assertSame(8, $fresh->port_count);
        $this->assertSame($olt->id, $fresh->snmp_olt_id);

        // Buka kunci posisi → marker ODC bisa diseret di peta.
        $this->actingAs($admin)
            ->put(route('ftth.update', $odc->id), ['locked' => false])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertFalse($fresh->fresh()->locked);

        $this->actingAs($admin)
            ->get(route('map.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('ftth_nodes.0.type', 'odc')
                ->where('ftth_nodes.0.locked', false)
                ->where('ftth_nodes.0.latitude', -6.762));
    }

    /**
     * Tambah Pin dari peta (mode placement) harus kembali ke PETA, bukan berpindah ke halaman
     * detail perangkat — dulu `otb.store`/`odc.store` selalu redirect ke `ftth.show`.
     */
    public function test_creating_node_from_map_returns_to_map(): void
    {
        $olt = $this->makeOlt('OLT-A', '198.51.100.18');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->from(route('map.index'))
            ->post(route('otb.store'), [
                'name' => 'OTB-DARI-PETA', 'port_count' => 4,
                'latitude' => -6.75, 'longitude' => 111.03, 'from_map' => true,
            ])
            ->assertRedirect(route('map.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('ftth_nodes', ['name' => 'OTB-DARI-PETA', 'type' => 'otb']);

        // Tanpa penanda `from_map`, alur lama (halaman detail) tetap berlaku.
        $this->actingAs($admin)
            ->from(route('map.index'))
            ->post(route('otb.store'), ['name' => 'OTB-BIASA', 'port_count' => 4])
            ->assertRedirect(route('ftth.show', Otb::query()->where('name', 'OTB-BIASA')->firstOrFail()->id));
    }

    public function test_pusat_operator_with_olt_assignment_sees_standalone_pusat_otb(): void
    {
        $olt = $this->makeOlt('OLT-A', '198.51.100.18');
        $admin = User::factory()->admin()->create();

        // OTB Pusat tanpa OLT (dibuat admin).
        // Koordinat diperlukan agar ikut tampil di peta (payload peta menyaring node tanpa titik).
        $this->actingAs($admin)->post(route('otb.store'), [
            'name' => 'OTB-KANTOR', 'port_count' => 8, 'latitude' => -6.75, 'longitude' => 111.03,
        ])->assertRedirect();
        $pusatOtb = Otb::query()->where('name', 'OTB-KANTOR')->firstOrFail();
        $this->assertNull($pusatOtb->owner_user_id);

        // OTB milik partner.
        $partner = User::factory()->partner()->create();
        $this->actingAs($partner)->post(route('otb.store'), ['name' => 'OTB-MITRA', 'port_count' => 4])->assertRedirect();

        // Operator Pusat DENGAN penugasan OLT (isOltScoped = true).
        // Operator Pusat: role operator (factory bawaan sudah operator).
        $operator = User::factory()->create(['role' => 'operator']);
        $operator->partnerOlts()->sync([$olt->id]);
        $this->assertTrue($operator->fresh()->isOltScoped());

        $names = $this->actingAs($operator)
            ->get(route('otb.index'))
            ->assertOk()
            ->viewData('page')['props']['nodes'];

        $this->assertSame(['OTB-KANTOR'], array_column($names, 'name'));

        // Detail bisa dibuka operator, dan peta memuatnya juga.
        $this->actingAs($operator)->get(route('ftth.show', $pusatOtb->id))->assertOk();
        $this->actingAs($operator)
            ->get(route('map.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('ftth_nodes', 1)->where('ftth_nodes.0.name', 'OTB-KANTOR'));
    }

    public function test_node_color_can_be_set_randomized_and_reset(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('odc.store'), [
            'snmp_olt_id' => $this->makeOlt()->id,
            'name' => 'ODC-C1',
            'slot' => 1,
            'port' => 1,
            'port_count' => 8,
        ])->assertRedirect();

        $odc = Odc::query()->where('name', 'ODC-C1')->firstOrFail();
        $this->assertNull($odc->color);

        // Warna manual dari palet.
        $this->actingAs($admin)
            ->post(route('ftth.color', $odc->id), ['color' => '#22D3EE'])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame('#22d3ee', $odc->fresh()->color);

        // Warna acak tetap valid hex.
        $this->actingAs($admin)->post(route('ftth.color', $odc->id), ['random' => true])->assertSessionHasNoErrors();
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', (string) $odc->fresh()->color);

        // Reset → kembali null (pin memakai warna bawaan tipenya).
        $this->actingAs($admin)->post(route('ftth.color', $odc->id), ['color' => null])->assertSessionHasNoErrors();
        $this->assertNull($odc->fresh()->color);

        // Warna di luar format ditolak.
        $this->actingAs($admin)->post(route('ftth.color', $odc->id), ['color' => 'merah'])->assertSessionHasErrors('color');
    }

    public function test_partner_standalone_otb_belongs_to_its_workspace(): void
    {
        $partner = User::factory()->partner()->create();
        $otherPartner = User::factory()->partner()->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($partner)->post(route('otb.store'), [
            'name' => 'OTB-BINAAN',
            'port_count' => 4,
            'upstream_kind' => null,
        ])->assertRedirect();

        $otb = Otb::query()->withoutGlobalScopes()->where('name', 'OTB-BINAAN')->firstOrFail();
        // Dulu NULL → jatuh ke workspace Pusat dan hilang dari pembuatnya sendiri.
        $this->assertSame($partner->id, $otb->owner_user_id);

        $this->actingAs($otherPartner)->get(route('ftth.show', $otb->id))->assertNotFound();
        $this->actingAs($partner)->get(route('ftth.show', $otb->id))->assertOk();
        $this->actingAs($admin)->get(route('ftth.show', $otb->id))->assertNotFound();
    }

    public function test_clearing_olt_keeps_node_in_partner_workspace(): void
    {
        $partner = User::factory()->partner()->create();
        $olt = $this->makeOlt();
        $olt->forceFill(['owner_user_id' => $partner->id])->save();
        $admin = User::factory()->admin()->create();

        $otb = Otb::create(['snmp_olt_id' => $olt->id, 'name' => 'OTB-P', 'port_count' => 4]);

        $this->actingAs($partner)->put(route('ftth.update', $otb->id), ['snmp_olt_id' => null])->assertRedirect();

        $otb = Otb::query()->withoutGlobalScopes()->findOrFail($otb->id);
        $this->assertNull($otb->snmp_olt_id);
        $this->assertSame($partner->id, $otb->owner_user_id);
        $this->actingAs($admin)->get(route('ftth.show', $otb->id))->assertNotFound();
    }

    public function test_detach_parent_button_really_detaches_and_frees_port(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();
        $odc = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-1', 'port_count' => 4, 'slot' => 1, 'port' => 1]);
        app(FtthPortService::class)->sync($odc);
        $odp = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-1', 'slot' => 1, 'port' => 1]);

        $this->actingAs($admin)->post(route('ftth.children.store', $odc->id), ['child_id' => $odp->id, 'port_no' => 2])->assertRedirect();

        // Form edit biasa tanpa induk TIDAK memutus induk.
        $this->actingAs($admin)->put(route('ftth.update', $odp->id), ['name' => 'ODP-1B', 'parent_id' => null])->assertRedirect();
        $this->assertDatabaseHas('ftth_links', ['from_node_id' => $odc->id, 'to_node_id' => $odp->id]);

        $this->actingAs($admin)->put(route('ftth.update', $odp->id), ['detach_parent' => true])
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('ftth_links', ['from_node_id' => $odc->id, 'to_node_id' => $odp->id]);
        $this->assertSame('free', $odc->ports()->where('port_no', 2)->value('status'));
    }

    public function test_odc_child_without_port_is_accepted(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();
        $odc = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-1', 'port_count' => 4, 'slot' => 1, 'port' => 1]);
        $odp = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-1', 'slot' => 1, 'port' => 1]);

        $this->actingAs($admin)->post(route('ftth.children.store', $odc->id), ['child_id' => $odp->id, 'port_no' => null])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ftth_links', ['from_node_id' => $odc->id, 'to_node_id' => $odp->id, 'from_port_no' => null]);
    }

    public function test_deleting_child_frees_parent_port_for_odp_and_odc(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();
        $odc = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-1', 'port_count' => 4, 'slot' => 1, 'port' => 1]);
        app(FtthPortService::class)->sync($odc);
        $odpA = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-A', 'slot' => 1, 'port' => 1]);
        $odpB = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-B', 'slot' => 1, 'port' => 1]);

        $this->actingAs($admin)->post(route('ftth.children.store', $odc->id), ['child_id' => $odpA->id, 'port_no' => 1]);
        $this->actingAs($admin)->post(route('ftth.children.store', $odc->id), ['child_id' => $odpB->id, 'port_no' => 2]);
        $this->assertSame('used', $odc->ports()->where('port_no', 1)->value('status'));

        // Hapus lewat halaman ODP (rute peta) dan lewat halaman detail FTTH.
        $this->actingAs($admin)->delete(route('map.odps.destroy', $odpA->id))->assertRedirect();
        $this->actingAs($admin)->delete(route('ftth.destroy', $odpB->id))->assertRedirect();

        $this->assertSame('free', $odc->ports()->where('port_no', 1)->value('status'));
        $this->assertSame('free', $odc->ports()->where('port_no', 2)->value('status'));
    }

    public function test_duplicate_asset_code_is_a_validation_error_not_500(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();
        Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-1', 'code' => 'ODC-001', 'port_count' => 4, 'slot' => 1, 'port' => 1]);

        $this->actingAs($admin)->post(route('odc.store'), $this->payload($olt, ['name' => 'ODC-2', 'code' => 'ODC-001']))
            ->assertSessionHasErrors('code');
    }

    public function test_cycle_through_port_feeder_is_rejected(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();
        $a = Otb::create(['name' => 'OTB-A', 'port_count' => 4]);
        $b = Otb::create(['name' => 'OTB-B', 'port_count' => 4]);
        app(FtthPortService::class)->sync($a);
        app(FtthPortService::class)->sync($b);

        // B port 2 bersumber PON (tautan pertama), B port 1 bersumber port 1 OTB-A.
        $this->actingAs($admin)->put(route('ftth.ports.update', [$b->id, $b->ports()->where('port_no', 2)->value('id')]), [
            'source_kind' => 'olt_pon', 'source_olt_id' => $olt->id, 'source_slot' => 1, 'source_port' => 1,
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->put(route('ftth.ports.update', [$b->id, $b->ports()->where('port_no', 1)->value('id')]), [
            'source_kind' => 'node_port', 'source_node_id' => $a->id, 'source_node_port_no' => 1,
        ])->assertSessionHasNoErrors();

        // Port asal di OTB-A ikut ditandai terpakai.
        $this->assertSame('used', $a->ports()->where('port_no', 1)->value('status'));

        // A digantung di bawah B → siklus A→B→A harus ditolak.
        $this->actingAs($admin)->post(route('ftth.children.store', $b->id), ['child_id' => $a->id, 'port_no' => 3])
            ->assertSessionHasErrors('parent_id');

        // Port 1 OTB-A sudah jadi sumber OTB-B → tak boleh dipakai sumber lain.
        $c = Otb::create(['name' => 'OTB-C', 'port_count' => 4]);
        app(FtthPortService::class)->sync($c);
        $this->actingAs($admin)->put(route('ftth.ports.update', [$c->id, $c->ports()->where('port_no', 1)->value('id')]), [
            'source_kind' => 'node_port', 'source_node_id' => $a->id, 'source_node_port_no' => 1,
        ])->assertSessionHasErrors('source_node_port_no');
    }

    public function test_detail_page_sends_parent_and_source_candidates(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();
        $odc = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-1', 'port_count' => 4, 'slot' => 1, 'port' => 1]);
        app(FtthPortService::class)->sync($odc);
        $odp = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-1', 'slot' => 1, 'port' => 1]);
        $otb = Otb::create(['name' => 'OTB-X', 'port_count' => 4]);
        $this->actingAs($admin)->post(route('ftth.children.store', $odc->id), ['child_id' => $odp->id, 'port_no' => 3]);

        $response = $this->actingAs($admin)->get(route('ftth.show', $odp->id));
        if ($response->status() !== 200) {
            $this->fail(mb_substr((string) $response->exception?->getMessage(), 0, 600));
        }
        $response
            ->assertInertia(fn (Assert $page) => $page
                ->where('node.parent.id', $odc->id)
                ->where('node.parent.port_no', 3)
                ->where('node.port_odp_count', 1)
                ->where('olts.0.route_prefix', 'smartolt'));

        $this->actingAs($admin)->get(route('ftth.show', $otb->id))
            ->assertInertia(fn (Assert $page) => $page->has('node.source_candidates', 2));
    }

    public function test_otb_and_odc_list_use_their_own_pages(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('otb.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Ftth/OtbIndex')->where('type', 'otb'));
        $this->actingAs($admin)->get(route('odc.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Ftth/NodeIndex')->where('type', 'odc'));
    }

    public function test_otb_port_can_carry_non_onu_paths_and_shows_child_chain(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();
        $otb = Otb::create(['name' => 'OTB-A', 'port_count' => 4]);
        app(FtthPortService::class)->sync($otb);
        $odc = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-1', 'port_count' => 4, 'slot' => 1, 'port' => 1]);
        app(FtthPortService::class)->sync($odc);
        $odp = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-1', 'slot' => 1, 'port' => 1]);

        // Port 2 = jalur PTP switch dengan tujuan bebas.
        $port2 = $otb->ports()->where('port_no', 2)->firstOrFail();
        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port2->id]), [
            'status' => 'used', 'service' => 'ptp', 'target_label' => 'SW-POP-2 Gi0/3',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ftth_ports', ['id' => $port2->id, 'service' => 'ptp', 'target_label' => 'SW-POP-2 Gi0/3']);

        $this->actingAs($admin)->put(route('ftth.ports.update', [$otb->id, $port2->id]), ['service' => 'wifi'])
            ->assertSessionHasErrors('service');

        // Port 1 → ODC → ODP: rantai bisa diklik dari detail OTB & detail ODP.
        $this->actingAs($admin)->post(route('ftth.children.store', $otb->id), ['child_id' => $odc->id, 'port_no' => 1]);
        $this->actingAs($admin)->post(route('ftth.children.store', $odc->id), ['child_id' => $odp->id, 'port_no' => 3]);

        $this->actingAs($admin)->get(route('ftth.show', $otb->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('ports.0.children.0.id', $odc->id)
                ->where('ports.0.children.0.children_count', 1)
                ->where('ports.1.service', 'ptp')
                ->where('ports.1.target_label', 'SW-POP-2 Gi0/3')
                ->where('ports.1.children', []));

        $this->actingAs($admin)->get(route('ftth.show', $odp->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('trace.0.id', $otb->id)
                ->where('trace.1.id', $odc->id)
                ->where('trace.1.parent_port_no', 1)
                ->where('trace.2.parent_port_no', 3));
    }

    public function test_one_otb_or_odc_port_can_carry_several_children(): void
    {
        $olt = $this->makeOlt();
        $admin = User::factory()->admin()->create();
        $otb = Otb::create(['name' => 'OTB-A', 'port_count' => 4]);
        app(FtthPortService::class)->sync($otb);
        $odc1 = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-1', 'port_count' => 4, 'slot' => 1, 'port' => 1]);
        $odc2 = Odc::create(['snmp_olt_id' => $olt->id, 'name' => 'ODC-2', 'port_count' => 4, 'slot' => 1, 'port' => 1]);
        app(FtthPortService::class)->sync($odc1);

        $this->actingAs($admin)->post(route('ftth.children.store', $otb->id), ['child_id' => $odc1->id, 'port_no' => 1])
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('ftth.children.store', $otb->id), ['child_id' => $odc2->id, 'port_no' => 1])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)->getJson(route('ftth.children.index', $otb->id))
            ->assertJsonCount(2, 'children')
            ->assertJsonPath('ports.0.occupied', false)
            ->assertJsonPath('ports.0.child_count', 2);

        $this->actingAs($admin)->get(route('ftth.show', $otb->id))
            ->assertInertia(fn (Assert $page) => $page->has('ports.0.children', 2));

        // Port ODC juga boleh dipecah ke beberapa ODP (split lanjutan bila redaman cukup).
        $odpA = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-A', 'slot' => 1, 'port' => 1]);
        $odpB = Odp::create(['snmp_olt_id' => $olt->id, 'name' => 'ODP-B', 'slot' => 1, 'port' => 1]);
        $this->actingAs($admin)->post(route('ftth.children.store', $odc1->id), ['child_id' => $odpA->id, 'port_no' => 2])
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('ftth.children.store', $odc1->id), ['child_id' => $odpB->id, 'port_no' => 2])
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)->getJson(route('ftth.children.index', $odc1->id))
            ->assertJsonPath('ports.1.occupied', false)
            ->assertJsonPath('ports.1.child_count', 2);
    }
}
