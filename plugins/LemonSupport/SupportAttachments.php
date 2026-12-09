<?php

namespace Plugin\LemonSupport;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportAttachments
{
    public const MAX_PER_MESSAGE = 5;

    public function upload(User $user, array $files): array
    {
        $stored = [];

        try {
            return DB::transaction(function () use ($user, $files, &$stored) {
                return array_map(function (UploadedFile $file) use ($user, &$stored) {
                    $path = $file->store('lemon-support', 'local');
                    if ($path === false) {
                        throw new RuntimeException('Could not store the support attachment.');
                    }
                    $stored[] = $path;

                    $attachment = (object) [
                        'user_id' => $user->id,
                        'filename' => mb_substr(preg_replace('/[\r\n]+/', ' ', $file->getClientOriginalName()), 0, 255),
                        'mime_type' => $file->getMimeType(),
                        'file_size' => $file->getSize(),
                        'path' => $path,
                    ];
                    $attachment->id = DB::table('lemon_support_attachments')->insertGetId((array) $attachment);

                    return $this->present($attachment);
                }, $files);
            });
        } catch (\Throwable $failure) {
            Storage::disk('local')->delete($stored);
            throw $failure;
        }
    }

    public function availableFor(User $user, array $ids): Collection
    {
        $attachments = DB::table('lemon_support_attachments')
            ->where('user_id', $user->id)
            ->whereNull('message_id')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($attachments->count() !== count($ids)) {
            throw ValidationException::withMessages(['attachment_ids' => '附件不存在或已用于其他消息。']);
        }

        return $attachments;
    }

    public function ticketBody(string $content, Collection $attachments): string
    {
        if ($attachments->isEmpty()) {
            return $content;
        }

        $base = rtrim((string) (admin_setting('app_url') ?: config('app.url')), '/');
        $links = $attachments->map(static fn ($attachment) => '附件：' . $base . URL::temporarySignedRoute(
            'lemon-support.shared-file', now()->addDay(), ['id' => $attachment->id], absolute: false
        ));

        return implode("\n", array_filter([$content, $links->implode("\n")], fn ($line) => $line !== ''));
    }

    public function present(object $attachment): array
    {
        return [
            'id' => (int) $attachment->id,
            'filename' => $attachment->filename,
            'file_size' => (int) $attachment->file_size,
            'mime_type' => $attachment->mime_type,
            'file_url' => '/files/' . $attachment->id,
            'thumbnail_url' => null,
        ];
    }

    public function find(int $id, ?User $user): object
    {
        $query = DB::table('lemon_support_attachments')->where('id', $id);
        $attachment = $user
            ? $query->where('user_id', $user->id)->first()
            : $query->whereNotNull('message_id')->first();
        abort_if($attachment === null, 404);

        return $attachment;
    }

    public function download(object $attachment): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($attachment->path), 404);

        return $disk->response($attachment->path, $attachment->filename, [
            'Content-Type' => $attachment->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
