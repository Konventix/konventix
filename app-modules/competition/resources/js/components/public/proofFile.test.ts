import { describe, expect, it } from 'vitest';
import {
    ACCEPT_ATTRIBUTE,
    MAX_PROOF_BYTES,
    refuseProofFile,
} from './proofFile';

describe('refuseProofFile', () => {
    it('lets a screenshot of each accepted type through', () => {
        for (const type of [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
        ]) {
            expect(
                refuseProofFile({ size: 1024, type, name: 'scoreboard' }),
            ).toBeNull();
        }
    });

    it('refuses an SVG and a PDF before they are sent', () => {
        for (const type of ['image/svg+xml', 'application/pdf']) {
            expect(refuseProofFile({ size: 10, type, name: 'proof' })).toMatch(
                /not a JPEG/,
            );
        }
    });

    it('refuses a file over 8 MB and accepts one of exactly 8 MB', () => {
        expect(
            refuseProofFile({
                size: MAX_PROOF_BYTES + 1,
                type: 'image/png',
                name: 'big.png',
            }),
        ).toMatch(/larger than 8 MB/);
        expect(
            refuseProofFile({
                size: MAX_PROOF_BYTES,
                type: 'image/png',
                name: 'edge.png',
            }),
        ).toBeNull();
    });

    it('offers the same types to the file dialog', () => {
        expect(ACCEPT_ATTRIBUTE).toBe(
            'image/jpeg,image/png,image/gif,image/webp',
        );
    });
});
