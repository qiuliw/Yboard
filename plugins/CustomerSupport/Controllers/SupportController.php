<?php

namespace Plugin\CustomerSupport\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rules\File;
use Plugin\CustomerSupport\SupportAttachments;
use Plugin\CustomerSupport\SupportChat;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportController
{
    public function __construct(private SupportChat $chat, private SupportAttachments $attachments)
    {
    }

    public function history(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $params = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'offset' => ['sometimes', 'integer', 'min:0'],
        ]);

        return response()->json($this->chat->history($user, $params['limit'] ?? 20, $params['offset'] ?? 0));
    }

    public function send(Request $request): JsonResponse
    {
        return response()->json($this->chat->send($this->user($request), $request->all()), 201);
    }

    public function unread(Request $request): JsonResponse
    {
        return response()->json($this->chat->unread($this->user($request)));
    }

    public function markRead(Request $request): JsonResponse
    {
        $ids = $this->chat->markRead($this->user($request), $request->all());

        return response()->json(['message_ids' => $ids]);
    }

    public function upload(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $input = $request->validate(['file' => ['required', File::image()->max('10mb')]]);

        return response()->json($this->attachments->upload($user, [$input['file']])[0], 201);
    }

    public function uploadMultiple(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $files = $request->file('files');
        $input = validator(['files' => $files instanceof UploadedFile ? [$files] : $files], [
            'files' => ['required', 'array', 'max:' . SupportAttachments::MAX_PER_MESSAGE],
            'files.*' => ['required', File::image()->max('10mb')],
        ])->validate();

        return response()->json(['attachments' => $this->attachments->upload($user, $input['files'])], 201);
    }

    public function fileInfo(Request $request, int $id): JsonResponse
    {
        return response()->json($this->attachments->present($this->attachments->find($id, $this->user($request))));
    }

    public function file(Request $request, int $id): StreamedResponse
    {
        return $this->attachments->download($this->attachments->find($id, $this->user($request)));
    }

    public function sharedFile(int $id): StreamedResponse
    {
        return $this->attachments->download($this->attachments->find($id, null));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && !$user->banned, 403);

        return $user;
    }
}
