#!/usr/bin/env python3
"""Reject new private identifiers without printing their matched values."""
import argparse
import ipaddress
import os
from pathlib import Path
import re
import subprocess
import sys

HOME = re.compile(r"(?:[A-Za-z]:[\\/]+Users[\\/]+|/home/)([A-Za-z_][A-Za-z0-9_. -]*)(?=[\\/])", re.I)
PUBLIC_USERS = {'public', 'example', 'user', 'username', 'testuser', 'lab', 'cachelab', 'runner', 'www'}
IPV4 = re.compile(r'(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?![\w.])')
DOCUMENTATION = tuple(ipaddress.ip_network(n) for n in ('192.0.2.0/24', '198.51.100.0/24', '203.0.113.0/24'))
TOKENS = (
    ('private-key material', re.compile(r'-----BEGIN (?:RSA |EC |OPENSSH |DSA |ENCRYPTED )?PRIVATE KEY-----')),
    ('GitHub token', re.compile(r'\b(?:gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{40,})\b')),
    ('Slack token', re.compile(r'\bxox[baprs]-[A-Za-z0-9-]{20,}\b')),
    ('AWS access key', re.compile(r'\bAKIA[0-9A-Z]{16}\b')),
)


def reasons(line, denied=()):
    found = set()
    for match in HOME.finditer(line):
        if match.group(1).lower() not in PUBLIC_USERS and not match.group(1).startswith(('$', '%', '{')):
            found.add('personal home path')
    for match in IPV4.finditer(line):
        try:
            address = ipaddress.ip_address(match.group())
        except ValueError:
            continue
        if re.search(r'(?:Chrome|Chromium|Firefox|Edg|Version)/$', line[:match.start()], re.I):
            continue
        if not address.is_global and not (address.is_loopback or address.is_unspecified or any(address in network for network in DOCUMENTATION)):
            found.add('non-documentation private IPv4 address')
    for label, pattern in TOKENS:
        if pattern.search(line):
            found.add(label)
    if any(value.casefold() in line.casefold() for value in denied if value.strip()):
        found.add('private identifier from external denylist')
    return sorted(found)


def added_lines(base=None, staged=False):
    args = ['git', 'diff', '--no-ext-diff', '--unified=0', '--no-color']
    args += ['--cached'] if staged else [base, 'HEAD']
    text = subprocess.check_output(args, encoding='utf-8', errors='replace')
    path, number, in_hunk = '', 0, False
    for line in text.splitlines():
        if line.startswith('diff --git '):
            in_hunk = False
        elif not in_hunk and line.startswith('+++ b/'):
            path = line[6:]
        elif line.startswith('@@ '):
            number = int(re.search(r'\+(\d+)', line).group(1))
            in_hunk = True
        elif in_hunk and line.startswith('+'):
            yield path, number, line[1:]
            number += 1
        elif line.startswith(' '):
            number += 1


def tracked_lines():
    names = subprocess.check_output(['git', 'ls-files', '-z']).decode('utf-8').split('\0')
    for name in filter(None, names):
        try:
            text = Path(name).read_text(encoding='utf-8')
        except (OSError, UnicodeError):
            continue
        for number, line in enumerate(text.splitlines(), 1):
            yield name, number, line


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    group = parser.add_mutually_exclusive_group(required=True)
    group.add_argument('--base', help='Scan added lines between this commit and HEAD.')
    group.add_argument('--staged', action='store_true')
    group.add_argument('--all-tracked', action='store_true')
    parser.add_argument('--denylist', type=Path, help='Ignored local file; one literal private identifier per line.')
    args = parser.parse_args()
    denied = os.environ.get('ULTRACACHE_PRIVATE_IDENTIFIERS', '').splitlines()
    if args.denylist:
        denied += args.denylist.read_text(encoding='utf-8').splitlines()
    lines = tracked_lines() if args.all_tracked else added_lines(args.base, args.staged)
    count = 0
    for path, number, line in lines:
        labels = reasons(line, denied)
        if labels:
            print(f'{path}:{number}: {", ".join(labels)}')
            count += 1
    print(f'Privacy guard: {count} flagged line(s). Matched values are never printed.')
    return bool(count)


if __name__ == '__main__':
    sys.exit(main())
