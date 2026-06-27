# mac-cleanup

A safe, single-file macOS cleanup script with per-step reporting and a dry-run mode.
It reclaims disk space from developer caches and build artifacts without touching
anything risky — and it tells you exactly how much each step freed.

## What it cleans

| Step | Targets | Notes |
| --- | --- | --- |
| **User caches & logs** | `~/Library/Caches`, `~/Library/Logs` | Removes contents, keeps the directories. |
| **Xcode** | `~/Library/Developer/Xcode/DerivedData`, `~/Library/Developer/CoreSimulator/Caches` | Also runs `xcrun simctl delete unavailable`. Your simulator *device set* is left intact. |
| **Homebrew** | `brew --cache` | Runs `brew cleanup -s` and `brew autoremove`. |
| **npm / yarn / pnpm** | each tool's cache dir | Skipped automatically if the tool isn't installed. |
| **Docker** | `docker system prune -a --volumes -f` | Removes unused images, containers, and volumes. |

After cleanup it also **reports** (without deleting) any `node_modules` directories
under `~/Sites` and `~/Documents`, and any local Time Machine snapshots — so you can
decide what to remove manually.

## Safety

- **Nothing is deleted in `--dry-run`** — it only estimates per-step sizes.
- Steps for tools you don't have installed are skipped, not errored.
- `rmContents()` refuses to operate on `/` or empty paths, and only removes the
  *contents* of a directory, never the directory itself.
- The script never deletes Xcode simulator devices, `node_modules`, or Time Machine
  snapshots — those are reported only.
- It does **not** require `sudo`. (Deleting Time Machine snapshots does, and is left
  to you.)

## Requirements

- macOS
- PHP (CLI) — the script uses `declare(strict_types=1)` and runs via `/usr/bin/env php`
- Optional: `xcrun`, `brew`, `npm`, `yarn`, `pnpm`, `docker` (each step self-skips if absent)

## Usage

```sh
# Estimate what would be freed — deletes nothing
php mac-cleanup.php --dry-run

# Run the cleanup for real
php mac-cleanup.php
```

Or make it executable and run directly:

```sh
chmod +x mac-cleanup.php
./mac-cleanup.php --dry-run
```

## Example output

```
▶ User caches & logs
  freed: 1.24 GB

▶ Xcode DerivedData + Simulator caches
  freed: 8.10 GB

▶ Homebrew cleanup
  freed: 420.00 MB

▶ npm cache
  freed: 180.00 MB

▶ Docker prune
  freed: 3.40 GB

────────────────────────────────────────────────────
total freed (df delta): 13.32 GB
```

## How the numbers are measured

- **Dry-run** estimates sizes with `du` on each target path.
- **Real runs** measure the change in free space with `df` taken before and after each
  step. This is a whole-disk delta, so it can read low or even negative if a background
  process writes to the disk mid-run.
- Homebrew's old kegs / `autoremove` savings and Docker's reclaimable space are **not**
  pre-estimated in dry-run, because neither is reliably measurable before deletion. Use
  `docker system df` to preview Docker's reclaimable space.

## After running

Some freed space is *purgeable* and isn't released until macOS gets around to it —
**reboot** to fully release it. To remove local Time Machine snapshots the script listed:

```sh
sudo tmutil deletelocalsnapshots <date>
```

## License

MIT
