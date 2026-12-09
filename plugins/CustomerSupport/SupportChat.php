<?php

namespace Plugin\CustomerSupport;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SupportChat
{
    public const BASE_PATH = '/api/v1/lemon-support';
    public const REPLY_CHANNEL = 'lemon-support:reply';

    public function __construct(private SupportAttachments $attachments)
    {
    }

    public function history(User $user, int $limit, int $offset): array
    {
        $query = $this->messages($user);
        $total = (clone $query)->count();
        $messages = $query->latest('id')->offset($offset)->limit($limit)->get();

        return ['items' => $this->presentMessages($messages), 'total' => $total];
    }

    public function unread(User $user): int
    {
        return $this->messages($user)->whereNotNull('agent_id')->where('is_read', false)->count();
    }

    public function markRead(User $user, array $input): array
    {
        $values = Validator::validate($input, [
            'message_ids' => ['required', 'array', 'max:100'],
            'message_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        $messages = $this->messages($user)->whereIn('id', $values['message_ids'])->whereNotNull('agent_id');
        $ids = $messages->pluck('id');
        $messages->update(['is_read' => true]);

        return $ids->map(fn ($id) => (int) $id)->all();
    }

    public function send(User $user, array $input): array
    {
        $values = Validator::validate($input, [
            'content' => ['nullable', 'string', 'max:2000'],
            'attachment_ids' => ['sometimes', 'array', 'max:' . SupportAttachments::MAX_PER_MESSAGE],
            'attachment_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $content = trim($values['content'] ?? '');
        $attachmentIds = $values['attachment_ids'] ?? [];
        if ($content === '' && $attachmentIds === []) {
            throw ValidationException::withMessages(['content' => '请输入消息或选择附件。']);
        }

        $message = DB::transaction(function () use ($user, $content, $attachmentIds) {
            $attachments = $this->attachments->availableFor($user, $attachmentIds);
            $message = SupportMessage::create(['user_id' => $user->id, 'content' => $content, 'is_read' => true]);
            $this->attachments->attachTo($message->id, $attachments);

            return $message;
        }, 3);

        try {
            app(SupportTelegram::class)->notify($message);
        } catch (\Throwable $failure) {
            Log::warning('Lemon support notification failed.', ['message_id' => $message->id, 'exception' => $failure::class]);
        }

        return $this->presentMessages(collect([$message]))[0];
    }

    public function receiveReply(SupportMessage $source, User $agent, int $chatId, int $telegramId, string $content): void
    {
        $reply = SupportMessage::firstOrCreate([
            'telegram_chat_id' => $chatId,
            'telegram_message_id' => $telegramId,
        ], [
            'user_id' => $source->user_id,
            'agent_id' => $agent->id,
            'content' => $content,
        ]);

        if (!$reply->wasRecentlyCreated) {
            return;
        }

        try {
            Redis::publish(self::REPLY_CHANNEL, json_encode([
                'user_id' => (int) $reply->user_id,
                'message' => $this->messagePayload($reply, []),
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\Throwable $failure) {
            Log::warning('Lemon support reply could not be pushed.', ['message_id' => $reply->id, 'exception' => $failure::class]);
        }
    }

    private function messages(User $user): Builder
    {
        return SupportMessage::where('user_id', $user->id);
    }

    private function presentMessages(Collection $messages): array
    {
        if ($messages->isEmpty()) {
            return [];
        }

        $attachments = $this->attachments->forMessages($messages->pluck('id'));

        return $messages->map(fn (SupportMessage $message) => $this->messagePayload(
            $message,
            $attachments->get($message->id, collect())->map($this->attachments->present(...))->all(),
        ))->all();
    }

    private function messagePayload(SupportMessage $message, array $attachments): array
    {
        return [
            'id' => (int) $message->id,
            'content' => $message->content,
            'sender_type' => $message->agent_id === null ? 'user' : 'agent',
            'message_type' => $attachments === [] ? 'text' : 'image',
            'created_at' => $message->created_at->toIso8601String(),
            'read' => (bool) $message->is_read,
            'attachments' => $attachments,
        ];
    }
}
