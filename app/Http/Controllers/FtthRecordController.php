<?php

namespace App\Http\Controllers;

use App\Models\FtthNode;
use App\Models\FtthRecord;
use App\Models\Odp;
use App\Models\SnmpOlt;
use App\Models\User;
use App\Services\Ftth\FtthRecordPhotoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class FtthRecordController extends Controller
{
    public function __construct(
        private readonly FtthRecordPhotoService $photos,
    ) {}

    public function index(Request $request): Response
    {
        $query = FtthRecord::query()->with(['olt:id,name', 'odp:id,name', 'ftthNode:id,name,type']);

        if ($q = trim((string) $request->input('q', ''))) {
            $query->where(function ($b) use ($q) {
                $b->where('title', 'ilike', "%{$q}%")
                    ->orWhere('description', 'ilike', "%{$q}%")
                    ->orWhere('address', 'ilike', "%{$q}%")
                    ->orWhere('author_name', 'ilike', "%{$q}%");
            });
        }

        if ($cat = $request->input('category')) {
            $query->where('category', $cat);
        }

        if ($oltId = $request->input('snmp_olt_id')) {
            $query->where('snmp_olt_id', $oltId);
        }

        $records = $query->latest('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (FtthRecord $r) => $this->serialize($r, $request->user()));

        return Inertia::render('FtthRecords/Index', [
            'records' => $records,
            'filters' => [
                'q' => $request->input('q', ''),
                'category' => $request->input('category', ''),
                'snmp_olt_id' => $request->input('snmp_olt_id', ''),
            ],
            'categories' => FtthRecord::CATEGORIES,
            'olts' => SnmpOlt::query()->select('id', 'name')->orderBy('name')->get(),
            'odps' => Odp::query()->select('id', 'name', 'snmp_olt_id')->orderBy('name')->get(),
            // Perangkat FTTH (OTB/ODC/ODP) untuk catatan lapangan mana pun.
            'nodes' => FtthNode::query()
                ->select('id', 'name', 'type', 'snmp_olt_id')
                ->orderBy('name')
                ->get()
                ->map(fn (FtthNode $node) => [
                    'id' => $node->id,
                    'name' => $node->name,
                    'type' => $node->type,
                    'type_label' => $node->type_label,
                    'snmp_olt_id' => $node->snmp_olt_id,
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'category' => ['required', 'string', 'in:'.implode(',', array_keys(FtthRecord::CATEGORIES))],
            'description' => ['nullable', 'string', 'max:5000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'address' => ['nullable', 'string', 'max:255'],
            'snmp_olt_id' => ['nullable', 'exists:snmp_olts,id'],
            'odp_id' => ['nullable', 'exists:ftth_nodes,id'],
            'ftth_node_id' => ['nullable', 'integer', 'exists:ftth_nodes,id'],
            ...FtthRecordPhotoService::rules(),
        ]);

        $this->validateVisibleLinks($validated);
        $record = new FtthRecord([
            'user_id' => $request->user()?->id,
            'author_name' => $request->user()?->name ?? 'Teknisi',
            'title' => $validated['title'],
            'category' => $validated['category'],
            'description' => $validated['description'] ?? null,
            'latitude' => isset($validated['latitude']) ? (float) $validated['latitude'] : null,
            'longitude' => isset($validated['longitude']) ? (float) $validated['longitude'] : null,
            'address' => $validated['address'] ?? null,
            'snmp_olt_id' => $validated['snmp_olt_id'] ?? null,
            ...$this->nodeColumns($validated, $request),
        ]);
        $record->save();

        if ($request->hasFile('photo')) {
            $this->photos->store($record, $request->file('photo'));
        }

        // Dibuat dari Peta ONU (mode Tambah Pin) → kembali ke peta, bukan ke daftar catatan.
        if ($request->boolean('from_map')) {
            return back()->with('success', 'Catatan penjaluran FTTH berhasil disimpan.');
        }

        return redirect()->route('ftth-records.index')->with('success', 'Catatan penjaluran FTTH berhasil disimpan.');
    }

    public function update(Request $request, FtthRecord $record): RedirectResponse
    {
        $user = $request->user();
        $canEdit = $user?->isAdmin() || $user?->isOperator() || ($user !== null && $record->user_id === $user->id);

        if (! $canEdit) {
            abort(403, 'Anda tidak berhak mengubah catatan ini.');
        }

        // Update boleh PARSIAL: geser pin di peta hanya mengirim latitude/longitude/locked,
        // jadi field lain memakai `sometimes` dan hanya ditulis bila memang dikirim.
        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'category' => ['sometimes', 'required', 'string', 'in:'.implode(',', array_keys(FtthRecord::CATEGORIES))],
            'description' => ['nullable', 'string', 'max:5000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'locked' => ['nullable', 'boolean'],
            'address' => ['nullable', 'string', 'max:255'],
            'snmp_olt_id' => ['nullable', 'exists:snmp_olts,id'],
            'odp_id' => ['nullable', 'exists:ftth_nodes,id'],
            'ftth_node_id' => ['nullable', 'integer', 'exists:ftth_nodes,id'],
            ...FtthRecordPhotoService::rules(),
        ]);

        $this->validateVisibleLinks($validated);

        $fields = [];
        foreach (['title', 'category', 'description', 'address', 'snmp_olt_id'] as $key) {
            if (array_key_exists($key, $validated)) {
                $fields[$key] = $validated[$key];
            }
        }
        foreach (['latitude', 'longitude'] as $key) {
            if (array_key_exists($key, $validated)) {
                $fields[$key] = $validated[$key] !== null ? (float) $validated[$key] : null;
            }
        }
        if ($request->has('locked')) {
            $fields['locked'] = (bool) ($validated['locked'] ?? false);
        }
        if (array_key_exists('ftth_node_id', $validated) || array_key_exists('odp_id', $validated)) {
            $fields = [...$fields, ...$this->nodeColumns($validated, $request)];
        }

        $record->fill($fields);
        $record->save();

        if ($request->hasFile('photo')) {
            $this->photos->store($record, $request->file('photo'));
        }

        // Geser pin / kunci posisi dari peta: tanpa flash toast supaya tak muncul tiap geser
        // (pola sama dengan pin ONU & ODP).
        if (! $request->hasAny(['title', 'category', 'description', 'address', 'snmp_olt_id', 'odp_id', 'ftth_node_id', 'photo'])) {
            if ($request->has('locked') && ! $request->hasAny(['latitude', 'longitude'])) {
                return back()->with('success', $record->locked ? __('flash.ftth_record_locked') : __('flash.ftth_record_unlocked'));
            }

            return back();
        }

        return back()->with('success', 'Catatan penjaluran FTTH berhasil diperbarui.');
    }

    public function destroy(Request $request, FtthRecord $record): RedirectResponse
    {
        $user = $request->user();
        $canDelete = $user?->isAdmin() || ($user !== null && $record->user_id === $user->id);

        if (! $canDelete) {
            abort(403, 'Anda tidak berhak menghapus catatan ini.');
        }

        $this->photos->delete($record);
        $record->delete();

        return redirect()->route('ftth-records.index')->with('success', 'Catatan penjaluran FTTH dihapus.');
    }

    public function photo(FtthRecord $record): BinaryFileResponse
    {
        $path = $this->photos->absolutePath($record);
        if ($path === null) {
            abort(404, 'Foto catatan FTTH tidak ditemukan.');
        }

        return response()->file($path, [
            'Cache-Control' => 'private, max-age=86400, must-revalidate',
        ]);
    }

    /**
     * Kolom tautan perangkat: `ftth_node_id` untuk semua tipe, plus `odp_id` warisan
     * (API/aplikasi lama masih membaca kolom itu). Bila pengguna hanya mengirim
     * `odp_id`, salin ke `ftth_node_id` supaya catatan ikut tampil di halaman detail.
     *
     * @param  array<string, mixed>  $validated
     * @return array{ftth_node_id:?int, odp_id:?int}
     */
    private function nodeColumns(array $validated, Request $request): array
    {
        $nodeId = $validated['ftth_node_id'] ?? $validated['odp_id'] ?? null;
        $node = $nodeId !== null ? FtthNode::query()->find($nodeId) : null;

        return [
            'ftth_node_id' => $node?->id,
            'odp_id' => $node?->type === FtthNode::TYPE_ODP ? $node->id : null,
        ];
    }

    /** ID dari request wajib melalui scope model, bukan hanya aturan exists. */
    private function validateVisibleLinks(array $validated): void
    {
        if (! empty($validated['snmp_olt_id'])) {
            SnmpOlt::query()->findOrFail($validated['snmp_olt_id']);
        }
        foreach (['ftth_node_id', 'odp_id'] as $key) {
            if (! empty($validated[$key])) {
                FtthNode::query()->findOrFail($validated[$key]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(FtthRecord $r, ?User $viewer): array
    {
        return [
            'id' => $r->id,
            'user_id' => $r->user_id,
            'author_name' => $r->author_name,
            'title' => $r->title,
            'category' => $r->category,
            'category_label' => $r->category_label,
            'description' => $r->description,
            'latitude' => $r->latitude,
            'longitude' => $r->longitude,
            'locked' => (bool) $r->locked,
            'address' => $r->address,
            'photo_url' => $this->photos->url($r, api: false),
            'snmp_olt_id' => $r->snmp_olt_id,
            'olt_name' => $r->olt?->name,
            'odp_id' => $r->odp_id,
            'odp_name' => $r->odp?->name,
            'ftth_node_id' => $r->ftth_node_id ?? $r->odp_id,
            'ftth_node_name' => $r->ftthNode?->name ?? $r->odp?->name,
            'ftth_node_type_label' => $r->ftthNode?->type_label,
            'created_at' => $r->created_at?->toISOString(),
            'created_at_human' => $r->created_at?->diffForHumans(),
            'created_at_formatted' => $r->created_at?->translatedFormat('d M Y, H:i'),
            'can_edit' => $viewer?->isAdmin() || $viewer?->isOperator() || ($viewer !== null && $r->user_id === $viewer->id),
            'can_delete' => $viewer?->isAdmin() || ($viewer !== null && $r->user_id === $viewer->id),
        ];
    }
}
