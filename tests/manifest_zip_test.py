#!/usr/bin/env python3
"""Validate exact ZIP-member/manifest correspondence and SHA-256 digests."""
import hashlib, json, sys, zipfile

if len(sys.argv) != 2:
    raise SystemExit("Usage: python3 tests/manifest_zip_test.py PATCH.zip")

with zipfile.ZipFile(sys.argv[1]) as archive:
    names = [name for name in archive.namelist() if not name.endswith("/")]
    if len(names) != len(set(names)):
        raise SystemExit("FAIL: duplicate ZIP members")
    if "manifest.json" not in names:
        raise SystemExit("FAIL: manifest.json missing")
    manifest = json.loads(archive.read("manifest.json"))
    if manifest.get("app") != "fnControl":
        raise SystemExit("FAIL: wrong app")
    if "VERSION" not in names or archive.read("VERSION").decode().strip() != manifest.get("version"):
        raise SystemExit("FAIL: VERSION does not match manifest.version")
    import subprocess
    if subprocess.run(["php", "-r", "exit(version_compare($argv[1],$argv[2],'>')?0:1);", manifest.get("version", ""), manifest.get("requires", "")]).returncode != 0:
        raise SystemExit("FAIL: manifest.version must be greater than manifest.requires")
    declared = {}
    for item in manifest.get("files", []):
        path = item.get("path")
        digest = item.get("sha256")
        if not path or path in declared:
            raise SystemExit(f"FAIL: missing/duplicate manifest path: {path}")
        declared[path] = digest
    actual = set(names) - {"manifest.json"}
    missing, extra = actual - set(declared), set(declared) - actual
    if missing:
        raise SystemExit("FAIL: undeclared ZIP files: " + ", ".join(sorted(missing)))
    if extra:
        raise SystemExit("FAIL: manifest paths absent from ZIP: " + ", ".join(sorted(extra)))
    migrations = manifest.get("migrations")
    if not isinstance(migrations, list):
        raise SystemExit("FAIL: manifest.migrations must be a list (empty when no migration is required)")
    for migration in migrations:
        path = "sql/migrations/" + str(migration)
        if not isinstance(migration, str) or not migration.endswith(".sql") or path not in declared:
            raise SystemExit("FAIL: migration is not declared in manifest.files: " + str(migration))
    if "database_migrations" in manifest:
        raise SystemExit("FAIL: use manifest.migrations, not database_migrations")
    bad = [path for path in sorted(actual)
           if hashlib.sha256(archive.read(path)).hexdigest() != declared[path]]
    if bad:
        raise SystemExit("FAIL: SHA-256 mismatch: " + ", ".join(bad))
    prohibited = [path for path in names if path == "config.php"
                  or path == "install.lock" or path.startswith("storage/")]
    if prohibited:
        raise SystemExit("FAIL: prohibited package paths: " + ", ".join(prohibited))
    print(f"PASS: {len(actual)} ZIP files declared and SHA-256 verified; manifest.json is the only exception.")
