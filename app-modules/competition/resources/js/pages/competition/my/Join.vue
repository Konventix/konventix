<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { store as holderStore } from '@/routes/admission/holder';
import { store as joinStore } from '@/routes/competition/my/join';
import { edit as editLinkedAccounts } from '@/routes/linked-accounts';

/**
 * Join by invite code (design §5.2, §10) — the only self-service way onto a
 * roster.
 *
 * The field is prefilled from `?code=`, so a captain can paste one link into
 * Discord instead of a code eight people have to retype. Normalising happens
 * on the server as well; what happens here is only so the field shows the
 * same characters the server will look up — spaces and dashes out, upper
 * case, eight characters.
 *
 * Copy comes from the catalog (ADR-0068).
 *
 * One refusal carries a second key, `linkedAccount` (design §5.6): the team
 * plays a competition that requires a linked account the person has not
 * linked. The page then links to the account settings below the error.
 *
 * Only a ticket in one's own name lets somebody onto a roster (D-CMP-40), and
 * a booking's tickets have no holder until somebody is named on them
 * (D-CMP-49). For every event of the brand where the person bought a ticket
 * nobody is named on and holds none, the page offers "Dieses Ticket mir
 * zuweisen": one click on Admission's own `admission.holder.store`. The
 * answer comes back to this page with the code still in the field, and the
 * join continues. The code itself is not looked at for the offer.
 *
 * a11y: the error is linked to the field through `aria-describedby` and
 * `aria-invalid`, per `.ai/rules/js.md` — the public pages target WCAG 2.1 AA
 * whatever the operator's own exemption says (ADR-0055).
 */
const props = defineProps<{
    code: string;
    unnamedTickets: Konventix.Competition.Data.UnnamedTicketData[];
}>();

const form = useForm({ code: props.code ?? '' });

const page = usePage();

/** The provider the refused join asked for, e.g. "Steam" (design §5.6). */
const missingLinkedAccount = computed<string | undefined>(
    () => page.props.errors?.linkedAccount,
);

const nonAlphanumeric = /[^A-Za-z0-9]/g;

function normalize(value: string): string {
    return value.replace(nonAlphanumeric, '').toUpperCase().slice(0, 8);
}

function submit(): void {
    form.code = normalize(form.code);
    form.post(joinStore().url, { preserveScroll: true });
}

/** Admission's refusal of "this one is mine" (`HolderController`). */
const holderError = computed<string | undefined>(
    () => page.props.errors?.holder,
);

const assigning = ref<string | null>(null);

function assignTicketToMe(admissionId: string): void {
    router.post(
        holderStore(admissionId).url,
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (assigning.value = admissionId),
            onFinish: () => (assigning.value = null),
        },
    );
}
</script>

<template>
    <Head :title="$t('Join a team')" />

    <div class="mx-auto w-full max-w-md px-4 py-6">
        <Heading
            as="h1"
            :title="$t('Join a team')"
            :description="$t('Enter the invite code your captain shared.')"
        />

        <section
            v-if="props.unnamedTickets.length > 0"
            class="mb-6 flex flex-col gap-3 rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 shadow-surfaces-flat"
            aria-labelledby="unnamed-tickets-heading"
        >
            <h2 id="unnamed-tickets-heading" class="font-medium text-text">
                {{ $t('A ticket without a name') }}
            </h2>
            <p id="unnamed-tickets-hint" class="text-sm text-text-muted">
                {{
                    $t(
                        'Only a ticket in your own name lets you join a team. You bought one that has no name on it yet:',
                    )
                }}
            </p>
            <ul class="flex flex-col gap-2">
                <li
                    v-for="ticket in props.unnamedTickets"
                    :key="ticket.admissionId"
                    class="flex flex-wrap items-center justify-between gap-2"
                >
                    <span class="text-sm text-text">{{
                        ticket.eventName
                    }}</span>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="assigning !== null"
                        :aria-describedby="
                            holderError
                                ? 'unnamed-tickets-hint unnamed-tickets-error'
                                : 'unnamed-tickets-hint'
                        "
                        @click="assignTicketToMe(ticket.admissionId)"
                    >
                        {{ $t('Assign this ticket to me') }}
                        <span class="sr-only">({{ ticket.eventName }})</span>
                    </Button>
                </li>
            </ul>
            <InputError id="unnamed-tickets-error" :message="holderError" />
        </section>

        <form class="flex flex-col gap-4" @submit.prevent="submit">
            <div class="flex flex-col gap-2">
                <Label for="invite-code">{{ $t('Invite code') }}</Label>
                <Input
                    id="invite-code"
                    v-model="form.code"
                    name="code"
                    autocomplete="off"
                    autocapitalize="characters"
                    spellcheck="false"
                    maxlength="32"
                    class="font-mono tracking-[0.3em] uppercase"
                    :aria-invalid="form.errors.code ? 'true' : undefined"
                    :aria-describedby="
                        form.errors.code
                            ? 'invite-code-error'
                            : 'invite-code-hint'
                    "
                    @blur="form.code = normalize(form.code)"
                />
                <p id="invite-code-hint" class="text-sm text-text-muted">
                    {{
                        $t(
                            'Eight characters. 0, O, 1 and I never appear in codes.',
                        )
                    }}
                </p>
                <InputError
                    id="invite-code-error"
                    :message="form.errors.code"
                />
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Playing locks your ticket, so you cannot pass it on to someone else. It is released when you leave the team or the tournament is over.',
                        )
                    }}
                </p>
                <p v-if="missingLinkedAccount" class="text-sm text-text">
                    <Link
                        :href="editLinkedAccounts().url"
                        class="underline underline-offset-4"
                        >{{
                            $t('Link your :provider account', {
                                provider: missingLinkedAccount,
                            })
                        }}</Link
                    >
                </p>
            </div>

            <Button
                type="submit"
                :disabled="form.processing || form.code.length === 0"
            >
                {{ $t('Join') }}
            </Button>
        </form>
    </div>
</template>
