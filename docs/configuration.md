# Configuration reference

Everything is in `config/mfa.php`, with comments. This page covers the parts that need more than a comment. For setting up an app, see [integration.md](integration.md).

## Switches

| `.env` | Default | |
|---|---|---|
| `MFA_ENABLED` | `true` | Kill switch. `false` lets every request through and removes the MFA routes. |
| `MFA_TOTP_ENABLED`, `MFA_EMAIL_ENABLED`, `MFA_SMS_ENABLED` | on, on, off | Factor types users can enroll. |
| `MFA_SMS_DRIVER` | `log` | `twilio`, `vonage`, `infobip`, `sns`, `failover`, `routing`, or a custom driver. |
| `MFA_DELIVERY_QUEUE`, `MFA_DELIVERY_QUEUE_CONNECTION` | empty | Either one queues code delivery. Both empty sends inline. |
| `MFA_UI_DRIVER` | `inertia` | `json` for other frontends; see [json-mode.md](json-mode.md). |
| `MFA_LOG_CHANNEL`, `MFA_LOG_LEVEL` | default channel, `info` | Where MFA events are logged, and the lowest level logged. |
| `MFA_NUDGE_ENABLED` | `true` | The "turn on two-factor" nudge for users without a method; see [Nudge](#nudge). |
| `MFA_ENROLLMENT_VERIFICATION` | `enforced` | Who must prove ownership (an email code or an admin link) before their first factor: `enforced`, `everyone` or `null`; see [Enrollment verification](#enrollment-verification). |
| `MFA_TRUSTED_BROWSERS` | `true` | Offer "Don't ask again on this browser for N days" on the challenge (never to users with a fixed lifetime window); see [Trusted browsers](#trusted-browsers). |
| `MFA_ENFORCED_LIFETIME`, `MFA_ENFORCED_IDLE`, `MFA_ENFORCED_GRACE` | `240`, `25`, `10` | Minutes: how long an enforced user's verification lasts, its idle timeout, and the grace after the window; see [Verification lifetime](#verification-lifetime). |
| `MFA_ENFORCED_ON_EXPIRY` | `logout` | What happens when it ends: `logout` (sign in again) or `challenge` (ask for a code again, still logged in). |
| `MFA_NOTIFICATIONS_ENABLED` | `true` | Security emails to the account owner; see [Security notifications](#security-notifications). |

**The name in authenticator apps.** `factors.totp.issuer` (`MFA_TOTP_ISSUER`, default `APP_NAME`) is what authenticator apps show for the account. Outside production the environment is added in brackets ("Acme (staging)", "Acme (local)"), so a test account never looks like the real one; set `factors.totp.issuer_environment` to `false` to turn that off. It applies to apps added from then on: an existing entry keeps the name it was added with. The downloaded recovery codes file is named after the same name (`acme-staging-recovery-codes-…`).

**Recommended types.** `factors.{type}.recommended` in `config/mfa.php` (default: `totp` only) lists that type first with a "Recommended" badge when users add a method. It's a hint only; nothing is enforced.

**Disabling a factor type fails open:** users whose only factors are of that type are no longer challenged. Disable a type only after they enroll another factor. `mfa:doctor` counts the users affected.

## Enforcement

```php
'enforcement' => [
    'roles' => ['admin', 'support'],          // from $user->getMfaRoles(); default [] (nobody)
    'policy' => \App\Mfa\MyPolicy::class,     // a Contracts\EnforcementPolicy (optional; default null)
    'required_types' => ['totp'],             // what enforced users must use, every one listed; default [] = any one
],
```

A user is enforced when their role is listed **or** the policy says so. With neither, MFA is opt-in. `getMfaRoles()` reads the `role` attribute. Override it for other role systems, e.g. spatie/laravel-permission: `return $this->getRoleNames()->all();`.

For a rule in code, write a policy class and leave `roles` empty, so it decides alone. It is resolved from the container on every check, so it can inject anything, the current `Request` included: under Octane it comes from the container of the request being handled, never the one the app booted with. For example:

```php
class EnforceForStaff implements \StrontiumCorp\LaravelMfa\Contracts\EnforcementPolicy
{
    public function mustEnroll(MultiFactorAuthenticatable $user): bool
    {
        return $user->isAdmin() || $user->team?->requires_mfa;
    }
}
```

`Policies\EnforceForAdmins` (users whose `isAdmin()` is true) ships as an example.

**Required types.** Enforced users must have a factor of **every** type in `required_types` (none by default: `[]` accepts any one enabled type; `['totp']` requires an authenticator app), and pass **each** of them at the challenge, one code each. Their other factors don't count:

| Enforced user has | At the challenge | After passing it |
|---|---|---|
| No factor | (not challenged) | Held on the settings page until they add every required type |
| Only other types (e.g. email) | Verifies with any one of them | Held on the settings page until they add every required type |
| Some required types | Passes each required type they have, one after the other; nothing else is offered | Held on the settings page until they add the rest |
| Every required type (and maybe others) | Passes each required type, one after the other ("Step 1 of 2"); nothing else is offered | Through |

A recovery code still passes the whole challenge on its own. Each passed step counts for 10 minutes from when it was passed, and goes on logging in or out and when the session is revoked. "Verify now" (`?renew=1`) walks through every step too. On the settings page an enforced user is offered only the required types; a method of another type they already have is shown grayed out as "Not used for sign-in", so they can remove it.

The server enforces this, not just the pages: a non-required factor is refused at `send` and `verify` (`FactorNotFound`), and at `POST /mfa/factors` and its confirm (`422`, "Your account can only use …"). Removing a required factor sends the user back to enroll. Users who aren't enforced can use any enabled type. Types that are disabled are ignored; if none of `required_types` is enabled, any factor satisfies enforcement and `mfa:doctor` warns.

**Upgrading from v0.2:** `Mfa::enforceUsing()` is removed. Move its closure into an `enforcement.policy` class as above, with `roles` empty if the closure decided alone.

**Upgrading from v0.1:** the top-level `'enforce'` key is now `enforcement.roles` (a list) or `enforcement.policy` (a class). The old key is still honoured when neither is set, and `mfa:doctor` warns until you move it.

## Password confirmation

Adding or removing a factor and regenerating recovery codes ask for the account password first, at most once per `auth.password_timeout`, Laravel's own setting (3 hours in Laravel's `config/auth.php`). MFA reads it as is, with no default of its own, and `mfa:doctor` fails if it isn't set. The MFA settings page asks itself: it shows a password prompt, then retries the change. The app needs no confirm-password page. Confirming a pending enrollment, resending its code and viewing the page never ask.

```php
'routes' => [
    'password_confirmation' => true,             // MFA's own prompt; false = never ask
    'password_confirmation_policy' => null,      // a Contracts\PasswordConfirmationPolicy class; null = everyone with a password
    'confirm_middleware' => [],                  // extra middleware, e.g. ['password.confirm'] for the app's own page
],
```

Who is asked:

| Setting | Users asked |
|---|---|
| `password_confirmation => true` (default) | Everyone with a password, except users the `password_confirmation_policy` exempts. Users whose stored password is empty are never asked. |
| `password_confirmation => false` | Nobody. Passing MFA in the session is enough to change factors. |
| `confirm_middleware => ['password.confirm']` | Runs before MFA's own check, so the app's confirm page asks first. Both use the session key `auth.password_confirmed_at`, so whichever confirmed the password satisfies the other. |

**Users without a password** (social login). Users whose stored password is empty (a nullable `password` column) are never asked. If social-login users have a password they don't know (e.g. a random one set at sign-up), exempt them with a policy class:

```php
class AskPasswordUsers implements \StrontiumCorp\LaravelMfa\Contracts\PasswordConfirmationPolicy
{
    public function mustConfirmPassword(MultiFactorAuthenticatable $user): bool
    {
        return $user->google_id === null;
    }
}

// config/mfa.php
'password_confirmation_policy' => \App\Mfa\AskPasswordUsers::class,
```

Like the enforcement policy, it is resolved from the current request's container on every check, so it may inject the `Request` (Octane included). Or set `password_confirmation` to `false` to ask nobody. `mfa:doctor` checks that the policy class implements the contract, and warns when Socialite is installed with no policy, and when confirmation is off entirely.

The password is checked by the session guard's user provider, as `Auth::validate()` would. Attempts are limited per account (`rate_limit.password_per_minute`, 5, and `rate_limit.password_per_day`, 20), counted before checking and cleared on success. While locked, the prompt counts down to the next allowed attempt.

Events, which reach the log, the audit table and metrics like every MFA event (the password itself is never logged):
- `PasswordConfirmationRequired`: a factor change was refused until the password is confirmed (context: `path`).
- `PasswordConfirmed`: the password was right.
- `PasswordConfirmationFailed`: the password was wrong (`invalid_password`), or the account is over its attempt limit (`rate_limited`).

A request with no password, or one over 1000 characters, gets a validation error before any of this: it isn't counted and fires no event.

`Mfa::grantForImpersonation()` drops any password confirmation in the session, because it was the impersonator's: an admin impersonating a user can't add or remove that user's factors without the user's password.

Logging out drops it too, even when the app's logout keeps the session (no `session()->invalidate()`, like artistly's admin logout), so the next login in that browser confirms its own password. It is Laravel's own `auth.password_confirmed_at` key, so this also resets the app's `password.confirm` for that session.

In host-app tests, `$this->actingAsMfaVerified($user)->withConfirmedPassword()` (from `InteractsWithMfa`) skips the prompt.

**Upgrading from v0.2:** `confirm_middleware` now defaults to `[]`, and the new `password_confirmation` (default `true`) asks on the MFA settings page instead.
- A published config that still has `'confirm_middleware' => ['password.confirm']` keeps sending users to the app's confirm page, and works as before. Set it to `[]` to use MFA's prompt.
- A published config with `'confirm_middleware' => []` to turn confirmation **off** (social login) now asks for the password. Add `'password_confirmation' => false`, or exempt password-less users with `password_confirmation_policy`.

## Enrollment verification

Before an account's **first** factor is added, the session must prove it owns the account beyond the password. Without this, someone holding only a leaked password could sign in as a user who must enroll (`enforcement.roles` / `.policy`), add their own authenticator app on the settings page, and own the account: the real owner would then be challenged for a factor they don't have. The password prompt doesn't stop them, because they have the password.

```php
'enrollment_verification' => [
    'required_for' => env('MFA_ENROLLMENT_VERIFICATION', 'enforced'), // 'enforced' | 'everyone' | null
    'email' => true,          // accept a code emailed to the account's address; false = admin links only
    'link_ttl' => 1440,       // minutes an administrator's link stays valid
    'notification' => \StrontiumCorp\LaravelMfa\Notifications\EnrollmentCodeNotification::class,
],
```

| `required_for` | Who proves ownership before their first factor |
|---|---|
| `'enforced'` (default) | Users an enforcement rule applies to. They can reach nothing but the MFA settings page until they enroll, which is exactly what a password-only attacker would use. |
| `'everyone'` | Every user adding a first factor. Also stops someone with the password from locking an opt-in owner out by adding a factor the owner doesn't have. Costs every user one email code on first setup. |
| `null` / `false` | Nobody (v0.5 behaviour). `mfa:doctor` warns when enforcement is configured. |

Users who already have a factor never need it: they passed MFA to reach the settings page. It is asked after the password confirmation, and only on the routes that add a factor (`POST mfa/factors`, and again at `POST mfa/factors/{id}/confirm`).

**Two proofs are accepted:**

1. **An email code** (`email => true`): the settings page says "we'll email a code to j\*\*\*@example.com" and the user enters it. The code goes to `getMfaEmail()` (the account's `email` by default), is bound to the browser session that asked for it, reuses the email factor's settings (`factors.email.length`, `ttl`, `max_attempts`, `resend_cooldown`), counts toward the verify rate limits, and toward the account's send caps (`rate_limit.send_per_hour`, `factors.email.send_per_day`, `rate_limit.confirmed_global_per_hour`), so it can't be used to flood the owner's inbox. The email also warns the owner: "Someone signed in to your account and is setting up two-factor sign-in… If this was not you, change your password now." So a password-only attempt is noticed even if nobody acts on the code. It is queued on the delivery queue (encrypted) when one is set, sent inline otherwise.
2. **An administrator's link**, for users without an email address, or for everyone when the mailbox can't be trusted (`email => false`):

   ```bash
   php artisan mfa:enrollment-link jane@example.com --minutes=60
   ```

   or `Mfa::enrollmentLink($user, minutes: 60)` from your own admin screen. The link is signed, works once, only in that user's own signed-in session (a signed-out user is sent to log in first), and stops working when their password changes or after `link_ttl` minutes. Verify the person out of band and send it on a channel you trust: with the password, it is enough to set up two-factor. Issuing one fires `EnrollmentLinkIssued`.

**If the email account is the thing that's compromised** (same password reused for the mailbox, say), an email code proves nothing: whoever has both can enroll. The owner still gets the code email and the "method added" notification (see [Security notifications](#security-notifications)), but in the same inbox. For roles where that matters, set `email => false` so only an administrator's link works, and treat that link like a password reset.

The proof lasts for the session (logging out clears it). `EnrollmentVerificationRequired` (context `path`), `EnrollmentVerificationSent`, `EnrollmentVerified` (context `method`: `email` or `link`) and `EnrollmentLinkIssued` reach the log, the audit table and metrics; wrong codes and refused links are `VerificationFailed` with `stage` `enrollment_verification` / `enrollment_link` (reason `invalid_link` for links, with `problem`: `other_account`, `revoked` or `used`). `EnrollmentLinkIssued` carries `via` (`app` from `Mfa::enrollmentLink()`, `console:mfa:enrollment-link` from the command, which also sets `by_administrator`) and emails the owner.

In host-app tests, `$this->loginWithSession($user)->withEnrollmentVerified($user)` (from `InteractsWithMfa`) skips it.

**Upgrading from v0.5:** republish the settings page and `factor-setup-dialog` ([integration step 6](integration.md#6-frontend)); an older page can't show the new step. This is on by default for enforced users. An enforced user who hasn't enrolled yet now gets one email code before adding their first method. Users with a factor see no change. If your app's tests enroll an enforced user, add `withEnrollmentVerified($user)` (or fake notifications and enter the emailed code). To keep the old behaviour, set `MFA_ENROLLMENT_VERIFICATION=null`.

## Enrollment window

How long a setup may take, in minutes. A setup has one window from starting a sign-in method to confirming its code, then a fresh one from there to downloading its recovery codes and pressing **Finish** (a new set of codes for an account that already has some waits as long). Once a window is over, that setup is gone: the method stays off, and the user starts again from the beginning. Nothing is half-enabled.

```php
'enrollment' => [
    'ttl' => (int) env('MFA_ENROLLMENT_TTL', 60), // minutes
],
```

Set `MFA_ENROLLMENT_TTL` to change it without republishing the config. A longer window keeps a verified first method's recovery codes (encrypted) in the session longer. Unfinished methods are pruned a day after they started, or after two windows if that is longer, so pruning never removes a setup that can still be finished.

## Nudge

Users who aren't required to use MFA can be asked to turn it on: a small floating card in the app's layout (`MfaEnableNudge`, [integration step 6](integration.md#6-frontend)), and the same title and body as a notice on the MFA settings page.

```php
'nudge' => [
    'enabled' => env('MFA_NUDGE_ENABLED', true),
    'title' => 'Protect your account',
    'body' => 'Turn on two-factor sign-in now. It takes a minute and will soon be required.',
    'button' => 'Turn on',
    'dismiss_label' => 'Not today',
],
```

- **Who sees it.** A logged-in user (on an MFA guard) with no confirmed method who isn't enforced, while MFA and its routes are on. Enforced users never see it: they are sent to enroll anyway. The shared context says `nudge.show = false` on MFA's own pages (routes named `mfa.*`), so the card hides itself there.
- **"Not today"** (or ×) hides it until the user's next local midnight. The browser sends its timezone (an unknown or missing one means `app.timezone`); the server works out that midnight, never taking a time from the client, and stores it as an instant, at most 26 hours away. A midnight that summer time skips becomes the day's first real minute.
- **Per user, not per browser.** The dismissal is kept in the cache (`cache.store`, a keyed hash of the user id, expiring at that instant), so it holds on every device and after signing in again. The session keeps a copy, so a page view reads nothing once it knows; otherwise a user without MFA costs one cache read per page. Users with MFA cost nothing extra.
- **Copy.** Plain strings, safe with `config:cache`. Each one goes through `__()`, so a `lang/{locale}.json` entry with the English text as its key translates it.
- **Event.** `NudgeDismissed`, with `until` (ISO 8601, app timezone), reaches the log, the audit table and metrics like every MFA event. Only a dismissal that hides it fires: a repeat while it is hidden (another tab or device, a double click) keeps the existing time and records nothing.

## Sending limits

Two separate budgets, so the protection against message bombing can't be used to lock an owner out:

| Sending to | Limits (defaults) |
|---|---|
| A confirmed destination (login codes) | Per-factor cooldown of 2 → 4 → 8 → 15 minutes over the codes sent in the last hour, across logins (see below). 10 sends per account per hour. 15 email and 5 SMS codes per account per network per day (see below). 1000 per hour app-wide (`rate_limit.confirmed_global_per_hour`; `null` or `0` turns it off), then login codes pause for everyone until the hour's window frees up. No per-IP limit, so shared networks are fine. |
| A new destination (enrollment) | 2 messages per destination per day across all accounts. 3 new destinations per account per day. 10 new destinations per IP per hour (IPv6 grouped per /64). 500 per hour app-wide, then sending pauses. These sends count toward the per-account hourly and daily caps too. |

A refused request doesn't use up any quota. Responses include `retry_after`, and the pages show a countdown. When an app-wide cap pauses sending, the message says when to try again: "Too many codes are being sent right now. Try again in 18 minutes, or use an authenticator app." (minutes rounded up).

**The cooldown spans logins.** A successful verification doesn't reset the curve, so someone who can read the inbox or phone can't log in, verify, log out and log in again to get a code every time (each costs you an SMS). The curve counts every code sent for the method in the last hour. While a code is out, a resend waits the curve's step. Once a code was used to verify, the next one (the next login) waits one step lower, measured from that code's send: with the defaults, the first re-login gets its code at once, the next waits 2 minutes from the previous send, then 4, 8, and 15 at most. An hour without sends starts over. A code that expired, or was burned by wrong guesses, still allows a new one at once. The challenge page gets `code_sent: false` with the remaining `retry_after` then, says "You recently used a code sent to …", counts down, and sends by itself when the wait ends.

**Daily caps per method and network.** `factors.email.send_per_day` (15) and `factors.sms.send_per_day` (5) cap the codes one account gets for that method from one network in 24 hours: login and enrollment, every address or number, counted apart for email and SMS. The window opens with the first send, like the hourly cap (the RateLimiter's fixed window). They bound what someone with the password and the inbox or phone can cost you by logging in again and again (the curve alone still allows one every 15 minutes, about 100 a day). `null` or `0` turns a cap off, and then nothing is counted. When one is reached the send gets `429` with reason `daily_limit` and the wait: "You've had too many codes today. Try again in 5 hours, or use an authenticator app." (hours rounded up; minutes below an hour). The challenge still offers an authenticator app and recovery codes, so the owner isn't locked out.

The daily caps count per user, per method and per network: the client IP, with IPv6 grouped per /64 like the per-IP enrollment limits. So someone with only the password can't use them up for the owner: logging in from elsewhere and burning each code with wrong guesses (which allows a new code at once) spends that network's budget, not the owner's. People behind one shared IP (an office, a carrier NAT) share a budget for their account. A send with no client IP (a challenge started outside an HTTP request) counts in one shared bucket per account and method, so it is still capped. This makes correct trusted proxies matter (see below): in an app that trusts `'*'` a client can spoof its IP and get a fresh daily budget for each one, and the worst case is then the per-account hourly cap (`rate_limit.send_per_hour`, 10) along the cooldown curve.

Like the hourly cap, it raises `SuspiciousCodeRequests` (`send_cap_reached`) once for a confirmed method, and writes one audit row per window.

The per-IP limits and the per-network daily caps are only as good as the client IP Laravel sees, so configure trusted proxies correctly. Behind a load balancer or CDN, trust only that layer (its addresses, or Cloudflare's published ranges), not `'*'`: trusting every proxy lets a client set its own `X-Forwarded-For` and pick a fresh IP for each request. `mfa:doctor` warns about both no trusted proxies and `'*'`.

The challenge opens on the user's authenticator app when they have one (it is one of the methods the challenge accepts), otherwise on the method they used last; "Try another way" lists the rest. The page sends an email or SMS code by itself when it opens on that method, or when the user picks it, once per method per visit. It doesn't send when a usable code is already out (after a refresh, say): it shows "We sent a code to …" and the remaining countdown instead, from each factor's `code_sent` and `retry_after`. Opening the page (the `GET`) never sends anything, so prefetches and back/forward are safe; the send is the page's own `POST`, under the same cooldown and limits. Each method's countdown runs from when the page got it, so switching methods shows the time actually left. A send refused only because the cooldown runs (say, back/forward restored older props and the page sent again) shows the countdown, not an error; other refusals still show theirs.

SMS numbers must also match `factors.sms.allowed_calling_codes` and not `factors.sms.blocked_prefixes` (by default, premium-rate ranges behind `+1`). Also turn on your provider's geo-permissions and fraud protection.

Events to act on:
- `SuspiciousCodeRequests`: repeated login codes without a successful login, which usually means the password leaked. The owner is emailed (see [Security notifications](#security-notifications)).
- `SendingCircuitTripped` (critical): an app-wide limit was hit, once per window (at most hourly) for each: `scope` is `unconfirmed` (enrollments paused) or `confirmed` (login codes paused; authenticator apps and recovery codes still work). Alert on it.

**Choosing `confirmed_global_per_hour`.** It stops SMS pumping through many accounts that each stay under the per-account cap (each account's number was confirmed once, so the enrollment limits no longer apply). It counts every email and SMS login code. The default, 1000 an hour (about 17 a minute, sustained, and twice the enrollment breaker), is far above what a login flow of a few thousand daily users sends, since a code goes out only for a new session of a user with an email or SMS method. Set it to about three times your busiest hour of login codes (the `challenge_sent` metric or audit rows); a refused send costs no quota.

## Security notifications

The account owner is emailed (at `getMfaEmail()`) when their two-factor setup changes, or when it looks like someone else has their password, so they notice an attack they didn't make:

| Event | Email |
|---|---|
| `FactorEnabled` | "A sign-in method was added to your account" |
| `FactorDisabled` | "A sign-in method was removed", or "An administrator removed …" after `mfa:reset` |
| `RecoveryCodesGenerated` | "New recovery codes … your previous ones no longer work" (not the first set, which comes with the first method) |
| `RecoveryCodeUsed` | "Someone signed in with one of your recovery codes", with how many are left |
| `SuspiciousCodeRequests` | "Someone signed in with your password and keeps asking for sign-in codes" (at most one an hour, however many methods or caps raise it) |
| `EnrollmentLinkIssued` | "A two-factor setup link was created for your account" ([enrollment verification](#enrollment-verification); "An administrator created…" from `mfa:enrollment-link`) |

Each says what happened, when (in `app.timezone`) and from which IP address, and never contains a code, a secret or the destination. They are on by default:

```php
'notifications' => [
    'enabled' => env('MFA_NOTIFICATIONS_ENABLED', true),
    'events' => [
        'factor_enabled' => true,
        'factor_disabled' => true,
        'recovery_codes_generated' => true,
        'recovery_code_used' => true,
        'suspicious_code_requests' => true,
        'enrollment_link_issued' => true,
    ],
    'notification' => \StrontiumCorp\LaravelMfa\Notifications\SecurityAlertNotification::class,
],
```

They go out like codes: queued on the delivery queue (`delivery.queue` / `delivery.queue_connection`) when one is set, inline otherwise, so they never wait on a queue nobody works. A failing send is reported and never blocks the request. To change the email, point `notification` at your own class: it receives the event's name (the keys above) and an array of details (`factor`, the method's label; `ip`; `occurred_at`, ISO 8601; `by_administrator`; `remaining`, for `recovery_code_used`). Extend `SecurityAlertNotification` to keep the queueing, or implement `ShouldQueue` yourself; a connection or queue your class sets itself is kept. To send through another channel as well, listen to the events directly.

Users without an email address get none. Changes made while impersonating are reported to the impersonated user, like any other.

**Upgrading from v0.5:** owners now get these emails. Check that the mailer works in each environment (`mfa:doctor` warns about the `log` and `array` mailers in production), and turn off any you don't want. If you already notify on `SuspiciousCodeRequests` yourself, set `suspicious_code_requests` to `false` to avoid sending two.

## SMS providers

`twilio`, `vonage`, `infobip` and `sns` call the providers' HTTP APIs directly, with no SDKs. Each attempt has a 3s connect and 5s total timeout (set `connect_timeout` / `timeout` on a driver). A request is retried only if it never reached the provider, so a retry can't send a duplicate.

When the outcome is unknown (the request went out but no answer came back, e.g. a read timeout), the message may still arrive, so nothing sends it again: a `failover` chain stops there instead of trying the next provider, a queued delivery fails at once instead of using its retries (`delivery.tries`), and the code stays valid. The user is told it was sent, with the usual resend cooldown, and can ask for a new code after it if none arrives. `ChallengeDeliveryFailed` and `SmsProviderFailed` carry `maybe_delivered: true` then. A delivery that certainly failed drops its code, so the user can resend at once.

Amazon SNS works from any host and needs an IAM key limited to `sns:Publish`:

```dotenv
MFA_SMS_DRIVER=sns
AWS_SNS_KEY=AKIA...
AWS_SNS_SECRET=...
AWS_SNS_REGION=us-east-1
AWS_SNS_ORIGINATION_NUMBER=+18885550100
```

Two drivers combine others:

```php
'driver' => 'routing',
'drivers' => [
    'routing'  => ['routes' => ['880' => 'bd'], 'default' => 'failover'], // by number prefix, longest match
    'failover' => ['drivers' => ['twilio', 'sns']],                        // in order, until one accepts
    'bd'       => ['transport' => 'failover', 'drivers' => ['infobip', 'twilio']], // a named chain
    // ...plus each provider's credentials
],
```

The user sees a delivery error only when every provider in a chain failed. Each failed provider fires `SmsProviderFailed`.

A custom provider:

```php
Mfa::extendSms('acme', fn ($app, array $config) => new AcmeSmsSender($config['token']));
```

`Mfa::extend('email', ...)` similarly replaces a built-in factor's implementation. The factor types themselves (TOTP, email, SMS) are fixed.

## Observability

Every action fires an event (`StrontiumCorp\LaravelMfa\Events\*`), which goes to three places. A failure in any of them never blocks a login.

- **Log:** one line per event, with `user_id`, `factor`, `reason`, `flow_id` and `ip`. Codes, secrets, URLs, emails and phone numbers are never logged.
- **Audit table** `mfa_audit_logs`: kept for `observability.audit.retention_days` (90). A refusal by a limit (`rate_limited`, `destination_limit`, `daily_limit`, `sending_paused`) is written once per user, event, stage and scope per limit window (until its `retry_after`), so hammering a limit can't flood the table. The log and metrics still record every refusal, so alert on those for volume.
- **Metrics:** through `Contracts\MetricsRecorder`. Bind your own (Prometheus, StatsD, Pulse); `log` and `null` are built in.

All events of one login attempt share a `flow_id`, which also appears in the app's own log lines for that request.

**Where email and SMS codes go, without the address.** `FactorEnrollmentStarted`, `ChallengeSent` and `FactorEnabled` for an email or SMS factor carry:

- `destination_fingerprint`: `fp_` plus 16 hex characters, a keyed HMAC of the normalised address (lowercased, trimmed). The same address gives the same value on any account, so one address used on several accounts shows up in the audit table, but it can't be turned back into the address without `APP_KEY`. It's computed with the current key only, so values from before an `APP_KEY` rotation don't match values after it.
- `destination_is_account_email` (email factors only): whether the address is the account's own (`getMfaEmail()`). For incident response: a factor confirmed for the account's own address means whoever confirmed it could read that inbox; one on another address points at an address someone added.

Authenticator apps carry neither.

Support commands:

```bash
php artisan mfa:status jane@example.com            # factors and recent events
php artisan mfa:status 42 --flow=3f2c...           # one login attempt
php artisan mfa:reset jane@example.com             # locked-out user; verify their identity first
```

## Trusted browsers

"Don't ask again on this browser for 30 days": an opt-in checkbox on the challenge, on by default. The user still signs in with their password (or is logged back in by remember-me); only the MFA step is skipped, on that browser, for that user, until it expires. Anyone else signing in on the same browser is still asked.

```php
'trusted_browsers' => [
    'enabled' => env('MFA_TRUSTED_BROWSERS', true),
    'days' => 30,
    'allow_enforced' => false,   // offer it to users enforcement applies to (admins)?
    'default_when_remembered' => true,   // the box starts ticked on a browser with the user's remember-me cookie
    'cookie' => 'mfa_trusted',   // cookie name prefix
],
```

- **What is stored.** The browser gets an http-only cookie (per guard and user, using the session cookie's path, domain, `secure` and `same_site`) holding a random token. The `mfa_trusted_browsers` table keeps only a keyed hash of it, a keyed hash of the user's password hash, a name for the browser ("Chrome on Mac"), the raw `User-Agent` it was trusted with (up to 1024 characters), and when it was added, last used and expires. The name comes from the client hints Chromium-based browsers send (`Sec-CH-UA`, `Sec-CH-UA-Platform`: they name Brave, Edge or Opera, and the platform behind a reduced user agent), else from the user agent. Both are what the browser says it is: one in DevTools' device mode, or with a changed user agent, is named as it pretends (no server can tell otherwise), and the stored user agent shows what it sent. Rows go with the user and are pruned daily after they expire.
- **When it ends**, besides expiry: the password changes (at once: on Laravel's `PasswordReset` event and whenever the user model, exactly `Mfa::userModel()`, not a subclass, is saved with a new password; a password changed some other way stops counting on the browser's next use). Laravel's rehash on login (`hash.rehash_on_login`, on by default since Laravel 11) counts too: after you change the hashing cost, each user's trusted browsers end at their next sign-in. So does Laravel's "sign out of other devices" (`Auth::logoutOtherDevices()`, which re-hashes the password), except for the browser that asked for it: if it was trusted, it stays trusted until its original expiry (`BrowserTrusted` with `via: other_devices_signed_out`); a sign-in method is added or removed (`mfa:reset` included); a recovery code is used (often a lost device); the user forgets it on the settings page (one browser, or all of them); or the feature is turned off. Logging out does **not** end it: that's the point.
- **Key rotation.** The cookie's name and token hashes are keyed from `APP_KEY`, with `APP_PREVIOUS_KEYS` and `MFA_PREVIOUS_KEYS` honoured. A browser trusted under an old key moves to the new one on its next use, while the old key is still in `APP_PREVIOUS_KEYS` (Laravel encrypts the cookie). See [Rotating APP_KEY](#rotating-app_key).
- **Ticked by default after "remember me"** (`default_when_remembered`, on). Remember-me keeps the user signed in, but each session it starts after `session.lifetime` (2 hours of inactivity by default) is a new one and needs MFA again; users who ticked "Remember me" at sign-in expect not to be asked daily. So when the browser holds the user's remember-me cookie, the challenge's "Don't ask again on this browser" box starts ticked (`trustBrowser.checked`). It only sets the box's default: the user sees it and can untick it, and it is never offered where trust isn't. `false` leaves it unticked.
- **Never offered** after signing in with a recovery code, to enforced users unless `allow_enforced` is on, or to users whose [lifetime profile](#verification-lifetime) has an `absolute` window or an `idle` timeout (enforced users by default), whatever `allow_enforced` says: the cookie would verify them again the moment either ends. Turning either off later makes their existing trust stop counting.
- **The trade-off.** A trusted browser plus the password is enough to sign in, so stealing the cookie from that browser skips the second factor. That is why it's opt-in per sign-in and not offered to users with a fixed window or idle timeout (enforced users by default). Set `MFA_TRUSTED_BROWSERS=false` to turn it off.
- **A reminder before it ends.** Trust is checked when a new session starts, so when it has run out, the next sign-in (say, after lunch, once remember-me logs the user back in) asks for the code again. To avoid that surprise mid-task, in the last `reminder.hours` (12) of a browser's trust the nudge card (the same "check coming up" reminder as the [lifetime window's](#verification-lifetime)) (`MfaEnableNudge`, [integration step 6](integration.md#6-frontend)) says "Two-factor check coming up … This browser will ask for your sign-in code again in 5 hours." **Verify now** opens the challenge early (`/mfa/challenge?renew=1`), with "don't ask again" already ticked, and returns to the page the user was on; the browser is then trusted for another `days`. **Later** hides it until the next verification. It shows only on a verified session running on that browser, never on MFA's own pages, and costs no query (the expiry is kept in the session). `reminder.hours => 0` turns it off; the copy (`reminder.title`, `body` with `:when`, `button`, `dismiss_label`) goes through `__()`. Opening `?renew=1` on a session that isn't on a trusted browser just redirects as before, so it can't be used to re-trust without the code.
- **MySQL 5.7 and MariaDB before 10.10.** With `explicit_defaults_for_timestamp` off (their default), the original create migrations' `expires_at` columns got `ON UPDATE CURRENT_TIMESTAMP`, so using a trusted browser moved its expiry to that moment and the next session was asked again (and a wrong guess at an emailed code expired it). The migration added after v0.9.1 removes it; run `php artisan migrate`. `mfa:doctor` fails while either column still updates itself.
- **Cost.** Nothing for verified sessions and for browsers without the cookie. A browser that sends one costs one indexed query, once, when its new session starts.
- **Events.** `BrowserTrusted` (context `trusted_browser_id`, `label`, `expires_at`); signing in on one is `VerificationSucceeded` with `via: trusted_browser`; `TrustedBrowsersForgotten` (context `count`, `cause`: `settings`, `factor_enabled`, `factor_disabled`, `recovery_code_used`, `password_changed` or `verifications_revoked`). `mfa:status` shows how many a user has.

**Upgrading:** it adds a migration (`mfa_trusted_browsers`, and later `user_agent` on it); run `php artisan migrate`. Apps that published the migrations (`--tag=mfa-migrations`, or `Mfa::ignoreMigrations()`) publish the new one too. Republish the challenge and settings pages with their components ([integration step 6](integration.md#6-frontend)). It is on by default since the verification lifetime release; an app whose published `config/mfa.php` still says `env('MFA_TRUSTED_BROWSERS', false)` keeps it off until it sets `MFA_TRUSTED_BROWSERS=true` or edits that default.

## Verification lifetime

How long one passed challenge lasts. By default, users an enforcement rule applies to (admins) are verified for a fixed **4 hours** with a **25-minute idle timeout**, and are **logged out** when either ends; everyone else stays verified until their session ends (as before, and with [trusted browsers](#trusted-browsers) available).

```php
'lifetime' => [
    'policy' => null,            // a class implementing Contracts\LifetimePolicy; null = "enforced" for enforced users, else "default"
    'profiles' => [
        'default' => ['absolute' => null, 'idle' => null, 'reminder' => null, 'grace' => null, 'on_expiry' => 'challenge'],
        'enforced' => [
            'absolute' => env('MFA_ENFORCED_LIFETIME', 240),   // minutes, counted from the challenge; not sliding
            'idle' => env('MFA_ENFORCED_IDLE', 25),            // minutes without activity
            'reminder' => 30,                                  // minutes before `absolute` ends
            'grace' => env('MFA_ENFORCED_GRACE', 10),          // minutes after it, for what the user was doing
            'on_expiry' => env('MFA_ENFORCED_ON_EXPIRY', 'logout'), // or 'challenge'
        ],
    ],
    'idle_ignore' => [],   // routes or paths that never count as activity (e.g. an autosave POST)
    'no_grace' => [],      // routes or paths challenged as soon as the window ends (sensitive actions)
    'reminder' => [ 'title' => …, 'body' => … ':when' …, 'button' => 'Verify now', 'dismiss_label' => 'Later' ],
],
```

- **The profile** is picked when a challenge succeeds (the policy runs then, not on every request), and the deadlines go into the session, so a verified request still costs no query. To split differently (support staff 4 hours, admins 8), add a profile and name a class implementing `LifetimePolicy` whose `profile($user)` returns its key. An unknown name falls back to `default`. A user whose role changes keeps the profile they verified with until their next challenge; call `Mfa::revokeVerifications($user)` to make it apply at once.
- **`absolute`: not sliding.** Activity never extends it. "Verify now" on the reminder, or any new challenge, starts a new window from then; it never stretches the old one.
- **`grace`: the end never breaks a request in progress.** When the window ends, the next page visit (a top-level navigation, or an Inertia visit that isn't a partial reload or prefetch) asks for the code and returns to that page afterwards. Form submits, uploads and background requests (`fetch`, partial reloads, polls) still go through for `grace` minutes, so a form opened at 3:58 can still be saved at 4:03; after the grace every request is challenged. A request already running is never cut off. Routes in `no_grace` (say, a bulk export) are challenged at once. `grace => null` turns it off. The first page visit in the grace ends the verification for the whole session, so a form submitted from another tab after it is challenged too. What counts as a page visit is read from request headers (`Sec-Fetch-*`, `X-Inertia`, `Purpose`), which the browser controls; whoever holds the session cookie can stretch to the end of the grace, never past it. For profiles where that matters, set `grace => null` or list sensitive GET routes in `no_grace`.
- **`idle`: an unattended screen.** Activity is a page visit, an Inertia visit or any non-GET request (form submits, `POST /mfa/session/keep-alive`). Background GETs (`fetch`, partial reloads, prefetches, and Inertia reloads of the page the user is on: `router.reload()` and `usePoll()`, recognised by the `Referer` being that page) and `GET /mfa/session` don't count, so polling can't keep a session alive; add other routes to `idle_ignore`. There is no grace after an idle timeout: the idle warning covers it. `session.lifetime` must be longer than `idle`, or the session ends first (`mfa:doctor` warns).
- **`reminder`.** That long before the window ends, the nudge card ([integration step 6](integration.md#6-frontend)) says "Two-factor check coming up … again in 25 minutes", with **Verify now** (the challenge, early, then back to the page) and **Later** (hidden until the next verification). It also appears on a page opened before the reminder was due, and stays through the grace period.
- **The idle warning.** `MfaIdleWarning` ([integration step 6](integration.md#6-frontend)) shows "Still there?" two minutes before the idle timeout, with **Stay signed in**. It checks with the server first, so activity in another tab counts.
- **`on_expiry`.** `logout` (the enforced profile's default) logs the user out (Laravel's logout: remember-me forgotten, the session invalidated, so other guards logged in to the same session are logged out too) and sends them to the `login` route; JSON gets `401 mfa_session_ended`. They sign in again with their password and pass the challenge. `challenge` keeps them logged in and asks for a code again; JSON gets `403 mfa_required` with `reason`. Set it per profile (`MFA_ENFORCED_ON_EXPIRY` for the enforced one). A revocation (`Mfa::revokeVerifications()`) follows it too; an administrator's reset always logs out.
- **Trusted browsers** are never offered to, or honoured for, a profile with an `absolute` window or an `idle` timeout.
- **Revocation.** An administrator's reset **logs the user out of every session** on its next request, whatever its profile, with no grace, including sessions still waiting at the challenge (someone with only the password): `Mfa::reset($user, 'admin:7')` removes the factors, recovery codes and trusted browsers, ends every login made before it, and gives the user a new remember token so no remember-me cookie logs them back in (`mfa:reset` uses it). The user signs in again with their password, then enrolls if they must. Keeping the factors and the login, `Mfa::revokeVerifications($user)` only makes every session pass MFA again (a role removed); pass `logout: true` to end the logins too (an account suspended). The login time each session needs comes from Laravel's `Login` event (password, Socialite, remember-me, a login swap); a session logged in before this release has none and counts as older than any reset. A reset at second T also ends a login in that same second: sign in again a second later. The time is kept in the `mfa_revocations` table and cached, so the check is one cache read per verified request and survives `cache:clear`; if the cache fails it reads the table, and if that fails too the request fails rather than passing unchecked. A revocation that the cache can neither store nor drop throws, so the reset fails visibly and can be retried. The revoked session also loses its confirmed password and any setup in progress. Use a shared cache on several servers (`mfa:doctor` fails on the `array` store and warns on `file`). Pass `byAdministrator: false` to `revokeVerifications()` when it isn't an administrator's action (the `VerificationsRevoked` event says so).
- **Outside the gate.** `Mfa::isVerified()`, `isSatisfied()` and the shared context read the session as it is; the lifetime window and revocations are applied by the gate, so on routes in `middleware.except` they may still say verified for a verification that has ended.
- **Cache outages.** Every request of a logged-in user now reads the MFA cache once (the revocation stamp, fetched together with the factor types in one `many()`). If the store fails, the table answers and a `RevocationCacheUnavailable` is reported, once per request: throttle it in the app (`Exceptions::throttle(fn ($e) => $e instanceof RevocationCacheUnavailable ? Limit::perMinute(1) : null)`). Give the Redis connection used for `mfa.cache.store` a `timeout` and `read_timeout`, or a hanging Redis delays every request. With the `database` cache store this read is a query on the `cache` table.
- **Clocks.** Revocations, logins and verifications are compared in whole seconds across servers: keep their clocks in sync (NTP), or a session verified on a server running behind can survive a reset made in the same seconds.
- **Codes per day.** An enforced user can be challenged many times a day (every 4 hours and after each 25 minutes idle), with a code for every required type. If `required_types` includes `email` or `sms`, those count against `factors.{type}.send_per_day` (15 and 5) and the resend cooldown; an authenticator app (the default) sends nothing. Raise the cap, the idle timeout, or keep codes that are sent out of `required_types`.
- **Events.** `VerificationSucceeded` gains `profile` and `expires_at` for a verification with a window; `VerificationExpired` (context `cause`: `absolute`, `idle` or `revoked`; `profile`, `verified_for` seconds, `on_expiry`; a reset's logout carries only `cause: revoked` and `on_expiry: logout`); `VerificationsRevoked` (context `by`, `by_administrator`, `logout`); `ChallengeStepPassed` when an enforced user passes one of several required types (context `factor_id`, `remaining`). JSON requests get `403 mfa_required` with `reason` when a verification has just ended ([json-mode.md](json-mode.md#detecting-that-mfa-is-needed)).
- `mfa:status` shows the profile a user gets and when their verifications were last revoked; `mfa:doctor` checks the policy class and each profile.

**Upgrading:** it adds a migration (`mfa_revocations`); run `php artisan migrate` before the new code serves requests: every logged-in request reads it (through the cache), so they fail until it exists (`mfa:doctor` checks it). Apps that published the migrations (`--tag=mfa-migrations`, or `Mfa::ignoreMigrations()`) publish the new one too. The `enforced` profile is on by default: enforced users are logged out after 4 hours, and after 25 minutes idle (`MFA_ENFORCED_ON_EXPIRY=challenge` asks for a code instead, still logged in). For the old behaviour, set `lifetime.profiles.enforced.absolute` and `.idle` to `null` (or `MFA_ENFORCED_LIFETIME=null`, `MFA_ENFORCED_IDLE=null`). Sessions verified before the upgrade are counted from when they were verified, so an enforced user verified more than 4 hours 10 minutes before the deploy is challenged on their first request after it. Sessions logged in before the upgrade have no recorded login time and are logged out by the first `Mfa::reset()` of their user. Republish `mfa-context.ts` and the challenge page, and add the idle warning ([integration step 6](integration.md#6-frontend)).

## Sessions, remember-me and re-challenges

Verification is stored in the session, so it lasts exactly as long as the session does. Then the user is asked again:

| What happened | Challenged again? |
|---|---|
| A new request in the same session | No (and it costs no MFA queries). |
| An enforced user's fixed window (4 hours) or idle timeout (25 minutes) ran out | **Logged out** by default, then signed in and challenged again; with `on_expiry: challenge`, challenged while still logged in. See [Verification lifetime](#verification-lifetime). |
| An administrator reset their MFA (`Mfa::reset()`, `mfa:reset`) | **Logged out** of every session on its next request; they sign in again (and enroll if they must). A reset also logs out a user who had no factor. |
| An administrator revoked their verifications (`Mfa::revokeVerifications()`) | **Yes**, on the next request, in every session. |
| Logged out, then logged in again | Yes. Logging out clears the verification even if the app keeps the session. |
| Idle longer than `session.lifetime`, logged back in by the remember-me cookie | **Yes.** Laravel restores the login from the recaller cookie into a fresh session, which has no verification in it. (Not on a [trusted browser](#trusted-browsers).) |
| Browser closed, with `session.expire_on_close` | Yes, on the next visit (remember-me or not). |

The remember-me case is deliberate: a remember-me cookie is a long-lived password substitute, so treating it as "already passed MFA" would let a stolen cookie skip the second factor. It does mean an app that forces remember-me with a short session (artistly: `SESSION_LIFETIME=120`) challenges its users after every two hours idle. Options, from least to most change:

- Accept it. For admins (who are enforced) this is a reasonable cadence; an authenticator code takes seconds.
- Raise `SESSION_LIFETIME` (e.g. to a working day). The session cookie is then the long-lived credential instead, with the same trade-off as above.
- [Trusted browsers](#trusted-browsers) (on by default): after a challenge the user may tick "Don't ask again on this browser for N days" (already ticked when they signed in with remember-me, `default_when_remembered`). Not for users with a fixed [lifetime](#verification-lifetime) window (enforced users by default), who are asked again every 4 hours anyway.

## Blocked requests

How the gate answers a request from a user who hasn't passed MFA yet (or must enroll):

| Request | Answer | Intended URL remembered? |
|---|---|---|
| A page the user opens (`Sec-Fetch-Mode: navigate` to a document; or, from browsers without Fetch Metadata, a `GET` that accepts `text/html`) | `302` to the challenge (or settings) | Yes: they land there after verifying |
| An Inertia visit | `302` for `GET`, `303` otherwise, to the challenge | No (the page they were on reloads) |
| A blocked `POST`, `PUT`, `PATCH` or `DELETE` (a stale tab, a form) | `303`, so the browser follows it with a `GET` (inertia-laravel 2.x doesn't turn the gate's 302 into a 303 itself, and a re-sent `PUT` to the challenge would be a `405`) | No |
| A JSON request (`Accept: application/json`, or axios' `X-Requested-With`), or a script's `fetch()` (`Sec-Fetch-Mode` `cors`, `same-origin` or `no-cors`) | `403` JSON `{ "error": "mfa_required" | "mfa_enrollment_required", "redirect": "…" }` | No |
| A prefetch, prerender or iframe load | `302` | No |

So a background poll in a stale tab gets a JSON error it can handle, and never replaces the page the user was going to. Apps whose own scripts call the backend should send the user to the challenge on that error: see the interceptor in [integration step 6](integration.md#6-frontend).

## Rotating APP_KEY

MFA data depends on `APP_KEY`: TOTP secrets and destinations are encrypted with it, and recovery codes, one-time codes and trusted browsers are kept as hashes keyed from it. Rotating it (say after the old key leaked) needs nobody to set MFA up again. Laravel's `APP_PREVIOUS_KEYS` already keeps everything working while the old key is listed there, but you want it out of there soon: Laravel trusts it for cookies, sessions, signed URLs and everything `Crypt` reads. `MFA_PREVIOUS_KEYS` (`previous_keys` in `config/mfa.php`, comma-separated like `APP_PREVIOUS_KEYS`, empty by default) holds old keys for MFA only: they decrypt existing secrets and destinations and verify existing recovery codes and hashes, and nothing new is ever encrypted or hashed with them.

1. Generate the new key and set it as `APP_KEY`. Put the old one in **both** `APP_PREVIOUS_KEYS` and `MFA_PREVIOUS_KEYS`, exactly as it was (`base64:…`).
2. Deploy (and `php artisan config:cache` if you cache config).
3. Run `php artisan mfa:rekey`. It re-encrypts every factor's TOTP secret and destination under the new key, decrypting with any known key. It reads in chunks (`--chunk=500`), counts what it did, `--dry-run` only counts, and it is safe to run again. A factor changed while it ran is left as it is (run it again); a factor no known key decrypts is listed by id and the command exits non-zero. `mfa:doctor` warns while any factor still needs an old key.
4. Wait while trusted browsers move over (see below), then remove the old key from `APP_PREVIOUS_KEYS`. Keep it in `MFA_PREVIOUS_KEYS` for as long as recovery codes made before the rotation should keep working.
5. Remove it from `MFA_PREVIOUS_KEYS` once those may stop working (users who saved their codes before the rotation can download new ones from the settings page). `mfa:doctor` reminds you while it is set and no factor needs it.

What moves to the new key, and when:

| Data | After the rotation |
|---|---|
| TOTP secrets, email and phone destinations | `mfa:rekey` re-encrypts them. Until then they decrypt with `APP_PREVIOUS_KEYS` or `MFA_PREVIOUS_KEYS`. New or changed ones always use `APP_KEY`. |
| Recovery codes | Stay as they are (only their hash is stored, so they can't be re-hashed). Codes made before the rotation work while their key is in `APP_PREVIOUS_KEYS` or `MFA_PREVIOUS_KEYS`; new sets use `APP_KEY`. |
| Trusted browsers | Moved on use: the first time a trusted browser is used after the rotation, its row and cookie move to the new key, with the same expiry. Laravel encrypts that cookie with `APP_KEY`, so this works only while the old key is still in `APP_PREVIOUS_KEYS`: a browser not used before it leaves is asked for a code once (and can be trusted again). Keep the old key there as long as you want those browsers carried over, at most `trusted_browsers.days`. |
| One-time codes, enrollment checks and links, pending recovery codes | Short-lived (minutes): they work while the old key is listed and are simply asked for again after that. |
| Send and rate-limit counters | Keyed from the current `APP_KEY` in the cache, so they start over at the rotation. |
| Audit `destination_fingerprint` | Values from before the rotation don't match values after it (see [Observability](#observability)). |

**Security.** A key in `MFA_PREVIOUS_KEYS` can still decrypt whatever MFA data was encrypted with it (until `mfa:rekey` re-encrypted it) and still verifies old recovery codes, so someone with that key and a copy of the database could read those secrets. Run `mfa:rekey` promptly, and keep a leaked key there no longer than you need old recovery codes to work. It never decrypts anything outside MFA's own columns.

## Security model

- TOTP secrets, phone numbers and email destinations are encrypted. Codes and recovery codes are stored only as keyed hashes (from `APP_KEY`; `APP_PREVIOUS_KEYS` and `MFA_PREVIOUS_KEYS` keep old ones valid after a rotation, see [Rotating APP_KEY](#rotating-app_key)).
- With [trusted browsers](#trusted-browsers) on, a browser the user trusted skips the challenge until it expires, the password or the methods change, or a recovery code is used; only a keyed hash of its token is stored.
- Codes are single use, expire, and are burned after 5 wrong attempts. TOTP codes can't be replayed. Concurrent requests can't use a code twice.
- Verification attempts are limited per user per minute and per day; the daily cap stops slow brute force.
- The session ID changes after verification. Logging out clears verification even if the app doesn't invalidate the session.
- Enforced users' verification lasts a fixed window with an idle timeout (see [Verification lifetime](#verification-lifetime)), and an administrator's reset ends every session of the user on its next request.
- Each logged-in guard must pass MFA on its own.
- The gate runs before route model binding (it is placed ahead of `SubstituteBindings` in the middleware priority, after the session and auth middleware), so an unverified user gets the challenge for every URL, whether the record exists or not, and the app's binding code doesn't run for them. An app that replaces the whole priority list (`->priority([...])` in `bootstrap/app.php`, or `$middlewarePriority` in a Kernel) should list `EnsureMfaVerified` right before `SubstituteBindings` itself.
- A user who has factors but hasn't verified can't open the MFA settings, so a stolen password can't add a factor.
- A user who must enroll (and, with `required_for => 'everyone'`, any user) proves ownership with an email code or an administrator's link before their first factor, so a stolen password alone can't enroll the attacker's authenticator (see [Enrollment verification](#enrollment-verification)).
- The owner is emailed when a method is added or removed, recovery codes are created or used, and when codes keep being requested (see [Security notifications](#security-notifications)).
- Adding or removing a factor and regenerating recovery codes ask for the password again (see [Password confirmation](#password-confirmation)), so a stolen session alone can't change them (unless confirmation is off or the user is exempt).
- A pending enrollment belongs to the browser session that started it and expires after the [enrollment window](#enrollment-window) (60 minutes by default).
- Deleting a user deletes their factors and codes. Their audit rows stay, unlinked, until pruned.

## Known limitations

Trade-offs we know about and have accepted for now. Each says who it affects, what to do when it happens, and what could change.

- **Someone with only the password can block code entry for a day.** Wrong codes count against `rate_limit.verify_per_day` (default 50) per user, not per network, so whoever has the password can use all 50 and the owner can't enter any code until the next day, authenticator-app codes and recovery codes included. Sending isn't affected: the daily send caps count per network, so the owner still gets codes; they just can't enter them.
  - *When it happens:* the owner sees the rate-limit message on the challenge. Verify their identity out of band, then `php artisan mfa:reset <email>` (or wait a day), and have them change their password: the attacker has it.
  - *What could change:* count the daily verify cap per user and per network, as the daily send caps already are (a per-network bucket keeps the owner's own network usable). Tracked on the roadmap.
- **A password and a mailbox stolen together can enroll.** The email code before a first factor proves inbox access, so someone who has both (a reused password, say) can still add their authenticator to an account that hasn't enrolled yet. The owner's warning emails go to that same inbox.
  - *What to do:* for roles that matter, set `enrollment_verification.email` to `false` so only an administrator's link works ([Enrollment verification](#enrollment-verification)).
- **People behind one IP share the daily send budget.** The per-method daily caps (`factors.email.send_per_day`, `factors.sms.send_per_day`) count per user and per network, so two devices of the same user on one office network or carrier-grade NAT share one budget. At 15 email / 5 SMS a day per user this rarely matters.
- **The per-network limits trust the client IP.** An app that trusts every proxy (`'*'`) can be sent a spoofed `X-Forwarded-For`, which dodges the per-IP and per-network limits; the per-account hourly cap and the app-wide caps still hold. Trust only your load balancer or CDN ranges (`mfa:doctor` warns).

## Performance

- A verified session costs no MFA queries, only one cache read (the revocation check; one query when that cache entry is cold). Its lifetime window is read from the session. Whether a user has MFA is cached and refreshed when their factors change. The cache holds the user's factor types, and the enabled types are applied on each read, so turning a type off or on takes effect at once. Within one request the cache is read once per user (kept on the request, never on a singleton), however often the gate, the shared context and the nudge ask.
- The nudge adds nothing for users with MFA, and at most one cache read per page for users without it (none once the session knows it was dismissed).
- Safe under Octane: no request state is kept between requests.
- On multiple servers, use a shared cache and session store (Redis or database). `mfa:doctor` warns otherwise.
