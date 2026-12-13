<?php

namespace App\Services\Zte;

use App\Models\SnmpOlt;
use App\Services\Snmp\OltSnmpClient;
use App\Services\ZteCliProvisioningExecutor;
use App\Support\AuditLogger;
use App\Support\OltTargetGuard;
use App\Support\SmartOltSupport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class OltSystemNameService
{
    public function __construct(
        private readonly OltSnmpClient $snmp,
        private readonly ZteCliProvisioningExecutor $cli,
    ) {}

    public function update(SnmpOlt $olt, string $name): bool
    {
        if ($olt->cli_transport !== 'telnet' || ! $olt->cli_username || ! $olt->cli_password) {
            $this->fail($olt, $name, __('zte.sys_name_cli_required'));
        }

        $lock = Cache::lock('olt-system-name:'.$olt->id, 240);
        if (! $lock->get()) {
            $this->fail($olt, $name, __('zte.sys_name_busy'));
        }

        try {
            return $this->apply($olt, $name);
        } finally {
            $lock->release();
        }
    }

    private function apply(SnmpOlt $olt, string $name): bool
    {
        try {
            OltTargetGuard::assertAllowed($olt);
        } catch (RuntimeException $exception) {
            $this->fail($olt, $name, $exception->getMessage());
        }

        try {
            $description = $this->snmp->systemDescription($olt);
            $previous = $this->snmp->systemName($olt);
        } catch (RuntimeException) {
            $this->fail($olt, $name, __('zte.sys_name_snmp_unavailable'));
        }

        if (! SmartOltSupport::isC300OrC320((string) $description)) {
            $this->fail($olt, $name, __('zte.sys_name_model_unsupported'));
        }

        if ($previous === $name) {
            $this->updateSnapshot($olt, $name);

            return false;
        }

        try {
            $accepted = $this->cli->execute($olt, "configure terminal\nhostname {$name}\nend")['ok'];
        } catch (RuntimeException) {
            $accepted = false;
        }

        // Baca ulang meski sesi terputus. Perintah mungkin sudah diterapkan sebelum CLI terputus.
        try {
            $actual = $this->snmp->systemName($olt);
        } catch (RuntimeException) {
            $actual = null;
        }

        if ($accepted || $actual === $name) {
            SnmpOlt::markConfigChanged($olt->id);
        }

        if ($actual !== $name) {
            $this->fail($olt, $name, $accepted
                ? __('zte.sys_name_unverified')
                : __('zte.sys_name_cli_failed'), $previous);
        }

        $this->updateSnapshot($olt, $name);
        AuditLogger::log('olt.system_name_updated', $olt, [
            'previous' => $previous,
            'sys_name' => $name,
        ], "Mengubah sysName OLT {$olt->name} menjadi {$name}");

        return true;
    }

    private function updateSnapshot(SnmpOlt $olt, string $name): void
    {
        DB::transaction(function () use ($olt, $name): void {
            $current = SnmpOlt::query()->whereKey($olt->id)->lockForUpdate()->firstOrFail();
            $snapshot = $current->last_test_result ?? [];
            data_set($snapshot, 'system.sys_name', $name);
            $current->forceFill(['last_test_result' => $snapshot])->save();
        });
    }

    private function fail(SnmpOlt $olt, string $name, string $message, ?string $previous = null): never
    {
        AuditLogger::log('olt.system_name_update_failed', $olt, [
            'previous' => $previous,
            'sys_name' => $name,
            'error' => $message,
        ], "Gagal mengubah sysName OLT {$olt->name}");

        throw ValidationException::withMessages(['sys_name' => $message]);
    }
}
