<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks;

/**
 * Marks a block type whose resolved props do not depend on the viewer: its
 * `resolve()` (or its data class) reads no user, session, role, consent,
 * capability or anything else of the request beyond the brand and the
 * locale. Only such types are rendered once by
 * `BlockCompositionRenderer::renderCached()` and shared by every viewer of
 * the brand (D-PLT-15).
 *
 * Opt-in on purpose, declared by the module that owns the type beside
 * `BlockType` (ADR-0003: Platform keeps no list of other modules' blocks): a
 * type that does not implement it renders live on every request, so a type
 * nobody classified costs speed, never a leak between viewers. A type whose
 * shared rendering goes stale at a known moment implements
 * {@see LimitsCacheTtl} as well.
 *
 * Drafts count as viewer data too: a type that would show an unpublished
 * thing to the editor who can see it, and hide it from everyone else, is
 * viewer-dependent and must not implement this.
 */
interface ViewerIndependent {}
