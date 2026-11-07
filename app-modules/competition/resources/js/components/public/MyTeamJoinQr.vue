<script setup lang="ts">
/** D-CMP-47: the join link as a QR code; server-rendered SVG from bacon/bacon-qr-code, not user input. Renders nothing without a link. */
defineProps<{
    team: Konventix.Competition.Data.MyTeamData;
}>();
</script>

<template>
    <div
        v-if="team.joinQrSvg && team.joinUrl"
        class="flex flex-wrap items-center gap-4"
    >
        <div
            class="w-36 max-w-full shrink-0 overflow-hidden rounded-controls-xs [&>svg]:size-full"
            role="img"
            :aria-label="
                $t('QR code of the join link for :team', {
                    team: team.name,
                })
            "
            data-test="join-qr"
            v-html="team.joinQrSvg"
        />
        <div class="flex min-w-0 flex-1 flex-col gap-1 text-sm">
            <span class="text-text-muted">{{
                $t(
                    'Teammates scan this with their phone camera, or open the link, to join the team.',
                )
            }}</span>
            <a
                :href="team.joinUrl"
                class="break-all text-text underline"
                data-test="join-link"
                >{{ team.joinUrl }}</a
            >
        </div>
    </div>
</template>
