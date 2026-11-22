# Evidence for consolidated rev4.1 (PR #1)

This branch holds **evidence only**. It shares no history with `main` or `integration/rev4`
and changes no code. It exists so that the independent reviewer can verify PR #1
(`integration/rev4` → `main`, head commit `213cbe471b06d63dd535f012ce200a5d59437c08`)
without chat attachments.

Nothing here approves rev4.1, authorizes a merge, a release, a deploy or migration 023.

## The three ZIPs

| ZIP | Path on this branch | SHA-256 |
|---|---|---|
| Consolidated rev4.1 (code) | `integration_2026-11-22/rev4_1_b25_round4_1/fnctrl_working_copy_sim79_consolidated_rev4_1_2026-11-22.zip` | `3ce15dd6f46df8e2c92154ae98c9882836b8d502606d21b3a4dfa6756598d825` |
| 10 raw WSL outputs | `integration_2026-11-22/rev4_1_b25_round4_1/wsl_raw_outputs_rev4_1_2026-11-22.zip` | `8236037fbbd4548fbcf198550b94a1f4bb3aeabd2f5054822aba507746612230` |
| Review bundle | `review_packages/rev4_1_review_bundle_2026-11-22.zip` | `c07033ce524f12ea08bd934eb0c1209d3a63cfea9d9a4ada8dcead7228f418cb` |

Check them with `sha256sum -c SHA256SUMS_zips.txt` from the branch root.

The contents of the review bundle are also present as plain files on this branch, byte-identical
(`integration_2026-11-22/...` and `b25_executor/round4/`, `b25_executor/round4_1/`), so they can be read
without unzipping.

## Where to look

| What | Path |
|---|---|
| Integration report (current) | `integration_2026-11-22/RELATORIO_INTEGRACAO.md` |
| Conflicts and dependencies | `integration_2026-11-22/CONFLITOS_E_DEPENDENCIAS.md` |
| QA suite | `integration_2026-11-22/QA_SUITE.md` |
| SHA-256 of every integration file | `integration_2026-11-22/SHA256SUMS.txt` |
| WSL run summary (rev4.1) | `integration_2026-11-22/rev4_1_b25_round4_1/RESUMO_EXECUCAO_WSL_rev4_1.md` |
| 10 raw WSL outputs (unzipped) | `integration_2026-11-22/rev4_1_b25_round4_1/evidence/wsl_fnb_gamingpc/raw/` |
| Their SHA-256 | `integration_2026-11-22/rev4_1_b25_round4_1/evidence/wsl_fnb_gamingpc/SHA256_raw.txt` |
| File manifest of the consolidated ZIP | `integration_2026-11-22/rev4_1_b25_round4_1/manifest_consolidated_rev4_1.sha256` |
| Script used for the WSL run | `integration_2026-11-22/rev4_1_b25_round4_1/tools/run_consolidated_rev4_1_wsl_rc.sh` |
| Diffs vs rev5 / rev4 / rev1 | `integration_2026-11-22/rev4_1_b25_round4_1/diffs/` |
| B25 executor round4 and round4.1 reports and evidence | `b25_executor/round4/`, `b25_executor/round4_1/` |

`integration_2026-11-22/historico/` (rev1 to rev3, about 90 MB) is not on this branch, so `sha256sum -c SHA256SUMS.txt`
reports those 123 lines as missing. All 58 other lines are `OK`.

Self-checks, from the branch root:

    sha256sum -c SHA256SUMS_zips.txt
    (cd integration_2026-11-22 && sha256sum -c SHA256SUMS.txt 2>/dev/null | grep -v '^historico/')
    (cd integration_2026-11-22/rev4_1_b25_round4_1/evidence/wsl_fnb_gamingpc/raw && sha256sum -c ../SHA256_raw.txt)

The unzipped `raw/` folder is identical to the contents of the `8236037f…` ZIP (`diff -r` returned nothing).

## How to verify that commit 213cbe47 matches the manifest

`manifest_consolidated_rev4_1.sha256` lists the SHA-256 of all 3,016 files in the `3ce15dd6…` ZIP.
The repository keeps 467 of them. The other 2,549 are runtime data excluded by `.gitignore`:
`storage/updates/{backup,staging,history,incoming}/`, `storage/updates/CHECKSUMS*.sha256`,
`storage/updates/update.lock` and `storage/migrations/last-error.json`. The repository adds 7 files:
`.gitignore`, `README.md` and five `storage/*/.gitkeep`.

**Option A: script** (hashes the content of each blob in the commit with SHA-256):

    git clone https://github.com/FnB1991/fnCtrl && cd fnCtrl
    git fetch origin integration/rev4 evidence/rev4_1
    git show origin/evidence/rev4_1:tools/verify_tree_vs_manifest.py > /tmp/verify.py
    git show origin/evidence/rev4_1:integration_2026-11-22/rev4_1_b25_round4_1/manifest_consolidated_rev4_1.sha256 > /tmp/manifest.sha256
    python3 /tmp/verify.py 213cbe471b06d63dd535f012ce200a5d59437c08 /tmp/manifest.sha256

Expected output (also saved in `tools/verify_output_213cbe47.txt`): 467 matching, 0 mismatches,
7 repository additions, 2,549 excluded runtime files, `RESULT: OK`.

**Option B: without the script**, compare the ZIP and the commit directly:

    mkdir /tmp/z && unzip -q <path>/fnctrl_working_copy_sim79_consolidated_rev4_1_2026-11-22.zip -d /tmp/z
    git worktree add /tmp/c 213cbe471b06d63dd535f012ce200a5d59437c08
    diff -r /tmp/z/sim79 /tmp/c -x .git

The only differences should be the excluded runtime paths above (`Only in /tmp/z/sim79/storage/...`)
and the 7 repository additions (`Only in /tmp/c: ...`).

## Test status, as recorded in the raw outputs

PHP 8.3.37 + MariaDB 11.8.6 (WSL, FNB-GAMINGPC): lint 219/219 and tests 133/133 PASS; Update Engine 22/22;
executor 51/51; dynamic SQL 62/62; **PHPStan FAIL** (3 pre-existing errors, to be fixed in separate tasks);
Pest SKIP. Suite result: `RESULT: FAILED — phpstan`.
