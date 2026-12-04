<?php

declare(strict_types=1);

namespace Modules\AI\Assistant;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Files people attach in "Your AI Assistant" (a contract PDF, a phone photo): held privately for one person for a
 * day, so a skill can file it on a deal. Nothing is read or sent anywhere until the person asks for it and presses
 * "Do it"; files nobody used are removed by the daily clean-up of the storage folder.
 */
final class AssistantFiles
{
    public const MIMES = ['application/pdf', 'image/jpeg', 'image/png', 'image/heic', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', ...self::AUDIO];

    /** AI-9: a voice note or a call recording, to be summarised onto a contact. */
    public const AUDIO = ['audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/m4a', 'audio/wav', 'audio/x-wav', 'audio/webm', 'audio/ogg', 'video/webm'];

    public const MAX_BYTES = 25 * 1024 * 1024;

    public const KEEP_HOURS = 24;

    /** @return array{id: string, name: string} */
    public function store(User $user, UploadedFile $file): array
    {
        $mime = (string) $file->getMimeType();
        if (! in_array($mime, self::MIMES, true) || $file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => 'Attach a PDF, photo, Word document or voice recording up to 25 MB.']);
        }
        $id = (string) Str::ulid();
        $path = $file->storeAs("assistant/{$user->tenant_id}/{$user->id}", $id.'.'.($file->guessExtension() ?? 'bin'), 'local');
        $name = mb_substr(preg_replace('/[^\pL\pN ._()-]+/u', '_', $file->getClientOriginalName()) ?? 'file', 0, 120);
        Cache::put(self::key($user, $id), ['path' => (string) $path, 'name' => $name, 'mime' => $mime], now()->addHours(self::KEEP_HOURS));

        return ['id' => $id, 'name' => $name];
    }

    /** @return array{path: string, name: string, mime: string}|null only this person's own file, within a day */
    public function find(User $user, string $id): ?array
    {
        $f = Cache::get(self::key($user, $id));
        if (! is_array($f) || ! is_string($f['path'] ?? null) || ! Storage::disk('local')->exists($f['path'])) {
            return null;
        }

        return ['path' => $f['path'], 'name' => (string) ($f['name'] ?? 'file'), 'mime' => (string) ($f['mime'] ?? 'application/octet-stream')];
    }

    /** The file as an upload, for the code that files deal documents. */
    public function asUpload(User $user, string $id): UploadedFile
    {
        $f = $this->find($user, $id) ?? throw ValidationException::withMessages(['attachment_id' => 'That attachment is no longer here. Please attach it again.']);

        return new UploadedFile(Storage::disk('local')->path($f['path']), $f['name'], $f['mime'], null, true);
    }

    private static function key(User $user, string $id): string
    {
        return 'assistant-file:'.$user->tenant_id.':'.$user->id.':'.$id;
    }
}
