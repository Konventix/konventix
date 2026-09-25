<script setup lang="ts">
/**
 * A field's error message. The `id` belongs on the `<p>` that holds the text,
 * because that element is what the control's `aria-describedby` reads — on
 * the wrapping `<div>` it would name a box, not a message. Take it from
 * `useFormField(...).errorId`. Class and other attributes still fall through
 * to the `<div>`.
 */
const props = defineProps<{
    id?: string;
    message?: string;
}>();
</script>

<template>
    <div v-show="message">
        <p :id="props.id" class="text-sm text-danger">
            {{ message }}
        </p>
    </div>
</template>
