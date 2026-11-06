<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import type { InertiaForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { revokeAll } from '@/routes/admin/mcp-clients';

/** One card of the operator settings; edits the page's own form. */
const props = defineProps<{
    form: InertiaForm<{
        signupsOpen: boolean;
        apiEnabled: boolean;
        mcpEnabled: boolean;
    }>;
    /**
     * The environment has closed signups for the whole instance
     * (`SIGNUPS_ENABLED=false`). The switch still saves, but cannot
     * re-open them — so the card says so beside it.
     */
    signupsForcedClosed: boolean;
    /** The operator's MCP host (D-MCP-06), set at install; null means no MCP. */
    mcpHost: string | null;
}>();

const form = props.form;

// Ending every MCP connection is a separate act from the switch (the switch
// alone revokes nothing), with its own two-step confirmation.
const revokeForm = useForm({});
const confirmingRevoke = ref(false);

function revokeAllConnections(): void {
    revokeForm.post(revokeAll().url, {
        preserveScroll: true,
        onFinish: () => {
            confirmingRevoke.value = false;
        },
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Accounts') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid gap-4">
            <div class="flex items-start gap-3">
                <Checkbox id="signupsOpen" v-model="form.signupsOpen" />
                <div class="grid gap-1">
                    <Label for="signupsOpen">
                        {{ $t('Let visitors create accounts') }}
                    </Label>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Off, the sign-up form and the Steam sign-up step tell a stranger that sign-up is closed. People who already have an account log in as before. An account is the person’s, so this applies on every brand host at once.',
                            )
                        }}
                    </p>
                    <!--
                        Always rendered so a screen reader has a live
                        region to observe when the environment's cap
                        is what decides (ADR-0055); only its text
                        comes and goes.
                    -->
                    <p
                        class="text-xs text-warning"
                        role="status"
                        data-test="signups-forced-closed"
                    >
                        <template v-if="signupsForcedClosed">
                            {{
                                $t(
                                    'Sign-up is closed by this instance’s configuration (SIGNUPS_ENABLED). The switch is saved, but cannot open it.',
                                )
                            }}
                        </template>
                    </p>
                </div>
                <InputError :message="form.errors.signupsOpen" />
            </div>
            <div class="flex items-start gap-3">
                <Checkbox id="apiEnabled" v-model="form.apiEnabled" />
                <div class="grid gap-1">
                    <Label for="apiEnabled">
                        {{ $t('Token API enabled') }}
                    </Label>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'Switched off, every API request is refused with 403; tokens stay and work again when switched back on.',
                            )
                        }}
                    </p>
                </div>
                <InputError :message="form.errors.apiEnabled" />
            </div>
            <div class="flex items-start gap-3">
                <Checkbox id="mcpEnabled" v-model="form.mcpEnabled" />
                <div class="grid gap-1">
                    <Label for="mcpEnabled">
                        {{ $t('MCP server enabled') }}
                    </Label>
                    <p
                        class="text-xs text-text-muted"
                        data-test="mcp-host-hint"
                    >
                        <template v-if="mcpHost">
                            {{
                                $t(
                                    'AI clients such as Claude connect at :host and act with the rights of the person who approves them. Switched off, the host answers with an error.',
                                    { host: mcpHost },
                                )
                            }}
                        </template>
                        <template v-else>
                            {{
                                $t(
                                    'No MCP host is configured for this instance, so the switch has no effect. The host is set at install.',
                                )
                            }}
                        </template>
                    </p>
                </div>
                <InputError :message="form.errors.mcpEnabled" />
            </div>
            <div
                v-if="mcpHost"
                class="grid gap-2 pl-7"
                data-test="mcp-revoke-all"
            >
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Switching the MCP server off does not end any connection: every approval stays stored and works again when the switch is turned back on. To end all connections now, revoke them here; each person then approves again.',
                        )
                    }}
                </p>
                <div class="flex items-center gap-2">
                    <Button
                        v-if="!confirmingRevoke"
                        type="button"
                        variant="outline"
                        data-test="mcp-revoke-all-start"
                        @click="confirmingRevoke = true"
                    >
                        {{ $t('Revoke all MCP connections') }}
                    </Button>
                    <template v-else>
                        <Button
                            type="button"
                            variant="destructive"
                            :disabled="revokeForm.processing"
                            data-test="mcp-revoke-all-confirm"
                            @click="revokeAllConnections"
                        >
                            {{ $t('Yes, end all connections') }}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            @click="confirmingRevoke = false"
                        >
                            {{ $t('Cancel') }}
                        </Button>
                    </template>
                </div>
            </div>
        </CardContent>
    </Card>
</template>
