/**
 * The proof upload's own rules (#322), kept out of the component so they are
 * testable without a DOM. They mirror what `ProofUploadController` enforces —
 * 8 MB, raster images, never SVG (#252) — so a 9 MB file fails with a
 * sentence instead of after the bytes have travelled. The server's `mimes`
 * rule stays the judge: it reads the file's real type, this only reads what
 * the browser claims.
 */
import { trans } from 'laravel-vue-i18n';

export const MAX_PROOF_BYTES = 8 * 1024 * 1024;

export const ACCEPTED_PROOF_TYPES = [
    'image/jpeg',
    'image/png',
    'image/gif',
    'image/webp',
] as const;

export const ACCEPT_ATTRIBUTE = ACCEPTED_PROOF_TYPES.join(',');

type Candidate = { size: number; type: string; name: string };

/** The sentence to show under the input, or null when the file may go. */
export function refuseProofFile(file: Candidate): string | null {
    if (!(ACCEPTED_PROOF_TYPES as readonly string[]).includes(file.type)) {
        return trans(':file is not a JPEG, PNG, GIF or WebP image.', {
            file: file.name,
        });
    }

    if (file.size > MAX_PROOF_BYTES) {
        return trans(':file is larger than 8 MB.', { file: file.name });
    }

    return null;
}
