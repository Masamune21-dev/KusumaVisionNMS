<?php

namespace Tests\Feature;

use App\Models\SnmpOlt;
use App\Models\User;
use App\Services\Snmp\OltSnmpClient;
use App\Services\ZteCliProvisioningExecutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OltSystemNameTest extends TestCase
{
    use RefreshDatabase;

    public static function supportedModels(): array
    {
        return [['C300'], ['C320']];
    }

    #[DataProvider('supportedModels')]
    public function test_updates_device_hostname_and_preserves_olt_name_and_inventory(string $model): void
    {
        $olt = $this->olt($model);
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('smartolt.detail', $olt))
            ->assertInertia(fn (Assert $page) => $page->component('SmartOlt/Detail')
                ->where('snapshot.system.sys_name', 'OLT-UJI-LAMA')
                ->where('olt.capabilities.supports_system_name_write', true)
                ->where('olt.connection_locked', false));

        $this->snmp($model, 'OLT-UJI.BARU');
        $this->mock(ZteCliProvisioningExecutor::class)
            ->shouldReceive('execute')->once()->withArgs(function (SnmpOlt $target, string $script) use ($olt): bool {
                // Simulasi polling mengisi inventori saat sesi CLI masih berjalan.
                $target->fresh()->forceFill(['last_test_result' => [
                    'system' => ['sys_name' => 'OLT-UJI-LAMA', 'sys_uptime' => '1234'],
                    'ports' => [['slot' => 1, 'port' => 2]],
                ]])->save();

                return $target->is($olt) && $script === "configure terminal\nhostname OLT-UJI.BARU\nend";
            })->andReturn(['ok' => true]);

        $this->put(route('smartolt.system-name.update', $olt), ['sys_name' => 'OLT-UJI.BARU'])
            ->assertRedirect(route('smartolt.detail', $olt))
            ->assertSessionHas('success');

        $olt->refresh();
        $this->assertSame('OLT Uji', $olt->name);
        $this->assertSame('OLT-UJI.BARU', data_get($olt->last_test_result, 'system.sys_name'));
        $this->assertSame('1234', data_get($olt->last_test_result, 'system.sys_uptime'));
        $this->assertSame(2, data_get($olt->last_test_result, 'ports.0.port'));
        $this->assertNotNull($olt->config_dirty_since);
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $olt->id, 'event' => 'olt.system_name_updated']);

        $this->get(route('smartolt.detail', $olt))
            ->assertInertia(fn (Assert $page) => $page->where('snapshot.system.sys_name', 'OLT-UJI.BARU'));
    }

    public function test_blocks_demo_and_unsupported_models_before_contacting_the_device(): void
    {
        $this->mock(OltSnmpClient::class)->shouldNotReceive('systemDescription');
        $this->mock(ZteCliProvisioningExecutor::class)->shouldNotReceive('execute');

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('smartolt.system-name.update', $this->olt('C600')), ['sys_name' => 'OLT-UJI-BARU'])
            ->assertForbidden();

        $this->actingAs(User::factory()->demo()->create())
            ->put(route('smartolt.system-name.update', $this->olt('C320', ['is_demo' => true, 'snmp_port' => 1161])), [
                'sys_name' => 'OLT-UJI-BARU',
            ])->assertForbidden();
    }

    public function test_rejects_cli_metacharacters_and_names_longer_than_32_characters(): void
    {
        $olt = $this->olt('C320');
        $this->mock(OltSnmpClient::class)->shouldNotReceive('systemDescription');
        $this->mock(ZteCliProvisioningExecutor::class)->shouldNotReceive('execute');
        $this->actingAs(User::factory()->admin()->create());

        foreach (["OLT-UJI\nwrite", 'OLT-UJI;write', str_repeat('Z', 33)] as $name) {
            $this->put(route('smartolt.system-name.update', $olt), ['sys_name' => $name])
                ->assertSessionHasErrors('sys_name');
        }
    }

    public function test_partner_can_only_edit_the_hostname_of_an_olt_they_own(): void
    {
        $partner = User::factory()->partner()->create();
        $assigned = $this->olt('C320');
        $owned = $this->olt('C320', ['ip' => '192.0.2.11']);
        $owned->forceFill(['owner_user_id' => $partner->id])->save();
        $partner->partnerOlts()->attach($assigned);
        config(['olt.target_guard.partner_cidrs' => ['192.0.2.0/24']]);

        $this->snmp('C320');
        $this->mock(ZteCliProvisioningExecutor::class)->shouldNotReceive('execute');
        $this->actingAs($partner)->get(route('smartolt.detail', $assigned))
            ->assertInertia(fn (Assert $page) => $page->where('olt.connection_locked', true));
        $this->put(route('smartolt.system-name.update', $assigned), ['sys_name' => 'OLT-UJI-LAMA'])
            ->assertForbidden();
        $this->put(route('smartolt.system-name.update', $owned), ['sys_name' => 'OLT-UJI-LAMA'])
            ->assertRedirect(route('smartolt.detail', $owned))
            ->assertSessionHas('success');
    }

    public function test_checks_the_target_address_before_contacting_the_device(): void
    {
        $olt = $this->olt('C320');
        config(['olt.target_guard.blocked_cidrs' => ['192.0.2.0/24']]);
        $this->mock(OltSnmpClient::class)->shouldNotReceive('systemDescription');
        $this->mock(ZteCliProvisioningExecutor::class)->shouldNotReceive('execute');

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('smartolt.system-name.update', $olt), ['sys_name' => 'OLT-UJI-BARU'])
            ->assertSessionHasErrors(['sys_name' => __('olt.target_not_allowed')]);
    }

    public function test_refuses_to_write_if_live_model_differs_from_the_configured_model(): void
    {
        $olt = $this->olt('C320');
        $this->snmp('C600');
        $this->mock(ZteCliProvisioningExecutor::class)->shouldNotReceive('execute');

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('smartolt.system-name.update', $olt), ['sys_name' => 'OLT-UJI-BARU'])
            ->assertSessionHasErrors(['sys_name' => __('zte.sys_name_model_unsupported')]);

        $this->assertNull($olt->fresh()->config_dirty_since);
    }

    public function test_leaves_cached_name_intact_when_cli_cannot_be_verified(): void
    {
        $olt = $this->olt('C320');
        $this->snmp('C320', 'OLT-UJI-LAMA');
        $this->mock(ZteCliProvisioningExecutor::class)
            ->shouldReceive('execute')->once()->andReturn(['ok' => true]);

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('smartolt.system-name.update', $olt), ['sys_name' => 'OLT-UJI-BARU'])
            ->assertSessionHasErrors(['sys_name' => __('zte.sys_name_unverified')]);

        $this->assertSame('OLT-UJI-LAMA', data_get($olt->fresh()->last_test_result, 'system.sys_name'));
        $this->assertNotNull($olt->fresh()->config_dirty_since);
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $olt->id, 'event' => 'olt.system_name_update_failed']);
    }

    public function test_skips_cli_when_the_device_already_uses_the_requested_name(): void
    {
        $olt = $this->olt('C320');
        $this->snmp('C320');
        $this->mock(ZteCliProvisioningExecutor::class)->shouldNotReceive('execute');

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('smartolt.system-name.update', $olt), ['sys_name' => 'OLT-UJI-LAMA'])
            ->assertSessionHas('success', __('zte.sys_name_unchanged', ['name' => 'OLT-UJI-LAMA']));

        $this->assertNull($olt->fresh()->config_dirty_since);
    }

    public function test_api_returns_verified_sys_name_to_authorized_staff(): void
    {
        $olt = $this->olt('C320');
        $this->snmp('C320', 'OLT-UJI-ANDROID');
        $this->mock(ZteCliProvisioningExecutor::class)->shouldReceive('execute')->once()->andReturn(['ok' => true]);

        $this->actingAs(User::factory()->admin()->create(), 'sanctum')
            ->getJson("/api/v1/olts/{$olt->id}")
            ->assertOk()
            ->assertJsonPath('data.can_write_system_name', true);
        $this->putJson("/api/v1/olts/{$olt->id}/system-name", ['sys_name' => 'OLT-UJI-ANDROID'])
            ->assertOk()
            ->assertJsonPath('data.sys_name', 'OLT-UJI-ANDROID')
            ->assertJsonPath('data.changed', true);
    }

    private function olt(string $model, array $attributes = []): SnmpOlt
    {
        return SnmpOlt::create([
            'name' => 'OLT Uji',
            'vendor' => "ZTE {$model}",
            'ip' => '192.0.2.10',
            'snmp_version' => 'v2c',
            'snmp_read_community' => 'uji-baca',
            'cli_transport' => 'telnet',
            'cli_username' => 'uji',
            'cli_password' => 'kata-sandi-uji',
            'last_test_result' => ['system' => ['sys_name' => 'OLT-UJI-LAMA']],
            ...$attributes,
        ]);
    }

    private function snmp(string $model, ?string $readback = null): void
    {
        $snmp = $this->mock(OltSnmpClient::class);
        $snmp->shouldReceive('systemDescription')->once()->andReturn("ZTE ZXA10 {$model}");
        $snmp->shouldReceive('systemName')->times($readback === null ? 1 : 2)
            ->andReturn('OLT-UJI-LAMA', $readback);
    }
}
