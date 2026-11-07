<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import type { InertiaForm } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';

/** Identity, language and hosts; edits the page's own details form. */
const props = defineProps<{
    form: InertiaForm<{
        name: string;
        slug: string;
        currency: string;
        hosts: string[];
        locale: string;
    }>;
}>();

const emit = defineEmits<{ submit: [] }>();

const form = props.form;

const page = usePage();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Details') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="emit('submit')">
                <div class="grid gap-2">
                    <Label for="brand-name">{{ $t('Name') }}</Label>
                    <Input id="brand-name" v-model="form.name" />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="brand-slug">{{ $t('Slug') }}</Label>
                        <Input id="brand-slug" v-model="form.slug" />
                        <InputError :message="form.errors.slug" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="brand-currency">{{ $t('Currency') }}</Label>
                        <Input
                            id="brand-currency"
                            v-model="form.currency"
                            maxlength="3"
                            :placeholder="'EUR'"
                        />
                        <InputError :message="form.errors.currency" />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label for="brand-locale">{{ $t('Language') }}</Label>
                    <NativeSelect
                        id="brand-locale"
                        v-model="form.locale"
                        aria-describedby="brand-locale-hint"
                    >
                        <option value="">
                            {{ $t('Operator default') }}
                        </option>
                        <option
                            v-for="option in page.props.locales"
                            :key="option.code"
                            :value="option.code"
                        >
                            {{ option.name }}
                        </option>
                    </NativeSelect>
                    <p id="brand-locale-hint" class="text-xs text-text-muted">
                        {{
                            $t(
                                'What this brand’s site speaks to a guest and to everyone who has not picked a language of their own. Your texts on it are read as written in it.',
                            )
                        }}
                    </p>
                    <InputError :message="form.errors.locale" />
                </div>
                <div class="grid gap-2">
                    <Label>{{ $t('Hosts') }}</Label>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'The first host is the primary. Removing a host stops serving the brand there immediately.',
                            )
                        }}
                    </p>
                    <div
                        v-for="(_, index) in form.hosts"
                        :key="index"
                        class="flex gap-2"
                    >
                        <Input
                            v-model="form.hosts[index]"
                            :placeholder="'brand.example'"
                        />
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            :disabled="form.hosts.length <= 1"
                            :aria-label="$t('Remove host')"
                            @click="form.hosts.splice(index, 1)"
                        >
                            <Trash2 class="size-4" />
                        </Button>
                    </div>
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        class="self-start"
                        @click="form.hosts.push('')"
                    >
                        {{ $t('Add host') }}
                    </Button>
                    <InputError :message="form.errors.hosts" />
                </div>
                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save details') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
