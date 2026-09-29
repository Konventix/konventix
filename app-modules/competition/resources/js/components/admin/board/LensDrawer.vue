<script setup lang="ts">
import { ref } from 'vue';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { roundLabel } from '../desk/matchLabel';

/**
 * The participant lens (board design §7.2): a drawer on the right, closed by
 * default. A person expands to their open matches; each opens the block
 * modal on its Tree tab with the match in view.
 */
const open = defineModel<boolean>('open', { required: true });
const props = defineProps<{
    lens: Konventix.Competition.Data.BoardPersonData[];
}>();
const emit = defineEmits<{ match: [stageId: string, matchId: string] }>();
const expanded = ref<string | null>(null);
</script>

<template>
    <Sheet v-model:open="open">
        <SheetContent side="right" class="w-full max-w-md overflow-y-auto">
            <SheetHeader>
                <SheetTitle>{{ $t('People') }}</SheetTitle>
            </SheetHeader>
            <ul class="flex flex-col gap-1 p-2 text-sm">
                <li
                    v-for="person in props.lens"
                    :key="person.userId"
                    class="rounded-md border border-border"
                >
                    <button
                        type="button"
                        class="flex w-full items-center justify-between gap-2 p-2 text-left"
                        :aria-expanded="expanded === person.userId"
                        @click="
                            expanded =
                                expanded === person.userId
                                    ? null
                                    : person.userId
                        "
                    >
                        <span>{{ person.name }}</span>
                        <span class="text-xs text-text-muted">
                            {{
                                $t(':load playable · :blocks stages', {
                                    load: String(person.load),
                                    blocks: String(person.blocks),
                                })
                            }}
                            <template v-if="person.liveMatch">
                                ·
                                {{
                                    $t('live in :competition', {
                                        competition:
                                            person.liveMatch.competitionName,
                                    })
                                }}</template
                            >
                        </span>
                    </button>
                    <ul
                        v-if="expanded === person.userId"
                        class="flex flex-col gap-1 border-t border-border p-2"
                    >
                        <li
                            v-for="match in person.openMatches"
                            :key="match.matchId"
                        >
                            <button
                                type="button"
                                class="text-left underline-offset-4 hover:underline"
                                @click="
                                    emit('match', match.stageId, match.matchId)
                                "
                            >
                                {{ match.competitionName }} ·
                                {{
                                    roundLabel(
                                        match.bracket === 'group'
                                            ? 'group'
                                            : match.bracket,
                                        match.round,
                                    )
                                }}
                                ·
                                {{
                                    $t('vs :opponent', {
                                        opponent: match.opponentName,
                                    })
                                }}
                            </button>
                        </li>
                    </ul>
                </li>
            </ul>
        </SheetContent>
    </Sheet>
</template>
