# 🔌 drupflare

> CMS module that satisfies platform needs with Cloudflare Workers bindings

[![Build](https://github.com/drupflare/drupflare/actions/workflows/build.yml/badge.svg)](https://github.com/drupflare/drupflare/actions/workflows/build.yml)
[![Prettier](https://github.com/drupflare/drupflare/actions/workflows/prettier.yml/badge.svg)](https://github.com/drupflare/drupflare/actions/workflows/prettier.yml)
[![Packagist](https://img.shields.io/packagist/v/drupflare/drupflare)](https://packagist.org/packages/drupflare/drupflare)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

drupflare replaces the compiled C libraries Drupal expects with Cloudflare Workers primitives. Mail,
outbound HTTP, images and logging become bindings, and a persistent PHP interpreter gets a
per-request reset. One seam, `Host`, carries every call to the runtime; the rest are Drupal plugins
that go through it.

---

## 📋 Table of Contents

- [Why Bindings](#-why-bindings)
- [What It Provides](#-what-it-provides)
- [Host Contract](#-host-contract)
- [Installation](#-installation)
- [Configuration](#-configuration)
- [Testing](#-testing)
- [Platform Limits](#-platform-limits)
- [Related Repositories](#-related-repositories)
- [Contributing](#-contributing)
- [License](#-license)

---

## 🎯 Why Bindings

A Worker has no sockets, no native `gd`, no SMTP transport and no writable disk worth using. PHP compiled to
WebAssembly arrives missing what Drupal assumes, and compiling those libraries back in costs both
bundle and memory: `gd` alone adds 684,821 bytes, and image decoding in PHP runs inside the Durable
Object's 128 MiB isolate. Decoding happens in the front Worker instead, through Cloudflare Images
and `tinyimg`, where the isolate is not on the hook for it. PHP's `gd` functions are a shim that
queues operations for that Worker to run.

The platform already provides all of it. Cloudflare has an email binding, `fetch()`, Cloudflare
Images and Workers Logs. Drupal's mail system, image toolkit, HTTP transport and logger are
**swappable plugins**, so reaching those bindings takes a module rather than a fork.

---

## 🧩 What It Provides

| Class                                 | Replaces                                 | Host function                                      |
| ------------------------------------- | ---------------------------------------- | -------------------------------------------------- |
| `Host`                                | -                                        | the seam itself; every other class goes through it |
| `Plugin\Mail\CfwMail`                 | `mail()` / SMTP                          | `cfwMail`                                          |
| `Config\MailInterfaceOverride`        | a `settings.php` assignment              | -                                                  |
| `Plugin\ImageToolkit\CfwImageToolkit` | `gd`                                     | `cfwImageUrl`                                      |
| `Logger\CfwLogger`                    | `dblog` as the only sink                 | `cfwLog`                                           |
| `StreamWrapper\HttpsStreamWrapper`    | the absent `https://` wrapper            | `cfwFetch`                                         |
| `StreamWrapper\CfwFileStreamWrapper`  | MEMFS for `public://` and `private://`   | the `cfwFile*` family                              |
| `File\CfwFileSystem`                  | `move_uploaded_file()`                   | the temp paths the host's multipart parser wrote   |
| `Queue\CfwDeferredHttp`               | a blocking HTTP client                   | `cfwHttpCacheGet`, `cfwQueueFetch`, `cfwFetchSync` |
| `Http\CachedFetchHandler`             | Guzzle's curl handler                    | the same three                                     |
| `Http\FetchHandler`                   | curl / the stream handler                | `cfHost` (**needs JSPI, not exercised**)           |
| `Network\CfwTcp`                      | `fsockopen()`                            | `cfwTcp`                                           |
| `Network\CfwOidc`                     | an in-request token exchange             | `cfwOidcClaims`                                    |
| `Shim\ShimRegistry`                   | absent `openssl_*` and `curl_*` builtins | `cfwHmac`, `cfwDigest`, `cfwRandom`                |
| `Exec\Router`                         | `exec()`, `proc_open()` and the family   | the park (`cfwpark+fetch://`, `cfwpark+sleep://`)  |
| `Shim\Gd`                             | `gd`, for the common upload path         | the park (`cfwpark+image://`)                      |
| `Mail\CfwMailTransport`               | symfony_mailer's SMTP socket             | `cfwMail`                                          |
| `Ops\OpsRunner`                       | Drush over a shell                       | -                                                  |
| `Ops\ConfigImportStepper`             | `config:import` in one request           | -                                                  |
| `Ops\QueueDrain`                      | advancedqueue's time-limited processor   | -                                                  |
| `Terminate`                           | the shutdown and terminate phase         | -                                                  |
| `Controller\StatusController`         | an admin page with nowhere to read from  | `cfwServeStats`                                    |
| `Controller\OwnerPanelController`     | -                                        | the owner routes, called from the browser          |
| `Controller\ModulesController`        | -                                        | `cfwModules` (the delivered list)                  |
| `Cache\MemoizedCacheContextsManager`  | recomputing an identical token list      | -                                                  |
| `DrupflareServiceProvider`            | -                                        | swaps `http_handler_stack`, builds the resetter    |
| `RequestResetter`                     | a fresh PHP process                      | -                                                  |
| `drupflare.module`                    | a host-side registration call            | registers `http`/`https` on every request          |
| `Hook\Requirements`                   | -                                        | probes all of them for the status report           |
| `Install\Requirements\Drupflare…`     | -                                        | the same probe at install time, never blocking     |

The health, repair and tripwire classes under `src/Health/` are documented in the host repository,
which is what drives them.

Three of these carry behaviour that differs from what they replace.

**`CfwImageToolkit` never processes an image itself.** It records the dimensions a manipulation
_would_ have produced so Drupal emits correct `width`/`height` attributes, and reports every operation
as successful-but-deferred so image styles do not fail. The pixels are produced at delivery, by a wasm
encoder running in the Worker or by Cloudflare Images depending on which engine the deployment
selects. A style-derived file on disk is therefore the original, so contrib that reads a derivative's
own pixels sees full-size images. Drupal core does not.

`ImageDelivery` implements `hook_file_url_alter` and rewrites a style URL to the delivery path, with
the style's size, fit and format in the query, so a page links to the resized image rather than the
copy on disk. It maps `image_scale`, `image_scale_and_crop`, `image_resize`, `image_convert` and
`image_convert_avif`; a style carrying any other effect keeps its ordinary URL.

`getSupportedExtensions()` reports what the selected engine can actually encode, and that honesty
decides whether AVIF styles work. All four shipped styles are `image_scale` plus `image_convert_avif`,
and core's `AvifImageEffect` asks the toolkit before applying the effect, falling through to the
style's `webp` fallback when the answer is no. Claim `avif` on an engine that cannot produce it and
the effect logs a failed derivative instead of falling back.

**`CfwDeferredHttp` answers 202 instead of a body.** Ten core files touch the HTTP client and none
needs a synchronous response on the anonymous request path: six are cron or admin, four are oEmbed,
which is cacheable after first resolution. The layering is cached -> deferred -> sync, and only the
last tier needs a suspension mechanism. A caller that cannot proceed without a body gets a 202 and
must handle it, so it is selected per service rather than globally.

**The interpreter survives between requests, and Drupal assumes a fresh process.** A fresh kernel
costs ~1,020 ms even with opcache, which prices out a disposable kernel per request. A
`drupal_static()` value set by one request is still present in the next. `drupal_static()` holds user
permissions, node access grants and language negotiation, so carrying it across a request boundary
is wrong-user data disclosure rather than a latency bug. Symfony solves this with `kernel.reset` plus
`ServicesResetter`; **Drupal ships neither**, because it does not include FrameworkBundle.

`RequestResetter` also closes two failures specific to a persistent kernel. PHP's session module
stays open, so every request after the first throws `Failed to start the session: already started by
PHP`. `PageCache` memoizes `$this->cid` on a middleware instance that never goes away, which makes
`/user/login`, `/node/1` and `/admin/content` re-serve the first request's page.

**SimpleSAMLphp keeps its SAML session in statics, and the resetter clears them.** When
`SimpleSAML\Session` or `SimpleSAML\SessionHandler` is loaded, `reset()` drops the static session, the
cached session handler and the `simplesamlphp_auth` manager's `Simple` instance and attributes. Left
alone, a request with no cookie to `/saml_login` was signed in as the previous visitor.

**`Drupal\drupflare\SimpleSaml\DatabaseStore` is a SimpleSAMLphp datastore in the site database.**
SimpleSAMLphp's own stores need a PDO driver, Predis or memcache, none of which exists in this
interpreter, and `simplesamlphp_auth` refuses `phpsession`. One line in the SimpleSAMLphp `config.php`
selects it, because `StoreFactory` accepts a class name for `store.type`:

```php
'store.type' => 'Drupal\drupflare\SimpleSaml\DatabaseStore',
```

Sessions, AuthnRequest state and assertion ids then live in the expirable key value table.

**`Drupal\drupflare\SimpleSaml\ResponseBridge` makes SimpleSAMLphp's CGI habits work, when
`simplesamlphp_auth` is enabled.** It answers the `/simplesaml/module.php/...` endpoints (the web
server alias SimpleSAMLphp expects) from the request event, turns the library's `exit` off through its
own `SIMPLESAMLPHP_TEST_NOEXIT` constant and converts the raw `header('Location')` it sets into the
response, saves the SAML session explicitly because the library does it from a
`header_register_callback` that never fires here, and installs the SAML2 container that SimpleSAMLphp's
`_include.php` would. A site owner supplies the SimpleSAMLphp config directory (`Configuration::setConfigDir()`
from a small module) and the `store.type` line.

---

## 🔗 Host Contract

`Host` is the only class that calls `vrzno_env()`. It centralises two things that would otherwise be
repeated in every plugin.

**The bridge carries JSON, and a JSON number is a double.** `PHP_INT_SIZE` is 8 on the shipping
build, but a value above 2^53 still comes back rounded because that is what the envelope can express.
Wide values cross as a codec envelope or a string. The ceiling was 2^31 while the interpreter was
built wasm32, and `Date.now()` came back as `-397708726`; the ceiling moved rather than went away.

**A capability may be absent.** A Worker deployed without an email binding has no `cfwMail`, so "is
this available" has one answer, in one place.

```php
use Drupal\drupflare\Host;

if (Host::has('cfwMail')) {
  $reply = Host::call('cfwMail', ['to' => 'someone@example.com', 'subject' => 'Hi']);
  // $reply always has an 'ok' key; on failure it also has 'error'
}
```

The names the module asks the runtime for, grouped by what needs them:

| Name                                                                                          | Direction | Needed for                                          |
| --------------------------------------------------------------------------------------------- | --------- | --------------------------------------------------- |
| `cfwLog`                                                                                      | sync      | `CfwLogger`, and the fatal handler                  |
| `cfwMail`                                                                                     | sync      | `CfwMail`                                           |
| `cfwImageUrl`                                                                                 | sync      | `CfwImageToolkit::deliveryUrl()`                    |
| `cfwFetch`                                                                                    | sync      | `HttpsStreamWrapper::stream_open()`                 |
| `cfwHttpCacheGet`                                                                             | sync      | `CfwDeferredHttp`, the cached tier                  |
| `cfwQueueFetch`                                                                               | sync      | `CfwDeferredHttp`, the deferred tier                |
| `cfwFetchSync`                                                                                | sync      | `CfwDeferredHttp`, the sync tier (**absent today**) |
| `cfwFileRead`, `cfwFileWrite`, `cfwFileDelete`, `cfwFileList`, `cfwFileStat`, `cfwFileRename` | sync      | `CfwFileStreamWrapper`                              |
| `cfwFilePublicBase`                                                                           | sync      | linking a mirrored public file off-Worker           |
| `cfwTcp`                                                                                      | sync      | `CfwTcp`, a declared exchange read back later       |
| `cfwOidcClaims`                                                                               | sync      | `CfwOidc`, the single-use claims ticket             |
| `cfwHmac`, `cfwDigest`, `cfwRandom`                                                           | sync      | `ShimRegistry`, for absent builtins                 |
| `cfwServeStats`, `cfwHealth`                                                                  | sync      | `StatusController` and the health probes            |
| `cfHost`                                                                                      | async     | `FetchHandler` (**needs JSPI**)                     |

`Host::has()` is the only correct way to ask whether one is present. A deployment without an email
binding has no `cfwMail`, and a replica refuses every name that mutates.

Every call is synchronous. `Host::call()` does `$reply = $invoke($json)` and reads the result
immediately, because PHP on an `ASYNCIFY=0` build cannot await. The `fetch()` itself happens in
JavaScript between PHP runs and lands in a durable cache table the next PHP run reads, so outbound
HTTP works cached-or-deferred without suspension.

---

## 📦 Installation

```sh
composer require drupflare/drupflare
drush en drupflare
```

`composer.json` sets `extra.installer-name`, so `composer/installers` places the module at
`web/modules/contrib/drupflare` under its machine name, which is what Drupal discovers it by.

The module is only useful **inside** a Worker. Outside one, `vrzno_env()` does not exist, every
`Host::has()` returns `FALSE`, and every capability declines by name.

---

## 🔧 Configuration

Mail and images are plugins, so each takes one line:

```sh
drush config:set system.mail interface.default cfw_mail
drush config:set system.image toolkit cfw_images
```

The HTTP transport needs no configuration. `DrupflareServiceProvider` rewrites
`http_handler_stack`'s arguments, and `HandlerStack::create($handler)` takes the transport as its
first argument, so every consumer of `\Drupal::httpClient()` is redirected with no module changes.
On a build **without JSPI** this override installs the handler that needs it; `CfwDeferredHttp` is
the alternative and is selected per service.

Cache-context conversion is memoised for the life of one request. `DrupflareServiceProvider` swaps
`cache_contexts_manager` for `MemoizedCacheContextsManager`, which answers a repeated token list from
a memo instead of recomputing it. On a steady-state front page core is asked to convert 51 token
lists of which 13 are distinct, so 74.5% of the calls repeat work already done in that request.

The memo is keyed on the request AND the current account, because `AccountSwitcher` changes the user
mid-request and `user.permissions` reads from it. The swap is skipped if the service has already been
replaced by something else.

The stream wrapper must be registered before anything touches a URL. Enabling the module is enough:
`drupflare.module` registers it and `drupflare.install` covers the one request the module file
cannot.

```php
use Drupal\drupflare\Logger\CfwLogger;
use Drupal\drupflare\StreamWrapper\HttpsStreamWrapper;

// only needed on a host that does not load Drupal modules the normal way
HttpsStreamWrapper::register();
CfwLogger::installFatalHandler();
```

**Registration lives at the top level of `drupflare.module`.** A stream wrapper has to exist before
any code that uses one runs, and no hook is that early: `hook_boot` is gone, a service provider runs
only on a container rebuild, and an event subscriber is later still. The include itself runs on every
request and is module-owned. `ModuleHandler::loadAll()` is called from `DrupalKernel::preHandle()` at
`core/lib/Drupal/Core/DrupalKernel.php:613`, three lines before the kernel registers core's own
wrappers at `:616`.

The Worker host also calls `HttpsStreamWrapper::register()` earlier, from `src/drupal/site-php.ts`,
covering the window before a kernel exists. The module file covers every other host. Installing the
fatal handler stays the host's job.

The request resetter is called by the host between requests:

```php
\Drupal::service('drupflare.request_resetter')->reset();
```

Its return value is a diagnostic: which services were reset, which failed, and how many `PageCache`
instances were cleared. A **zero** cleared count means the middleware chain changed shape and a
persistent kernel is about to serve stale pages, so treat it as a failure rather than a no-op.

---

## 🧪 Testing

| Lane                       | Command                                    | Count    | Needs                              |
| -------------------------- | ------------------------------------------ | -------- | ---------------------------------- |
| syntax                     | `php tests/lint.php`                       | 95 files | nothing but PHP                    |
| the health layer           | `php tests/health-suite.php`               | **1098** | nothing but PHP                    |
| class loading and refusals | `php tests/load-classes.php <drupal-root>` | **112**  | a Drupal 11.3+ root with `vendor/` |
| the capabilities executing | `curl localhost:8787/capability`           | **26**   | `drupflare/worker` running         |

Each suite ends in `exit()`, so coverage runs one per process. With no suite named it runs them
all, one child each, and reports every one:

```sh
php tests/coverage.php        # every suite
php tests/coverage.php health # just one
php tests/coverage.php classes /path/to/drupal-root
```

`php -l` cannot see a linkage error against real Drupal. `CfwImageToolkit` was lint-clean with a
guaranteed fatal in it:

```txt
Fatal error: Class Drupal\drupflare\ImageToolkit\CfwImageToolkit contains 2
abstract methods and must therefore be declared abstract or implement the remaining
methods (PluginFormInterface::buildConfigurationForm, ::submitConfigurationForm)
```

`ImageToolkitBase` implements `PluginFormInterface` but leaves those two abstract, so the class was
not loadable at all, and the error is raised the first time something autoloads it.
`tests/load-classes.php` is the gate: it loads every class under `E_ALL`, asserts each is
instantiable, checks every plugin id and every `services.yml` class reference, and drives the
absent-capability controls, where a missing capability must refuse **by name** rather than return
something plausible.

**The floor is Drupal 11.3.** `ImageToolkitInterface` has extended `ContainerFactoryPluginInterface`
in every version, but `PluginBase::create()` only exists from 11.3.0
(`core/lib/Drupal/Core/Plugin/PluginBase.php:40`, where `PluginBase` also gained
`AutowiredInstanceTrait` at line 19). Below that it stays abstract and the class cannot be declared:

| Drupal | `tests/load-classes.php`      |
| ------ | ----------------------------- |
| 11.0.0 | fatal, `create` unimplemented |
| 11.1.0 | fatal, `create` unimplemented |
| 11.2.0 | fatal, `create` unimplemented |
| 11.3.0 | **passes**                    |
| 11.4.0 | passes                        |

No 11.2.x patch release backported the trait, checked 11.2.1 through 11.2.7, so the floor is the
minor rather than a patch inside it. `build.yml`'s `classes` job runs both **11.3.0 and 11.4.5**, so
the floor stays tested.

The 26 assertions need the host functions installed, which needs a Worker. They cover `cfwLog`
arriving host-side, the stream wrapper reading a prefetched URL exactly (559 bytes), the cached ->
deferred layering returning 200 and 202, `CfwMail` returning FALSE with a logged reason when no
binding exists, and a control of six capabilities present against a seventh absent.

---

## 🧱 Platform Limits

Properties of the runtime.

- **The runtime advertises `http` and `https`, and reading them kills the invocation.** On
  `static-free-v1`, `stream_get_wrappers()` returns
  `compress.zlib,php,file,glob,data,http,https`, and reading through the native wrapper throws
  `ReferenceError: Asyncify is not defined` from inside the wasm import. That is a **JS** exception:
  `@` does not suppress it, PHP's `catch (Throwable)` never sees it, and the whole invocation dies.
  Any vendor or contrib `file_get_contents('https://...')` is an uncatchable invocation-killer, which
  makes registering `HttpsStreamWrapper` over it mandatory. The object recovers; the request does
  not.
- **The stream wrapper does not stream.** The whole body is fetched on open and served from memory,
  because `stream_read()` is synchronous and a streaming read would have to suspend the interpreter
  mid-call.
- **`url_stat()` reports "exists, unknown size".** A HEAD would cost a subrequest per stat, and PHP
  stats speculatively.
- **Mail is one-way.** The binding takes `to`, `from`, `replyTo`, `subject`, `text` and `html` and
  rejects unknown headers, so only `Cc`, `Bcc`, `In-Reply-To` and `References` pass through.
- **A style with an effect the delivery path cannot express serves the original.** Crop, rotate and
  desaturate are among them. See `ImageDelivery` above.
- **`exec()` and the process family serve a fixed table of programs.** `Exec\Router` tokenises
  the line itself and refuses pipes, redirects, `&`, `;`, substitution and globs with a named
  reason. Programs outside the table fail as a failed launch (`false`, exit 127) and record a
  degradation.
- **`gd` is 40 functions that queue operations.** They are the ones the WordPress, Joomla and Drupal
  image paths call: copy, merge, fill, flip, eight filters, a color table, and JPEG, PNG, GIF, WebP
  and AVIF in and out. The host runs the queue through `tinyimg`. `imagecolorat()`, the drawing
  functions and text are undefined, a fill or copy that needs pixels is refused, `imageavif()`
  returns false for an image with alpha, and `imageinterlace()` cannot interlace a PNG or GIF.
  `extension_loaded('gd')` is true, held by `tests/gd-differential.php` against native gd.
  `imagegd2()` is defined, so Drupal's `GDToolkit` is selectable; `cfw_images` stays the default and GD builds
  every derivative at save time (measured notes: `worker/docs/configuration/serving/files-and-images.md`).
- **symfony_mailer needs a `cfwmail://default` DSN.** The transport sends text and html and
  refuses a message with attachments.
- **`config:import` runs in beats.** `cim` runs up to ten operations per call and reports what is
  left; an extension change ends the beat.
- **`Terminate::drain()` runs shutdown callbacks and the TERMINATE subscribers named in the
  `drupflare_terminate_subscribers` setting.** automated_cron is refused by name.
- **`Host::call()` cannot carry a wide integer as a number.** It goes through `pw_encode()` and
  arrives as a decimal string or a codec envelope; a plain number above 2^53 comes back rounded,
  because the envelope is JSON and a JSON number is a double.

---

## 🔗 Related Repositories

| Repository                                                          | What it is                                                                                 |
| ------------------------------------------------------------------- | ------------------------------------------------------------------------------------------ |
| [`drupflare/worker`](https://github.com/drupflare/worker)           | the site: the Worker, the Durable Object and the packing pipeline                          |
| [`drupflare/rom`](https://github.com/drupflare/rom)                 | `composer require drupflare/rom` - the Drupal 11 database driver for Durable Object SQLite |
| [`drupflare/stream-http`](https://github.com/drupflare/stream-http) | the `https://` stream wrapper `HttpsStreamWrapper` extends; a hard `require`               |
| [`drupflare/phasm`](https://github.com/drupflare/phasm)             | the PHP-to-WebAssembly build that produces the interpreter both modules run inside         |

This module does **not** require the driver, and the driver does not require this module; they share
no class and no service. Each lists the other in `suggest`, because a Worker deployment normally
wants both.

---

## 🤝 Contributing

Clone the repositories as siblings and point Composer at the local checkout with a path repository.
It symlinks, so edits are live with no reinstall.

```sh
composer install
composer run lint       # phpcs: docs, naming, API misuse
composer run analyze    # phpstan level 5, --memory-limit=1G
bunx prettier --check . # layout, every language including PHP

php tests/health-suite.php
DRUPAL_ROOT=/path/to/drupal php tests/load-classes.php # 110; loads every class for real
```

Layout is Prettier's, tabs rendered 4 wide at `printWidth` 100. `phpcs.xml.dist` gives up the sniffs
that disagree with it and keeps every semantic one. PHPStan needs `--memory-limit=1G`; the 128M
default OOMs partway through and reports a small error count that reads like a pass.

## 📄 License

MIT (c) Gregory Mitchell 2026. See [LICENSE](LICENSE).
