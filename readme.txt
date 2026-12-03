=== UltraCache - Cache and Speed Optimization ===
Contributors: orloxgr
Tags: cache, redis, varnish, webp, avif
Donate link: https://iniotakis.com/ultracache/
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 3.13.18
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WordPress page and Redis/APCu/SQLite object caching, AVIF/WebP, CSS/font and JavaScript optimization, warm-up and major Varnish support.

== Description ==
UltraCache is a WordPress performance plugin for site owners who want fast public page delivery.

It provides WordPress page caching, Redis/APCu/SQLite object caching, AVIF/WebP media tools, CSS/font optimization, smart JavaScript error fixing, warm-up, major Varnish support, image conversion and diagnostics from one dashboard.

Eligible dynamic parts can use ordinary ESI, optional verified parallel ESI through a compatible Varnish adapter, or the existing Ajax delivery path. Parallel ESI is enabled per site in the adapter and remains OFF by default. UltraCache also works without ESI and without Varnish.

= Main features =

* Registered WordPress parts: discover available widgets, callable shortcodes and dynamic blocks. Choose a site-wide Native, Ajax + ESI or ESI default and override delivery, scope and lifetime for individual parts. Generic shortcodes/blocks use saved public content, templates and patterns; programmatic input or custom JavaScript initialization may need a provider adapter.

* HTML page cache for eligible anonymous public requests, with  Apache Static HTML Delivery on compatible servers.
* Object-cache drop-in with Redis, APCu, SQLite, and Disk backends plus a runtime-only fallback.
* Media Rewrite for AVIF/WebP URLs using a primary output format, fallback format, and shared image compression level.
* Batch media conversion, generation on upload, background generation of missing variants, and opt-in regeneration of existing optimized images.
* Media Library Replacement for promoting verified AVIF/WebP rewrite files into WordPress attachment originals and generated sizes, with Prepare-discovered grouped blocker decisions, metadata, database-reference, and Theme CSS updates.
* Dashboard image conversion comparison tests for reviewing original, WebP, and AVIF output before larger media operations.
* Google Fonts localization and self-hosted font CSS optimization.
* Delayed icon-font loading.
* CSS bundling, independent CSS minification and conservative unused static CSS removal, with visible exclusions.
* LCP priority with exact manual CSS selectors or timed frontend discovery.
* Lazy image loading, CLS image dimensions.
* Smart JavaScript Error Fixer with browser runtime scans and pasted console-error analysis.
* Scheduled and manual warm-up for the homepage, menu URLs, selected URLs, and full-site queues.
* Varnish and Litespeed pre warm, purge helpers, deterministic HTML-only BAN or entire-host PURGE scope selection.
* Dashboard diagnostics for page cache, object cache, media, CSS, storage, OPcache/APCu, Varnish, and STORE profiles.
* Optional Cookie Scan in Cache and the Setup Wizard: inspect observed site cookies, repeated independent sources, delivered HTML and browser DOM, then review Shared / Vary / Private proposals with manual Save & Apply.

= Cookie Scan =

Start Cookie Scan automatically processes representative public page types and presents findings when finished. Choose whether to include the current logged-in session. Chrome or Edge in a secure context is required for anonymous credentialless browser frames. These frames separate anonymous browsing from your login; sequential frames are not proof of independent clean visitors. Consent and unexercised application states remain untested.

The scan stores original documents in the existing UltraCache diagnostic SQL owner. Original HTML is available only to the administrator who owns that scan; normal progress and site findings contain no cookie values. HTTP cookies, including HttpOnly cookies, are collected through the browser's actual session without exporting their values to JavaScript.

Source comparisons render native parts and preserve scripts, forms and nonces. Repeats with the same inputs identify render variation before changed-cookie states are compared. Correlated cookies and untested states remain inconclusive; finite equality does not prove every possible state is interchangeable. Cookie Decisions shows observed site names and saved custom selectors, with catalogue guidance and explicit draft proposals. Neither scanning nor catalogue updates apply administrator choices automatically. Connected panel imports preserve active WordPress-local site decisions: a conflicting import stops through the existing transaction. Align panel site decisions or explicitly restore inherited choices in WordPress before synchronizing. An unchanged site decision can still receive inherited updates; no bidirectional policy editor or new protocol is added.

Extra initialization is separate from Shared / Vary / Private HTML policy. Observed Set-Cookie names alone do not start another WordPress request. Per-cookie choices use the existing Save & Apply: only declared application work, no cookie-triggered request, or separate server initialization. The global Independent Cookie Delivery control must be enabled for this extra operation. Supported session-form tokens initialize when their form is submitted. Required native session and application behavior remains active; private cookie values are never replayed from shared HTML.

Findings show scan-only browser writers and the observed extra request cost. Detailed findings expand below each cookie across the table width. An actual anonymous browser write without the extra request can propose no cookie-triggered request next to Extra initialization; other cases explain why no conclusion was reached. Existing retained observations can supply this proposal without another scan. These observations do not prove cart, form, consent or server-tracking equivalence. Changed scanners, providers or related settings mark saved evidence for review while retaining approved choices. Run a new scan to update evidence, or explicitly review a proposal in your draft before Save & Apply.

Parts analysis offers delivery alternatives only for observed supported components. Apply delivery saves the selected alternative through the existing per-part setting. Native output follows the parent page lifetime; ESI composes before initial delivery; Ajax moves fragment work after it. Moving work does not by itself remove PHP or improve readiness. Native WooCommerce transactional shortcodes declare private visitor input rather than inheriting the unknown-part public default.

Retired CSS bundles are cleaned by the existing scheduled asset-maintenance worker. Creating a bundle does not scan all old bundles. Cleanup keeps active bundles and cached HTML references, respects the recorded HTML lifetime and your deletion limit, and schedules a continuation when more work remains.

Clean historical cookie combinations forgets remembered inactive cookie-route observations used as additional Warm targets. It keeps existing HTML, active static routes, scan findings, saved policy and unsaved editor drafts. Current published combinations can still be warmed; later visits can record combinations again. Cleanup does not classify cookies or apply policy proposals.

Cookie Scan proposes Shared for repeated equal anonymous source HTML. Stable isolated differences can support Vary or Private when the existing catalogue identifies public state selection or personal HTML. Correlated cookies, changed request conditions, unstable repeats and unknown public/private purpose remain inconclusive. Every proposal stays a draft until Save & Apply. Findings explain the active cookie's cache-key role and show catalogue integration guidance separately from observed evidence.

= Object cache =

Recommended backend order:

1. Redis
2. APCu
3. SQLite for persistent local storage on single-server sites

= Media Rewrite and image conversion =

Media Rewrite changes frontend image URLs to AVIF/WebP variants when those files exist and match the selected output policy. The Image Output Format selects the primary format, the Fallback Format controls the secondary compatible output, and the shared Image compression level is used by AVIF/WebP media optimization, upload generation, and Media Library Replacement.

WebP is the default output for fresh installations. AVIF generation and delivery are enabled only after UltraCache successfully encodes, decodes, and validates both its bundled opaque JPEG and transparent RGBA test images.

Actual media files are generated by batch conversion, generation on upload, or the missing-media queue. Normal frontend requests stay lookup-only and do not encode images. The dashboard also provides a sample conversion comparison and an opt-in Regen. existing control for recompressing already optimized media with the current quality setting.

= Media Library Replacement =

Media Library Replacement can promote verified UltraCache-generated AVIF/WebP rewrite files into the WordPress Media Library by replacing existing JPG/PNG attachment originals and registered intermediate sizes. Prepare discovers and freezes conversion blockers and destination collisions; Decide Blockers applies one persisted decision per blocker group before Apply is enabled. The workflow then updates attachment metadata and can replace matched media references in current-install WordPress database tables and active parent/child theme CSS files.

= CSS, JavaScript, and fonts =

UltraCache includes CSS bundling, async CSS controls, JavaScript defer/delay tools, Google Fonts localization, self-hosted font CSS optimization, optional delayed icon-font loading, and an advanced runtime font CSS rewrite switch.

The Smart JavaScript Error Fixer can scan a selected frontend URL for browser runtime errors or analyze console errors pasted by an administrator. Source discovery continues in resumable batches across active plugin and theme JavaScript. Runtime Scan also compares supported menu, slider and WooCommerce variation scenarios with the baseline, and retains captured errors/resources for later inspection. Functional scenarios use programmatic DOM/JavaScript actions in the scanner; they do not certify every custom widget, visual detail or trusted user gesture.

= Warm-up and diagnostics =

Warm-up tools can build cache for the homepage, menu URLs, selected URLs, or full-site queues.

Dashboard and Wizard homepage Warm save progress between requests. Completed HTML publications and verified proxy contexts are retained; an interrupted request resumes the same job from its last confirmed checkpoint. Success is reported only after the selected publications and delivery checks finish. Purge All or changed settings retires an old continuation rather than reporting stale work as complete.

== WP-CLI ==

UltraCache includes WP-CLI commands for status, purge, warm-up, object-cache flush, media queue work, CSS diagnostics, Google Fonts rebuilds, Varnish helpers, settings, cleanup, and STORE profiles.

Examples:

* `wp ultracache status --format=json`
* `wp ultracache purge --all`
* `wp ultracache warm_frontpage_html_css`
* `wp ultracache media status --media-format=both --format=json`
* `wp ultracache flush_object_cache`

== External services ==

UltraCache does not require an external SaaS account and does not send visitor data to an UltraCache-owned service.

= Google Fonts =

When Local Google Fonts Optimization is enabled by an administrator, UltraCache may request CSS and font files from Google Fonts in order to build local copies in `ultracache/google-fonts/` below the active WordPress uploads directory.

This may contact:

* `fonts.googleapis.com`
* `fonts.gstatic.com`

Data sent: the server makes HTTP requests for the configured Google Fonts CSS/font files.

Service provider: Google LLC  
Terms: https://policies.google.com/terms  
Privacy: https://policies.google.com/privacy  
Google Fonts privacy FAQ: https://developers.google.com/fonts/faq/privacy

= Optional support and donation links =

The dashboard includes optional support/donation links shown only to administrators. If an administrator opens a PayPal link, PayPal receives the normal browser request for that visit.

Service provider: PayPal  
Terms: https://www.paypal.com/us/legalhub/paypal/useragreement-full  
Privacy: https://www.paypal.com/us/legalhub/paypal/privacy-full

== Privacy ==

UltraCache stores cache files, generated assets, settings, queue records, and diagnostics locally on the WordPress installation.

== Installation ==

= Upgrading from dev.1295 and earlier =

The SQL storage update starts with fresh UltraCache settings and generated caches. Previous settings, JSON metadata and transients are cleared rather than imported. After updating, open Overview and use Start Wizard or configure UltraCache manually; re-enter credentials, exclusions and other preferences as needed.

WordPress/WooCommerce content, original uploads, optimized media files and the media replacement/restore records required by completed replacements are preserved. This clean initialization runs once for storage without the new revision; reopening the dashboard and later updates preserve the new configuration.

= Setup =

1. Install the ZIP from the WordPress Plugins screen, or place the `ultracache` folder in the active WordPress plugins directory.
2. Activate UltraCache and open its dashboard from the WordPress admin menu or the admin bar. The Setup Wizard never opens automatically; launch it explicitly from Overview. If an interrupted Wizard checkpoint exists, Overview shows Resume Wizard plus Restart Wizard; Resume continues from the checkpoint, while Restart discards it and begins again from Analyze.
3. Run the Setup Wizard. It analyzes the environment, applies the recommended configuration, lets you select the Object Cache backend and warm-up scope through the existing subsystems, validates HTML compression and image conversion, and applies detected WooCommerce/MailerLite/WPBakery compatibility integrations.
4. UltraCache prepares the website through the existing engines. The selected warm-up scope can be Homepage, Homepage + Menu, or Full Site; homepage AVIF/WebP conversion runs live through the shared batch-conversion mechanism.
5. Setup runs hidden same-origin Browser Runtime Error checks on the public homepage and up to three selected navigation URLs. If no runtime errors are captured, no additional JavaScript safeguard is added. When real runtime errors are detected, UltraCache applies only exact recommended Error Fixer actions with a resolved Defer Instead or Do Not Defer or Delay target, then purges/rewarm and verifies again. Analyze HTML JS Dependencies remains a fallback when Error Fixer has no deterministic automatic action. Automatic repair is bounded to ten runtime scans and stops early when zero runtime errors remain.
6. If multiple assigned menus have no clear primary/main/header signal, UltraCache preserves the existing Warm Cache menu selection rather than guessing. Configure Varnish separately when present.
7. Existing installations can use Overview Ξ²β€ β€™ Start Wizard at any time to repeat the same analyzed configuration, preparation, and error-first JavaScript runtime check without changing JavaScript safeguard lists when the runtime is already clean.

The Wizard orchestrates the normal UltraCache subsystems rather than maintaining duplicate setup workers or settings, so the existing dashboard status and controls remain authoritative after setup.

= Must-do post-install check =

The automated setup cannot prove visible browser behavior. Open the public website and verify the menu/mobile navigation, sliders or popups, forms and search, and cart/checkout/account interactions when applicable.

If an interaction remains broken, use the visible Browser Runtime Errors / Runtime Scan or Console Error Handler in JS Defer / Delay Safeguards & Diagnostics for the exact affected page. Residual runtime errors that do not map to a deterministic automatic safeguard remain for manual review instead of triggering speculative exclusions.

The fixed `Help for the installed version` button in the lower-right corner of the UltraCache dashboard opens the detailed setup, post-install guide, complete FAQ, and a Manual Setup checklist with the current Overview / Cache / Javascript / Fonts & CSS / Media / Server / Automation / Advanced locations for every major setup step.

== Screenshots ==
1. UltraCache dashboard overview.
2. Cache engine and object cache controls.
3. Media, CSS, fonts, warm-up, and diagnostics panels.
