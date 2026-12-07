<?php

namespace App\Models;

use App\Services\Claude\MessageRole;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Touches;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $conversation_id
 * @property int|null $claude_run_id
 * @property MessageRole $role
 * @property string $content
 * @property string|null $request_id The client's ID for the send, so a retried request doesn't post the message twice.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['role', 'content', 'request_id', 'claude_run_id'])]
#[Touches(['conversation'])]
class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => MessageRole::class,
        ];
    }

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * The run that produced this message, for assistant messages.
     *
     * @return BelongsTo<ClaudeRun, $this>
     */
    public function claudeRun(): BelongsTo
    {
        return $this->belongsTo(ClaudeRun::class);
    }
}
