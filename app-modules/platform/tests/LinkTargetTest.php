<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Data\Blocks\SocialLinkData;
use Konventix\Platform\Links\LinkTarget;

/**
 * The closed list of link targets (footer, menu, social-link block): paths,
 * http(s), mailto, and the app schemes a LAN party links to — never a
 * scheme that could run script.
 */
it('accepts paths, web, mail and the listed app schemes', function (string $url): void {
    expect(preg_match(LinkTarget::PATTERN, $url))->toBe(1);
})->with(['/policies/imprint', 'https://sxlan.de', 'HTTPS://SXLAN.DE', 'mailto:orga@sxlan.de', 'ts3server://ts.sxlan.de?port=9987', 'teamspeak://ts.sxlan.de', 'discord://discord.com/channels/1', 'steam://connect/1.2.3.4:27015', 'mumble://voice.sxlan.de']);

it('refuses every other scheme', function (string $url): void {
    expect(preg_match(LinkTarget::PATTERN, $url))->toBe(0);
})->with(['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,x', 'vbscript:x', 'file:///etc/passwd', 'ftp://x', 'skype://x', 'ts3server:no-slashes']);

it('tells an app link from a page link', function (): void {
    expect(LinkTarget::isAppLink('ts3server://ts.sxlan.de'))->toBeTrue()
        ->and(LinkTarget::isAppLink('Discord://x'))->toBeTrue()
        ->and(LinkTarget::isAppLink('https://sxlan.de'))->toBeFalse()
        ->and(LinkTarget::isAppLink(null))->toBeFalse();
});

it('validates a social link block with the same rule', function (): void {
    expect(fn () => SocialLinkData::validateAndCreate(['network' => 'discord', 'url' => 'discord://discord.com/invite/x']))->not->toThrow(Throwable::class)
        ->and(fn () => SocialLinkData::validateAndCreate(['network' => 'website', 'url' => 'javascript:alert(1)']))->toThrow(ValidationException::class);
});

it('keeps the console\'s list in step with the server\'s', function (): void {
    $ts = file_get_contents(base_path('resources/js/lib/appLinks.ts'));
    preg_match('/APP_SCHEMES = \[(.*?)\] as const/s', (string) $ts, $match);
    preg_match_all("/'([a-z0-9]+)'/", $match[1] ?? '', $schemes);

    expect($schemes[1])->toBe(LinkTarget::APP_SCHEMES);
});
