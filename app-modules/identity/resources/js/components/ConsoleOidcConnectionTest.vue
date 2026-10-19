<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { test as testConnection } from '@/routes/admin/settings/console-sso';

/**
 * "Verbindung testen" (#534 spec §6.3): reads the discovery document and the
 * key set of the issuer typed above — or the one in effect when the field
 * is blank — and shows what came back. No sign-in happens. `useHttp`
 * rejects after a non-422 failure, so the rejection is swallowed and the
 * callback's sentence is the answer (the coupon preview's shape).
 */
const props = defineProps<{ issuer: string }>();

type Result = Konventix.Identity.Data.ConsoleOidcConnectionTestData;

const result = ref<Result | null>(null);
const failure = ref<string | null>(null);
const http = useHttp<{ issuer: string | null }, Result>({ issuer: null });

async function run(): Promise<void> {
    result.value = null;
    failure.value = null;
    http.issuer = props.issuer.trim() === '' ? null : props.issuer.trim();

    const failed = (): void => {
        failure.value = trans('The test could not be run. Try again.');
    };

    const body = await http
        .post(testConnection().url, {
            onError: (errors) => {
                failure.value =
                    Object.values(errors as Record<string, string>)[0] ??
                    trans('The test could not be run. Try again.');
            },
            onHttpException: failed,
            onNetworkError: failed,
        })
        .catch(() => undefined);

    result.value = (body as Result | undefined) ?? null;
}
</script>

<template>
    <div class="grid gap-2">
        <Button
            type="button"
            variant="outline"
            class="w-fit"
            :disabled="http.processing"
            data-test="console-oidc-test"
            @click="run"
        >
            <Spinner v-if="http.processing" />
            {{ $t('Test connection') }}
        </Button>

        <div
            v-if="result"
            role="status"
            class="grid gap-1 text-sm"
            data-test="console-oidc-test-result"
        >
            <template v-if="result.ok">
                <p class="text-success">
                    {{ $t('Discovery document and key set read.') }}
                </p>
                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 break-all">
                    <dt class="text-text-muted">{{ $t('Issuer') }}</dt>
                    <dd>{{ result.issuer }}</dd>
                    <dt class="text-text-muted">
                        {{ $t('Authorization endpoint') }}
                    </dt>
                    <dd>{{ result.authorizationEndpoint }}</dd>
                    <dt class="text-text-muted">{{ $t('Token endpoint') }}</dt>
                    <dd>{{ result.tokenEndpoint }}</dd>
                    <dt class="text-text-muted">
                        {{ $t('Userinfo endpoint') }}
                    </dt>
                    <dd>{{ result.userinfoEndpoint ?? '—' }}</dd>
                    <dt class="text-text-muted">{{ $t('Signing keys') }}</dt>
                    <dd>{{ result.keyCount }}</dd>
                </dl>
            </template>
            <p v-else class="text-danger">{{ result.error }}</p>
        </div>

        <p v-if="failure" role="alert" class="text-sm text-danger">
            {{ failure }}
        </p>
    </div>
</template>
