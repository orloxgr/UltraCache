/* UltraCache Admin - Option help registry and label helpers */
(function (window) {
	'use strict';

	const admin = window.UltraCacheAdmin;
	if (!admin || typeof admin.define !== 'function' || typeof admin.get !== 'function') {
		throw new Error('UltraCache admin namespace was not loaded.');
	}

	const core = admin.get('core');
	if (!core) {
		throw new Error('UltraCache admin core module was not loaded before help.js.');
	}

	const { h, classNames } = core;

	function renderLabelWithHelp(label, helpText, className) {
		if (!label) {
			return null;
		}

		const text = String(helpText || '').trim();
		return h('span', { className: classNames('uc-label-with-help', className || '') }, [
			h('span', { key: 'label' }, label),
			text ? h('span', {
				className: 'uc-help-icon',
				title: text,
				tabIndex: 0,
				'aria-label': text,
				key: 'help',
			}, 'i') : null,
		]);
	}

	function normalizeOptionHelpKey(value) {
		return String(value || '').replace(/\s+/g, ' ').trim().toLowerCase();
	}

	function makeOptionHelp(lines) {
		return lines.join('\n\n');
	}

	const OPTION_SPECIFIC_HELP = {};
	function addOptionHelp(label, lines) {
		OPTION_SPECIFIC_HELP[normalizeOptionHelpKey(label)] = makeOptionHelp(lines);
	}

	[
		['Start Wizard', [
			'What it does: opens the shared Setup Wizard, which applies UltraCache’s recommended performance configuration and lets you select the JavaScript Strategy profile, Object Cache backend, and warm-up scope using the existing subsystems.',
			'Why it helps: fresh installs and later reconfiguration use one maintained setup path instead of separate setup and optimal-settings flows.',
			'Watch for: infrastructure credentials, schedules, exclusions, safeguards, and other user-maintained lists are preserved. If UltraCache cannot identify one primary frontend menu deterministically, it preserves the existing menu selection instead of guessing.',
		]],
		['Serve cached pages', [
            'What it does: serves eligible public requests from prepared HTML cache. It does not control builds caused by visits.',
            'Watch for: turning delivery off preserves selected optimizations. Dynamic WordPress processing may significantly increase TTFB. Manual Warm remains available.',
        ]],
        ['Build cache on visit', [
            'What it does: allows eligible visits to build missing or expired public HTML. Existing fresh HTML is not rebuilt on each visit.',
            'Watch for: independent of Serve cached pages, manual Warm, and explicitly enabled automation.',
        ]],
        ['Purge affected pages after save', [
            'What it does: batches real public content changes for invalidation, using existing saved URL, homepage, listing and archive relationships. Default OFF.',
            'Watch for: related URLs are not proof that the changed object appeared in their HTML. This switch is independent of automatic Warm.',
        ]],
        ['Warm after content changes', [
            'What it does: selects Off, the saved page only, or the saved page and related pages. Only sources selected in Full-site warm-up sources are warmed.',
            'Watch for: work coalesces in approximately five-minute batches. Related-page rebuilding can be expensive on stores and large websites. Manual Warm processes only the selected URLs.',
        ]],
        ['Cookie Scan', [
            'What it does: one Start Cookie Scan action selects a fixed representative URL plan, discovers real HTTP and JavaScript cookies, compares repeated source renders and displays the findings when finished. No Prepare or Continue step is required.',
            'Evidence: repeated independent WordPress source renders, ordinary delivered HTML and post-JavaScript DOM remain separate. Originals and exact changed regions are available for review; unstable, correlated and untested states remain inconclusive.',
            'Watch for: requires Chrome or Edge in a secure context; keep the tab open while it runs. Show HTML compares stored anonymous snapshots with scripts and form actions disabled. The scan does not reset consent, run JavaScript repairs or change cookie policy. Apply reviewed choices using Save & Apply.',
        ]],
		['Browser Cache Headers', [
			'What it does: writes Apache .htaccess rules that tell browsers how long static files can be reused.',
			'Why it helps: returning visitors do not need to download the same images, CSS, JS, fonts, manifests, WASM, audio, or video again so soon.',
			'Watch for: these rules help repeat visits. They do not replace page cache, and servers that do not read .htaccess may need matching server or CDN rules.',
		]],
		['Apache Static HTML Delivery', [
			'What it does: lets Apache hand out the saved HTML file before PHP and WordPress wake up. Think of it like taking a ready page from a shelf.',
			'Why it helps: it can remove WordPress startup time for safe anonymous, queryless GET requests.',
			'Watch for: the rules deliberately skip query strings, unsafe cookies, login/admin/REST/AJAX paths, WooCommerce dynamic paths, cart, checkout, account, and session-like visits. PHP debug headers and PHP hit counters do not run for those server-level hits.',
		]],
		['LiteSpeed HTML Cache', [
			'What it does: writes managed LiteSpeed cache lookup rules, labels eligible UltraCache HTML with TTL and tags, and can populate LSCache through the existing page-warm pipeline.',
			'Why it helps: a confirmed LiteSpeed cache engine can serve the saved public page before WordPress and PHP start. One HTML representation describes the selected main/fallback image chain; actual cookie contexts and HTTP compression remain independent. Full purges use the site tag; affected URLs can be rebuilt and exact-purged again immediately before refill.',
			'Stale regeneration: when Automation Stale While Revalidate is enabled with a real stale window, affected exact URL tags are marked stale before regeneration. The shared page pipeline then rebuilds UltraCache HTML, performs a final hard exact purge, and refills every active LiteSpeed bucket.',
			'Detection: UltraCache identifies a LiteSpeed/OpenLiteSpeed origin from the anonymous frontend response. Native cache operation does not depend on a MISS/HIT verification test.',
			'Production telemetry: bounded counters and the latest 30 site-purge, exact-URL purge, stale exact-URL purge, and refill operations are stored separately from behavior-test traffic. URLs are reduced to local paths and response bodies are never stored.',
			'Watch for: Native purge uses a short-lived signed same-site control response, and explicit LiteSpeed bypass responses are reported as failed refills instead of successful warm requests.',
		]],
		['HTML Compression', [
			'What it does: checks actual server HTML compression and uses Server managed when gzip or Brotli is already supplied. Otherwise, an available PHP encoder can provide UltraCache Gzip or Brotli.',
			'Why it helps: compressed HTML is smaller, so the first document can travel faster over the network.',
			'Watch for: when the server already compresses HTML, compression is managed by the server and UltraCache Gzip and Brotli options are disabled.',
		]],
		['Speculation Rules Prefetch', [
			'What it does: asks WordPress Core to add safe prefetch hints for likely next internal pages.',
			'When off: disables the speculation rules generated through WordPress Core.',
			'Why it helps: the browser can quietly prepare a page before the visitor clicks it, making the next navigation feel faster.',
			'Watch for: UltraCache avoids logged-in users, query-string links, WooCommerce flows, admin-like paths, nofollow links, and excluded paths because those are not safe guesses.',
		]],
		['Enable Media Rewrite', [
			'What it does: rewrites frontend image URLs to AVIF or WebP according to the selected output mode, but only when the optimized files already exist.',
			'Why it helps: smaller image files can improve transfer time and LCP, especially for large product or hero images.',
			'Watch for: this does not convert images inside the visitor request. Upload conversion, batch conversion, or on-demand queueing must create the files first.',
		]],
		['Image Rewrite Format', [
			'What it does: chooses the primary optimized image format UltraCache prefers: AVIF or WebP.',
			'Why it helps: AVIF is often smaller, while WebP is broadly compatible and remains the migrated default for older Automatic settings.',
			'Watch for: changing this affects which generated files are used and which formats the best queue policy creates.',
		]],
		['Image Rewrite Fallback Format', [
			'What it does: chooses whether AVIF output falls back to WebP or to the original attachment file. WebP output always falls back to the original attachment file.',
			'Why it helps: WebP fallback keeps an optimized path for browsers that cannot use AVIF; Original file fallback avoids generating an extra WebP layer.',
			'Watch for: WebP fallback is available only when Image Rewrite Format is AVIF. The original attachment may itself be AVIF or WebP after upload conversion or Media Library Replacement.',
		]],
		['Upload image format', [
			'What it does: chooses whether Convert new uploads stores the actual uploaded attachment as AVIF or WebP.',
			'Why it helps: upload storage can be selected independently from frontend rewrite and Media Library Replacement formats.',
			'Watch for: this changes the uploaded attachment file itself and applies only to future uploads processed while Convert new uploads is enabled.',
		]],
		['Image compression level', [
			'What it does: chooses the shared encoder quality used for generated AVIF/WebP variants, Convert new uploads, and Media Library Replacement files.',
			'Why it helps: Compact is the recommended default for near-original appearance on typical website images. Very small files and Minimum size add stronger compression below Small files.',
			'Watch for: existing generated files keep their current quality until they are regenerated.',
		]],
		['Rewrite on upload', [
			'What it does: queues newly uploaded images and their registered thumbnail sizes for AVIF/WebP conversion.',
			'Why it helps: new media can be ready before visitors request it.',
			'Watch for: uploads may create background conversion work. Original images stay untouched.',
		]],
		['Convert new uploads', [
			'What it does: converts the actual uploaded image file to the selected Upload image format during the WordPress upload flow.',
			'Why it helps: newly added media can start as WebP or AVIF immediately instead of waiting for batch conversion.',
			'Watch for: this changes the uploaded attachment file itself. If the selected encoder cannot produce the requested format, the upload fails with a visible diagnostic error.',
		]],
		['Queue Missing Media During Page Generation', [
			'What it does: while WordPress generates or regenerates page HTML, UltraCache queues missing AVIF/WebP variants and starts one background worker after the response finishes.',
			'Why it helps: missing optimized images discovered during page generation can be created without making the visitor request perform the conversion.',
			'Watch for: conversion runs separately in the background. WP-Cron remains a recovery fallback if loopback dispatch is unavailable.',
		]],
		['Safe CLS Dimensions', [
			'What it does: adds missing width and height to local images using WordPress attachment metadata first, then local file dimensions when needed.',
			'Why it helps: the browser can reserve the right space before the image loads, reducing layout jumps.',
			'Watch for: this is meant for normal local raster images. If a theme intentionally uses fluid images in unusual ways, check the first viewport and product grids.',
		]],
		['LCP Image Priority', [
			'What it does: finds the likely hero or LCP image and gives it early loading priority. It can add fetchpriority and a preload when safe.',
			'Why it helps: the most important visible image is discovered sooner, which can improve LCP.',
			'Watch for: if the wrong image is picked, add a Manual LCP selector so UltraCache knows which image matters most.',
		]],
		['Lazy load & async images', [
			'What it does: adds native lazy loading and async decoding to eligible images.',
			'Why it helps: below-the-fold images wait their turn, so the browser can focus on the first view.',
			'Watch for: when LCP Image Priority is enabled, UltraCache tries to lazy-load only images after the detected LCP image so the hero is not delayed.',
		]],
		['Lazy load third-party iframes', [
			'What it does: keeps eligible offscreen third-party iframes inert until they are within 400 pixels of the viewport.',
			'How it loads: HTML retains the real source with native lazy loading. The parser-early runtime controls the 400-pixel boundary; if scripting cannot run, the browser can still load the embed without a duplicate iframe.',
			'Why it helps: maps, videos, and other visual embeds do not start their own JavaScript, images, and network requests during the first view.',
			'Choose exceptions: Iframe URL Exclusions and Iframe Page Exclusions are editable and empty by default. Providers, URL keywords, hidden styling and checkout/account paths do not create automatic exclusions. Add functional embeds that need immediate loading to your list, or use loading=eager or data-ultracache-no-lazy-iframe on the embed.',
		]],
		['JavaScript Strategy', [
			'What it does: chooses the base JavaScript mode. Off leaves scripts alone, Defer lets the browser run eligible scripts after parsing, and Delay holds eligible scripts until the delayed queue releases.',
			'Author exceptions: Defer and Delay respect explicit script skip attributes, including data-no-defer, data-noptimize, data-no-optimize, data-skip-moving, data-skip-lazy-load, nitro-exclude, data-dont-merge, data-wpmeteor-nooptimize, data-pagespeed-no-defer, consent-skip-blocker and data-consent-skip-blocker. A bare/empty attribute enables the exception; false, 0, off or no disables it. data-cfasync uses the inverse convention: false, 0, off or no opts out. Registered and dynamically created scripts use the same values.',
			'Why it helps: moving non-critical scripts later can reduce render blocking and main-thread pressure.',
			'Watch for: this control only changes the base Defer JS and Delay all JS settings. Third-party, local, LCP, and pattern-based delay controls stay independent.',
		]],
		['LCP Boundary Delay', [
			'What it does: uses the LCP image found by LCP Image Priority as a line in the HTML. Eligible local scripts printed after that line can be delayed.',
			'Why it helps: scripts after the hero image wait so the first visible content gets attention first.',
			'Watch for: this depends on LCP Image Priority. If a script after the boundary creates something visible above the fold, move it to Defer Instead or exclude it.',
		]],
		['Delay third-party JS', [
			'What it does: delays third-party analytics, pixels, ads, tracking, and marketing scripts that match the third-party delay pattern list.',
			'Why it helps: those scripts usually do not need to block the first view, so delaying them can improve LCP and TBT.',
			'Watch for: tracking may fire later. If a tag must run immediately for consent, payment, login, or a critical form, protect it with a visible safeguard.',
		]],
		['Delay non-critical/local JS', [
			'What it does: delays selected same-site enhancement scripts like popups, filters, sliders, marketing helpers, and other local footer scripts.',
			'Author exceptions: explicit enabled script skip attributes are respected as described under JavaScript Strategy. A disabled marker such as data-no-defer="0" does not override your Delay setting.',
			'Why it helps: local extras stop competing with the browser while it builds the first view.',
			'Watch for: same-site does not always mean safe. If a local script defines a jQuery plugin or a global needed by later code, Defer Instead is usually better than Delay.',
		]],
		['Delay known functional third-party JS', [
			'What it does: delays matched third-party scripts that provide visible features such as cookie banners, captcha, maps, chat, booking, forms, popups, newsletters, or reviews.',
			'Why it helps: many of these widgets are not needed until the visitor scrolls, clicks, or uses the feature.',
			'Watch for: if a form, captcha, cookie banner, checkout, map, or chat must work immediately, exclude or defer-instead its script after testing.',
		]],
		['Delay all third-party JS', [
			'What it does: delays external scripts from third-party domains unless a visible safeguard protects them.',
			'Why it helps: it is a broad way to stop outside scripts from crowding the first page load.',
			'Watch for: this is powerful. Captcha, payments, consent, login, booking, maps, and critical forms often need special care.',
		]],
		['Event triggers', [
			'What it does: chooses which visitor actions can release the delayed JavaScript queue early.',
			'Why it helps: if someone clicks, types, touches, or moves the pointer, the site can wake delayed scripts before the fallback timer.',
			'Watch for: leaving all events off gives pure timer-based release unless Do not autostart JS is selected. With Do not autostart JS and every trigger OFF, delayed scripts remain paused until an explicit release.',
		]],
		['If no event happens, autostart JS after', [
			'What it does: sets the fallback timer for every delayed JavaScript queue, or disables that timer with Do not autostart JS.',
			'Why it helps: timed values guarantee delayed scripts eventually run even if the visitor does nothing; Do not autostart JS keeps them waiting for a configured trigger.',
			'Watch for: shorter timers are safer for functionality but less aggressive for speed. Do not autostart JS has no timer release. With every trigger OFF, delayed scripts remain paused until an explicit release.',
		]],
		['Minimum Delay Release', [
			'What it does: blocks every delayed-JavaScript release until the selected minimum time has elapsed from page navigation.',
			'Why it helps: an early click, touch, key press, mouse move, After page load trigger, or existing Auto Release request can be captured without releasing the delayed lane too early.',
			'Watch for: this is a gate, not another release timer. Disabled preserves existing behavior; with Auto Release at 2 seconds and Minimum Delay Release at 3 seconds, release occurs no earlier than 3 seconds.',
		]],
		['CSS Bundling', [
			'What it does: creates local UltraCache CSS bundles from eligible stylesheet links.',
			'Why it helps: fewer CSS requests can shorten the render-blocking chain.',
			'Watch for: bundling changes how styles arrive. If layout breaks, add the stylesheet to CSS Bundle Exclusions or use a safer bundle mode.',
		]],
		['CSS Bundling Scope', [
			'What it does: chooses where generated CSS bundles are used: homepage only, shared site bundle, or per-page bundles.',
			'Why it helps: the right scope reduces request count without making one giant bundle serve pages that do not need it.',
			'Watch for: homepage only is safest. Per-page can be more accurate but creates more generated files.',
		]],
		['CSS Bundle Mode', [
			'What it does: chooses how brave UltraCache is when combining local CSS. Safe is careful, Aggressive includes more, and Full CSS Bundle goes furthest.',
			'Why it helps: broader bundling can remove more blocking requests.',
			'Watch for: bigger bundles can include CSS a page does not need or change order-sensitive layouts. Test the first viewport, product grids, menus, and sliders.',
		]],
		['Inline CSS Bundling', [
			'What it does: places the generated CSS bundle directly inside the cached HTML head instead of linking a file.',
			'Why it helps: the browser does not need a separate CSS request before painting.',
			'Watch for: large inline CSS makes the HTML document bigger. This can help small critical bundles and hurt huge bundles.',
		]],
		['Consolidate Remaining CSS', [
			'What it does: after the main CSS bundle is placed, UltraCache combines eligible leftover local CSS and inline styles in their original order, using separate bundles around exclusions.',
			'Why it helps: it reduces the small tail of plugin or theme CSS requests that still block rendering.',
			'Watch for: protected hero, slider, and risky CSS should stay out. If a small stylesheet matters above the fold, exclude it.',
		]],
		['First Visit CSS Bundle Handling', [
			'What it does: decides what happens when a visitor opens a page before its CSS bundle exists.',
			'Why it helps: building on entry can avoid missing bundles, while async build avoids making the visitor wait as much.',
			'Watch for: do nothing is safest but may leave the first visit unbundled. Build on entry can cost time on the first uncached page.',
		]],
		['Async Remaining CSS', [
			'What it does: loads remaining homepage CSS asynchronously after the saved Critical CSS is applied on desktop. Mobile, other pages and sources without an extracted part retain full delivery.',
			'Why it helps: the extracted initial styles can paint while the remaining CSS loads.',
			'Watch for: run Autodetect and review Preview / Compare. Use Critical CSS Keep stylesheets blocking for exceptions. An existing standalone async setting is preserved until you explicitly switch or turn it off.',
		]],
		['Async external CSS', [
			'What it does: lets UltraCache async-load stylesheets from other domains.',
			'Why it helps: third-party CSS stops blocking your first render.',
			'Watch for: external CSS can still be visually important. Protect icon libraries, fonts, or layout CSS if the page flashes or changes late.',
		]],
		['Aggressive Async CSS', [
			'What it does: broadens async CSS rewriting to almost all remaining local stylesheet links, including late output.',
			'Why it helps: it can reduce render-blocking CSS independently of Critical CSS.',
			'Watch for: this is a speed-first option. Use the Async CSS Exclude List for any stylesheet needed to draw the first view correctly.',
		]],
		['Font Display Optimization', [
			'What it does: sets font-display: swap for missing, auto or block values in local font-face rules, including delayed fonts, and adds display=swap to Google Fonts requests. Existing swap, optional and fallback choices stay unchanged. With this control OFF, self-hosted format optimization can still fill a missing display value but preserves authored display values.',
			'Why it helps: text can appear with a fallback font instead of staying invisible while custom fonts download.',
			'Watch for: text may change shape slightly when the real font arrives. That is usually better than invisible text, but check headings and product cards.',
		]],
		['Local Google Fonts Optimization', [
			'What it does: downloads Google Fonts CSS and WOFF2 files into UltraCache storage and rewrites matching frontend Google Fonts links to local files.',
			'Why it helps: font files come from your site instead of a remote Google request, which can reduce connection work and improve privacy.',
			'Watch for: the local font cache is built from the homepage plus any additional scan URLs. If a font appears only on another page, add that URL and rebuild.',
		]],
		['Optimize Self-Hosted Font CSS', [
			'What it does: adds missing font-display: swap to local and inline @font-face CSS, reuses linked WOFF2 sources for the same family and matching weights with their language subsets, losslessly compresses remaining local TTF fonts to WOFF in the background, and preserves working font URLs when CSS is relocated. It does not automatically preload fonts; use Priority Preloads for explicit selections.',
			'Why it helps: fallback text can appear while fonts download; matching WOFF2 or compressed WOFF copies reduce font transfer size without removing characters or changing the originals.',
			'Watch for: sharing a font across providers can select a different version and change character dimensions. Check headers, menus, product titles, and decorative fonts after enabling.',
		]],
		['Bundle Generated Font-Mix CSS', [
			'What it does: combines ordered groups of local font-mix stylesheets processed by UltraCache, including already optimized sources. CSS Bundle Exclusions keep their source positions.',
			'Why it helps: combining compatible groups reduces stylesheet requests while preserving source order.',
			'Watch for: delivery is blocking unless an async CSS option selects the bundle. Async delivery can change first-paint text or layout; check the first viewport and visible exclusions.',
		]],
		['Async Generated Font-Mix CSS Bundle', [
			'What it does: asynchronously loads the bundles created by Bundle Generated Font-Mix CSS, while preserving CSS Bundle Exclusions.',
			'Why it helps: a large font-mix bundle can leave the critical path, reducing render-blocking time.',
			'Watch for: text or icons may appear with fallback styling first and settle later. Check the first viewport, menu, product cards, and decorative fonts.',
		]],
		['Delay icon fonts', [
			'What it does: defers font loading for entries matching the visible pattern list while keeping surrounding CSS rules in place. This does not make the whole stylesheet asynchronous. Use Scan Front Page to append detected patterns, then save the visible list.',
			'Why it helps: icon fonts often draw small decorative symbols and do not need to block the whole page.',
			'Watch for: if icons are visible above the fold, they may appear late. Put important text or brand fonts in Never Delay These Fonts.',
		]],
		['Advanced Runtime Font CSS Rewrite', [
			'What it does: prepares late-added local font CSS and rewrites new links when their generated result is ready. Already loaded stylesheets and widget CSSOM edits are preserved.',
			'Why it helps: builders or plugins can reuse prepared font CSS on subsequent insertions and newly prepared pages without reloading the first stylesheet.',
			'Watch for: it uses a browser MutationObserver, so keep it off unless a site specifically needs late font-link rewriting.',
		]],
		['Exclude WooCommerce endpoints from cache', [
			'What it does: keeps cart, checkout, account, order endpoints, and cart-changing requests away from unsafe public caching.',
			'Why it helps: shop browsing can still be fast while private cart/session pages stay correct.',
			'Watch for: this should usually stay on for WooCommerce stores.',
		]],
		['Cart fragments behavior', [
			'What it does: controls WooCommerce cart-fragments on safe anonymous pages. It can leave them alone, delay the request, or suppress empty-cart execution.',
			'Why it helps: cart fragments can create an early wc-ajax request that competes with the first page load.',
			'Watch for: active cart, checkout, account, logged-in, and session-cookie contexts keep normal WooCommerce behavior.',
		]],
		['WooCommerce release timer', [
			'What it does: chooses when the delayed WooCommerce cart-fragments helper releases the request.',
			'Why it helps: using the shared Delayed JS timer keeps Woo timing aligned with the rest of the delayed queue.',
			'Watch for: a longer timer can improve first-load timing but makes the mini-cart refresh later.',
		]],
		['Clean WooCommerce product/gallery assets outside product pages', [
			'What it does: removes zoom, flexslider, PhotoSwipe, variation, and single-product assets when the cached HTML is not a single product page.',
			'Why it helps: non-product pages do not need product gallery machinery.',
			'Watch for: if a theme shows product galleries in custom places, add an Asset Cleanup Exclusion or turn this off.',
		]],
		['Clean product filter assets when no filter is detected', [
			'What it does: removes filter scripts and styles when UltraCache cannot find filter markup in the generated HTML.',
			'Why it helps: pages without product filters avoid loading filter code.',
			'Watch for: if filters are injected late or hidden until interaction, UltraCache may not see them. Exclude the filter asset or disable this cleanup.',
		]],
		['Clean WooCommerce Blocks CSS when no Woo blocks are detected', [
			'What it does: removes Woo Blocks CSS when the cached HTML does not contain WooCommerce block markup.',
			'Why it helps: many classic-theme pages load Woo Blocks CSS even when no block needs it.',
			'Watch for: if blocks are injected later by a builder or shortcode, check the page before keeping this on.',
		]],
		['Lazy MailerLite nonce refresh', [
			'What it does: stops MailerLite forms from calling WordPress Ajax on page load just to create a nonce.',
			'Why it helps: the page can load first, then refresh the nonce on first form interaction or before submit.',
			'Watch for: test MailerLite forms after enabling, especially submit behavior after a page has been open for a while.',
		]],
		['Main Thread Relief', [
			'What it does: releases delayed scripts gradually during browser idle time instead of dumping the whole queue at once.',
			'Why it helps: the browser gets smaller bites of JavaScript work, which can reduce long tasks and TBT.',
			'Watch for: some delayed widgets may initialize a little later because UltraCache is pacing them.',
		]],
		['Critical Request Chain Relief', [
			'What it does: preloads discovered SR7 slider fetch requests. Priority Preloads and the JavaScript/CSS manual file lists work independently.',
			'Why it helps: the browser gets a shorter, clearer path to the files that matter for the first view.',
			'Watch for: keep manual script delay and async stylesheet choices in their JavaScript and CSS sections.',
		]],
		['Fix sliders / hero sections', [
			'What it does: when slider or hero markup is detected, UltraCache protects risky slider/runtime assets and uses safer LCP handling for SR7/Revolution-style first slides.',
			'Why it helps: sliders are often the LCP element and can be broken by normal CSS, JS, or image rewrites.',
			'Watch for: this is a safety feature, not a magic slider optimizer. Still test the first slide, arrows, autoplay, mobile layout, and lazy images.',
		]],
		['Enable Debug', [
			'What it does: enables UltraCache-owned frontend diagnostics, runtime timings/counters, Varnish/LiteSpeed operation metrics, and request-triggered source headers.',
			'Why it helps: collect detailed UltraCache evidence during investigation. With Debug OFF, frontend diagnostic queues, POSTs and timing instrumentation are disabled; server task failures remain recorded.',
			'Watch for: keep it off on production unless you are actively debugging.',
		]],
		['Additional URLs for Google Fonts scanning', [
			'What it does: adds extra local pages for the Google Fonts local-cache builder to scan.',
			'Why it helps: fonts that appear only on shop, category, product, or special pages can be discovered and localized.',
			'Watch for: these scans run from admin/save or manual rebuild, not live visitor requests. Use one local URL per line.',
		]],
		['Enable query-string args caching', [
			'What it does: allows UltraCache to cache public URL variants that include query-string arguments.',
			'Why it helps: filter or taxonomy URLs can become cache hits instead of rebuilding every time.',
			'Watch for: excluded query args always bypass cache. The whitelist must contain every query key; an empty whitelist bypasses query-string caching.',
		]],
		['Query-string args whitelist', [
			'What it does: lists query keys that are allowed to create cacheable public variants.',
			'Why it helps: safe filters like product attributes or taxonomy queries can be cached without opening the door to every random query string.',
			'Watch for: one key per line. If a URL has any query key not on the whitelist, it will not be cached.',
		]],
		['Excluded query-string args from Caching', [
			'What it does: lists query keys that always bypass public page cache.',
			'Why it helps: preview, add-to-cart, wc-ajax, search actions, and private actions do not become public cached HTML.',
			'Watch for: this list wins over the whitelist. Keep unsafe dynamic query args here.',
		]],
		['Exclude Paths From Caching', [
			'What it does: lists paths that UltraCache should never store or serve from public HTML cache.',
			'Why it helps: private or changing pages like cart, checkout, account, admin-like flows, or special forms stay live.',
			'Watch for: one path fragment per line. Broad fragments are powerful, so prefer the smallest path that protects the page.',
		]],
		['Asset Cleanup Exclusions', [
			'What it does: protects matching handles, URLs, or HTML fragments from WooCommerce asset cleanup.',
			'Why it helps: builders, search widgets, carts, checkout helpers, filters, and custom widgets can keep their needed assets.',
			'Watch for: this affects asset cleanup only. It does not protect JavaScript from defer/delay or CSS from async rules.',
		]],
		['Manual LCP selector', [
			'What it does: gives UltraCache a hint for the main above-the-fold hero or LCP target.',
			'Why it helps: if automatic detection chooses the wrong image or block, this points the optimizer at the right thing.',
			'Watch for: CSS selectors scope discovery to a block. Image URL fragments become manual LCP preload targets.',
		]],
		['Priority Preloads', [
			'What it does: lists important resources that should be discovered early. Lines can start with image, style, script, font, or fetch.',
			'Why it helps: the browser can start fetching a known important file before it would normally discover it.',
			'Watch for: preloading too much creates traffic jams. Use it for real critical resources found in diagnostics.',
		]],
		['Delay Specific Scripts', [
			'What it does: delays only selected same-host scripts through the normal JavaScript router and runtime.',
			'Why it helps: explicit script selection does not enable the automatic local-script selection.',
			'Watch for: normal exclusions, compatibility controls and dependency handling still apply.',
		]],
		['Async Specific Stylesheets', [
			'What it does: sends selected stylesheet handles or URLs through the normal async CSS loader.',
			'Why it helps: chosen non-critical CSS can leave the initial render path independently of JavaScript.',
			'Watch for: async exclusions still apply; preserve layout-critical styles as blocking CSS.',
		]],
		['CSS Bundle Exclusions', [
			'What it does: keeps matching CSS out of UltraCache CSS bundles.',
			'Why it helps: order-sensitive, layout-critical, or troublesome stylesheets can stay exactly where the theme or plugin printed them.',
			'Watch for: this does not automatically exclude the CSS from Async CSS. Use the async exclusion list for that separate timing control.',
		]],
		['Async CSS Exclude List', [
			'What it does: keeps matching stylesheets in the normal blocking CSS flow.',
			'Why it helps: first-view or layout-critical CSS remains available before the browser paints.',
			'Watch for: this protects against Aggressive Async CSS, generated font-mix async delivery and the existing standalone async setting. Critical CSS has its own blocking list.',
		]],
		['Delay These Fonts / Icon Font', [
			'What it does: lists font-family names, filenames, or URL fragments whose @font-face blocks may move into delayed font CSS.',
			'Why it helps: decorative icon fonts can stop blocking the first render.',
			'Watch for: use this mostly for icon fonts. Do not delay body text or brand fonts that are visible immediately.',
		]],
		['Never async these external CSS URLs / patterns', [
			'What it does: protects matching external stylesheets from async loading.',
			'Why it helps: third-party CSS that is needed for the first view stays render-blocking on purpose.',
			'Watch for: use domains, filenames, or clear fragments. This does not exclude same-site CSS from normal async rules.',
		]],
		['Never Delay These Fonts / Patterns', [
			'What it does: protects matching fonts from delayed icon-font handling.',
			'Why it helps: important text and brand fonts stay in the normal CSS flow.',
			'Watch for: put visible heading, menu, body, product-title, and logo fonts here if delayed fonts cause late changes.',
		]],
		['Delay third-party JS Patterns', [
			'What it does: lists third-party script fragments that UltraCache may treat as safe to delay, such as analytics and tracking.',
			'Why it helps: those scripts often do not need to run before the visitor sees the page.',
			'Watch for: these are matching patterns for scripts already printed by the site. They do not add new scripts.',
		]],
		['Known Functional Third-Party Delay Patterns', [
			'What it does: lists third-party widget fragments that may be delayed, such as consent, captcha, maps, chat, booking, forms, popups, newsletters, and reviews.',
			'Why it helps: widgets can wait until the delayed queue releases instead of blocking the first view.',
			'Watch for: functional widgets are more fragile than analytics. If a user-facing feature must work immediately, protect it.',
		]],
		['Enable Object Cache', [
			'What it does: installs and uses the WordPress object-cache.php drop-in with the backend you choose.',
			'Why it helps: WordPress can reuse expensive database results and computed objects during requests that still reach PHP.',
			'Watch for: Redis needs correct connection settings. APCu is local memory for one server. SQLite is persistent local storage. Disk is mainly for debugging or constrained hosts.',
		]],
		['Object Cache Fallback', [
			'What it does: chooses what UltraCache tries when the selected object-cache backend cannot be used.',
			'Why it helps: the site can keep running with APCu, SQLite, Disk, or runtime-only cache instead of failing hard.',
			'Watch for: fallback is a safety net, not a performance plan. If fallback is active often, fix the primary backend.',
		]],
		['Redis host', [
			'What it does: tells UltraCache where the Redis server lives.',
			'Why it helps: the object cache can store and fetch shared cache entries from Redis.',
			'Watch for: 127.0.0.1 is common for same-server Redis. External Redis should be intentional and network-safe.',
		]],
		['Redis port', [
			'What it does: tells UltraCache which Redis port to connect to.',
			'Why it helps: Redis only answers on its configured port, commonly 6379.',
			'Watch for: wrong ports make the connection fail and may activate fallback.',
		]],
		['Redis username', [
			'What it does: sends a Redis ACL username when your Redis server requires one.',
			'Why it helps: managed Redis services often use ACL users instead of only a password.',
			'Watch for: leave it blank for older/simple Redis setups that do not use usernames.',
		]],
		['Redis password', [
			'What it does: stores or keeps the Redis secret used to authenticate the object-cache backend.',
			'Why it helps: Redis can be protected while UltraCache still connects.',
			'Watch for: the current saved password is never displayed. Leaving the field blank keeps the current managed password unless you explicitly remove it.',
		]],
		['Redis database', [
			'What it does: chooses the Redis logical database number.',
			'Why it helps: it separates this site from other Redis data when your host uses database numbers.',
			'Watch for: some Redis services allow only database 0. Changing databases can make old cache entries invisible until rebuilt.',
		]],
		['Redis prefix / namespace', [
			'What it does: adds a prefix to cache keys created by this site.',
			'Why it helps: multiple sites can share one Redis server without mixing their object-cache entries.',
			'Watch for: changing the prefix is like starting with an empty object cache.',
		]],
		['Use TLS', [
			'What it does: connects to Redis using TLS when the Redis service expects encrypted transport.',
			'Why it helps: it protects Redis traffic when Redis is not only local/private plain TCP.',
			'Watch for: enabling TLS against a non-TLS Redis endpoint will fail the connection.',
		]],
		['Persistent connection', [
			'What it does: lets PHP reuse Redis connections between requests when the Redis extension supports it.',
			'Why it helps: fewer connection handshakes can reduce overhead on busy sites.',
			'Watch for: persistent connections depend on PHP-FPM and host behavior. If Redis acts odd after config changes, test with this off.',
		]],
		['Connect timeout (ms)', [
			'What it does: sets how long PHP waits while opening the Redis connection.',
			'Why it helps: a dead Redis server should not freeze the page for too long.',
			'Watch for: too low can fail on slow networks. Too high can make outages feel slow.',
		]],
		['Purge mode', [
			'What it does: chooses how UltraCache talks to Varnish: an HTTP purge listener or the admin-secret interface.',
			'Why it helps: hosts expose Varnish purge in different ways, and UltraCache needs to use the one your server supports.',
			'Watch for: use the Varnish listener your host exposes. It can share the public site port when Varnish receives those requests.',
		]],
		['HTTP endpoints', [
			'What it does: lists Varnish HTTP listener endpoints that can receive BAN or PURGE requests.',
			'Why it helps: Flush All Cache can also clear Varnish when page cache is purged.',
			'Watch for: the receiver must accept the requested operation and credentials. Explicit HTTPS endpoints keep normal certificate verification.',
		]],
		['Admin endpoints', [
			'What it does: lists Varnish admin socket endpoints in host:port format.',
			'Why it helps: admin-secret mode can purge Varnish without needing an HTTP purge listener.',
			'Watch for: admin mode is safest on local or private endpoints protected by firewall and secret.',
		]],
		['HTTP token / VCL contract key', [
			'What it does: stores the token used by a Varnish HTTP purge endpoint or the optional UltraCache CWP VCL v2 contract.',
			'Why it helps: the advanced contract can authenticate structured exact PURGE and object-side BAN operations while generic hosts continue using their own interface.',
			'Watch for: the saved secret is not displayed. The bundled CWP template supports local-direct exact PURGE and a separate admin interface for BAN; it has no token-contract switch. The optional v2 adapter requires a separately deployed VCL implementation using the same random 32-128 character [A-Za-z0-9_-] token.',
		]],
		['Admin secret', [
			'What it does: stores the shared secret for Varnish admin-secret mode.',
			'Why it helps: UltraCache can prove it is allowed to send purge commands to the Varnish admin interface.',
			'Watch for: admin-secret mode uses sensitive server access. Use local/private endpoints when possible.',
		]],
		['Command type', [
			'What it does: chooses BAN or PURGE for HTTP-mode Varnish flushing. Admin mode effectively uses BAN.',
			'Why it helps: different Varnish configs understand different purge commands.',
			'Watch for: BAN is usually safer unless your Varnish setup explicitly requires PURGE.',
		]],
		['Timeout (seconds)', [
			'What it does: sets how long UltraCache waits for each Varnish endpoint.',
			'Why it helps: a slow or unreachable cache layer should not hold up the dashboard for too long.',
			'Watch for: too low can fail on slow networks. Too high makes failed flushes feel stuck.',
		]],
		['Include APCu Flush on Scheduled Cache Cleanup', [
			'What it does: clears APCu user cache when scheduled cache cleanup runs.',
			'Why it helps: APCu entries can be refreshed along with UltraCache generated files.',
			'Watch for: this clears the whole APCu user cache for that PHP runtime, including entries other plugins or apps may use.',
		]],
		['Also flush OPcache', [
			'What it does: includes PHP OPcache reset when Flush All Cache runs.',
			'Why it helps: after code changes, PHP can stop using old compiled script memory.',
			'Watch for: OPcache is about PHP code, not page HTML. Flushing it too often can cause a short warm-up cost.',
		]],
		['Also flush APCu', [
			'What it does: includes APCu user-cache clearing when Flush All Cache runs.',
			'Why it helps: local memory cache entries refresh together with page cache.',
			'Watch for: APCu can be shared by other plugins in the same PHP runtime. If APCu is selected as the object cache backend, this inclusion is forced on.',
		]],
		['Also flush LiteSpeed Cache', [
			'What it does: also asks LiteSpeed/OpenLiteSpeed cache to purge when Flush All Cache runs.',
			'Why it helps: the server cache and UltraCache do not disagree about old pages.',
			'Watch for: with native LiteSpeed HTML Cache enabled, this purges only UltraCache-tagged pages for the current site through the signed control response. Otherwise the existing confirmed LiteSpeed WordPress purge integration is used.',
		]],
		['Also flush Varnish Cache', [
			'What it does: also flushes the configured UltraCache Varnish endpoint when Flush All Cache runs.',
			'Why it helps: Varnish and UltraCache clear together instead of leaving stale outer-cache pages.',
			'Watch for: enable and test Varnish integration first. If Varnish is detected but not flushable, fix that before including it.',
		]],
		['Also flush Elementor Cache', [
			"What it does: calls Elementor's native cache clear before UltraCache removes its own page cache.",
			"Why it helps: Elementor cached element output and generated files are invalidated with UltraCache HTML, while each page\'s referenced Elementor CSS is regenerated as needed before that page is cached again.",
			"Watch for: leave this off unless you want every Flush All Cache operation to clear Elementor\'s native cache and generated files. UltraCache does not run a global Elementor CSS regeneration; regeneration is per page as that page is stored or warmed.",
		]],
		['Also warm CSS bundles', [
			'What it does: makes the three manual warm actions build the configured UltraCache CSS bundle scope together with HTML.',
			'Why it helps: one Homepage, Configured Menu, or Full Site action can prepare both cached HTML and the CSS bundles those pages need.',
			'Watch for: CSS Bundling must be enabled. Turn this off when you intentionally want the warm actions to rebuild HTML only.',
		]],
		['Menu warm-up', [
			'What it does: chooses a saved WordPress menu as the URL source for menu warm-up.',
			'Why it helps: important navigation pages can be cached before visitors reach them.',
			'Watch for: only selected menu URLs are warmed. Choose the menu visitors actually use.',
		]],
		['Menu depth', [
			'What it does: decides how deep UltraCache follows the selected menu.',
			'Why it helps: top-level warming is light, while all-depth warming covers more pages.',
			'Watch for: deeper menus create more work. Use a limit that matches the server.',
		]],
		['Full-site warm-up sources', [
			'What it does: chooses which site URL sources feed full-site and scheduled warm-up.',
			'Why it helps: UltraCache can prebuild more cache files after purges or cleanup.',
			'Watch for: source counts can be large. The Scheduled / Cron warm limit still controls how much work runs.',
		]],
		['Scheduled Cache Cleanup', [
			'What it does: runs an automatic full cache purge on the interval you set.',
			'Why it helps: old generated files and stale cache are cleaned without manual work.',
			'Watch for: a purge creates cold cache until warm-up rebuilds it. Pair with full-site background warm-up when appropriate.',
		]],
		['Warm full site after Scheduled Cleanup', [
			'What it does: creates a background full-site warm plan after scheduled cleanup purges cache.',
			'Why it helps: the site refills cache automatically after the scheduled emptying.',
			'Watch for: Scheduled Cache Cleanup must be enabled. The selected Full-site warm-up sources and scheduled limit define the plan.',
		]],
		['Warm full site after Flush All Cache', [
			'What it does: creates a background full-site warm plan after Flush All Cache completes.',
			'Why it helps: the site begins rebuilding cache right after you clear it.',
			'Watch for: this can create immediate background traffic after pressing Flush All Cache.',
		]],
		['Cleanup interval (hours)', [
			'What it does: sets how often scheduled cache cleanup runs.',
			'Why it helps: you control how often old generated output is cleared.',
			'Watch for: shorter intervals mean more purges and more warm-up work. Longer intervals keep cache around longer.',
		]],
		['Background warm pages per minute', [
			'What it does: sets how many URLs the shared background automation worker processes each minute.',
			'Why it helps: it throttles scheduled and targeted background warming so the server is not hit too hard.',
			'Watch for: set 0 to pause processing. Higher numbers warm faster but use more CPU and network.',
		]],
		['Scheduled / Cron warm limit', [
			'What it does: caps how many URLs are selected for each scheduled full-site warm plan.',
			'Why it helps: very large sites do not accidentally warm thousands of pages at once.',
			'Watch for: targeted work from updates, imports, LCP, or media discovery is not cut by this full-site selection limit.',
		]],
		['Stale While Revalidate', [
			'What it does: serves stale HTML inside the allowed window while UltraCache refreshes it in the background.',
			'Why it helps: visitors can still get a fast response instead of waiting for a rebuild.',
			'Watch for: stale means old. Use sensible Fresh TTL and Max stale values for stores or frequently changing pages.',
		]],
		['Fresh TTL (minutes)', [
			'What it does: sets how long cached HTML counts as fresh. When Varnish is enabled, the same value is used as its HTML TTL.',
			'Why it helps: UltraCache and the optional Varnish layer follow one freshness policy.',
			'Watch for: content changes still use targeted invalidation; shorter freshness creates more expiry-driven rebuild work.',
		]],
		['Max stale window (minutes)', [
			'What it does: sets the maximum total age at which UltraCache may still serve stale HTML while refreshing in the background.',
			'Why it helps: stale cache can protect visitors from slow rebuilds after freshness expires.',
			'Watch for: do not make this longer than the site content can tolerate.',
		]],
		['Old CSS retention', [
			'What it does: automatically derives retired CSS retention from the HTML cache lifetime, including enabled stale serving and shared-cache windows.',
			'Why it helps: Flush All invalidates the active manifest immediately while older HTML can still load its versioned CSS files.',
			'Watch for: each file records retirement and expiry times. Choose Custom if an external HTML cache uses a different lifetime.',
		]],
		['Custom old CSS retention (hours)', [
			'What it does: sets an explicit duration for newly retired CSS files when Custom duration is selected.',
			'Why it helps: matches a separately configured CDN or browser HTML lifetime.',
			'Watch for: already-retired files keep their recorded expiry; cleanup runs remove files once eligible.',
		]],
		['CSS bundle cleanup delete limit', [
			'What it does: limits how many orphan-like CSS bundle files cleanup deletes in one run.',
			'Why it helps: cleanup stays controlled instead of doing a huge delete job at once.',
			'Watch for: lower values are safer on shared hosting. Higher values clear test leftovers faster.',
		]],
		['URL or path', [
			'What it does: gives the Cache Decision Tester a page to simulate without using your admin cookies.',
			'Why it helps: you can see why a page would cache, bypass, match a path rule, match a query rule, or hit a WooCommerce rule.',
			'Watch for: use the real path or full local URL that you want to understand.',
		]],
		['Uninstall cleanup policy', [
			'What it does: chooses what UltraCache removes if the plugin is deleted.',
			'Why it helps: you can keep settings for reinstall testing or remove generated data when you are done.',
			'Watch for: delete-everything is permanent for UltraCache data. It should not delete original media, themes, plugins, or user content.',
		]],
	].forEach((entry) => addOptionHelp(entry[0], entry[1]));

	function getSpecificOptionHelpText(labelText) {
		const key = normalizeOptionHelpKey(labelText);
		if (OPTION_SPECIFIC_HELP[key]) {
			return OPTION_SPECIFIC_HELP[key];
		}
		if (key.indexOf('browser cache headers') !== -1) {
			return OPTION_SPECIFIC_HELP['browser cache headers'];
		}
		if (key.indexOf('apache static html delivery') !== -1) {
			return OPTION_SPECIFIC_HELP['apache static html delivery'];
		}
		return '';
	}

	function getOptionHelpText(label, description, tooltip) {
		const explicit = String(tooltip || '').trim();
		if (explicit) {
			return explicit;
		}

		const shortText = String(description || '').trim();
		if (!shortText) {
			return '';
		}

		const labelText = String(label || '').replace(/\s+/g, ' ').trim();
		const specific = getSpecificOptionHelpText(labelText);
		if (specific) {
			return specific;
		}

		const haystack = (labelText + ' ' + shortText).toLowerCase();
		const notes = [
			'What it does: ' + shortText,
		];

		if (haystack.includes('apache static html')) {
			notes.push('Speed impact: lets Apache serve already-built anonymous HTML cache files before PHP starts, which can remove WordPress bootstrap time on repeat visits.');
			notes.push('Safety model: this is intentionally separate from Browser Cache Headers because it changes page delivery. The generated .htaccess rules allow only plain GET requests with no query string, skip WordPress/WooCommerce/auth cookies, and skip cart, checkout, account, admin, REST, login, preview, and AJAX-style paths.');
			notes.push('Tradeoff: PHP hit counters, PHP debug headers, and PHP-side stale validation do not run for these server-level hits. Use this only after normal page cache is stable.');
		} else if (haystack.includes('browser cache')) {
			notes.push('Speed impact: tells browsers to reuse static assets on later page views instead of re-downloading them. This helps repeat visits and can reduce Lighthouse cache warnings.');
			notes.push('Scope: this writes Apache .htaccess rules for static assets such as CSS, JS, images, fonts, manifests, AVIF/AVIFS, WASM, audio, and video. HTML and generic JSON/XML are deliberately given revalidation-style expiry, not immutable long cache.');
			notes.push('Server note: this affects Apache-compatible .htaccess hosts. Nginx, LiteSpeed server config, and CDN edge rules may need their own configuration.');
		} else if (haystack.includes('defer') || haystack.includes('delay') || haystack.includes('javascript') || haystack.includes(' js')) {
			notes.push('Speed impact: JavaScript timing controls can reduce parser blocking, main-thread work, and total blocking time when non-critical scripts move later.');
			notes.push('Compatibility note: scripts that provide globals or jQuery plugins for other scripts may need Defer Instead of Delay or Do Not Defer or Delay. Use Browser Scanner and Console Error Handler to build visible fixes from real errors.');
		} else if (haystack.includes('css') || haystack.includes('font')) {
			notes.push('Speed impact: CSS and font controls target render-blocking requests, font-display behavior, and request count. They can improve FCP/LCP timing when the resulting layout remains stable.');
			notes.push('Compatibility note: layout-critical CSS should stay blocking. If a page shifts, loses styling, or changes above-the-fold rendering, back off the aggressive option or add a visible exclusion.');
		} else if (haystack.includes('woocommerce') || haystack.includes('cart') || haystack.includes('checkout')) {
			notes.push('Speed impact: WooCommerce controls try to keep catalog and anonymous cacheable pages fast while avoiding dynamic cart, checkout, account, and session-sensitive behavior.');
			notes.push('Safety note: always test homepage, shop/category, product, cart, checkout, account, add-to-cart, and header mini-cart/search after changing this.');
		} else if (haystack.includes('media') || haystack.includes('image') || haystack.includes('webp') || haystack.includes('avif')) {
			notes.push('Speed impact: media controls reduce image transfer size and can improve LCP when the hero image is converted, preloaded, or prioritized correctly.');
			notes.push('Compatibility note: keep the original media available and test browsers that do not support the newest format. UltraCache should fall back rather than breaking images.');
		} else if (haystack.includes('object cache') || haystack.includes('redis') || haystack.includes('apcu')) {
			notes.push('Speed impact: object cache reduces repeated database work during WordPress requests. It helps cache misses, admin requests, WooCommerce, and any page that still reaches PHP.');
			notes.push('Save Redis Settings stores these values. Use Test Redis Connection to check the server independently.');
		} else if (haystack.includes('warm') || haystack.includes('pre-render') || haystack.includes('preload')) {
			notes.push('Speed impact: warming builds cache before visitors need it, reducing cold misses after purges, saves, or scheduled cleanup.');
			notes.push('Resource note: larger warm jobs use server CPU/network. Keep rates conservative on shared or busy servers.');
		} else if (haystack.includes('purge') || haystack.includes('cleanup') || haystack.includes('delete')) {
			notes.push('Safety note: cleanup and purge options remove cached or generated files. They should never delete original media, theme files, plugin files, or user content unless the option explicitly says so.');
			notes.push('Operational note: after a purge, pair this with warm-up if you want visitors to avoid cold cache generation.');
		} else if (haystack.includes('varnish') || haystack.includes('nginx') || haystack.includes('litespeed') || haystack.includes('opcache')) {
			notes.push('Speed impact: external cache/runtime integrations can serve or prepare responses before WordPress does. They are powerful but depend on the host configuration.');
			notes.push('Safety note: UltraCache only flushes layers it can detect or safely target. If a host-level cache remains stale, verify the server/plugin integration outside WordPress too.');
		} else if (haystack.includes('exclude') || haystack.includes('allowlist') || haystack.includes('list') || haystack.includes('pattern')) {
			notes.push('How to use: enter one handle, URL fragment, path, query key, cookie name, or pattern per line as described by the field. More specific entries are safer than broad fragments.');
			notes.push('Debugging note: visible lists are the control surface. Prefer scanner suggestions and real browser errors over guessing.');
		} else {
			notes.push('Speed impact: this setting changes how UltraCache prepares, stores, serves, or cleans optimized output. The safest workflow is to change one group of settings, purge/warm if needed, then test the main user paths.');
			notes.push('Compatibility note: if behavior changes unexpectedly, disable this option first or use the related visible exclusion/safeguard fields.');
		}

		return notes.join('\n\n');
	}


	admin.define('help', {
		renderLabelWithHelp,
		getOptionHelpText,
	});
})(window);
