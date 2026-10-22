<script setup lang="ts">
/**
 * Why a cart cannot be paid although the organizer takes payments (D-COM-38,
 * ADR-0091 point 4): its lines' ticket types share no payment method. The
 * server words it — which items, what each allows, and that they are to be
 * checked out separately (`PaymentMethodConflict`) — and refuses the
 * checkout with the same sentence; this only shows it, as an alert beside
 * where the Continue buttons would be, and takes the place of the "no way to
 * pay" note. Its own block, apart from the account choice.
 */
defineProps<{
    message: string;
}>();
</script>

<template>
    <p
        role="alert"
        class="rounded-surfaces edge-surfaces border-border bg-surface-raised p-4 text-sm font-medium break-words text-danger shadow-surfaces-flat"
        data-test="payment-methods-problem"
    >
        {{ message }}
    </p>
</template>
