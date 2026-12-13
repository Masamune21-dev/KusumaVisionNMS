<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\FtthNode;
use App\Models\FtthRecord;
use App\Models\SnmpOlt;
use App\Models\User;
use App\Services\Ftth\FtthRecordPhotoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class FtthRecordController extends Controller
{
    public function __construct(
        private readonly FtthRecordPhotoService $photos,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = FtthRecord::query()->with(['olt:id,name', 'odp:id,name']);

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

        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $paginator = $query->latest('id')->paginate($perPage);

        $user = $request->user();

        return response()->json([
            'data' => collect($paginator->items())->map(fn (FtthRecord $r) => $this->serialize($r, $user)),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'categories' => FtthRecord::CATEGORIES,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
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
            ...FtthRecordPhotoService::rules(),
        ]);

        $this->validateVisibleLinks($validated);
        $user = $request->user();
        $record = new FtthRecord([
            'user_id' => $user?->id,
            'author_name' => $user?->name ?? 'Teknisi',
            'title' => $validated['title'],
            'category' => $validated['category'],
            'description' => $validated['description'] ?? null,
            'latitude' => isset($validated['latitude']) ? (float) $validated['latitude'] : null,
            'longitude' => isset($validated['longitude']) ? (float) $validated['longitude'] : null,
            'address' => $validated['address'] ?? null,
            'snmp_olt_id' => $validated['snmp_olt_id'] ?? null,
            'odp_id' => $validated['odp_id'] ?? null,
        ]);
        $record->save();

        if ($request->hasFile('photo')) {
            $this->photos->store($record, $request->file('photo'));
        }

        $record->load(['olt:id,name', 'odp:id,name']);

        return response()->json([
            'data' => $this->serialize($record, $user),
            'ok' => true,
        ], 201);
    }

    public function update(Request $request, FtthRecord $record): JsonResponse
    {
        $user = $request->user();
        $canEdit = $user?->isAdmin() || $user?->isOperator() || ($user !== null && $record->user_id === $user->id);

        if (! $canEdit) {
            abort(403, 'Anda tidak berhak mengubah catatan ini.');
        }

        // PARSIAL: geser pin / kunci posisi dari aplikasi hanya mengirim sebagian field.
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
            ...FtthRecordPhotoService::rules(),
        ]);

        $this->validateVisibleLinks($validated);

        $fields = [];
        foreach (['title', 'category', 'description', 'address', 'snmp_olt_id', 'odp_id'] as $key) {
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

        $record->fill($fields);
        $record->save();

        if ($request->hasFile('photo')) {
            $this->photos->store($record, $request->file('photo'));
        }

        $record->load(['olt:id,name', 'odp:id,name']);

        return response()->json([
            'data' => $this->serialize($record, $user),
            'ok' => true,
        ]);
    }

    public function show(Request $request, FtthRecord $record): JsonResponse
    {
        $record->load(['olt:id,name', 'odp:id,name']);

        return response()->json([
            'data' => $this->serialize($record, $request->user()),
        ]);
    }

    public function destroy(Request $request, FtthRecord $record): JsonResponse
    {
        $user = $request->user();
        $canDelete = $user?->isAdmin() || ($user !== null && $record->user_id === $user->id);

        if (! $canDelete) {
            abort(403, 'Anda tidak berhak menghapus catatan ini.');
        }

        $this->photos->delete($record);
        $record->delete();

        return response()->json(['ok' => true]);
    }

    public function photo(FtthRecord $record): BinaryFileResponse
    {
        $path = $this->photos->absolutePath($record);
        if ($path === null) {
            abort(404, 'Foto tidak ditemukan.');
        }

        return response()->file($path, [
            'Cache-Control' => 'private, max-age=86400, must-revalidate',
        ]);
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
            'photo_url' => $this->photos->url($r, api: true),
            'snmp_olt_id' => $r->snmp_olt_id,
            'olt_name' => $r->olt?->name,
            'odp_id' => $r->odp_id,
            'odp_name' => $r->odp?->name,
            'created_at' => $r->created_at?->toISOString(),
            'can_edit' => $viewer?->isAdmin() || $viewer?->isOperator() || ($viewer !== null && $r->user_id === $viewer->id),
            'can_delete' => $viewer?->isAdmin() || ($viewer !== null && $r->user_id === $viewer->id),
        ];
    }
}
