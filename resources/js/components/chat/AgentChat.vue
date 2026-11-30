<script setup lang="ts">
import { CopilotKitProvider, HttpAgent } from '@copilotkit/vue/v2';
import type { Interrupt, Message } from '@copilotkit/vue/v2';
import '@copilotkit/vue/styles.css';
import AgentChatView from '@/components/chat/AgentChatView.vue';
import { createIQStreamAgent } from '@/lib/iqStreamAgent';

type Props = {
    // The Laravel endpoint running the agent: it streams the AG-UI events itself, or answers with an IQ-Stream ticket.
    url: string;
    // "http" reads the events from the endpoint's response, "iq-stream" from the IQ stream of its ticket.
    transport?: 'http' | 'iq-stream';
    threadId: string;
    messages: Message[];
    // The approvals a suspended run was waiting for when the page was loaded.
    pendingApprovals: Interrupt[];
};

const props = withDefaults(defineProps<Props>(), {
    transport: 'http',
});

function xsrfToken(): string {
    const cookie = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='));

    return cookie ? decodeURIComponent(cookie.split('=')[1]) : '';
}

const config = {
    url: props.url,
    threadId: props.threadId,
    // The agent clones its messages with structuredClone(), which rejects Vue's reactive proxies.
    initialMessages: JSON.parse(JSON.stringify(props.messages)),
    headers: { 'X-XSRF-TOKEN': xsrfToken() },
};

// The chat talks straight to the Laravel controller: no Copilot runtime in between.
const agent =
    props.transport === 'iq-stream'
        ? createIQStreamAgent(config)
        : new HttpAgent(config);

// As after a live interrupt, the agent refuses a new message until the approvals are answered.
agent.pendingInterrupts = JSON.parse(JSON.stringify(props.pendingApprovals));

const agents = { default: agent };
</script>

<template>
    <CopilotKitProvider :self-managed-agents="agents" :enable-inspector="false">
        <AgentChatView
            :thread-id="threadId"
            :pending-approvals="pendingApprovals"
        />
    </CopilotKitProvider>
</template>
