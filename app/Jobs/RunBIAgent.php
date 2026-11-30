<?php

namespace App\Jobs;

use App\Neuron\BIAgent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use IQStream\Exceptions\IQError;
use IQStream\IQClient;
use NeuronAI\Agent\Adapters\AGUIAdapter;
use NeuronAI\Agent\Frontend\AGUIInputTranslator;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Workflow\Streaming\Channel\IQStreamChannel;
use RuntimeException;
use Throwable;

class RunBIAgent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    /**
     * @param  string  $streamId  The IQ stream of the ticket the browser subscribes with: one per dispatch, since a stream carries a single segment
     * @param  list<array<string, mixed>>  $messages  The AG-UI messages currently displayed by the frontend
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $resume  The approval decisions continuing a suspended run
     * @param  list<array<string, mixed>>  $tools  The AG-UI declarations of the tools the frontend executes
     * @param  bool  $continuation  Whether approval decisions or frontend tool results continue a suspended run
     */
    public function __construct(
        public string $threadId,
        public string $runId,
        public string $streamId,
        public string $prompt,
        public array $messages = [],
        public array $state = [],
        public array $resume = [],
        public array $tools = [],
        public bool $continuation = false,
    ) {}

    /**
     * Run the agent in the background, publishing its AG-UI events to the IQ stream the browser reads.
     */
    public function handle(IQClient $iq): void
    {
        Log::debug('AI Agent Running In a Background Job!');

        // IQ keeps the frames of a running stream, so the browser may subscribe before or after the first publish.
        // The events are delivered to the channel while they are consumed: stream() is lazy, run() consumes eagerly.
        $agent = BIAgent::make(workflowId: $this->threadId)
            ->setStreamAdapter(fn (): AGUIAdapter => $this->adapter())
            ->setChannel(fn (): IQStreamChannel => new IQStreamChannel($iq, $this->streamId))
            ->addFrontendTools((new AGUIInputTranslator)->tools(['tools' => $this->tools]));

        if ($this->continuation) {
            // The translator reads any "resume" key as approval decisions, so frontend tool results must be sent without it.
            $payload = $this->resume === [] ? ['messages' => $this->messages] : ['messages' => $this->messages, 'resume' => $this->resume];

            $agent->submitInputs($payload, new AGUIInputTranslator)->run();

            return;
        }

        $agent->chat(new UserMessage($this->prompt), true);
    }

    /**
     * Failures during the run are published by the agent itself. This covers the ones
     * happening around it (e.g. the job timeout), so the browser is never left waiting.
     */
    public function failed(?Throwable $exception): void
    {
        $channel = new IQStreamChannel(app(IQClient::class), $this->streamId);
        $exception ??= new RuntimeException('The run failed.');

        try {
            foreach ($this->adapter()->error($exception) as $event) {
                $channel->send($event);
            }

            $channel->failed($exception, $this->threadId);
        } catch (IQError $error) {
            // A run that failed inside its segment already sent RUN_ERROR and closed the stream.
            if ($error->errorCode !== 'stream_closed') {
                report($error);
            }
        }
    }

    protected function adapter(): AGUIAdapter
    {
        return new AGUIAdapter($this->threadId, $this->runId, $this->messages, $this->state);
    }
}
