<?php

namespace App\Http\Controllers;

use App\Http\Requests\RunAgentRequest;
use App\Jobs\RunBIAgent;
use App\Models\ChatMessage;
use App\Neuron\BIAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use IQStream\IQClient;
use NeuronAI\Agent\Adapters\AGUIAdapter;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Exceptions\InputTranslationException;
use NeuronAI\Workflow\WorkflowEngine;

class ChatBackgroundController extends Controller
{
    /**
     * Show the chat page, restoring the messages of the current conversation.
     */
    public function show(Request $request, MessageStoreInterface $messageStore, WorkflowEngine $workflowEngine): Response
    {
        $threadId = $this->currentThreadId($request);

        // The whole conversation, archived messages included, and the pending interruption of the thread's run.
        $page = (new AGUIAdapter($threadId))->hydrate($messageStore->loadAll($threadId), $workflowEngine->inspect($threadId));

        return Inertia::render('ChatBackground', [
            'threadId' => $threadId,
            'messages' => $page['messages'],
            'pendingApprovals' => $page['interrupts'],
        ]);
    }

    /**
     * Start a new conversation.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->session()->put('chat_thread_id', $this->newThreadId($request));

        return to_route('chat-background');
    }

    /**
     * Queue the agent run and answer with the IQ ticket the browser reads its AG-UI events with.
     */
    public function stream(RunAgentRequest $request, IQClient $iq): JsonResponse
    {
        $threadId = $request->string('threadId')->toString();

        // The frontend tools are validated here, so a malformed declaration is a plain HTTP error instead of a failed job.
        try {
            BIAgent::make(workflowId: $threadId)->addFrontendTools($request->frontendTools());
        } catch (InputTranslationException $exception) {
            abort(400, $exception->getMessage());
        }

        // A new stream for every dispatch, a continuation included: a closed stream takes no other segment.
        // The ticket is the browser's authorization to read that stream, and only this authorized request mints it.
        $ticket = $iq->ticket();

        dispatch(new RunBIAgent(
            $threadId,
            $request->string('runId')->toString(),
            $ticket->streamId->value,
            $request->prompt(),
            $request->messages(),
            $request->array('state'),
            array_values($request->array('resume')),
            array_values($request->array('tools')),
            $request->isContinuation(),
        ));

        return response()->json($ticket, 202);
    }

    /**
     * The conversation in progress: the one in session, otherwise the last one the user had.
     */
    protected function currentThreadId(Request $request): string
    {
        $threadId = $request->session()->get('chat_thread_id')
            ?? ChatMessage::query()
                ->where('thread_id', 'like', "user-{$request->user()->id}-%")
                ->latest('id')
                ->value('thread_id')
            ?? $this->newThreadId($request);

        $request->session()->put('chat_thread_id', $threadId);

        return $threadId;
    }

    protected function newThreadId(Request $request): string
    {
        return "user-{$request->user()->id}-".Str::uuid();
    }
}
