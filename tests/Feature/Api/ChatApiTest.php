<?php

use App\Actions\Chat\ReplyProgress;
use App\Jobs\AnswerChatMessage;
use App\Jobs\GenerateConversationTitle;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Claude\MessageRole;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Queue::fake([GenerateConversationTitle::class]);
});

it('rejects requests without a token', function () {
    $this->getJson(route('api.v1.conversations.index'))->assertUnauthorized();
});

it('lists only the token owner\'s conversations', function () {
    $user = Sanctum::actingAs(User::factory()->create());
    Conversation::factory()->for($user)->create(['title' => 'Weekend plans']);
    Conversation::factory()->create(['title' => 'Someone else\'s secret']);

    $response = $this->getJson(route('api.v1.conversations.index'));

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'Weekend plans');
});

it('returns 404 for another user\'s conversation', function () {
    Sanctum::actingAs(User::factory()->create());
    $conversation = Conversation::factory()->create();

    $this->getJson(route('api.v1.conversations.show', $conversation))->assertNotFound();
    $this->postJson(route('api.v1.conversations.messages.store', $conversation), ['message' => 'Hi'])->assertNotFound();
    $this->postJson(route('api.v1.conversations.reply', $conversation))->assertNotFound();
});

it('starts a conversation and answers it as the token owner, with the household tools', function () {
    $user = Sanctum::actingAs(User::factory()->create());
    $captured = fakeClaudeProcess(claudeFixture('stream-web-search.jsonl'));

    $response = $this->postJson(route('api.v1.conversations.store'), ['message' => 'What is the top headline?']);

    $response->assertCreated()
        ->assertJsonPath('data.title', 'What is the top headline?')
        ->assertJsonPath('data.messages.0.role', 'user')
        ->assertJsonPath('data.messages.1.role', 'assistant')
        ->assertJsonPath('data.messages.1.content', 'The top story is a by-election result.');
    expect($user->conversations()->sole()->claude_session_id)->toBe('539a1777-5933-47e9-832a-fa0e4010c2d3');
    expect($captured->process->environment['HOUSEHOLD_USER_ID'])->toBe((string) $user->id);
    Queue::assertPushed(GenerateConversationTitle::class);
});

it('continues a conversation by resuming its claude session', function () {
    $captured = fakeClaudeProcess(claudeFixture('stream-web-search.jsonl'));
    $conversation = Conversation::factory()->withSession()->create();
    Message::factory()->for($conversation)->create();
    Message::factory()->fromAssistant()->for($conversation)->create();
    Sanctum::actingAs($conversation->user);

    $response = $this->postJson(route('api.v1.conversations.messages.store', $conversation), ['message' => 'And the weather?']);

    $response->assertAccepted()->assertJsonCount(4, 'data.messages');
    expect(claudeOption($captured->process->command, '--resume'))->toBe($conversation->claude_session_id);
    expect($captured->process->input)->toBe('And the weather?');
});

it('streams the reply as server-sent events', function () {
    fakeClaudeProcess(claudeFixture('stream-web-search.jsonl'));
    $user = Sanctum::actingAs(User::factory()->create());

    $response = $this->postJson(route('api.v1.conversations.store'), ['message' => 'What is the top headline?', 'stream' => true]);

    $response->assertCreated()->assertHeader('Content-Type', 'text/event-stream; charset=utf-8');
    $content = $response->streamedContent();
    $conversation = $user->conversations()->sole();
    expect($content)
        ->toContain("event: conversation\ndata: {\"id\":{$conversation->id},")
        ->toContain("event: text\ndata: {\"text\":\"The top story is a by-election result.\"}")
        ->toContain("event: done\ndata: {\"message\":{\"id\":");
    expect($conversation->messages()->where('role', MessageRole::Assistant)->sole()->content)->toBe('The top story is a by-election result.');
});

it('streams a reply that the queue worker is still writing as it goes', function () {
    Queue::fake([AnswerChatMessage::class]);
    Sleep::fake();
    $user = Sanctum::actingAs(User::factory()->create());
    $steps = [
        fn (Conversation $conversation) => ReplyProgress::for($conversation)->usingTool('Searching the web…'),
        fn (Conversation $conversation) => ReplyProgress::for($conversation)->append('The top story '),
        fn (Conversation $conversation) => ReplyProgress::for($conversation)->append('is a by-election.'),
        function (Conversation $conversation) {
            $conversation->messages()->create(['role' => MessageRole::Assistant, 'content' => 'The top story is a by-election.']);
            ReplyProgress::for($conversation)->clear();
        },
    ];
    Sleep::whenFakingSleep(function () use (&$steps, $user) {
        if ($step = array_shift($steps)) {
            $step($user->conversations()->sole());
        }
    });

    $content = $this->postJson(route('api.v1.conversations.store'), ['message' => 'What is the top headline?', 'stream' => true])
        ->streamedContent();

    expect($content)
        ->toContain("event: status\ndata: {\"text\":\"Searching the web…\"}")
        ->toContain("event: text\ndata: {\"text\":\"The top story \"}")
        ->toContain("event: text\ndata: {\"text\":\"is a by-election.\"}")
        ->toContain("event: done\ndata: {\"message\":{\"id\":")
        ->not->toContain('The top story is a by-election."}');
    Queue::assertPushed(AnswerChatMessage::class);
});

it('streams the error when the reply fails', function () {
    Queue::fake([AnswerChatMessage::class]);
    Sleep::fake();
    $user = Sanctum::actingAs(User::factory()->create());
    Sleep::whenFakingSleep(fn () => ReplyProgress::for($user->conversations()->sole())->fail('Claude exited with code 1: Not logged in'));

    $content = $this->postJson(route('api.v1.conversations.store'), ['message' => 'Hello?', 'stream' => true])
        ->streamedContent();

    expect($content)->toContain("event: error\ndata: {\"message\":\"Claude exited with code 1: Not logged in\"}");
});

it('keeps the question and reports the failure when claude fails, so it can be retried', function () {
    Exceptions::fake();
    fakeClaudeProcess(exitCode: 1, errorOutput: 'Not logged in');
    $user = Sanctum::actingAs(User::factory()->create());

    $response = $this->postJson(route('api.v1.conversations.store'), ['message' => 'Hello?']);

    $conversation = $user->conversations()->sole();
    $response->assertCreated()
        ->assertJsonPath('data.replying', false)
        ->assertJsonPath('data.reply_error', 'Claude exited with code 1: Not logged in');
    expect($conversation->messages()->sole()->role)->toBe(MessageRole::User);

    fakeClaudeProcess(claudeFixture('stream-web-search.jsonl'));

    $this->postJson(route('api.v1.conversations.reply', $conversation))
        ->assertAccepted()
        ->assertJsonCount(2, 'data.messages')
        ->assertJsonPath('data.replying', false)
        ->assertJsonPath('data.reply_error', null);
});

it('answers in the background and says the reply is on its way', function () {
    Queue::fake([AnswerChatMessage::class]);
    $conversation = Conversation::factory()->create();
    Sanctum::actingAs($conversation->user);

    $response = $this->postJson(route('api.v1.conversations.messages.store', $conversation), ['message' => 'Hello?']);

    $response->assertAccepted()
        ->assertJsonCount(1, 'data.messages')
        ->assertJsonPath('data.replying', true)
        ->assertJsonPath('data.reply_error', null);
    Queue::assertPushed(AnswerChatMessage::class, fn (AnswerChatMessage $job) => $job->conversation->is($conversation));
    $this->getJson(route('api.v1.conversations.show', $conversation))->assertJsonPath('data.replying', true);
});

it('does not post a message twice when the app retries the same request', function () {
    Queue::fake([AnswerChatMessage::class]);
    $conversation = Conversation::factory()->create();
    Sanctum::actingAs($conversation->user);
    $send = ['message' => 'Add milk', 'request_id' => 'send-1'];

    $this->postJson(route('api.v1.conversations.messages.store', $conversation), $send)->assertAccepted();
    $this->postJson(route('api.v1.conversations.messages.store', $conversation), $send)
        ->assertOk()
        ->assertJsonCount(1, 'data.messages');

    expect($conversation->messages()->sole()->request_id)->toBe('send-1');
    Queue::assertPushed(AnswerChatMessage::class, 1);
});

it('does not start a conversation twice when the app retries the same request', function () {
    Queue::fake([AnswerChatMessage::class]);
    $user = Sanctum::actingAs(User::factory()->create());
    $send = ['message' => 'Dinner ideas?', 'request_id' => 'start-1'];

    $first = $this->postJson(route('api.v1.conversations.store'), $send)->assertCreated();
    $this->postJson(route('api.v1.conversations.store'), $send)
        ->assertOk()
        ->assertJsonPath('data.id', $first->json('data.id'));

    expect($user->conversations()->count())->toBe(1);
    Queue::assertPushed(AnswerChatMessage::class, 1);
});

it('does not match another user\'s request id', function () {
    Queue::fake([AnswerChatMessage::class]);
    $theirs = Conversation::factory()->create();
    Message::factory()->for($theirs)->create(['request_id' => 'start-1']);
    $user = Sanctum::actingAs(User::factory()->create());

    $this->postJson(route('api.v1.conversations.store'), ['message' => 'Dinner ideas?', 'request_id' => 'start-1'])->assertCreated();

    expect($user->conversations()->count())->toBe(1);
});

it('refuses a new message while claude is still replying', function () {
    Queue::fake([AnswerChatMessage::class]);
    $conversation = Conversation::factory()->create();
    Message::factory()->fromAssistant()->for($conversation)->create();
    ReplyProgress::for($conversation)->begin();
    Sanctum::actingAs($conversation->user);

    $this->postJson(route('api.v1.conversations.messages.store', $conversation), ['message' => 'Hello?'])->assertConflict();

    expect($conversation->messages()->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('refuses a new message while the last one is unanswered', function () {
    fakeClaudeProcess();
    $conversation = Conversation::factory()->create();
    Message::factory()->for($conversation)->create();
    Sanctum::actingAs($conversation->user);

    $this->postJson(route('api.v1.conversations.messages.store', $conversation), ['message' => 'Hello?'])->assertConflict();

    expect($conversation->messages()->count())->toBe(1);
    Process::assertNothingRan();
});

it('rejects an empty message', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson(route('api.v1.conversations.store'), ['message' => ''])->assertJsonValidationErrors('message');
});

it('refuses to retry while claude is still replying', function () {
    fakeClaudeProcess();
    $conversation = Conversation::factory()->create();
    Message::factory()->for($conversation)->create();
    ReplyProgress::for($conversation)->begin();
    Sanctum::actingAs($conversation->user);

    $this->postJson(route('api.v1.conversations.reply', $conversation))->assertConflict();

    Process::assertNothingRan();
});
