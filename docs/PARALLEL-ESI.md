# Optional parallel ESI

UltraCache accepts the optional parallel ESI capability only through a successful
authenticated adapter operation. Installed, available, enabled and runtime
verified are separate states. Stale or absent optional evidence does not remove
ordinary ESI support. Without ESI, the existing Ajax path remains available;
without Varnish, normal WordPress delivery and caching remain available.

The per-site **Enable parallel ESI** control belongs to the compatible adapter.
It is OFF by default. Install the matching adapter release and follow its public
module preparation and qualification instructions before enabling it. An
installed library or a checked box alone does not establish runtime support.

## Qualified behavior

Hestia lab coverage includes pinned Varnish 9.1 ABI builds, licensed optional
module patches, authenticated capabilities, enable/disable/removal, serial
fallback, public/private output order, nested gzip/error behavior, Range,
purge, concurrent private mutation/admission, and complete resource cleanup.
Ordinary WordPress observations include two independent WooCommerce owners and
eight warm private HITs with zero page PHP/renders. Native mutation fixtures
and application/SQL observations retain their separate scopes.

Ordinary public whole-response measurements used one matched application-cold
and warm pair per mode, with warm operating-system/PHP pools:

| Mode | Cold | Warm | Completed PHP requests, cold / warm |
| --- | --- | --- | --- |
| Serial ESI | 139.35 ms | 1.523 ms | 3 / 0 |
| Parallel ESI | 145.79 ms | 1.525 ms | 3 / 0 |

The workload showed no established speed gain from parallel ESI. Independent
native includes overlapped in a separately verified scenario; enabling parallel
ESI does not make callbacks inside one PHP request execute concurrently. Choose
it for a site's measured independent-fragment workload, not a promised score.

The existing private Ajax combine path reduced cold application bootstraps from
9 to 6 and Basic/no-ESI warm bootstraps from 4 to 1 in its separate workload.
Signed subsets, duplicate placements, per-fragment failures, refresh and two
private owners were checked. Public requests remain independent because these
measurements did not justify adding a public batch.

## Release verification

The installable WordPress archive is built from committed product paths using
`tools/package-release.py`. It excludes tests, development skills and raw lab
evidence. Verify its SHA-256 against the release's `SHA256SUMS.txt`.
The private exact-module lab ZIP is not a public installer. Module build,
qualification and activation remain owned by the server adapter.
