#!/usr/bin/env python3
"""Verify that a commit's tree matches manifest_consolidated_rev4_1.sha256.

Usage (from a clone of FnB1991/fnCtrl with both branches fetched):
    git fetch origin integration/rev4 evidence/rev4_1
    git show origin/evidence/rev4_1:tools/verify_tree_vs_manifest.py > /tmp/verify.py
    git show origin/evidence/rev4_1:integration_2026-11-22/rev4_1_b25_round4_1/manifest_consolidated_rev4_1.sha256 > /tmp/manifest.sha256
    python3 /tmp/verify.py 213cbe471b06d63dd535f012ce200a5d59437c08 /tmp/manifest.sha256

It hashes every blob of the commit with SHA-256 (the content of each file, as in the ZIP)
and compares it with the manifest. Exit code 0 only when:
  - every file in the tree that is in the manifest has the same SHA-256;
  - every file in the tree but not in the manifest is one of the repository additions
    (.gitignore, README.md, storage/<dir>/.gitkeep);
  - every file in the manifest but not in the tree is runtime data excluded by .gitignore
    (see EXCLUDED below).
"""
import re
import subprocess
import sys

ADDED = re.compile(r"^(\.gitignore|README\.md|storage/(secrets|updates|migrations|verification|uploads)/\.gitkeep)$")
EXCLUDED = re.compile(
    r"^storage/updates/(backup|staging|history|incoming)/"
    r"|^storage/updates/CHECKSUMS[^/]*\.sha256$"
    r"|^storage/updates/update\.lock$"
    r"|^storage/migrations/last-error\.json$"
)


def git(*args: str) -> bytes:
    return subprocess.run(["git", *args], check=True, capture_output=True).stdout


def main() -> int:
    if len(sys.argv) != 3:
        print(__doc__)
        return 2
    commit, manifest_path = sys.argv[1], sys.argv[2]
    manifest = {}
    with open(manifest_path, encoding="utf-8") as fh:
        for line in fh:
            line = line.rstrip("\n")
            if not line:
                continue
            digest, path = line[:64], line[64:].lstrip(" *")
            path = path[2:] if path.startswith("./") else path
            manifest[path] = digest

    tree = {}
    for entry in git("ls-tree", "-r", "-z", commit).split(b"\0"):
        if not entry:
            continue
        meta, path = entry.split(b"\t", 1)
        tree[path.decode("utf-8")] = meta.split()[2].decode()

    # Hash all blobs in one git process.
    paths = sorted(tree)
    proc = subprocess.run(["git", "cat-file", "--batch"], input="".join(tree[p] + "\n" for p in paths).encode(),
                          check=True, capture_output=True)
    out, pos, hashes = proc.stdout, 0, {}
    import hashlib
    for p in paths:
        header_end = out.index(b"\n", pos)
        size = int(out[pos:header_end].split()[2])
        start = header_end + 1
        hashes[p] = hashlib.sha256(out[start:start + size]).hexdigest()
        pos = start + size + 1

    matched = [p for p in paths if p in manifest and manifest[p] == hashes[p]]
    mismatched = [p for p in paths if p in manifest and manifest[p] != hashes[p]]
    extra = [p for p in paths if p not in manifest]
    extra_bad = [p for p in extra if not ADDED.match(p)]
    missing = sorted(p for p in manifest if p not in tree)
    missing_bad = [p for p in missing if not EXCLUDED.match(p)]

    print(f"commit:                         {commit}")
    print(f"manifest entries:               {len(manifest)}")
    print(f"tree files:                     {len(paths)}")
    print(f"tree files matching manifest:   {len(matched)}")
    print(f"SHA-256 mismatches:             {len(mismatched)}")
    print(f"repo additions (expected):      {len(extra) - len(extra_bad)}  {', '.join(p for p in extra if ADDED.match(p))}")
    print(f"unexpected extra files:         {len(extra_bad)}")
    print(f"excluded runtime files:         {len(missing) - len(missing_bad)}")
    print(f"unexpected missing files:       {len(missing_bad)}")
    for label, items in (("MISMATCH", mismatched), ("EXTRA", extra_bad), ("MISSING", missing_bad)):
        for p in items:
            print(f"{label}: {p}")
    ok = not (mismatched or extra_bad or missing_bad)
    print("RESULT:", "OK" if ok else "FAILED")
    return 0 if ok else 1


if __name__ == "__main__":
    sys.exit(main())
