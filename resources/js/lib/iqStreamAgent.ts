import { EventSchemas, EventType } from '@copilotkit/vue/v2';
import type { BaseEvent, Message, RunAgentInput } from '@copilotkit/vue/v2';
import { StreamAgent } from '@neuron-core/iq-stream/ag-ui';
import { createProtocolStream, subscribeToIQ } from '@neuron-core/streaming';

/**
 * What the Laravel endpoint answers with: one IQ stream for the queued run, and the token to read it.
 */
type Ticket = {
    streamId: string;
    token: string;
    url: string;
    expiresAt: number;
};

type IQStreamAgentConfig = {
    // The Laravel endpoint that queues the run and answers with its ticket.
    url: string;
    threadId: string;
    initialMessages: Message[];
    headers: Record<string, string>;
};

/**
 * An AG-UI agent for runs executed by a queue worker: it posts the run input as HttpAgent does,
 * then reads the AG-UI events the worker publishes on the IQ stream of the ticket it gets back.
 */
export function createIQStreamAgent(
    config: IQStreamAgentConfig,
): StreamAgent<Ticket> {
    return new StreamAgent<Ticket>({
        threadId: config.threadId,
        initialMessages: config.initialMessages,
        start: async (input: RunAgentInput): Promise<Ticket> => {
            const response = await fetch(config.url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    ...config.headers,
                },
                body: JSON.stringify(input),
            });

            if (!response.ok) {
                throw new Error(
                    `HTTP ${response.status}: ${await response.text()}`,
                );
            }

            return response.json();
        },
        open: readEvents,
    });
}

/**
 * The AG-UI events of the stream. Each IQ frame is a Neuron envelope: the bridge orders and reassembles
 * them, then every event is validated against the AG-UI schema before reaching CopilotKit.
 */
function readEvents(ticket: Ticket): ReadableStream<BaseEvent> {
    const reader = createProtocolStream(
        (callbacks) => subscribeToIQ(ticket.url, callbacks),
        (event) => EventSchemas.parse(event) as BaseEvent,
    ).getReader();

    let runFailed = false;

    return new ReadableStream<BaseEvent>({
        async pull(controller) {
            try {
                const { done, value } = await reader.read();

                if (done) {
                    controller.close();

                    return;
                }

                runFailed ||= value.type === EventType.RUN_ERROR;
                controller.enqueue(value);
            } catch (error) {
                // A failed run sends RUN_ERROR, then Neuron's stream.failed errors the bridge: CopilotKit already knows.
                if (runFailed) {
                    controller.close();
                } else {
                    controller.error(error);
                }
            }
        },
        cancel: (reason) => reader.cancel(reason),
    });
}
