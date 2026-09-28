import { describe, expect, it } from 'vitest';
import { editableGrants } from './roleGrants';

/**
 * The role editor seeds its form from the role's grants, but only those the
 * rendered catalogue offers (#163): a legacy operator-only grant on a brand
 * role is not shown, so it must not be resubmitted and refused on save.
 */
describe('editableGrants', () => {
    const catalog = [
        {
            module: 'platform',
            permissions: [
                'platform.access-admin',
                'platform.view-static-pages',
            ],
        },
        { module: 'identity', permissions: ['identity.view-users'] },
    ];

    it('keeps the grants the catalogue renders', () => {
        expect(
            editableGrants(
                ['identity.view-users', 'platform.access-admin'],
                catalog,
            ),
        ).toEqual(['identity.view-users', 'platform.access-admin']);
    });

    it('drops a grant the catalogue hides', () => {
        expect(
            editableGrants(
                ['platform.access-admin', 'platform.manage-operator'],
                catalog,
            ),
        ).toEqual(['platform.access-admin']);
    });
});
