<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Chat\ReplyProgress;
use App\Actions\Chat\ReplyToConversation;
use App\Http\Controllers\Controller;
use App\Http\Responses\ConversationReplyResponse;
use App\Jobs\AnswerChatMessage;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class ConversationReplyController extends Controller
{
    /**
     * Try again to answer the latest message, after Claude failed to. The
     * reply is written in the background.
     */
    public function __invoke(Request $request, Conversation $conversation, ReplyToConversation $replyToConversation): ConversationReplyResponse
    {
        Gate::authorize('view', $conversation);

        $request->validate([
            'stream' => ['sometimes', 'boolean'],
        ]);

        if ($replyToConversation->unansweredMessage($conversation) === null) {
            return new ConversationReplyResponse($conversation);
        }

        abort_unless(ReplyProgress::for($conversation)->claim(), 409, 'Claude is still replying.');

        AnswerChatMessage::dispatch($conversation);

        return new ConversationReplyResponse($conversation, Response::HTTP_ACCEPTED);
    }
}
