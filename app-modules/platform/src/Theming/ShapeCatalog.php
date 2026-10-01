<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

/**
 * The shape tokens of a theme (ADR-0074, D-THM-02): three element groups,
 * each with a corner radius, a border width and style, and a shadow.
 *
 * The defaults are today's look at the default 16px root font size —
 * controls 6px (`rounded-md` under `--radius: 0.5rem`), surfaces 12px
 * (`rounded-xl`), overlays 8px (`rounded-lg`), 1px solid borders and the
 * "soft" shadows the components carried before themes had a shape.
 * `resources/css/app.css` states the same defaults as CSS expressions; a
 * compiled theme declares a shape variable only where it differs from these
 * numbers, so an untouched group keeps app.css's exact expression and with
 * it exactly today's computed value. Keep the two in step BY HAND, like
 * TokenCatalog and app.css's colours.
 */
final class ShapeCatalog
{
    /** @var list<string> */
    public const array GROUPS = ['controls', 'surfaces', 'overlays'];

    /** @var list<string> */
    public const array BORDER_STYLES = ['solid', 'dashed', 'double', 'none'];

    /** @var list<string> */
    public const array SHADOWS = ['none', 'soft', 'hard'];

    public const int MAX_RADIUS = 24;

    public const int MAX_BORDER_WIDTH = 4;

    public const int MAX_SHADOW_OFFSET = 8;

    /**
     * Groups whose changed border also reaches the elements that carry none
     * by default — filled buttons, badges, chips (plan "Resolved" 22).
     *
     * @var list<string>
     */
    public const array FLAT_BORDER_GROUPS = ['controls'];

    /**
     * Groups whose hard shadow also reaches the elements that carry none by
     * default — those controls, and the panels pages draw by hand.
     *
     * @var list<string>
     */
    public const array FLAT_SHADOW_GROUPS = ['controls', 'surfaces'];

    private function __construct() {}

    /**
     * `shadowX`, `shadowY` and `shadowColor` only matter for a hard shadow;
     * their defaults are what the editor offers when someone switches to it.
     *
     * @return array<string, array{radius: int, borderWidth: int, borderStyle: string, shadow: string, shadowX: int, shadowY: int, shadowColor: string}>
     */
    public static function defaults(): array
    {
        return [
            'controls' => ['radius' => 6, 'borderWidth' => 1, 'borderStyle' => 'solid', 'shadow' => 'soft', 'shadowX' => 2, 'shadowY' => 2, 'shadowColor' => 'text'],
            'surfaces' => ['radius' => 12, 'borderWidth' => 1, 'borderStyle' => 'solid', 'shadow' => 'soft', 'shadowX' => 3, 'shadowY' => 3, 'shadowColor' => 'text'],
            'overlays' => ['radius' => 8, 'borderWidth' => 1, 'borderStyle' => 'solid', 'shadow' => 'soft', 'shadowX' => 4, 'shadowY' => 4, 'shadowColor' => 'text'],
        ];
    }

    /**
     * The custom properties (without `--`) a group's shadow is written to.
     * Overlays carry four because today they carry four: dialogs and
     * sheets the large shadow, menus, selects and comboboxes the medium
     * one, the brand bar's navigation flyout the small one and toasts
     * vue-sonner's own (plan "Resolved" 24). A theme sets all of them at
     * once.
     *
     * @return list<string>
     */
    public static function shadowVariables(string $group): array
    {
        return $group === 'overlays'
            ? ['overlays-shadow', 'overlays-shadow-menu', 'overlays-shadow-flyout', 'overlays-shadow-toast']
            : [$group.'-shadow'];
    }
}
