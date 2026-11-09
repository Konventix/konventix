// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Cs2ChatSetup from './Cs2ChatSetup.vue';
import MinecraftChatSetup from './MinecraftChatSetup.vue';

const post = vi.fn();
const ask = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    router: { post: (...args: unknown[]) => post(...args), on: () => () => {} },
}));
vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
}));
vi.mock('@/composables/useConfirm', () => ({
    useConfirm: () => ask,
}));
vi.mock('@/routes/admin/game-ops/servers/chat', () => ({
    token: (id: string) => ({ url: `/chat/${id}/token` }),
}));
vi.mock('@/lib/datetime', () => ({ formatDateTime: (value: string) => value }));

const stubs = {
    Card: { template: '<div><slot /></div>' },
    CardHeader: { template: '<div><slot /></div>' },
    CardTitle: { template: '<div><slot /></div>' },
    CardContent: { template: '<div><slot /></div>' },
    Button: {
        template: '<button v-bind="$attrs"><slot /></button>',
    },
};

const server = {
    id: 'srv1',
    isFunServer: true,
    tokenSet: true,
    tokenRotatedAt: '2026-11-09T10:00:00+00:00',
    logRegisteredAt: null,
    lastLineAt: null,
    webhookUrl: 'https://example.test/hook',
} as unknown as Konventix.GameOps.Data.ServerChatServerData;

const global = {
    stubs,
    mocks: { $t: (key: string) => key },
};

async function click(wrapper: ReturnType<typeof mount>): Promise<void> {
    await wrapper.get('[data-test="rotate-token"]').trigger('click');
    await new Promise((resolve) => setTimeout(resolve, 0));
}

describe('rotating a chat secret asks first (#763)', () => {
    beforeEach(() => {
        post.mockReset();
        ask.mockReset();
    });

    it('does not rotate a Minecraft token when the question is declined', async () => {
        ask.mockResolvedValue(false);
        const wrapper = mount(MinecraftChatSetup, {
            props: { server },
            global,
        });

        await click(wrapper);

        expect(ask).toHaveBeenCalledOnce();
        expect(ask.mock.calls[0][0].body).toContain('plugin');
        expect(post).not.toHaveBeenCalled();
    });

    it('rotates a Minecraft token once confirmed', async () => {
        ask.mockResolvedValue(true);
        const wrapper = mount(MinecraftChatSetup, {
            props: { server },
            global,
        });

        await click(wrapper);

        expect(post).toHaveBeenCalledWith(
            '/chat/srv1/token',
            {},
            { preserveScroll: true },
        );
    });

    it('generates the first token without asking: nothing is using one yet', async () => {
        const wrapper = mount(MinecraftChatSetup, {
            props: { server: { ...server, tokenSet: false } },
            global,
        });

        await click(wrapper);

        expect(ask).not.toHaveBeenCalled();
        expect(post).toHaveBeenCalledOnce();
    });

    it('does not rotate a CS2 log secret when declined, and names RCON in the question', async () => {
        ask.mockResolvedValue(false);
        const wrapper = mount(Cs2ChatSetup, {
            props: { server, lastLine: '—' },
            global,
        });

        await click(wrapper);

        expect(ask.mock.calls[0][0].body).toContain('RCON');
        expect(post).not.toHaveBeenCalled();
    });

    it('rotates a CS2 log secret once confirmed', async () => {
        ask.mockResolvedValue(true);
        const wrapper = mount(Cs2ChatSetup, {
            props: { server, lastLine: '—' },
            global,
        });

        await click(wrapper);

        expect(post).toHaveBeenCalledOnce();
    });
});
