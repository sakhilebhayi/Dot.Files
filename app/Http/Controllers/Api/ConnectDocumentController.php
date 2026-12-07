<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\VersionConflictException;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Models\FileLink;
use App\Models\FilePointer;
use App\Services\Connect\ActingPerson;
use App\Services\Connect\DocumentCatalogue;
use App\Services\Connect\PlatformFiling;
use App\Services\FileVersions;
use Closure;
use Dot\Connect\Http\Middleware\RequirePass;
use Dot\Connect\Jwt\Pass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dot.Files as the document service (R-81 Phase 2b): another Dot platform browses, reads, files and references a
 * company's documents for the person working in it. Every route needs a pass InfoDot issued in that person's name
 * (`documents.read` or `documents.write`); the pass is a ceiling, and the person's own membership and role in the
 * company's library decide the rest. Nothing here reaches another company, the trash, or a person's own workspace
 * unless the pass names it.
 *
 * The older signed platform file API (a platform acting as itself, reaching only what it filed) is unchanged.
 */
class ConnectDocumentController extends Controller
{
    public function __construct(private DocumentCatalogue $catalogue, private PlatformFiling $filing) {}

    /** The company's library: files in use, newest first, and (on the first page) documents that live in other platforms. */
    public function index(Request $request): JsonResponse
    {
        [$pass, $acting, $refusal] = $this->acting($request, 'read');

        if ($refusal) {
            return $refusal;
        }

        $search = mb_substr(trim((string) $request->query('search')), 0, 100);
        $limit = max(1, min(50, (int) $request->query('limit', 20)));
        $before = ctype_digit((string) $request->query('before')) ? (int) $request->query('before') : null;

        $files = $this->catalogue->files($acting->team, $search, $limit, $before);

        return $this->answer([
            'company_uuid' => $pass->companyUuid,
            'documents' => $files->map(fn (File $file) => $this->catalogue->shape($file))->all(),
            'pointers' => $before === null
                ? $this->catalogue->pointers($acting->team, $search, $limit)->map(fn (FilePointer $p) => $this->catalogue->shapePointer($p))->all()
                : [],
            'next_before' => $files->count() === $limit ? (int) $files->last()->getAttribute('catalogue_id') : null,
        ]);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        [, $acting, $refusal] = $this->acting($request, 'read');

        if ($refusal) {
            return $refusal;
        }

        $file = $this->catalogue->file($acting->team, $uuid);

        if ($file === null) {
            return $this->answer(['error' => 'not_found'], 404);
        }

        return $this->answer($this->catalogue->shape($file) + [
            'used_in' => FileLink::query()->where('file_id', $file->id)->orderBy('id')->get()
                ->map(fn (FileLink $link) => $this->shapeLink($link))->all(),
        ]);
    }

    /** The content itself, streamed from the private disk for this one request. No address that outlives it. */
    public function content(Request $request, string $uuid): Response
    {
        [$pass, $acting, $refusal] = $this->acting($request, 'read');

        if ($refusal) {
            return $refusal;
        }

        $file = $this->catalogue->file($acting->team, $uuid);

        if ($file === null || ! Storage::disk('local')->exists($file->path)) {
            return $this->answer(['error' => 'not_found'], 404);
        }

        $this->record($pass, $acting, (string) $file->uuid, 'fetched');

        return response()->file(Storage::disk('local')->path($file->path), [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
            'X-Dot-Document-Version' => (string) (int) ($file->current_version ?: 1),
            'X-Dot-Document-Checksum' => (string) $file->checksum,
        ]);
    }

    /** File a new document into the company's library, in the person's name. */
    public function store(Request $request): JsonResponse
    {
        [$pass, $acting, $refusal] = $this->acting($request, 'create');

        if ($refusal) {
            return $refusal;
        }

        return $this->once($request, $pass, function () use ($request, $pass, $acting) {
            $input = $this->input($request, [
                'name' => ['required', 'string', 'max:255'],
                'content_b64' => ['required', 'string', 'max:'.(int) ceil(PlatformFiling::MAX_BYTES * 1.4)],
                'folder' => ['nullable', 'string', 'max:255'],
            ]);

            if ($input === null) {
                return $this->answer(['error' => 'invalid_request'], 422);
            }

            $name = $this->filing->cleanName($input['name']);
            $binary = base64_decode($input['content_b64'], true);

            if ($problem = $this->filing->refusal($name, $binary)) {
                return $this->answer(['error' => $problem], $problem === 'too_large' ? 413 : 422);
            }

            $file = $this->filing->store($acting->team, $pass->caller, $name, (string) $binary, null, $input['folder'] ?? null, $acting->user->id);
            $this->record($pass, $acting, (string) $file->uuid, 'stored');

            return $this->answer($this->catalogue->shape($file->refresh()), 201);
        });
    }

    /** New content for a document: a new version in the person's name. The earlier content stays in the history. */
    public function addVersion(Request $request, string $uuid, FileVersions $versions): JsonResponse
    {
        [$pass, $acting, $refusal] = $this->acting($request, 'update');

        if ($refusal) {
            return $refusal;
        }

        return $this->once($request, $pass, function () use ($request, $pass, $acting, $uuid, $versions) {
            $input = $this->input($request, [
                'content_b64' => ['required', 'string', 'max:'.(int) ceil(PlatformFiling::MAX_BYTES * 1.4)],
                'base_version' => ['nullable', 'integer', 'min:1'],
            ]);
            $file = $this->catalogue->file($acting->team, $uuid);

            if ($input === null || $file === null) {
                return $input === null ? $this->answer(['error' => 'invalid_request'], 422) : $this->answer(['error' => 'not_found'], 404);
            }

            $binary = base64_decode($input['content_b64'], true);

            // The name, and so the format, stays as it is: a version is new content for the same document.
            if ($problem = $this->filing->refusal($file->name, $binary)) {
                return $this->answer(['error' => $problem], $problem === 'too_large' ? 413 : 422);
            }

            try {
                $version = $versions->replace($file, (string) $binary, $this->filing->mime((string) $binary, $file->mime), $acting->user->id,
                    $pass->caller, 'replaced', null, isset($input['base_version']) ? (int) $input['base_version'] : null);
            } catch (VersionConflictException $e) {
                return $this->answer(['error' => 'version_conflict', 'current_version' => $e->currentVersion, 'checksum' => $file->refresh()->checksum], 409);
            }

            $this->record($pass, $acting, (string) $file->uuid, 'updated');

            return $this->answer($this->catalogue->shape($file->refresh()) + ['version' => (int) $version->version, 'checksum' => $version->checksum], 201);
        });
    }

    /** A record in the calling platform uses this document. Saying so twice changes nothing but the label. */
    public function link(Request $request, string $uuid): JsonResponse
    {
        [$pass, $acting, $refusal] = $this->acting($request, 'update');

        if ($refusal) {
            return $refusal;
        }

        $input = $this->input($request, $this->recordRules() + ['label' => ['required', 'string', 'max:255']]);
        $file = $this->catalogue->file($acting->team, $uuid);

        if ($input === null || $file === null) {
            return $input === null ? $this->answer(['error' => 'invalid_request'], 422) : $this->answer(['error' => 'not_found'], 404);
        }

        $link = FileLink::query()->updateOrCreate(
            ['file_id' => $file->id, 'platform' => $pass->caller, 'record_type' => $input['record_type'], 'record_uuid' => $input['record_uuid'], 'relation' => $input['relation'] ?? 'attached'],
            ['team_id' => $acting->team->id, 'label' => trim($input['label']), 'linked_by' => $acting->user->id],
        );

        $this->record($pass, $acting, (string) $file->uuid, 'linked');

        return $this->answer($this->shapeLink($link), $link->wasRecentlyCreated ? 201 : 200);
    }

    /** The calling platform's record no longer uses this document. Only its own references can be removed. */
    public function unlink(Request $request, string $uuid): JsonResponse
    {
        [$pass, $acting, $refusal] = $this->acting($request, 'update');

        if ($refusal) {
            return $refusal;
        }

        $input = $this->input($request, $this->recordRules());
        $file = $this->catalogue->file($acting->team, $uuid);

        if ($input === null || $file === null) {
            return $input === null ? $this->answer(['error' => 'invalid_request'], 422) : $this->answer(['error' => 'not_found'], 404);
        }

        $removed = FileLink::query()->where('file_id', $file->id)->where('platform', $pass->caller)
            ->where('record_type', $input['record_type'])->where('record_uuid', $input['record_uuid'])
            ->when(isset($input['relation']), fn ($q) => $q->where('relation', $input['relation']))
            ->delete();

        if ($removed > 0) {
            $this->record($pass, $acting, (string) $file->uuid, 'unlinked');
        }

        return $this->answer(['removed' => $removed]);
    }

    /** A document that lives in the calling platform is listed in the company's library: title and where it opens. */
    public function registerPointer(Request $request): JsonResponse
    {
        [$pass, $acting, $refusal] = $this->acting($request, 'create');

        if ($refusal) {
            return $refusal;
        }

        $input = $this->input($request, [
            'type' => ['required', 'string', 'regex:/^[a-z_]{1,40}$/'],
            'uuid' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{1,64}$/'],
            'title' => ['required', 'string', 'max:255'],
            // A path inside the calling platform, never a full address: where it leads is this app's own record of that platform.
            'path' => ['required', 'string', 'max:500', 'regex:#^/(?!/)[A-Za-z0-9/_\-.~%]*$#'],
        ]);

        if ($input === null || str_contains($input['path'], '..')) {
            return $this->answer(['error' => 'invalid_request'], 422);
        }

        $pointer = FilePointer::query()->updateOrCreate(
            ['team_id' => $acting->team->id, 'platform' => $pass->caller, 'type' => $input['type'], 'remote_uuid' => $input['uuid']],
            ['title' => trim($input['title']), 'path' => $input['path'], 'registered_by' => $acting->user->id],
        );

        return $this->answer($this->catalogue->shapePointer($pointer), $pointer->wasRecentlyCreated ? 201 : 200);
    }

    /** The document was deleted in the calling platform, so it leaves the library's list. */
    public function removePointer(Request $request): JsonResponse
    {
        [$pass, $acting, $refusal] = $this->acting($request, 'update');

        if ($refusal) {
            return $refusal;
        }

        $input = $this->input($request, [
            'type' => ['required', 'string', 'regex:/^[a-z_]{1,40}$/'],
            'uuid' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{1,64}$/'],
        ]);

        if ($input === null) {
            return $this->answer(['error' => 'invalid_request'], 422);
        }

        return $this->answer(['removed' => FilePointer::query()->where('team_id', $acting->team->id)->where('platform', $pass->caller)
            ->where('type', $input['type'])->where('remote_uuid', $input['uuid'])->delete()]);
    }

    // ---- shared steps ------------------------------------------------------------------------------

    /**
     * Who the platform is acting for, and whether they may do this here.
     *
     * @return array{0: Pass, 1: ActingPerson, 2: ?JsonResponse}
     */
    private function acting(Request $request, string $permission): array
    {
        $pass = RequirePass::pass($request);
        $acting = ActingPerson::from($pass);

        $refusal = match (true) {
            $acting->outcome === ActingPerson::NOT_FOUND => $this->answer(['error' => 'not_found'], 404),
            $acting->outcome === ActingPerson::UNCONFIRMED => $this->answer(['error' => 'access_unconfirmed'], 503),
            ! $acting->ok(), ! $acting->may($permission) => $this->answer(['error' => 'no_access'], 403),
            default => null,
        };

        return [$pass, $acting, $refusal];
    }

    /**
     * A write is done once per Idempotency-Key (R-81 standard): the same key from the same platform for the same
     * person gets the first answer back, and the work is not repeated.
     *
     * @param  Closure(): JsonResponse  $work
     */
    private function once(Request $request, Pass $pass, Closure $work): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');

        if (preg_match('/^[A-Za-z0-9_.:-]{8,128}$/', $key) !== 1) {
            return $this->answer(['error' => 'idempotency_key_required'], 400);
        }

        $slot = 'dotconnect:once:'.hash('sha256', implode('|', [$pass->caller, (string) $pass->personUuid, $request->method(), $request->path(), $key]));

        if (is_array($done = Cache::get($slot))) {
            return $this->answer($done['body'], $done['status'])->header('Idempotent-Replay', 'true');
        }

        // Two arrivals of the same key at once: the second waits its turn by being told to come back.
        if (! Cache::add($slot.':working', 1, 60)) {
            return $this->answer(['error' => 'in_progress'], 409);
        }

        try {
            $response = $work();

            if ($response->isSuccessful()) {
                Cache::put($slot, ['status' => $response->getStatusCode(), 'body' => $response->getData(true)], 86400);
            }

            return $response;
        } finally {
            Cache::forget($slot.':working');
        }
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>|null
     */
    private function input(Request $request, array $rules): ?array
    {
        $validator = Validator::make((array) json_decode($request->getContent(), true), $rules);

        return $validator->fails() ? null : $validator->validated();
    }

    /** @return array<string, mixed> */
    private function recordRules(): array
    {
        return [
            'record_type' => ['required', 'string', 'regex:/^[a-z_]{1,40}$/'],
            'record_uuid' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{1,64}$/'],
            'relation' => ['nullable', 'string', 'regex:/^[a-z_]{1,32}$/'],
        ];
    }

    /** @return array<string, mixed> */
    private function shapeLink(FileLink $link): array
    {
        return [
            'platform' => $link->platform,
            'record_type' => $link->record_type,
            'record_uuid' => $link->record_uuid,
            'label' => $link->label,
            'relation' => $link->relation,
            'linked_at' => $link->created_at?->toIso8601String(),
        ];
    }

    private function record(Pass $pass, ActingPerson $acting, string $fileUuid, string $event): void
    {
        DB::table('platform_file_events')->insert([
            'platform' => $pass->caller,
            'team_id' => $acting->team->id,
            'user_id' => $acting->user->id,
            'file_uuid' => $fileUuid,
            'event' => $event,
            'created_at' => now(),
        ]);
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
