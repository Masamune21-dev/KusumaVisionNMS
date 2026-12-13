<?php

namespace App\Http\Controllers;

use App\Models\FtthCable;
use App\Models\FtthLink;
use App\Models\FtthNode;
use App\Models\FtthSplice;
use App\Models\SnmpOlt;
use App\Support\FiberColors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman daftar kabel FTTH (`/kabel`).
 *
 * Melengkapi peta: peta dipakai untuk MENGGAMBAR rute, halaman ini untuk MELIHAT datanya —
 * daftar kabel, panjang, isi core, dan perangkat mana yang dilayani. Semua data dibaca dari
 * model yang membawa `PartnerOltScope`, jadi partner hanya melihat kabelnya sendiri (termasuk
 * kabel tanpa OLT yang dimiliki workspace-nya).
 *
 * Penyaringan & paginasi dikerjakan di klien (payload kabel puluhan–ratusan baris, sama seperti
 * halaman ODP/OTB/ODC) supaya angka ringkasan bisa dihitung tanpa request tambahan.
 */
class FtthCableController extends Controller
{
    public function index(Request $request): Response|JsonResponse
    {
        // Hitung tautan per kabel tanpa memuat barisnya.
        $usedCores = FtthLink::query()
            ->whereNotNull('cable_id')
            ->whereNotNull('core_no')
            ->selectRaw('cable_id, count(*) as total')
            ->groupBy('cable_id')
            ->pluck('total', 'cable_id');

        $cables = FtthCable::query()
            ->with(['olt:id,name', 'fromNode:id,name,type', 'toNode:id,name,type'])
            ->orderBy('code')
            ->get()
            ->map(function (FtthCable $cable) use ($usedCores) {
                // Pemakaian core = sambungan topologi + penanda manual (booking/lapangan),
                // tanpa menghitung dua kali core yang sama. Lihat FtthCableService::cores().
                $linked = (int) ($usedCores[$cable->id] ?? 0);
                $marks = is_array($cable->core_marks) ? $cable->core_marks : [];
                $manual = collect($marks)
                    ->filter(fn ($mark) => is_array($mark) && in_array($mark['status'] ?? '', ['used', 'reserved'], true))
                    ->count();

                return [
                    'id' => $cable->id,
                    'code' => $cable->code,
                    'name' => $cable->name,
                    'kind' => $cable->kind,
                    'kind_label' => FtthCable::KINDS[$cable->kind] ?? $cable->kind,
                    'core_count' => $cable->core_count,
                    'used_cores' => $linked + $manual,
                    'fiber_type' => $cable->fiber_type,
                    'status' => $cable->status,
                    'status_label' => FtthCable::STATUSES[$cable->status] ?? $cable->status,
                    'color' => $cable->colorOrDefault(),
                    'length_m' => $cable->length_m,
                    'slack_percent' => $cable->slack_percent,
                    'notes' => $cable->notes,
                    'snmp_olt_id' => $cable->snmp_olt_id,
                    'olt_name' => $cable->olt?->name,
                    'from_node' => $cable->fromNode?->name,
                    'to_node' => $cable->toNode?->name,
                    'points' => is_array($cable->geometry) ? count($cable->geometry) : 0,
                    // Untuk modal ubah: rute dipakai apa adanya (GeoJSON [lng, lat]).
                    'geometry' => $cable->geometry,
                ];
            })
            ->values();

        if ($request->routeIs('api.ftth.cables.index')) {
            return response()->json(['ok' => true, 'data' => $cables->map(fn ($row) => Arr::except($row, 'geometry'))]);
        }

        return Inertia::render('Cable/Index', [
            'cables' => $cables,
            // Perangkat FTTH untuk memilih ujung sambungan (kabel ↔ port OTB/ODC/ODP).
            'nodes' => FtthNode::query()
                ->orderBy('name')
                ->get(['id', 'name', 'type', 'code', 'port_count'])
                ->map(fn (FtthNode $node) => [
                    'id' => $node->id,
                    'name' => $node->name,
                    'type' => $node->type,
                    'type_label' => $node->type_label,
                    'code' => $node->code,
                    'port_count' => $node->port_count,
                ])
                ->values(),
            'splice_kinds' => collect(FtthSplice::KINDS)
                ->map(fn (string $label, string $key) => ['value' => $key, 'label' => $label])
                ->values(),
            'olts' => SnmpOlt::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (SnmpOlt $olt) => ['id' => $olt->id, 'name' => $olt->name])
                ->values(),
            'kinds' => collect(FtthCable::KINDS)
                ->map(fn (string $label, string $key) => ['value' => $key, 'label' => $label])
                ->values(),
            'statuses' => collect(FtthCable::STATUSES)
                ->map(fn (string $label, string $key) => ['value' => $key, 'label' => $label])
                ->values(),
            // Kode warna serat standar (TIA-598) untuk pratinjau isi core & pemilih warna.
            'fiber_palette' => FiberColors::palette(),
            'can_edit' => (bool) (function () use ($request): bool {
                $user = $request->user();

                return $user !== null
                    && ! $user->isDemo()
                    && ($user->isAdmin() || $user->isOperator() || $user->isPartner());
            })(),
        ]);
    }
}
