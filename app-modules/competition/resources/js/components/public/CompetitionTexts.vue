<script setup lang="ts">
/**
 * The organizer's description and rules, rendered on the server as markdown
 * with raw HTML stripped and unsafe link targets dropped
 * (`TournamentPages::markdown()`), which is what makes `v-html` safe here.
 */
defineProps<{
    competition: Konventix.Competition.Data.CompetitionDetailData;
}>();
</script>

<template>
    <!-- eslint-disable-next-line vue/no-v-html -->
    <div
        v-if="competition.descriptionHtml"
        class="flex flex-col gap-3 text-text [&_a]:underline [&_ol]:list-decimal [&_ol]:pl-5 [&_ul]:list-disc [&_ul]:pl-5"
        :lang="
            $page.props.contentLocale !== $page.props.locale
                ? $page.props.contentLocale
                : undefined
        "
        v-html="competition.descriptionHtml"
    />

    <details
        v-if="competition.rulesHtml"
        class="rounded-surfaces edge-surfaces border-border p-4 shadow-surfaces-flat"
    >
        <summary class="cursor-pointer font-medium text-text">
            {{ $t('Rules') }}
        </summary>
        <!-- eslint-disable-next-line vue/no-v-html -->
        <div
            class="mt-3 flex flex-col gap-3 text-text [&_a]:underline [&_ol]:list-decimal [&_ol]:pl-5 [&_ul]:list-disc [&_ul]:pl-5"
            :lang="
                $page.props.contentLocale !== $page.props.locale
                    ? $page.props.contentLocale
                    : undefined
            "
            v-html="competition.rulesHtml"
        />
    </details>
</template>
