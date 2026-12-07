<?php

namespace App\Http\Resources;

use App\Actions\Chat\ReplyProgress;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'messages' => MessageResource::collection($this->whenLoaded('messages')),
            // Where Claude's reply to the latest message is, for an app polling the conversation.
            $this->mergeWhen($this->relationLoaded('messages'), function (): array {
                $progress = ReplyProgress::for($this->resource)->get();

                return [
                    'replying' => $progress !== null && $progress['error'] === null,
                    'reply_error' => $progress['error'] ?? null,
                ];
            }),
        ];
    }
}
