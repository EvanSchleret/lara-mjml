<p align="center">
  <img src=".github/assets/banner.png" alt="LaraMJML banner" width="100%" />
</p>

<h1 align="center">LaraMJML</h1>

<p align="center">
  MJML rendering for Laravel Blade emails with a dedicated view engine, configurable MJML options,
  and predictable output for Mailables and Notifications.
</p>

<p align="center">
  <a href="https://packagist.org/packages/evanschleret/lara-mjml"><img src="https://img.shields.io/packagist/v/evanschleret/lara-mjml?label=packagist" alt="Packagist Version" /></a>
  <a href="https://packagist.org/packages/evanschleret/lara-mjml"><img src="https://img.shields.io/packagist/dt/evanschleret/lara-mjml" alt="Packagist Downloads" /></a>
  <a href="https://packagist.org/packages/evanschleret/lara-mjml"><img src="https://img.shields.io/packagist/l/evanschleret/lara-mjml" alt="License" /></a>
  <a href="https://github.com/EvanSchleret/lara-mjml/actions/workflows/run-tests.yml"><img src="https://github.com/EvanSchleret/lara-mjml/actions/workflows/run-tests.yml/badge.svg" alt="Tests" /></a>
  <img src="https://img.shields.io/badge/PHP-%3E%3D8.2-777BB4" alt="PHP >= 8.2" />
  <img src="https://img.shields.io/badge/Laravel-12.x%20%7C%2013.x-FF2D20" alt="Laravel 12.x | 13.x" />
</p>

## Why LaraMJML

LaraMJML gives you a focused way to render MJML in Laravel without changing your email workflow:

- keeps Laravel Blade as the template layer
- compiles `.mjml.blade.php` layouts through an MJML view engine
- supports MJML runtime options from Laravel config
- works with Mailables and Notifications
- keeps rendering behavior deterministic across environments

## Requirements

- PHP `>=8.2`
- Laravel `12.x` or `13.x`
- Node.js runtime with the `mjml` package installed

## Installation

Install the package:

```bash
composer require evanschleret/lara-mjml
```

Install MJML in your Laravel app:

```bash
npm install mjml
```

Publish the package config (optional):

```bash
php artisan vendor:publish --provider="EvanSchleret\LaraMjml\Providers\LaraMjmlServiceProvider"
```

Or install the configuration, layout and example Mailable in one command:

```bash
php artisan laramjml:install
```

Use `--without-examples` to generate only the configuration and layout, or `--force` to replace existing generated files.

The installer creates:

```text
config/laramjml.php
resources/views/layouts/mjml.blade.php
app/Mail/ExampleMail.php
resources/views/emails/example.mjml.blade.php
```

## Template library (development version)

The [signed registry](https://github.com/EvanSchleret/lara-mjml-templates) offers 82 templates across 13 categories. Library commands require the development version, PHP Sodium and HTTPS access to GitHub or a local signed catalogue via `LARAMJML_REGISTRY_FILE`. Rendering installed emails is offline.

```bash
php artisan laramjml:templates --category=authentication --json
php artisan laramjml:template:preview authentication/welcome --theme=soft --locale=fr
php artisan laramjml:template:install authentication/welcome --theme=soft --mail --notification
```

The default welcome composition takes a name and URL. Use trusted application data when rendering.

```php
use App\Mail\Authentication\WelcomeMail;

$html = (new WelcomeMail([
    'name' => 'Ada',
    'url' => 'https://example.com/dashboard',
    'mailLocale' => 'fr',
    'mailTheme' => ['brand' => ['name' => 'Studio North', 'primary' => '#2450ce']],
]))->render();
```

Use `--variant=onboarding` on first install for a two-step welcome. Read the selected variant’s example in `resources/laramjml/previews/authentication/welcome.json`. Copy and themes are under `resources/laramjml`. Edit the HTML and text views under `resources/views/emails` and the shared Blade components under `resources/views/vendor/laramjml/components`.

```bash
php artisan laramjml:theme:install minimal
php artisan laramjml:theme:create studio --extends=minimal
php artisan laramjml:component:install button
php artisan laramjml:block:install billing/invoice-summary
php artisan laramjml:layout:install newsletter
php artisan laramjml:status
php artisan laramjml:template:diff authentication/welcome
php artisan laramjml:template:update authentication/welcome --dry-run
php artisan laramjml:update --dry-run
```

Commit the installed resources and `laramjml.lock` together. Inspect diffs before applying updates. Conflicting local changes must be resolved manually. Use a clean Git checkout for recovery if a process is interrupted. Generate real links, tokens and unsubscribe actions in the consuming application. The sample data is synthetic.

## Import a local Plywick delivery (development version)

This optional integration requires ext-zip and a compatible checkout of `plywick/runtime` providing `PortablePlan` (delivery/2) in your Composer autoloader. Use a trusted local ZIP. The manifest digest checks integrity and does not authenticate the publisher.

```sh
php artisan laramjml:template:import alpine.zip --dry-run
php artisan laramjml:template:import alpine.zip
```

The native Studio canvas also exports delivery/3 archives. Install a runtime checkout with VisualPlan and ext-mbstring for these deliveries. For a variable named booking.seat pass `['input' => ['booking' => ['seat' => '42C']]]` to the installed view. Values must be strings. Missing values fail rendering. Sample data is excluded from the ZIP. Gallery sections remain outside this format.

Use `php artisan laramjml:template:import alpine.zip --dry-run --json` in CI. A successful command reports `planned`, `installed` or `unchanged` and a file count. A failed import returns a nonzero exit code and `{"status":"failed"}` without archive paths or delivery credentials. Add `--update` to check an upgrade.

### Authorize a delivery in a non-interactive job

Feed the single-use code through a pipe from a protected secret source. Disable shell tracing and never pass the code as an argument.

```bash
set +x
printf '%s\n' "$DELIVERY_CODE" | php artisan laramjml:login "$DELIVERY_URL" --code-stdin --no-interaction
php artisan laramjml:template:import "$DELIVERY_URL" --check --json
```

Authorization is limited to this delivery. Use the same application key and cache for both commands. Use the interactive hidden prompt on a terminal.

### Verify installed templates in GitHub Actions

After installing the application dependencies, compare the committed archive with the installed views and lock file.

```yaml
- name: Check installed email
  run: php artisan laramjml:template:import alpine.zip --check --json
```

The check performs a read-only update preview. Exit code `0` means the files match, `2` means installation or updates are pending, and `1` indicates an error such as a protected local edit. A check never consumes a cached delivery. Use a local archive in CI to avoid interactive authentication.

For conditional and repeated visual groups, use a runtime with delivery/4 support. Pass the typed input expected by the document, including native booleans and lists of records. Run `php artisan laramjml:template:import nested.zip --dry-run` to inspect the installation, then repeat without `--dry-run`. An unchanged archive is a no-op. Review changes using `--update --dry-run` before applying `--update`. Keep your own edits in separate views. The installer refuses to replace locally modified files.

The importer validates the plan and generates Blade views locally. Repeat imports of identical files are safe. Use `--update` for a changed delivery. Resolve conflicts with local edits before retrying. For Alpine Express, pass the projected data array as `input` to both views.

```php
$html = view('emails.plywick.alpine_express', ['input' => $data])->render();
$text = view('emails.plywick.alpine_express.plain', ['input' => $data])->render();
```

Keep the installed plan in `resources/laramjml/deliveries` alongside the generated views when deploying. Rendering requires no connection to Plywick.

## Quick start

Create an MJML layout:

```blade
<mjml>
  <mj-body>
    <mj-section>
      <mj-column>
        @yield('content')
      </mj-column>
    </mj-section>
  </mj-body>
</mjml>
```

Save it as:

```text
resources/views/layouts/base.mjml.blade.php
```

Create your email view with regular Blade inheritance:

```blade
@extends('layouts.base')

@section('content')
  <mj-text>Hello {{ $userName }}</mj-text>
@endsection
```

Save it as:

```text
resources/views/emails/welcome.blade.php
```

## Blade file rules

LaraMJML supports two view conventions. In both cases, the layout contains `<mjml>` and `<mj-body>`, and its filename ends in `.mjml.blade.php`.

### Blade views inside an MJML layout

Use a regular `.blade.php` view when the view extends an MJML layout:

```text
resources/views/layouts/base.mjml.blade.php
resources/views/emails/welcome.blade.php
```

The child view uses Blade inheritance and contains MJML components inside its sections, as shown in the Quick start example.

### Direct MJML Blade views

Use `.mjml.blade.php` when the view itself should use the MJML view engine. The generators create this type of view and extend the generated `layouts.mjml` layout:

```text
resources/views/layouts/mjml.blade.php
resources/views/emails/example.mjml.blade.php
```

Pass the view name without its file extension to a Mailable or Notification, for example `emails.example`. Both conventions are supported; choose the one that matches how the view is structured.

## Generate a Mailable

Generate a Mailable, its MJML view and the shared layout:

```bash
php artisan laramjml:make:mail WelcomeMail
```

Customize the view name with `--view` or replace existing files with `--force`:

```bash
php artisan laramjml:make:mail WelcomeMail --view=emails.welcome --force
```

## Generate a Notification

Generate a Notification, its MJML view and the shared layout:

```bash
php artisan laramjml:make:notification InvoicePaid
```

The generated notification uses the mail channel and is immediately usable with `Notifiable` models.

## Preview a view locally

Render a view, convert its MJML to HTML and open the result in the default browser:

```bash
php artisan laramjml:preview emails.example --data='{"name":"John"}'
```

Save the preview at a specific path:

```bash
php artisan laramjml:preview emails.example \
  --data='{"name":"John"}' \
  --output=storage/app/mjml-preview.html \
  --no-open
```

Use `--no-open` to skip browser opening. Without `--output`, the command writes the HTML to a temporary file.

## Use with Mailable

```php
<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WelcomeMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public string $userName,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Welcome',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.welcome',
            with: [
                'userName' => $this->userName,
            ],
        );
    }
}
```

Send it:

```php
use App\Mail\WelcomeMail;
use Illuminate\Support\Facades\Mail;

Mail::to($user->email)->send(new WelcomeMail($user->name));
```

## Use with Notification

```php
<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WelcomeNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly User $user,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage())
            ->subject('Welcome')
            ->view('emails.welcome', [
                'userName' => $this->user->name,
            ]);
    }
}
```

Dispatch it:

```php
$user->notify(new WelcomeNotification($user));
```

## Configuration

The `config/laramjml.php` file controls:

- `binary_path`: path to the Node binary for MJML execution
- `beautify`: format generated HTML
- `minify`: minify generated HTML
- `keep_comments`: preserve MJML comments in output
- `options`: extra options passed to MJML

Environment variables:

```env
MJML_NODE_PATH=null
LARA_MJML_BEAUTIFY=false
LARA_MJML_MINIFY=true
LARA_MJML_KEEP_COMMENTS=false
```

## Rendering events

LaraMJML dispatches lifecycle events when a MJML Blade view is rendered:

- `EvanSchleret\LaraMjml\Events\MjmlRendering` before rendering starts
- `EvanSchleret\LaraMjml\Events\MjmlRendered` after a successful conversion
- `EvanSchleret\LaraMjml\Events\MjmlRenderingFailed` when Blade or MJML throws an exception

The events expose the view path, the detected MJML version when available, the validation level, and the rendering duration in milliseconds on completed or failed renders. Successful renders also expose structured MJML validation errors. Failed renders expose the original exception and the failing phase (`blade` or `mjml`). Template data and generated HTML are never included in the event payload.

The existing exception behavior is preserved: failed renders continue to throw the original exception after dispatching `MjmlRenderingFailed`.

```php
use EvanSchleret\LaraMjml\Events\MjmlRendered;
use Illuminate\Support\Facades\Event;

Event::listen(MjmlRendered::class, function (MjmlRendered $event): void {
    logger()->info('MJML view rendered', [
        'path' => $event->path,
        'duration_ms' => $event->durationMs,
        'mjml_version' => $event->mjmlVersion,
    ]);
});
```

## Troubleshooting

- Empty or broken HTML: ensure only the layout contains `<mjml>` and `<mj-body>`
- MJML binary error: install `mjml` in the project and verify Node.js is available
- Malformed MJML exceptions: remove `.mjml` suffix from child views and keep it only on the layout

## Testing

Run tests:

```bash
composer test
```

### Test application emails

Run tests in a booted Laravel application with Node and MJML installed. Use synthetic fixtures and trusted application code. A scenario is a JSON object. For the view `booking.confirmation`, save this example as `resources/mail/scenarios/booking/confirmation/solo.json`.

```json
{"name":"Ada","seats":["A1"]}
```

Create `resources/views/booking/confirmation.mjml.blade.php`.

```blade
<mjml>
  <mj-body>
    <mj-section>
      <mj-column>
        <mj-text>{{ $name }}</mj-text>
        @foreach ($seats as $seat)
          <mj-text>{{ $seat }}</mj-text>
        @endforeach
      </mj-column>
    </mj-section>
  </mj-body>
</mjml>
```

Add an optional entry to the array in `config/laramjml.php`. Each key is a literal Laravel view name. Laravel validation rules operate on the decoded fixture. Use the same constraints for all locales.

```php
'testing' => [
    'booking.confirmation' => [
        'rules' => [
            'name' => 'required|string',
            'seats' => 'present|array',
            'seats.*' => 'string',
        ],
        'contains' => ['solo' => ['A1']],
        'forbidden' => ['PLACEHOLDER'],
        'require_alt' => true,
        'max_html_bytes' => 100000,
        'max_mime_bytes' => 500000,
        'snapshot' => true,
    ],
],
```

Use `text` for a companion plain Blade view name and `inline` for an image map such as `['logo' => 'images/logo.png']` relative to resources. Reference it using `src="cid:logo"`. The suite checks configured inline images, contract rules, output fragments, HTML and MIME budgets and optional snapshots. HTML checks are static heuristics. Remote URLs are never probed. The MIME budget for views measures a synthetic email. Use a Mailable to test its own composition.

```bash
php artisan laramjml:test booking.confirmation --scenario=solo --locale=en --locale=fr --record
php artisan laramjml:test --locale=en --locale=fr
```

Review and commit new HTML references under `tests/__snapshots__/laramjml`. Recording exclusively creates missing files. An existing reference is always compared byte for byte. To accept an intentional change, move that reference aside, record locally and review the diff. Pin MJML and freeze volatile dates and identifiers. Keep recording disabled in CI.

### PHPUnit and Pest

Use the following chain in a Laravel PHPUnit test method or a Pest test using your Laravel TestCase. It uses the same fixtures and snapshots as Artisan.

```php
use EvanSchleret\LaraMjml\LaraMjml;

it('renders a solo booking', function () {
    LaraMjml::test('booking.confirmation')
        ->scenario('solo')
        ->locale('fr')
        ->assertValidContract()
        ->assertRenders()
        ->assertNoMissingVariables()
        ->assertValidMime()
        ->assertMatchesSnapshot();
});
```

Use `assertHasPlainText()` and `assertHasInlineImage('logo')` when the message includes those parts. Use `html()` for custom assertions. Pass a prepared Laravel Mailable to `LaraMjml::mailable($mail)->assertRenders()->assertValidMime()`. Standard Mailables use an isolated array transport with a synthetic recipient. Their application code, callbacks and views still run. Stub external services and avoid production credentials. Artisan discovers JSON view scenarios only.

### CI reports

```bash
php artisan laramjml:test --format=json > mail.json
php artisan laramjml:test --format=junit > mail.xml
php artisan laramjml:test --format=github
```

Choose one format per run. An empty selection or failed scenario exits 1. An unsupported format exits 2. JSON v1 includes one row per fixture and locale, sizes and skipped optional checks on success. Failures are reported without fixture values. The runner continues with subsequent scenarios.

For GitHub Actions, add these steps after checking out your Laravel app, installing Composer and Bun dependencies, and preparing the testing environment with Node and MJML available.

```yaml
- name: Check email scenarios
  env:
    APP_ENV: testing
    MAIL_MAILER: array
  run: php artisan laramjml:test --locale=en --locale=fr --format=github
- name: Run application tests
  run: vendor/bin/pest --no-coverage --log-junit mail-tests.xml
- uses: actions/upload-artifact@v4
  if: always()
  with:
    name: mail-tests
    path: mail-tests.xml
    retention-days: 7
```

For PHPUnit applications, use `vendor/bin/phpunit --no-coverage --log-junit mail-tests.xml`. For other pipelines, collect the Artisan JUnit output even on failure and preserve the command exit code.

## Validate MJML templates

Validate all MJML Blade layouts:

```bash
php artisan laramjml:validate
```

Validate specific paths:

```bash
php artisan laramjml:validate --path=resources/views/emails
php artisan laramjml:validate --path=resources/views/layouts/base.mjml.blade.php
```

Use a different validation level:

```bash
php artisan laramjml:validate --validation=soft
```

The command returns a non-zero exit code when at least one template fails validation, so it is ready for CI workflows.

### Validation output formats

The default table output remains unchanged. Use JSON output when another tool needs structured validation results:

```bash
php artisan laramjml:validate --format=json
```

Use GitHub workflow annotations to display MJML errors directly on changed files in GitHub Actions:

```bash
php artisan laramjml:validate --format=github
```

JSON results include the template path, validation status, formatted errors, and structured issues with their line and MJML tag.

### Render Blade before validation

Use `--render` to render Blade directives and expressions before passing the result to MJML. The option is useful for templates that contain Blade syntax:

```bash
php artisan laramjml:validate \
  --path=resources/views/emails \
  --render \
  --data='{"userName":"Ada"}'
```

The `--data` option accepts a JSON object and defaults to an empty object. Without `--render`, the command keeps validating the original template source as in previous versions.

### Check the generated example

The development version renders Blade layouts, sections and includes in both commands. Preview converts the complete document to HTML once. Validation checks the rendered MJML before conversion to HTML.

```bash
php artisan laramjml:install
php artisan laramjml:preview emails.example --data='{"name":"Ada"}' --no-open
php artisan laramjml:validate --path=resources/views/emails/example.mjml.blade.php --render --data='{"name":"Ada"}'
```

In v1.1.0 these commands can report `Undefined variable $__env` for inherited views. Use a standalone document for CLI checks on that release.

## Roadmap

- [x] Add an optional Artisan install command (`laramjml:install`) to publish config in one step
- [ ] Add optional plain HTML fallback rendering when MJML conversion fails
- [x] Add built-in MJML lint/validate command for CI workflows
- [ ] Add a stub generator for MJML layout + starter email view
- [ ] Add snapshot tests for common MJML output patterns
- [ ] Add first-party examples for dark mode email patterns
- [ ] Add docs for queue-first email pipelines with MJML pre-rendering
- [ ] Add benchmarking docs and performance tips for high-volume mailing

## Other packages

If you want to explore more of my packages:

- [evanschleret/formforge](https://github.com/EvanSchleret/formforge)
- [evanschleret/formformclient (FormForge Client)](https://github.com/EvanSchleret/formforgeclient)
- [evanschleret/laravel-user-presence](https://github.com/EvanSchleret/laravel-user-presence)
- [evanschleret/laravel-typebridge](https://github.com/EvanSchleret/laravel-typebridge)

## Open source

- Contributing guide: [CONTRIBUTING.md](CONTRIBUTING.md)
- Security policy: [SECURITY.md](SECURITY.md)
- Code of conduct: [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md)
- License: [LICENSE](LICENSE)

### Single-delivery access

Studio can issue a ten-minute download link and a separate single-use code for a visual delivery. Use the configured HTTPS API origin (default https://api.plywick.com). For local development only, set LARAMJML_DELIVERY_ORIGIN=http://127.0.0.1:8100. The target application needs a valid application key and a cache that persists across Artisan invocations. Never put the code in shell arguments.

```bash
php artisan laramjml:login "$DELIVERY_URL"
php artisan laramjml:template:import "$DELIVERY_URL" --dry-run
php artisan laramjml:template:import "$DELIVERY_URL"
```

Login downloads one ZIP. It validates the manifest and plan, then caches the archive encrypted for up to ten minutes. A successful installation clears the local cache entry. Fetch a fresh link if redemption is interrupted. Use a local ZIP for disconnected installs. The optional runtime must support delivery/5 for loop counters, conditional styling and fallback text. Installed views do not contact Studio at send time.

Add `--json` to `laramjml:login --code-stdin` for a non-interactive CI result. A successful command prints `{"ready":true,"ttl_seconds":600}`. Failure returns exit code 1 and a JSON error code. Neither the URL nor the delivery code appears in the result.

For a single CI job without a cached archive, pipe a fresh delivery code directly into the importer.

```sh
printf '%s\n' "$DELIVERY_CODE" | php artisan laramjml:template:import "$DELIVERY_URL" --code-stdin --update --json --no-interaction
```

Use a masked secret and disable shell tracing. Each download consumes a code, including `--dry-run` and `--check`. Use the login workflow above to check and install the same delivery with one code. A check returns 2 for pending changes, 0 for an unchanged installation and 1 for failure.

### Local delivery status

Run `php artisan laramjml:delivery "$DELIVERY_URL" --json` to check a cached delivery offline. Exit codes are 0 for ready, 2 for missing or expired, and 1 for invalid data or a cache failure. Add `--forget` to remove only that cached delivery. Installed files are unaffected. Dynamic row values, metrics and HTTPS image sources require a runtime supporting `delivery/6`.

### Inline QR and Code 128 images

For delivery/7 templates install an updated Plywick runtime, enable GD and run `composer require tecnickcom/tc-lib-barcode:^2.5`. During Laravel mail rendering the connector embeds local PNGs via the message object. Plain text and standalone views without a message retain the code text. Use printable ASCII, up to 256 characters for QR or 40 for Code 128 and at most 20 images per message. Check readability on real devices before sending.
