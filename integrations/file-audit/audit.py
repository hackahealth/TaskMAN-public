#!/usr/bin/env python3
"""Read-only directory SHA-256 audit. Never follows symlinks or modifies scanned files."""
from __future__ import annotations
import argparse
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import sys

DEFAULT_EXCLUDES = frozenset({'.git', '.dart_tool', 'node_modules', '__pycache__', 'build', '.venv', 'venv'})


def load_manifest(path: Path) -> dict[str, str]:
    """The explicit authoritative manifest maps canonical relative POSIX paths to SHA-256."""
    data = json.loads(path.read_text(encoding='utf-8'))
    if not isinstance(data, dict):
        raise ValueError('Manifest must be an object mapping relative paths to SHA-256 strings')
    result = {}
    for name, digest in data.items():
        if not isinstance(name, str) or not name or name == '.' or '\0' in name or '\\' in name:
            raise ValueError('Manifest paths must use nonempty relative POSIX paths')
        rel = PurePosixPath(name)
        if rel.is_absolute() or '..' in rel.parts or str(rel) != name or re.match(r'^[A-Za-z]:', name):
            raise ValueError(f'Noncanonical or unsafe manifest path: {name}')
        if not isinstance(digest, str) or not re.fullmatch(r'[a-fA-F0-9]{64}', digest):
            raise ValueError(f'Invalid SHA-256: {name}')
        result[name] = digest.lower()
    return result


def hash_file(path: Path) -> str:
    # O_NOFOLLOW closes the final-component symlink race on platforms that support it.
    flags = os.O_RDONLY | getattr(os, 'O_BINARY', 0) | getattr(os, 'O_NOFOLLOW', 0)
    descriptor = os.open(path, flags)
    with os.fdopen(descriptor, 'rb') as stream:
        digest = hashlib.sha256()
        while chunk := stream.read(1024 * 1024):
            digest.update(chunk)
        return digest.hexdigest()


def audit(root: Path, manifest: dict[str, str] | None = None, excludes=DEFAULT_EXCLUDES, ignore_files=()) -> dict:
    if root.is_symlink():
        raise ValueError('Scan root cannot be a symlink')
    root = root.resolve(strict=True)
    if not root.is_dir():
        raise ValueError('Scan root must be a directory')
    excluded = set(excludes)
    ignored = {Path(p).absolute() for p in ignore_files}
    files, skipped, errors = {}, [], []
    def walk_error(error):
        errors.append({'path': str(error.filename), 'error': str(error)})
    for current, directories, names in os.walk(root, followlinks=False, onerror=walk_error):
        base = Path(current)
        keep = []
        for name in sorted(directories):
            path = base / name
            if name in excluded or path.is_symlink():
                skipped.append({'path': path.relative_to(root).as_posix(), 'reason': 'symlink' if path.is_symlink() else 'excluded_directory'})
            else:
                keep.append(name)
        directories[:] = keep
        for name in sorted(names):
            path = base / name
            relative = path.relative_to(root).as_posix()
            if path.is_symlink() or not path.is_file() or path.absolute() in ignored:
                skipped.append({'path': relative, 'reason': 'symlink_or_nonregular_or_control_file'})
                continue
            try:
                before = path.stat()
                digest = hash_file(path)
                after = path.stat()
                if (before.st_size, before.st_mtime_ns, before.st_ino) != (after.st_size, after.st_mtime_ns, after.st_ino):
                    raise OSError('File changed during hashing; rerun after writers stop')
                files[relative] = {'sha256': digest, 'size': after.st_size}
            except OSError as error:
                errors.append({'path': relative, 'error': str(error)})
    groups = {}
    for path, item in files.items():
        groups.setdefault(item['sha256'], []).append(path)
    duplicates = [{'sha256': digest, 'paths': sorted(paths), 'bytes_per_copy': files[paths[0]]['size']}
                  for digest, paths in sorted(groups.items()) if len(paths) > 1]
    comparison = None
    if manifest is not None:
        # A reference under an excluded directory is reported missing rather than silently trusted.
        comparison = {'missing': sorted(set(manifest)-set(files)), 'extra': sorted(set(files)-set(manifest)),
                      'changed': [{'path': path, 'expected': manifest[path], 'actual': files[path]['sha256']}
                                  for path in sorted(set(files)&set(manifest)) if files[path]['sha256'] != manifest[path]],
                      'matched': sorted(path for path in set(files)&set(manifest) if files[path]['sha256'] == manifest[path])}
    return {'root': str(root), 'read_only': True, 'file_count': len(files), 'files': dict(sorted(files.items())),
            'duplicate_groups': duplicates, 'comparison': comparison, 'skipped': skipped, 'errors': errors}


def main(argv=None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('root', type=Path)
    parser.add_argument('--manifest', type=Path, help='Explicit authoritative JSON path -> SHA-256')
    parser.add_argument('--exclude', action='append', default=[], help='Additional directory basename to skip')
    args = parser.parse_args(argv)
    try:
        if any(not name or '/' in name or '\\' in name or name in {'.','..'} for name in args.exclude):
            raise ValueError('--exclude must be a directory basename')
        manifest = load_manifest(args.manifest) if args.manifest else None
        report = audit(args.root, manifest, DEFAULT_EXCLUDES | set(args.exclude), [args.manifest] if args.manifest else [])
    except (OSError, ValueError, json.JSONDecodeError) as error:
        print(json.dumps({'error': str(error)}, ensure_ascii=False), file=sys.stderr)
        return 2
    print(json.dumps(report, ensure_ascii=False, indent=2))
    return 1 if report['errors'] else 0


if __name__ == '__main__':
    raise SystemExit(main())
