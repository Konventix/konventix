<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import ProfileController from '@/actions/Konventix/Identity/Http/Controllers/ProfileController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';

/**
 * The profile settings' switch for the console's single-key shortcuts
 * (D-SRC-13/14). Its own small form; the page decides whether to show it.
 */
defineProps<{
    enabled: boolean;
}>();
</script>

<template>
    <div class="flex flex-col space-y-6" data-test="console-shortcuts">
        <Heading
            variant="small"
            :title="$t('Keyboard shortcuts')"
            :description="
                $t(
                    'Single keys such as ? / s and g then a letter, in the admin console. Ctrl/Cmd+K always works.',
                )
            "
        />
        <Form
            v-bind="ProfileController.updateShortcuts.form()"
            class="space-y-4"
            v-slot="{ processing }"
        >
            <input type="hidden" name="enabled" value="0" />
            <label class="flex items-start gap-2 text-sm">
                <input
                    type="checkbox"
                    name="enabled"
                    value="1"
                    class="mt-1 size-4 accent-accent"
                    data-test="console-shortcuts-toggle"
                    :checked="enabled"
                />
                <span>{{
                    $t('Use single-key shortcuts in the admin console')
                }}</span>
            </label>
            <Button
                :disabled="processing"
                data-test="update-console-shortcuts-button"
                >{{ $t('Save') }}</Button
            >
        </Form>
    </div>
</template>
