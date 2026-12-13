<?php

namespace Tests\Feature;

use App\Models\FtthNode;
use App\Models\FtthRecord;
use App\Models\SnmpOlt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FtthRecordWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_catatan_tanpa_olt_terpisah_di_api_peta_dan_web(): void
    {
        $pusat = User::factory()->create(['role' => 'admin']);
        $mitra = User::factory()->create(['role' => 'partner']);
        $mitraLain = User::factory()->create(['role' => 'partner']);
        $operator = User::factory()->create(['role' => 'operator']);
        $buat = fn ($user, $judul) => FtthRecord::create([
            'user_id' => $user->id, 'author_name' => 'Teknisi', 'title' => $judul,
            'category' => 'sambungan', 'latitude' => -6.7, 'longitude' => 110.1,
        ]);
        $catatanPusat = $buat($pusat, 'Pusat');
        $buat($mitra, 'Mitra');
        $buat($operator, 'Operator Pusat');
        $buat($mitraLain, 'Mitra lain');

        $this->actingAs($mitra, 'sanctum')->getJson('/api/v1/ftth-records')
            ->assertOk()->assertJsonCount(1, 'data')->assertDontSee('Pusat')->assertDontSee('Mitra lain');
        $this->getJson('/api/v1/map')
            ->assertOk()->assertJsonCount(1, 'data.ftth_records')->assertDontSee('Pusat')->assertDontSee('Mitra lain');
        $this->getJson('/api/v1/ftth-records/'.$catatanPusat->id)->assertNotFound();
        $this->getJson('/api/v1/ftth-records/'.$catatanPusat->id.'/photo')->assertNotFound();
        $this->putJson('/api/v1/ftth-records/'.$catatanPusat->id, ['title' => 'ubah'])->assertNotFound();
        $this->deleteJson('/api/v1/ftth-records/'.$catatanPusat->id)->assertNotFound();
        $this->actingAs($operator, 'sanctum')->getJson('/api/v1/ftth-records')
            ->assertOk()->assertJsonCount(2, 'data')->assertDontSee('Mitra lain');
        $this->actingAs($pusat)->get(route('ftth-records.index'))->assertOk()->assertSee('Pusat')->assertDontSee('Mitra lain');
        $this->actingAs($pusat, 'sanctum')->getJson('/api/v1/ftth-records')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_relasi_olt_dan_node_tidak_boleh_melewati_workspace(): void
    {
        $pusat = User::factory()->create(['role' => 'admin']);
        $mitra = User::factory()->create(['role' => 'partner']);
        $olt = SnmpOlt::create([
            'name' => 'OLT Uji', 'vendor' => 'ZTE C320', 'ip' => '192.0.2.1',
            'snmp_port' => 161, 'snmp_read_community' => 'public', 'snmp_version' => 'v2c', 'cli_transport' => 'telnet',
        ]);
        $node = FtthNode::create(['type' => 'otb', 'name' => 'Node Pusat', 'is_demo' => false]);
        $pusatOlt = FtthRecord::create(['user_id' => $pusat->id, 'author_name' => 'Teknisi', 'title' => 'OLT Pusat', 'category' => 'lainnya', 'snmp_olt_id' => $olt->id]);
        $pusatNode = FtthRecord::create(['user_id' => $pusat->id, 'author_name' => 'Teknisi', 'title' => 'Node Pusat', 'category' => 'lainnya', 'ftth_node_id' => $node->id]);
        $this->actingAs($mitra, 'sanctum')->getJson('/api/v1/ftth-records')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/ftth-records/'.$pusatOlt->id)->assertNotFound();
        $this->getJson('/api/v1/ftth-records/'.$pusatNode->id)->assertNotFound();
        $this->postJson('/api/v1/ftth-records', ['title' => 'Palsu', 'category' => 'lainnya', 'snmp_olt_id' => $olt->id])->assertNotFound();
        $this->postJson('/api/v1/ftth-records', ['title' => 'Palsu', 'category' => 'lainnya', 'odp_id' => $node->id])->assertNotFound();
    }
}
