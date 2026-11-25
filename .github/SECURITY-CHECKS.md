# Development privacy checks

Work on `main`. Preserve local work before removing old branches; never merge an
old implementation merely to retire its branch. Release tags remain intact.

The workflow checks newly added lines for personal home paths, private IPv4 addresses,
private-key material and high-confidence token formats. It prints locations and
rule names, never matched values. Loopback and RFC5737 documentation addresses
are permitted. This narrow guard supplements secret scanning; it is not proof
that every secret or personal identifier has been found.

Private domains, hostnames and SSH aliases belong in the external newline-separated
`ULTRACACHE_PRIVATE_IDENTIFIERS` GitHub Actions secret, never a committed denylist.
Locally, keep that list outside the checkout and run:

```sh
python3 .github/scripts/privacy_guard.py --all-tracked --denylist /private/identifiers.txt
python3 .github/scripts/privacy_guard.py --staged --denylist /private/identifiers.txt
```

The changed-lines check prevents additions; it does not sanitize old commits,
release assets or preexisting development fixtures. Review those separately and
do not rewrite history without explicit authorization. Generic fixture identities
must use documentation domains/addresses; real operational configuration belongs
outside Git. Keep raw audit reports and backups outside the repository.
