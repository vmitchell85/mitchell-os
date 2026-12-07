<?php

namespace App\Http\Responses;

use App\Actions\Chat\ReplyProgress;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Services\Claude\MessageRole;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A conversation whose reply is written by the queued AnswerChatMessage job,
 * so it never depends on the request staying open. As JSON, it's returned
 * at once, with `replying` and `reply_error` saying where the reply is. When
 * the request asks to stream, it follows the job as server-sent events:
 * `conversation`, then `status` and `text` as Claude works, then `done` with
 * the saved message or `error`.
 */
class ConversationReplyResponse implements Responsable
{
    /**
     * How often the stream checks on the reply.
     */
    public const int PollMilliseconds = 250;

    /**
     * How often an idle stream sends a comment, so proxies don't close it
     * while Claude is busy with a tool.
     */
    public const int KeepAliveSeconds = 15;

    public function __construct(
        protected Conversation $conversation,
        protected int $status = Response::HTTP_OK,
    ) {}

    /**
     * Create an HTTP response that represents the object.
     *
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        return $request->boolean('stream') ? $this->streamed($request) : $this->json($request);
    }

    protected function json(Request $request): JsonResponse
    {
        return (new ConversationResource($this->conversation->load(['messages' => fn ($query) => $query->oldest('id')])))
            ->response($request)
            ->setStatusCode($this->status);
    }

    protected function streamed(Request $request): StreamedResponse
    {
        return response()->stream(function () use ($request): void {
            $this->send('conversation', ['id' => $this->conversation->id, 'title' => $this->conversation->title]);

            $progress = ReplyProgress::for($this->conversation);
            $sentText = '';
            $sentStatus = null;
            $lastSentAt = microtime(true);
            $deadline = microtime(true) + (int) config('claude.timeout') + 60;

            while (true) {
                $current = $progress->get();

                if ($current === null) {
                    $this->finish($request, $sentText);

                    return;
                }

                if ($current['error'] !== null) {
                    $this->send('error', ['message' => $current['error']]);

                    return;
                }

                if ($current['status'] !== null && $current['status'] !== $sentStatus) {
                    $this->send('status', ['text' => $current['status']]);
                    $sentStatus = $current['status'];
                    $lastSentAt = microtime(true);
                }

                if (strlen($current['text']) > strlen($sentText) && str_starts_with($current['text'], $sentText)) {
                    $this->send('text', ['text' => substr($current['text'], strlen($sentText))]);
                    $sentText = $current['text'];
                    $lastSentAt = microtime(true);
                }

                if (microtime(true) - $lastSentAt >= self::KeepAliveSeconds) {
                    $this->write(": keep-alive\n\n");
                    $lastSentAt = microtime(true);
                }

                if (connection_aborted()) {
                    return;
                }

                if (microtime(true) >= $deadline) {
                    $this->send('error', ['message' => __('Claude is taking longer than expected. The reply will still be saved if it finishes.')]);

                    return;
                }

                Sleep::for(self::PollMilliseconds)->milliseconds();
            }
        }, $this->status, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * The job has finished: send the saved reply, including any text this
     * stream didn't see being written, or say why there isn't one.
     */
    protected function finish(Request $request, string $sentText): void
    {
        $reply = $this->conversation->messages()->latest('id')->first();

        if ($reply?->role !== MessageRole::Assistant) {
            $this->send('error', ['message' => __('The reply was interrupted. Try again.')]);

            return;
        }

        if ($sentText === '') {
            $this->send('text', ['text' => $reply->content]);
        }

        $this->send('done', ['message' => (new MessageResource($reply))->resolve($request)]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function send(string $event, array $data): void
    {
        $this->write("event: {$event}\ndata: ".json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n\n");
    }

    protected function write(string $output): void
    {
        echo $output;

        if (ob_get_level() > 0) {
            ob_flush();
        }

        flush();
    }
}
