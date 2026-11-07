<?php

declare(strict_types=1);

namespace Konventix\Identity\Mail;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Konventix\Identity\Data\AccountMergedClosedMailData;
use Konventix\Identity\Data\AccountMergedSurvivorMailData;
use Konventix\Identity\Data\EmailChangedMailData;
use Konventix\Identity\Data\EmailChangedOldAddressMailData;
use Konventix\Identity\Data\EmailMissingNoticeData;
use Konventix\Identity\Data\EmailUndeliverableNoticeData;
use Konventix\Identity\Data\PasswordResetMailData;
use Konventix\Identity\Data\RegistrationAttemptMailData;
use Konventix\Identity\Data\VerifyEmailChangeMailData;
use Konventix\Identity\Data\VerifyEmailMailData;
use Konventix\Identity\Data\WelcomeMailData;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\MaskedEmail;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Shop\ShopCatalogue;
use RuntimeException;
use Spatie\LaravelData\Data;

/**
 * ADR-0048 point 5: Identity's authentication mail — the two links Laravel's
 * own contracts (`MustVerifyEmail`, `CanResetPassword`) ask an app to send,
 * plus the welcome that follows the first verification — goes through
 * Messaging instead of Laravel's stock notifications, so every one of them
 * carries the brand's sender identity and branded layout and leaves a
 * delivery-log row. Laravel keeps generating and validating the signed
 * link/token; this class only decides where it is sent and how it reads
 * (`User::sendEmailVerificationNotification()` / `sendPasswordResetNotification()`,
 * `Listeners\SendWelcomeOnVerified`).
 *
 * `BrandContext` is a scoped binding (`.ai/rules/providers.md`): resolved
 * per call via `resolveBrandId()`, never constructor-injected, so this class
 * stays safe to build once per Octane worker. A console/queue caller carries
 * no ambient brand at all — the account's own first brand membership stands
 * in, and failing that, the instance's only brand when it has exactly one
 * (#311) — the operator admin `konventix:install` creates never gets a
 * membership row of its own, and a console/queue caller resetting its
 * password is exactly the case with no request to read a brand from. A
 * user that still resolves none (should not happen once registration always
 * runs behind `ResolveBrand`, but costs nothing to guard) is skipped with a
 * `Log::warning`, the same shape `PromoteFromWaitlist::notify()` established
 * for a `SendMessage` failure.
 */
final class AuthMailer
{
    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly BrandUrl $brandUrl,
    ) {}

    /**
     * The URL is built exactly as Laravel's own `VerifyEmail::
     * verificationUrl()` does, absolute rather than prefixed with
     * `BrandUrl::baseFor()`: a signed route's signature is computed over the
     * exact string it will later be re-validated against
     * (`URL::hasCorrectSignature()` checks `$request->url()`, the absolute
     * form), so signing a relative path and prepending a brand base would
     * produce a URL whose signature never matches. `absolute: true` uses the
     * current request's host in a web request — the ordinary path, and already
     * the right brand host since verification happens on it — and degrades to
     * `config('app.url')` with no ambient request at all (console/queue), same
     * as Registration's `WaitlistOfferMailData` link.
     *
     * #529: the one exception is the operator console. A request on the admin
     * host (`OperatorContext`) has no brand and its host is the console's, but
     * the person opens the link on their brand. There the URL is signed
     * *against the brand's origin* (`URL::forceRootUrl()` around the signing,
     * the previous root restored in a `finally`), so the signature matches the brand-host request
     * that will validate it, and the whole send runs inside
     * `BrandContext::withBrand()` because `BrandScope` reads zero rows on the
     * admin host. A brand without a domain falls back to the ordinary URL.
     *
     * #648: which words go with the link depends on the account, not on the
     * caller. An account that has had a confirmed address before
     * (`User::hasConfirmedAnAddressBefore()`) is confirming a *changed*
     * address — the profile form, the console, the mandatory change, or the
     * resend button for any of them — and gets `identity.verify-email-change`,
     * naming the brand; every other account is confirming its first address
     * and gets the sign-up wording, `identity.verify-email`. Both are
     * contractual and urgent.
     */
    public function sendVerification(User $user): void
    {
        $brandId = $this->resolveBrandId($user);

        if ($brandId === null) {
            $this->logSkipped('Verification', $user);

            return;
        }

        $validMinutes = (int) config('auth.verification.expire', 60);

        $onConsole = app(OperatorContext::class)->hasOperator();
        $addressChange = $user->hasConfirmedAnAddressBefore();
        $brand = $onConsole || $addressChange ? Brand::query()->find($brandId) : null;
        $signingBrand = $onConsole ? $brand : null;

        $deliver = function () use ($user, $brandId, $validMinutes, $addressChange, $brand, $signingBrand): void {
            $verifyUrl = $this->signedVerificationUrl($user, $validMinutes, $signingBrand);

            if ($addressChange) {
                $this->send($user, $brandId, 'identity.verify-email-change', new VerifyEmailChangeMailData(
                    verifyUrl: $verifyUrl,
                    validMinutes: $validMinutes,
                    brandName: $brand === null ? (string) config('app.name') : $brand->name,
                ), urgent: true);

                return;
            }

            $this->send($user, $brandId, 'identity.verify-email', new VerifyEmailMailData(
                verifyUrl: $verifyUrl,
                validMinutes: $validMinutes,
            ), urgent: true);
        };

        if ($signingBrand === null) {
            $deliver();

            return;
        }

        app(BrandContext::class)->withBrand($signingBrand, $deliver);
    }

    private function signedVerificationUrl(User $user, int $validMinutes, ?Brand $brand): string
    {
        $sign = fn (): string => URL::temporarySignedRoute(
            'verification.verify',
            Carbon::now()->addMinutes($validMinutes),
            ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
        );

        $base = $brand === null ? null : $this->brandUrl->baseFor($brand);

        if ($base === null) {
            return $sign();
        }

        // Restore the PREVIOUS root, not null: `UrlGenerator` has no getter for
        // a forced root, but `formatRoot()` answers the root in effect (the
        // forced one, else the request's), and forcing that back is
        // equivalent for the rest of the request.
        $previous = URL::formatRoot(URL::formatScheme());

        URL::forceRootUrl($base);

        try {
            return $sign();
        } finally {
            URL::forceRootUrl($previous);
        }
    }

    public function sendPasswordReset(User $user, string $token): void
    {
        $brandId = $this->resolveBrandId($user);

        if ($brandId === null) {
            $this->logSkipped('Password reset', $user);

            return;
        }

        $validMinutes = (int) config('auth.passwords.users.expire');

        $this->send($user, $brandId, 'identity.password-reset', new PasswordResetMailData(
            resetUrl: $this->absoluteRouteUrl('password.reset', [
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ], Brand::query()->find($brandId)),
            validMinutes: $validMinutes,
        ), urgent: true);
    }

    /**
     * ADR-0016/#18: what carries the *existing* account forward when
     * somebody names its address on the registration form or the Steam
     * signup completion, instead of the "already taken" validation error
     * those two forms used to show the requester. No token is minted here —
     * the mail points at the ordinary forgot-password form
     * (`password.request`), so the real owner re-proves ownership the usual
     * way rather than this class handing out a second, un-throttled reset
     * link. Silent (`logSkipped`) rather than thrown when no brand can be
     * resolved, the same shape every other method here uses — an account
     * this mail cannot reach is not a reason to fail the registration
     * attempt it is answering.
     */
    public function sendRegistrationAttemptNotice(User $user): void
    {
        $brandId = $this->resolveBrandId($user);

        if ($brandId === null) {
            $this->logSkipped('Registration attempt notice', $user);

            return;
        }

        $this->send($user, $brandId, 'identity.registration-attempt', new RegistrationAttemptMailData(
            resetUrl: $this->absoluteRouteUrl('password.request', [], Brand::query()->find($brandId)),
        ), urgent: true);
    }

    /**
     * #81: the receipt for the account an operator-performed merge kept.
     * Silent (`logSkipped`) when no brand can be resolved, the same shape
     * every other method here uses — a merge that already happened is not
     * undone because a courtesy mail could not find an address to send from.
     */
    public function sendAccountMergedSurvivorNotice(User $survivor, string $otherEmail): void
    {
        $brandId = $this->resolveBrandId($survivor);

        if ($brandId === null) {
            $this->logSkipped('Account merged (survivor) notice', $survivor);

            return;
        }

        $this->send($survivor, $brandId, 'identity.account-merged-survivor', new AccountMergedSurvivorMailData(
            otherEmail: $otherEmail,
        ));
    }

    /**
     * #81: the notice for the address an operator-performed merge closed —
     * the one safety net a merge that skips self-service proof-of-control
     * still gets. Sent to `$closed` by its own id/address, which is still
     * the account's true address at send time: `MergeUserAccounts` scrubs
     * credentials, never `email`, precisely so this call (and any later
     * audit) still reaches the right inbox.
     */
    public function sendAccountMergedClosedNotice(User $closed, string $survivorEmail): void
    {
        $brandId = $this->resolveBrandId($closed);

        if ($brandId === null) {
            $this->logSkipped('Account merged (closed) notice', $closed);

            return;
        }

        $this->send($closed, $brandId, 'identity.account-merged-closed', new AccountMergedClosedMailData(
            survivorEmail: $survivorEmail,
        ));
    }

    /**
     * `$brandId` is resolved by the caller (`Listeners\SendWelcomeOnVerified`
     * — `Illuminate\Auth\Events\Verified` carries only the account, no
     * brand) via `resolveBrandId()`, the same fallback every other method
     * here uses.
     */
    public function sendWelcome(User $user, string $brandId): void
    {
        $brand = Brand::query()->find($brandId);

        if ($brand === null) {
            Log::warning('Welcome mail skipped: brand no longer exists.', [
                'user_id' => $user->id,
                'brand_id' => $brandId,
            ]);

            return;
        }

        $homeUrl = $this->brandUrl->baseFor($brand) ?? route('home', [], absolute: true);

        $catalogue = app()->bound(ShopCatalogue::class) ? app(ShopCatalogue::class) : null;

        $this->send($user, $brandId, 'identity.welcome', new WelcomeMailData(
            brandName: $brand->name,
            homeUrl: $homeUrl,
            // ADR-0080: linked once the brand's shop has something in it —
            // Commerce answers through Platform's contract, Identity never
            // imports it.
            shopUrl: $catalogue?->hasPublishedProducts($brandId) === true ? rtrim($homeUrl, '/').'/shop' : null,
        ), topicKey: 'identity.welcome');
    }

    /**
     * #648: what follows the confirmation of a *changed* address instead of
     * the welcome — the account is not new, only its address is
     * (`Listeners\SendWelcomeOnVerified` decides which). Contractual, so no
     * topic: a preference must not hide that the account's address changed.
     * Not urgent; like the welcome it waits for the brand's mail budget. The
     * profile settings are linked on the brand's own host when it has one,
     * and left out otherwise rather than pointing at whatever host this runs
     * on. `$brandId` is resolved by the caller, as for `sendWelcome()`.
     */
    public function sendEmailChanged(User $user, string $brandId): void
    {
        $brand = Brand::query()->find($brandId);

        if ($brand === null) {
            Log::warning('Address-changed mail skipped: brand no longer exists.', [
                'user_id' => $user->id,
                'brand_id' => $brandId,
            ]);

            return;
        }

        $base = $this->brandUrl->baseFor($brand);

        $this->send($user, $brandId, 'identity.email-changed', new EmailChangedMailData(
            brandName: $brand->name,
            email: $user->email,
            settingsUrl: $base === null ? null : rtrim($base, '/').route('profile.edit', [], absolute: false),
        ));
    }

    /**
     * #748 (D-V1-16): the notice to the address an account no longer has,
     * after somebody other than the holder changed it. Contractual, so no
     * topic and no preference can hide it; urgent, because it is a security
     * notice and should not wait for the brand's mail budget. Sent to
     * `$oldEmail` explicitly with the account as recipient: Messaging then
     * keys the delivery-log row to the account, so an erasure
     * (`MessagingGdprHandler::delete()`) overwrites that address like any
     * other on the account's rows, and nothing here keeps it elsewhere. The
     * payload holds the new address masked only. An address Messaging
     * refuses (suppression list, reserved TLD) is logged there as
     * suppressed/skipped and never sent. On the operator console host there
     * is no ambient brand, so the send runs inside the resolved one, as for
     * the undeliverable notice.
     */
    public function sendEmailChangedNotice(User $user, string $oldEmail): void
    {
        // A staff account with a role and no membership, on an instance with two or more
        // brands, resolves no brand (A3) - and that is the account whose address change
        // matters most. The notice then goes out on the operator's oldest brand, the
        // fallback the codebase uses for a notice without a brand (`ChainStages`).
        $brandId = $this->resolveBrandId($user) ?? $this->operatorsOldestBrandId();

        if ($brandId === null) {
            $this->logSkipped('Address-changed notice (old address)', $user);

            return;
        }

        $brand = Brand::query()->find($brandId);

        if ($brand === null) {
            $this->logSkipped('Address-changed notice (old address)', $user);

            return;
        }

        $deliver = fn () => $this->send($user, $brandId, 'identity.email-changed-old-address', new EmailChangedOldAddressMailData(
            brandName: $brand->name,
            newEmailMasked: MaskedEmail::of($user->email),
        ), urgent: true, recipientEmail: $oldEmail);

        if (app(OperatorContext::class)->hasOperator()) {
            app(BrandContext::class)->withBrand($brand, $deliver);

            return;
        }

        $deliver();
    }

    /**
     * The in-app nudge for an account on a placeholder address (#293): a
     * row in its inbox pointing at the page that collects a real one. Not a
     * mail — there is nowhere to send one — so the topic carries the in-app
     * channel alone. The caller is whoever put the placeholder there (the
     * Eventula importer, #87), once, right after `UserRegistered` has
     * projected Messaging's recipient row; a second call would simply add a
     * second inbox row, so it is not a per-login hook.
     */
    public function sendEmailMissingNotice(User $user, string $brandId): void
    {
        if (! $user->hasPlaceholderEmail()) {
            return;
        }

        $this->send($user, $brandId, 'identity.email-missing', new EmailMissingNoticeData(
            url: $this->absoluteRouteUrl('verification.notice', [], Brand::query()->find($brandId)),
        ), topicKey: 'identity.email-missing', urgent: true);
    }

    /**
     * The in-app notice for an account whose address stopped arriving (#529):
     * one inbox row pointing at the page that collects a new one. In-app only
     * - the mail would go to the dead address - and urgent, like the missing-
     * address nudge. `MarkEmailUndeliverable` sends it on the transition
     * unmarked -> marked and nowhere else, which is where "exactly one" comes
     * from. Without `$brandId` the brand is resolved like every other send;
     * an account none resolves for is skipped with the usual warning. On the
     * operator console host (an operator marking an account) the send runs
     * inside the resolved brand, see below.
     */
    public function sendEmailUndeliverableNotice(User $user, ?string $brandId = null): void
    {
        $brandId ??= $this->resolveBrandId($user);

        if ($brandId === null) {
            $this->logSkipped('Undeliverable-address notice', $user);

            return;
        }

        $brand = Brand::query()->find($brandId);

        $deliver = function () use ($user, $brandId, $brand): void {
            $this->send($user, $brandId, 'identity.email-undeliverable', new EmailUndeliverableNoticeData(
                url: $this->absoluteRouteUrl('verification.notice', [], $brand),
            ), topicKey: 'identity.email-undeliverable', urgent: true);
        };

        // A console mark runs on the operator host: no ambient brand, and
        // `BrandScope` reads zero rows there (recipient, template, inbox, log),
        // which would silently lose the notice. Run it inside the brand, like
        // `sendVerification()` does for the console.
        if ($brand !== null && app(OperatorContext::class)->hasOperator()) {
            app(BrandContext::class)->withBrand($brand, $deliver);

            return;
        }

        $deliver();
    }

    /**
     * `app(BrandContext::class)->id()` first — the ambient brand of the
     * request the signed link/token was issued or followed from — falling
     * back to the account's earliest `BrandMembership` when there is none
     * (console/queue context), and finally to the instance's only brand
     * (#311): the operator admin created by `konventix:install` has no
     * membership of its own on a fresh instance, and on day one there is
     * exactly one brand to mean. Shared with `Listeners\SendWelcomeOnVerified`,
     * which needs the same answer before it can call `sendWelcome()`.
     */
    public function resolveBrandId(User $user): ?string
    {
        return app(BrandContext::class)->id()
            ?? BrandMembership::withoutBrandScope()
                ->where('user_id', $user->id)
                ->orderBy('first_seen_at')
                ->value('brand_id')
            ?? $this->soleBrandId();
    }

    private function operatorsOldestBrandId(): ?string
    {
        $operatorId = app(OperatorContext::class)->id();

        $brandId = Brand::query()
            ->when($operatorId !== null, fn ($query) => $query->where('operator_id', $operatorId))
            ->oldest('created_at')
            ->value('id');

        return is_string($brandId) ? $brandId : null;
    }

    /**
     * #311: an instance with exactly one brand has exactly one sensible
     * answer for "which brand". `null` the moment a second brand exists,
     * rather than guess — a wrong brand's sender identity and links are
     * worse than a skipped mail.
     */
    private function soleBrandId(): ?string
    {
        return Brand::query()->count() === 1 ? Brand::query()->value('id') : null;
    }

    /**
     * `$urgent` (#355) is true for the mails a person needs to get back into
     * an account — verification (either wording, #648), password reset, the
     * registration-attempt notice, and the missing-address nudge (in-app only
     * today, where the flag changes nothing; it stays urgent should a mail
     * channel join it). Someone locked out during an announcement wave cannot
     * wait for the brand's mail budget (`Messaging\Mail\MailQuota`) to reopen
     * an hour later, or at the next midnight. Urgent bypasses the hold and
     * quiet hours but still counts against the budget, so the wave behind it
     * is held one mail sooner. The welcome, the address-changed confirmation
     * (#648) and the two account-merged notices are courtesy mails and wait
     * like any other.
     */
    private function send(User $user, string $brandId, string $templateKey, Data $payload, ?string $topicKey = null, bool $urgent = false, ?string $recipientEmail = null): void
    {
        try {
            $this->sendMessage->handle(new SendMessageRequest(
                recipientId: $user->id,
                templateKey: $templateKey,
                payload: $payload,
                recipientEmail: $recipientEmail ?? $user->email,
                // ADR-0068 §5: SendMessage resolves the effective locale
                // (the person's, else the brand's) at send time.
                recipientLocale: null,
                brandId: $brandId,
                topicKey: $topicKey,
                urgent: $urgent,
            ));
        } catch (RuntimeException $exception) {
            Log::warning('Auth mail could not be sent.', [
                'user_id' => $user->id,
                'template_key' => $templateKey,
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    private function logSkipped(string $kind, User $user): void
    {
        Log::warning(sprintf('%s mail skipped: no brand could be resolved for the account.', $kind), [
            'user_id' => $user->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function absoluteRouteUrl(string $routeName, array $parameters, ?Brand $brand): string
    {
        $base = $brand === null ? null : $this->brandUrl->baseFor($brand);

        return $base === null
            ? route($routeName, $parameters, absolute: true)
            : rtrim($base, '/').route($routeName, $parameters, absolute: false);
    }
}
