<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ShieldAlert } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

/**
 * Consent for an AI client (ADR-0096, D-MCP-02). The client's name is chosen
 * by whoever registered it, so it is shown as plain text beside the host the
 * browser will return to: the host is the part nobody can pick freely.
 */
const props = defineProps<{
    error?: string;
    client?: { name: string; firstConnection: boolean };
    redirectHost?: string;
    redirectLoopback?: boolean;
    organisation?: string;
    person?: { name: string; email: string };
    nonce?: string;
    decideUrl?: string;
}>();

defineOptions({
    layout: {
        title: 'Connect an application',
        description: 'An application asks to work with your account.',
    },
});

const form = useForm({ nonce: props.nonce ?? '', decision: '' });

function decide(decision: 'approve' | 'deny') {
    form.decision = decision;
    form.post(props.decideUrl ?? '', { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('Connect an application')" />

    <div v-if="error" class="grid gap-4" data-test="mcp-consent-error">
        <p class="text-sm" role="alert">{{ error }}</p>
    </div>

    <div v-else-if="client" class="grid gap-5" data-test="mcp-consent">
        <p class="text-sm">
            {{
                $t(':name wants to connect to :organisation as :person.', {
                    name: client.name,
                    organisation: organisation ?? '',
                    person: person?.name ?? '',
                })
            }}
        </p>

        <dl
            class="grid gap-2 rounded-surfaces-panel edge-surfaces border-border p-3 text-sm"
        >
            <div class="grid gap-0.5">
                <dt class="text-text-muted">{{ $t('Application') }}</dt>
                <dd class="font-medium break-words" data-test="client-name">
                    {{ client.name }}
                </dd>
            </div>
            <div class="grid gap-0.5">
                <dt class="text-text-muted">
                    {{ $t('You will be sent back to') }}
                </dt>
                <dd class="font-medium break-all" data-test="redirect-host">
                    {{ redirectHost }}
                    <span v-if="redirectLoopback" class="text-text-muted">
                        ({{ $t('an application on this computer') }})
                    </span>
                </dd>
            </div>
            <div class="grid gap-0.5">
                <dt class="text-text-muted">{{ $t('Signed in as') }}</dt>
                <dd>{{ person?.email }}</dd>
            </div>
        </dl>

        <div class="flex gap-2 text-sm" role="note">
            <ShieldAlert class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
            <p data-test="acts-with-your-rights">
                {{
                    $t(
                        'If you approve, this application acts with your rights: it can read and change everything you can, in every brand where you hold a role, until you disconnect it in your account. Only approve applications you started yourself.',
                    )
                }}
            </p>
        </div>

        <p v-if="client.firstConnection" class="text-xs text-text-muted">
            {{
                $t(
                    'This application has not been connected to your organisation before.',
                )
            }}
        </p>

        <div class="grid gap-2">
            <Button
                :disabled="form.processing"
                data-test="approve"
                @click="decide('approve')"
            >
                <Spinner
                    v-if="form.processing && form.decision === 'approve'"
                />
                {{ $t('Approve') }}
            </Button>
            <Button
                variant="outline"
                :disabled="form.processing"
                data-test="deny"
                @click="decide('deny')"
            >
                {{ $t('Cancel') }}
            </Button>
        </div>
    </div>
</template>
