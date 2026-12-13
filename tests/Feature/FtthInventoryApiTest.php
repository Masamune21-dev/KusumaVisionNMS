<?php

namespace Tests\Feature;

use App\Models\FtthCable;
use App\Models\FtthNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FtthInventoryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_daftar_dan_detail_membatasi_inventaris_ke_workspace_web(): void
    {
        $pusat = User::factory()->create(['role' => 'admin']);
        $mitra = User::factory()->create(['role' => 'partner']);
        $operator = User::factory()->create(['role' => 'operator']);
        $demo = User::factory()->create(['role' => 'demo']);

        foreach ([['odcs', 'odc'], ['otbs', 'otb']] as [$index, $type]) {
            $publik = FtthNode::create(['type' => $type, 'name' => 'Perangkat Uji Pusat']);
            $milikMitra = FtthNode::create(['type' => $type, 'name' => 'Perangkat Uji Cabang', 'owner_user_id' => $mitra->id]);
            $this->actingAs($pusat, 'sanctum')->getJson("/api/v1/ftth/$index")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $publik->id);
            $this->actingAs($mitra, 'sanctum')->getJson("/api/v1/ftth/$index")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $milikMitra->id);
            $this->getJson("/api/v1/ftth/nodes/{$milikMitra->id}")->assertOk()->assertJsonPath('data.node.id', $milikMitra->id);
            $this->getJson("/api/v1/ftth/nodes/{$publik->id}")->assertNotFound();
            $this->getJson("/api/v1/ftth/nodes/{$publik->id}/photo")->assertNotFound();
            $this->actingAs($operator, 'sanctum')->getJson("/api/v1/ftth/nodes/{$milikMitra->id}")->assertNotFound();
            $this->actingAs($demo, 'sanctum')->getJson("/api/v1/ftth/$index")->assertOk()->assertJsonCount(0, 'data');
        }

        $cableData = ['kind' => 'feeder', 'core_count' => 2, 'geometry' => [[111.01, -6.75], [111.02, -6.76]]];
        $pusatCable = FtthCable::create($cableData + ['code' => 'UJI-PUSAT']);
        $mitraCable = FtthCable::create($cableData + ['code' => 'UJI-CABANG', 'owner_user_id' => $mitra->id]);
        $this->actingAs($mitra, 'sanctum')->getJson('/api/v1/ftth/cables')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mitraCable->id);
        $this->getJson("/api/v1/ftth/cables/{$mitraCable->id}")->assertOk()->assertJsonCount(2, 'cores');
        $this->getJson("/api/v1/ftth/cables/{$pusatCable->id}")->assertNotFound();
    }
}
