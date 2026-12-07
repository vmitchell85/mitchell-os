<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Chat\ReplyProgress;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationResource;
use App\Http\Responses\ConversationReplyResponse;
use App\Jobs\AnswerChatMessage;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Claude\MessageRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ConversationController extends Controller
{
    /**
     * The user's own conversations, most recently active first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return ConversationResource::collection(
            $request->user()->conversations()->latest('updated_at')->latest('id')->paginate(50),
        );
    }

    /**
     * Start a conversation with its first message, and answer it in the
     * background. Sending the same request_id again returns the
     * conversation it started instead of starting another.
     */
    public function store(Request $request): ConversationReplyResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:20000'],
            'stream' => ['sometimes', 'boolean'],
            'request_id' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $requestId = $validated['request_id'] ?? null;

        $sent = $requestId === null ? null : Message::where('request_id', $requestId)
            ->whereHas('conversation', fn ($query) => $query->whereBelongsTo($request->user()))
            ->first();

        if ($sent !== null) {
            return new ConversationReplyResponse($sent->conversation);
        }

        $conversation = $request->user()->conversations()->create([
            'title' => Str::limit($validated['message'], 60),
        ]);

        ReplyProgress::for($conversation)->claim();

        $conversation->messages()->create([
            'role' => MessageRole::User,
            'content' => $validated['message'],
            'request_id' => $requestId,
        ]);

        AnswerChatMessage::dispatch($conversation);

        return new ConversationReplyResponse($conversation, Response::HTTP_CREATED);
    }

    public function show(Conversation $conversation): ConversationResource
    {
        Gate::authorize('view', $conversation);

        return new ConversationResource($conversation->load(['messages' => fn ($query) => $query->oldest('id')]));
    }
}
