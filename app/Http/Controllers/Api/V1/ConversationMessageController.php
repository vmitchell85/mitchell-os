<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Chat\ReplyProgress;
use App\Actions\Chat\ReplyToConversation;
use App\Http\Controllers\Controller;
use App\Http\Responses\ConversationReplyResponse;
use App\Jobs\AnswerChatMessage;
use App\Models\Conversation;
use App\Services\Claude\MessageRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class ConversationMessageController extends Controller
{
    /**
     * Send a message, and answer it in the background. Sending the same
     * request_id again returns the conversation instead of a second copy.
     */
    public function store(Request $request, Conversation $conversation, ReplyToConversation $replyToConversation): ConversationReplyResponse
    {
        Gate::authorize('view', $conversation);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:20000'],
            'stream' => ['sometimes', 'boolean'],
            'request_id' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $requestId = $validated['request_id'] ?? null;

        if ($requestId !== null && $conversation->messages()->where('request_id', $requestId)->exists()) {
            return new ConversationReplyResponse($conversation);
        }

        abort_if(
            $replyToConversation->unansweredMessage($conversation) !== null,
            409,
            'The last message hasn\'t been answered yet. Retry it with the reply endpoint first.',
        );

        abort_unless(ReplyProgress::for($conversation)->claim(), 409, 'Claude is still replying.');

        $conversation->messages()->create([
            'role' => MessageRole::User,
            'content' => $validated['message'],
            'request_id' => $requestId,
        ]);

        AnswerChatMessage::dispatch($conversation);

        return new ConversationReplyResponse($conversation, Response::HTTP_ACCEPTED);
    }
}
