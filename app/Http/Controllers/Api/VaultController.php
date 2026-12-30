<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VaultFile;
use App\Models\VaultFolder;
use App\Services\Subscriptions\SubscriptionGate;
use App\Services\Vault\VaultStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VaultController extends Controller
{
    public function __construct(
        private readonly SubscriptionGate $gate,
        private readonly VaultStorageService $storage,
    ) {}

    /**
     * Returns vault quota summary, retention/freeze status, the pinned immutable
     * "My CVs" system folder, and all custom user folders.
     */
    public function overview(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $canUseVault = $this->gate->allowsVault($user);

        $fileStats = VaultFile::where('user_id', $user->id)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(size_bytes), 0) as total_bytes')
            ->first();

        $usedBytes = (int) ($fileStats->total_bytes ?? 0);
        $filesCount = (int) ($fileStats->cnt ?? 0);
        $cvsCount = $user->generatedCvs()->count();

        $isFrozen = ! $canUseVault && ($filesCount > 0 || $user->vault_frozen_since !== null);
        $accessState = $canUseVault ? 'pro' : ($isFrozen ? 'frozen' : 'free');

        $customFolders = $user->vaultFolders()
            ->withCount('files')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (VaultFolder $folder): array => [
                'id' => $folder->id,
                'is_system' => false,
                'system_key' => null,
                'name' => $folder->name,
                'icon' => $folder->icon,
                'color' => $folder->color,
                'files_count' => (int) $folder->files_count,
                'sort_order' => $folder->sort_order,
                'created_at' => $folder->created_at?->toISOString(),
                'updated_at' => $folder->updated_at?->toISOString(),
            ])
            ->values()
            ->all();

        // Pinned, undeletable system folder for generated CVs always sits first.
        $systemCvsFolder = [
            'id' => null,
            'is_system' => true,
            'system_key' => 'my_cvs',
            'name_ar' => 'سيرتي الذاتية',
            'name_en' => 'My CVs',
            'icon' => 'document',
            'color' => 'teal',
            'files_count' => $cvsCount,
            'sort_order' => -1,
        ];

        $maxFiles = $this->storage->maxFilesFor($user);
        $quotaBytes = $this->storage->maxStorageBytesFor($user);

        return response()->json([
            'data' => [
                'access_state' => $accessState, // pro | frozen | free
                'can_use_vault' => $canUseVault,
                'plan_key' => $this->storage->planKeyFor($user),
                'used_bytes' => $usedBytes,
                'quota_bytes' => $quotaBytes,
                'max_file_bytes' => $this->storage->maxFileBytes(),
                'files_count' => $filesCount,
                'max_files' => $maxFiles,
                'remaining_files' => max(0, $maxFiles - $filesCount),
                'folders_count' => count($customFolders),
                'max_folders' => $this->storage->maxFolders(),
                'retention_days' => (int) config('monetization.vault.retention_days', 365),
                'frozen_since' => $user->vault_frozen_since?->toISOString(),
                'delete_after' => $user->vault_delete_after?->toISOString(),
                'system_folder' => $systemCvsFolder,
                'folders' => $customFolders,
                'allowed_icons' => VaultFolder::ALLOWED_ICONS,
                'allowed_colors' => VaultFolder::ALLOWED_COLORS,
            ],
        ]);
    }

    public function storeFolder(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->gate->assertCanUseVault($user);

        if ($user->vaultFolders()->count() >= $this->storage->maxFolders()) {
            return response()->json([
                'message' => 'Maximum folder limit reached.',
            ], 422);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'icon' => ['nullable', 'string', Rule::in(VaultFolder::ALLOWED_ICONS)],
            'color' => ['nullable', 'string', Rule::in(VaultFolder::ALLOWED_COLORS)],
        ]);

        $nextOrder = ((int) $user->vaultFolders()->max('sort_order')) + 1;
        $folder = VaultFolder::create([
            'user_id' => $user->id,
            'name' => trim($validated['name']),
            'icon' => $validated['icon'] ?? 'folder',
            'color' => $validated['color'] ?? 'teal',
            'sort_order' => $nextOrder,
        ]);

        return response()->json([
            'data' => [
                'id' => $folder->id,
                'is_system' => false,
                'system_key' => null,
                'name' => $folder->name,
                'icon' => $folder->icon,
                'color' => $folder->color,
                'files_count' => 0,
                'sort_order' => $folder->sort_order,
                'created_at' => $folder->created_at?->toISOString(),
                'updated_at' => $folder->updated_at?->toISOString(),
            ],
        ], 201);
    }

    public function updateFolder(Request $request, VaultFolder $folder): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($folder->user_id === $user->id, 404);
        $this->gate->assertCanUseVault($user);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'icon' => ['sometimes', 'string', Rule::in(VaultFolder::ALLOWED_ICONS)],
            'color' => ['sometimes', 'string', Rule::in(VaultFolder::ALLOWED_COLORS)],
        ]);

        $folder->fill([
            'name' => array_key_exists('name', $validated) ? trim($validated['name']) : $folder->name,
            'icon' => $validated['icon'] ?? $folder->icon,
            'color' => $validated['color'] ?? $folder->color,
        ])->save();

        return response()->json([
            'data' => [
                'id' => $folder->id,
                'is_system' => false,
                'system_key' => null,
                'name' => $folder->name,
                'icon' => $folder->icon,
                'color' => $folder->color,
                'files_count' => $folder->files()->count(),
                'sort_order' => $folder->sort_order,
                'created_at' => $folder->created_at?->toISOString(),
                'updated_at' => $folder->updated_at?->toISOString(),
            ],
        ]);
    }

    /**
     * Allowed for both active Pro and expired/frozen users (Apple 5.1.1 / Saudi PDPL).
     */
    public function destroyFolder(Request $request, VaultFolder $folder): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($folder->user_id === $user->id, 404);

        $this->storage->deleteFolder($folder);

        return response()->json(['deleted' => true]);
    }

    public function listFiles(Request $request, VaultFolder $folder): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($folder->user_id === $user->id, 404);

        $sortParam = $request->query('sort', 'newest');
        $sort = is_string($sortParam) ? $sortParam : 'newest';
        $query = $folder->files();
        match ($sort) {
            'name' => $query->orderBy('display_name'),
            'size' => $query->orderByDesc('size_bytes'),
            default => $query->latest(),
        };

        $files = $query->get()->map(fn (VaultFile $file): array => $this->serializeFile($file))->values()->all();

        return response()->json([
            'data' => [
                'folder' => [
                    'id' => $folder->id,
                    'name' => $folder->name,
                    'icon' => $folder->icon,
                    'color' => $folder->color,
                ],
                'can_use_vault' => $this->gate->allowsVault($user),
                'files' => $files,
            ],
        ]);
    }

    public function storeFile(Request $request, VaultFolder $folder): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($folder->user_id === $user->id, 404);
        $this->gate->assertCanUseVault($user);

        $maxKb = (int) ceil($this->storage->maxFileBytes() / 1024);
        $validated = $request->validate([
            'file' => ['required', 'file', "max:{$maxKb}"],
            'display_name' => ['nullable', 'string', 'max:160'],
            'source' => ['nullable', 'string', Rule::in(['upload', 'scan'])],
        ]);

        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        $idempotencyKey = $idempotencyKey !== '' ? mb_substr($idempotencyKey, 0, 64, 'UTF-8') : null;

        $file = $this->storage->storeFile(
            user: $user,
            folder: $folder,
            uploaded: $request->file('file'),
            displayName: $validated['display_name'] ?? null,
            source: $validated['source'] ?? 'upload',
            idempotencyKey: $idempotencyKey,
        );

        return response()->json([
            'data' => $this->serializeFile($file),
        ], 201);
    }

    public function updateFile(Request $request, VaultFile $file): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($file->user_id === $user->id, 404);
        $this->gate->assertCanUseVault($user);

        $validated = $request->validate([
            'display_name' => ['sometimes', 'required', 'string', 'max:160'],
            'folder_id' => ['sometimes', 'integer'],
        ]);

        if (isset($validated['folder_id'])) {
            $target = VaultFolder::where('id', $validated['folder_id'])
                ->where('user_id', $user->id)
                ->first();
            abort_if($target === null, 404);
            $file->folder_id = $target->id;
        }

        if (array_key_exists('display_name', $validated)) {
            $file->display_name = trim($validated['display_name']);
        }

        $file->save();

        return response()->json([
            'data' => $this->serializeFile($file),
        ]);
    }

    /**
     * Pro-only authenticated file download. Expired/frozen users receive 402.
     */
    public function downloadFile(Request $request, VaultFile $file): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($file->user_id === $user->id, 404);
        $this->gate->assertCanUseVault($user);

        $disk = Storage::disk($file->disk ?: $this->storage->diskName());
        abort_unless($disk->exists($file->storage_path), 404);

        // Path separators and control chars are illegal in Content-Disposition filenames;
        // `%` and non-ASCII are additionally illegal in the ASCII fallback (Symfony throws).
        $extension = (string) $file->extension;
        $downloadName = preg_replace('/[\x00-\x1F\x7F\/\\\\]/', '_', $file->display_name.'.'.$extension);
        if (! is_string($downloadName) || trim($downloadName) === '') {
            $downloadName = 'document.'.$extension;
        }
        $asciiFallback = preg_replace('/[^\x20-\x7E]|[%\/\\\\]/', '_', $downloadName);
        if (! is_string($asciiFallback) || trim($asciiFallback) === '') {
            $asciiFallback = 'document.'.$extension;
        }
        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $downloadName,
            $asciiFallback,
        );

        return $disk->response($file->storage_path, $downloadName, [
            'Content-Type' => $file->mime_type,
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Allowed for both active Pro and expired/frozen users (Apple 5.1.1 / Saudi PDPL).
     */
    public function destroyFile(Request $request, VaultFile $file): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($file->user_id === $user->id, 404);

        $this->storage->deleteFile($file);

        return response()->json(['deleted' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeFile(VaultFile $file): array
    {
        return [
            'id' => $file->id,
            'folder_id' => $file->folder_id,
            'display_name' => $file->display_name,
            'original_filename' => $file->original_filename,
            'mime_type' => $file->mime_type,
            'extension' => $file->extension,
            'size_bytes' => $file->size_bytes,
            'source' => $file->source,
            'created_at' => $file->created_at?->toISOString(),
            'updated_at' => $file->updated_at?->toISOString(),
        ];
    }
}
