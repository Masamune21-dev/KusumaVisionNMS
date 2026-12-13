<?php

namespace Tests\Feature;

use App\Models\FtthRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FtthRecordTest extends TestCase
{
    use RefreshDatabase;

    public function test_technician_can_list_and_create_ftth_record_via_web(): void
    {
        $user = User::factory()->create(['role' => 'operator', 'name' => 'Budi Teknisi']);

        $response = $this->actingAs($user)->get(route('ftth-records.index'));
        $response->assertOk();

        $post = $this->actingAs($user)->post(route('ftth-records.store'), [
            'title' => 'Tarik Dropcore ODP-01',
            'category' => 'tarik_kabel',
            'description' => 'Tarik kabel 150m ke tiang 3',
            'latitude' => -7.1234567,
            'longitude' => 110.1234567,
            'address' => 'Jl. Merpati No 10',
        ]);

        $post->assertRedirect(route('ftth-records.index'));

        $this->assertDatabaseHas('ftth_records', [
            'title' => 'Tarik Dropcore ODP-01',
            'category' => 'tarik_kabel',
            'author_name' => 'Budi Teknisi',
        ]);

        $record = FtthRecord::first();

        // Update via Web
        $update = $this->actingAs($user)->post(route('ftth-records.update', $record->id), [
            'title' => 'Tarik Dropcore ODP-01 Revisi',
            'category' => 'tarik_kabel',
            'description' => 'Tarik kabel 200m ke tiang 4',
            'latitude' => -7.1234567,
            'longitude' => 110.1234567,
            'address' => 'Jl. Merpati No 12',
        ]);
        $update->assertRedirect(route('ftth-records.index'));
        $this->assertDatabaseHas('ftth_records', [
            'id' => $record->id,
            'title' => 'Tarik Dropcore ODP-01 Revisi',
            'description' => 'Tarik kabel 200m ke tiang 4',
        ]);
    }

    public function test_api_v1_ftth_records_crud(): void
    {
        $user = User::factory()->create(['role' => 'operator', 'name' => 'Agus Lapangan']);
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson(route('api.ftth-records.store'), [
                'title' => 'Sambungan Joint Closure 24 Core',
                'category' => 'sambungan',
                'description' => 'Splicing core 1-6 merah biru',
                'latitude' => -7.5000000,
                'longitude' => 110.5000000,
                'address' => 'Depan gardu trafo',
            ]);

        $response->assertCreated();
        $recordId = $response->json('data.id');
        $this->assertNotNull($recordId);

        $get = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson(route('api.ftth-records.index'));

        $get->assertOk();
        $this->assertCount(1, $get->json('data'));
        $this->assertSame('Sambungan Joint Closure 24 Core', $get->json('data.0.title'));

        // Update via API
        $up = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson(route('api.ftth-records.update', $recordId), [
                'title' => 'Sambungan Joint Closure 48 Core',
                'category' => 'sambungan',
                'description' => 'Splicing core 1-12 merah biru',
            ]);
        $up->assertOk();
        $this->assertSame('Sambungan Joint Closure 48 Core', $up->json('data.title'));

        $del = $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson(route('api.ftth-records.destroy', $recordId));

        $del->assertOk();
        $this->assertDatabaseMissing('ftth_records', ['id' => $recordId]);
    }

    public function test_map_can_drag_and_lock_record_pin_with_partial_payload(): void
    {
        $user = User::factory()->create(['role' => 'operator']);

        $record = FtthRecord::create([
            'title' => 'Tarik Dropcore',
            'category' => 'tarik_kabel',
            'author_name' => $user->name,
            'user_id' => $user->id,
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);

        $this->assertTrue($record->fresh()->locked);

        // Buka kunci dari kartu peta (hanya `locked`, tanpa field lain).
        $this->actingAs($user)
            ->put(route('ftth-records.update', $record->id), ['locked' => false])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertFalse($record->fresh()->locked);
        $this->assertSame('Tarik Dropcore', $record->fresh()->title);

        // Geser pin: payload koordinat saja harus tersimpan (tanpa judul/kategori).
        $this->actingAs($user)
            ->put(route('ftth-records.update', $record->id), ['latitude' => -6.76, 'longitude' => 111.04])
            ->assertSessionHasNoErrors();

        $fresh = $record->fresh();
        $this->assertEqualsWithDelta(-6.76, $fresh->latitude, 0.0000001);
        $this->assertEqualsWithDelta(111.04, $fresh->longitude, 0.0000001);
        $this->assertSame('Tarik Dropcore', $fresh->title);
        $this->assertSame('tarik_kabel', $fresh->category);

        // Peta mengirim status kunci pada payload-nya.
        $this->actingAs($user)
            ->get(route('map.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('ftth_records.0.locked', false)
                ->where('ftth_records.0.latitude', -6.76));
    }

    /**
     * Catatan penjaluran yang dibuat dari Peta ONU (mode Tambah Pin) kembali ke peta,
     * bukan ke daftar catatan — supaya pin barunya langsung terlihat.
     */
    public function test_creating_record_from_map_returns_to_map(): void
    {
        $user = User::factory()->create(['role' => 'operator']);

        $this->actingAs($user)
            ->from(route('map.index'))
            ->post(route('ftth-records.store'), [
                'title' => 'Tarik feeder dari peta',
                'category' => 'tarik_kabel',
                'latitude' => -6.75,
                'longitude' => 111.03,
                'from_map' => true,
            ])
            ->assertRedirect(route('map.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('ftth_records', ['title' => 'Tarik feeder dari peta']);

        // Tanpa penanda, alur lama (daftar catatan) tetap berlaku.
        $this->actingAs($user)
            ->from(route('map.index'))
            ->post(route('ftth-records.store'), [
                'title' => 'Tarik feeder biasa',
                'category' => 'tarik_kabel',
            ])
            ->assertRedirect(route('ftth-records.index'));
    }

    public function test_api_can_drag_and_lock_record_pin(): void
    {
        $user = User::factory()->create(['role' => 'operator']);
        $record = FtthRecord::create([
            'title' => 'Catatan API',
            'category' => 'lainnya',
            'author_name' => $user->name,
            'user_id' => $user->id,
            'latitude' => -6.75,
            'longitude' => 111.03,
        ]);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/v1/ftth-records/{$record->id}", ['locked' => false, 'latitude' => -6.77, 'longitude' => 111.05])
            ->assertOk()
            ->assertJsonPath('data.locked', false);

        $fresh = $record->fresh();
        $this->assertFalse($fresh->locked);
        $this->assertEqualsWithDelta(-6.77, $fresh->latitude, 0.0000001);
        $this->assertSame('Catatan API', $fresh->title);
    }
}
