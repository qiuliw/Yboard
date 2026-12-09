<?php

namespace Plugin\LemonSupport;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\TicketService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SupportChat
{
    public const BASE_PATH = '/api/v1/lemon-support';
    public const REPLY_CHANNEL = 'lemon-support:reply';

    public function __construct(private TicketService $tickets, private SupportAttachments $attachments)
    {
    }

    public function history(User $user, int $limit, int $offset): array
    {
        $query = $this->messages($user);
        $total = (clone $query)->count();
        $messages = $query->orderByDesc('v2_ticket_message.id')->offset($offset)->limit($limit)->get();

        return ['items' => $this->presentMessages($user, $messages), 'total' => $total];
    }

    public function unread(User $user): int
    {
        return $this->messages($user)
            ->where('v2_ticket_message.user_id', '<>', $user->id)
            ->whereNotIn('v2_ticket_message.id', DB::table('lemon_support_message_state')->where('is_read', true)->select('message_id'))
            ->count();
    }

    public function markRead(User $user, array $input): array
    {
        $values = Validator::validate($input, [
            'message_ids' => ['required', 'array', 'max:100'],
            'message_ids.*' => ['required', 'integer', 'min:1'],
        ]);

        $ids = $this->messages($user)->whereIn('v2_ticket_message.id', $values['message_ids'])
            ->where('v2_ticket_message.user_id', '<>', $user->id)
            ->pluck('v2_ticket_message.id');

        if ($ids->isNotEmpty()) {
            DB::table('lemon_support_message_state')->upsert(
                $ids->map(fn ($id) => ['message_id' => $id, 'is_read' => true])->all(),
                ['message_id'], ['is_read']
            );
        }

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

        [$ticket, $message, $event] = DB::transaction(function () use ($user, $content, $attachmentIds) {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $attachments = $this->attachments->availableFor($user, $attachmentIds);
            $body = $this->attachments->ticketBody($content, $attachments);

            $ticket = Ticket::where('user_id', $user->id)
                ->where('status', Ticket::STATUS_OPENING)->latest('id')->lockForUpdate()->first();
            if ($ticket) {
                if ((int) admin_setting('ticket_must_wait_reply', 0)
                    && (int) $ticket->messages()->latest('id')->value('user_id') === (int) $user->id) {
                    abort(409, __('Please wait for the technical enginneer to reply'));
                }
                $message = $this->tickets->reply($ticket, $body, $user->id);
                abort_if($message === false, 500, '消息保存失败。');
                $event = 'ticket.reply.user.after';
            } else {
                $ticket = $this->tickets->createTicket($user->id, 'Lemon 客服', 1, $body);
                $message = $ticket->messages()->orderByDesc('id')->firstOrFail();
                $event = 'ticket.create.after';
            }

            if ($attachments->isNotEmpty()) {
                DB::table('lemon_support_message_state')->insert(['message_id' => $message->id, 'content' => $content]);
                DB::table('lemon_support_attachments')->whereIn('id', $attachmentIds)->update(['message_id' => $message->id]);
            }

            return [$ticket, $message, $event];
        }, 3);

        try {
            HookManager::call($event, $ticket);
        } catch (\Throwable $failure) {
            Log::warning('Lemon support ticket notification failed.', ['ticket_id' => $ticket->id, 'exception' => $failure::class]);
        }

        return $this->presentMessages($user, collect([$message]))[0];
    }

    public function agentMessage(Ticket $ticket, TicketMessage $message): array
    {
        return $this->messagePayload($message, (int) $ticket->user_id, null, []);
    }

    private function messages(User $user): Builder
    {
        return TicketMessage::query()->whereHas('ticket', fn (Builder $query) => $query->where('user_id', $user->id));
    }

    private function presentMessages(User $user, Collection $messages): array
    {
        if ($messages->isEmpty()) {
            return [];
        }

        $ids = $messages->pluck('id');
        $states = DB::table('lemon_support_message_state')->whereIn('message_id', $ids)->get()->keyBy('message_id');
        $attachments = DB::table('lemon_support_attachments')->whereIn('message_id', $ids)->orderBy('id')->get()->groupBy('message_id');

        return $messages->map(fn (TicketMessage $message) => $this->messagePayload(
            $message,
            (int) $user->id,
            $states->get($message->id),
            $attachments->get($message->id, collect())->map($this->attachments->present(...))->all(),
        ))->all();
    }

    private function messagePayload(TicketMessage $message, int $ownerId, ?object $state, array $attachments): array
    {
        $isUser = (int) $message->user_id === $ownerId;

        return [
            'id' => (int) $message->id,
            'content' => $state->content ?? $message->message,
            'sender_type' => $isUser ? 'user' : 'agent',
            'message_type' => $attachments === [] ? 'text' : 'image',
            'created_at' => gmdate(DATE_ATOM, (int) $message->created_at),
            'read' => $isUser || (bool) ($state->is_read ?? false),
            'attachments' => $attachments,
        ];
    }
}
