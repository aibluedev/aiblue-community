#!/usr/bin/env python3
"""Wrap the exact curated installer and reviewed edge; signatures stay detached."""

import argparse
import gzip
import json
from pathlib import Path
import shutil
import tarfile

import community_package_provenance as package
from provenance import DIGEST, SHA, digest


def build(installer, edge_path, output, version, downtime, changes):
    if not output.parent.is_dir() or shutil.disk_usage(output.parent).free < 8 * 1024**3 + installer.stat().st_size:
        raise ValueError("Insufficient staging space")
    edge = json.loads(edge_path.read_text())
    if (edge["schema"], edge["platform"]) != ("aiblue.community.compatibility.v1", "linux/amd64"):
        raise ValueError("A reviewed native compatibility edge is required")
    if not all(SHA.fullmatch(edge[k]) for k in ("from_source", "to_source")):
        raise ValueError("Exact compatibility source identities required")
    expected = package.FILES | {package.MANIFEST}
    expanded = edge_path.stat().st_size
    with tarfile.open(installer, "r:gz") as source:
        entries = source.getmembers()
        if len(entries) != len(expected) or {entry.name for entry in entries} != expected or not all(entry.isfile() for entry in entries):
            raise ValueError("Installer is not the exact curated package")
        manifest = json.load(source.extractfile(package.MANIFEST))
        if manifest.get("source_sha") != edge["to_source"] or set(manifest["subjects"]) != package.FILES:
            raise ValueError("Installer manifest does not match the edge")
        import hashlib
        for name, subject in manifest["subjects"].items():
            entry = source.getmember(name)
            if not DIGEST.fullmatch(subject["sha256"]) or subject["bytes"] != entry.size:
                raise ValueError("Installer subject size or digest invalid")
            h = hashlib.sha256()
            with source.extractfile(entry) as reader:
                for chunk in iter(lambda: reader.read(1048576), b""):
                    h.update(chunk)
            if h.hexdigest() != subject["sha256"]:
                raise ValueError("Installer subject digest differs")
        with output.open("xb") as raw, gzip.GzipFile(fileobj=raw, filename="", mode="wb", mtime=0, compresslevel=1) as zipped:
            with tarfile.open(fileobj=zipped, mode="w") as bundle:
                for entry in sorted(entries, key=lambda item: item.name):
                    member = tarfile.TarInfo("target/" + entry.name)
                    member.size = entry.size
                    member.mode = 0o600
                    with source.extractfile(entry) as reader:
                        bundle.addfile(member, reader)
                    expanded += entry.size
                member = tarfile.TarInfo("compatibility.json")
                member.size = edge_path.stat().st_size
                member.mode = 0o600
                with edge_path.open("rb") as reader:
                    bundle.addfile(member, reader)
    record = {
        "schema": "aiblue.updates.channel.v1", "edition": "community", "platform": edge["platform"],
        "from_source": edge["from_source"], "to_source": edge["to_source"], "version": version,
        "downtime_minutes": downtime, "components": changes, "archive_sha256": digest(output),
        "bytes": output.stat().st_size, "expanded_bytes": expanded,
    }
    with output.with_suffix(".channel.json").open("x") as stream:
        json.dump(record, stream, sort_keys=True)
    return record


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for key in ("installer", "edge", "output", "changes"):
        parser.add_argument("--" + key, required=True, type=Path)
    parser.add_argument("--version", required=True)
    parser.add_argument("--downtime-minutes", required=True, type=int)
    args = parser.parse_args()
    print(json.dumps(build(args.installer, args.edge, args.output, args.version,
                           args.downtime_minutes, json.loads(args.changes.read_text()))))
