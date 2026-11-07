<script setup lang="ts">
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

/** What single sign-on does to accounts and roles, and the URL to register. */
defineProps<{ callbackUrl: string }>();
</script>

<template>
    <Card class="max-w-3xl">
        <CardHeader>
            <CardTitle>{{ $t('How it works') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid gap-2 text-sm">
            <p>
                {{
                    $t(
                        'The first sign-in creates the account, and the groups the identity provider sends decide the console roles.',
                    )
                }}
            </p>
            <p>
                {{
                    $t(
                        'Konventix asks for no second factor of its own after a single sign-on: multi-factor authentication is handled by the identity provider.',
                    )
                }}
            </p>
            <p>
                {{
                    $t(
                        'A role the identity provider no longer grants is removed at the next single sign-on of that person; open sessions keep their roles until then. Roles assigned by hand are never touched.',
                    )
                }}
            </p>
            <p>
                {{
                    $t('Register this redirect URL at your identity provider:')
                }}
                <code class="break-all" data-test="console-oidc-callback-url">{{
                    callbackUrl
                }}</code>
            </p>
        </CardContent>
    </Card>
</template>
