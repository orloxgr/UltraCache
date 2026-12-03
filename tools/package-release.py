"""Build the distributable WordPress ZIP from one committed production tree."""
from pathlib import Path, PurePosixPath
import argparse, datetime, hashlib, io, re, subprocess, tarfile, zipfile

PRODUCT = ['LICENSE', 'assets', 'changelog.txt', 'includes', 'languages',
           'readme.txt', 'resources', 'templates', 'ultracache.php', 'uninstall.php']

def package(commit, destination):
    repo = Path(__file__).resolve().parents[1]
    revision = subprocess.check_output(['git', 'rev-parse', commit], cwd=repo, text=True).strip()
    archive = subprocess.check_output(['git', 'archive', revision, *PRODUCT], cwd=repo)
    with tarfile.open(fileobj=io.BytesIO(archive)) as incoming:
        files = {m.name: incoming.extractfile(m).read() for m in incoming if m.isfile()}
    version = re.search(rb'^ \* Version: ([^\r\n]+)', files['ultracache.php'], re.M).group(1).decode()
    assert re.search(rb'^Stable tag: ([^\r\n]+)', files['readme.txt'], re.M).group(1).decode() == version
    assert files['ultracache.php'].count(("'" + version + "'").encode()) == 1
    destination = Path(destination).resolve()
    assert not destination.exists(), destination
    destination.parent.mkdir(parents=True, exist_ok=True)
    stamp = int(subprocess.check_output(['git', 'show', '-s', '--format=%ct', revision], cwd=repo, text=True))
    date = datetime.datetime.fromtimestamp(stamp, datetime.timezone.utc).timetuple()[:6]
    with zipfile.ZipFile(destination, 'w', compression=zipfile.ZIP_DEFLATED, compresslevel=9) as output:
        for name, data in sorted(files.items()):
            path = PurePosixPath(name)
            assert not path.is_absolute() and '..' not in path.parts
            item = zipfile.ZipInfo('ultracache/' + name, date_time=date)
            item.create_system = 3
            item.external_attr = 0o100644 << 16
            item.compress_type = zipfile.ZIP_DEFLATED
            output.writestr(item, data, compresslevel=9)
    with zipfile.ZipFile(destination) as result:
        assert result.testzip() is None
        assert {m.filename.removeprefix('ultracache/'): result.read(m) for m in result.infolist()} == files
    return {'commit': revision, 'version': version, 'files': len(files), 'bytes': destination.stat().st_size,
            'sha256': hashlib.sha256(destination.read_bytes()).hexdigest(), 'path': str(destination)}

if __name__ == '__main__':
    import json
    args = argparse.ArgumentParser()
    args.add_argument('--commit', default='HEAD')
    args.add_argument('--out', required=True)
    selected = args.parse_args()
    print(json.dumps(package(selected.commit, selected.out)))
