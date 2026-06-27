#!/usr/bin/env php
<?php
// mac-cleanup.php — safe macOS cleanup with per-step reporting
// Usage:
//   php mac-cleanup.php             # run cleanup
//   php mac-cleanup.php --dry-run   # estimate per-step sizes, no deletions

declare(strict_types=1);

$dryRun = in_array('--dry-run', $argv, true);
$home   = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');
if ($home === '') { fwrite(STDERR, "cannot determine \$HOME\n"); exit(1); }

// ─── helpers ────────────────────────────────────────────────────────

function freeBytes(): int {
    return (int)trim(shell_exec("df -k / | awk 'NR==2{print \$4}'") ?? '0') * 1024;
}

function human(int $b): string {
    $sign = $b < 0 ? '-' : '';
    $b = abs($b);
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; }
    return sprintf('%s%.2f %s', $sign, $b, $units[$i]);
}

function duBytes(array $paths): int {
    $total = 0;
    foreach ($paths as $p) {
        if (!file_exists($p)) continue;
        $out = shell_exec('du -sk ' . escapeshellarg($p) . " 2>/dev/null | awk '{print \$1}'");
        $total += (int)trim($out ?? '0') * 1024;
    }
    return $total;
}

function cmdExists(string $cmd): bool {
    return !empty(trim(shell_exec('command -v ' . escapeshellarg($cmd) . ' 2>/dev/null') ?? ''));
}

function rmContents(array $dirs): void {
    foreach ($dirs as $d) {
        if ($d === '' || $d === '/' || !is_dir($d)) continue;
        // remove direct children (including dotfiles), keep the dir itself
        shell_exec('find ' . escapeshellarg($d) . ' -mindepth 1 -maxdepth 1 -exec rm -rf {} + 2>/dev/null');
    }
}

// dry-run: estimate target size via du. real: measure df delta around $action.
function runStep(string $label, array $targets, callable $action, bool $dryRun): int {
    echo "\n▶ $label\n";
    if ($dryRun) {
        $est = duBytes($targets);
        echo '  [dry-run] would free ~' . human($est) . "\n";
        return $est;
    }
    $before = freeBytes();
    $action();
    $freed = freeBytes() - $before;
    echo '  freed: ' . human($freed) . "\n";
    return $freed;
}

// npm/yarn/pnpm share a shape: ask the tool for its cache dir, size it, clean it.
function stepCacheTool(string $tool, string $dirCmd, string $cleanCmd, bool $dryRun): int {
    echo "\n▶ $tool cache\n";
    if (!cmdExists($tool)) { echo "  $tool not installed, skipping\n"; return 0; }
    $dir = trim(shell_exec($dirCmd . ' 2>/dev/null') ?? '');
    if ($dryRun) {
        $est = ($dir !== '' && file_exists($dir)) ? duBytes([$dir]) : 0;
        echo '  [dry-run] cache: ' . ($dir !== '' ? $dir : '(unknown)') . ' — would free ~' . human($est) . "\n";
        return $est;
    }
    $before = freeBytes();
    shell_exec($cleanCmd . ' 2>&1');
    $freed = freeBytes() - $before;
    echo '  freed: ' . human($freed) . "\n";
    return $freed;
}

// ─── steps ──────────────────────────────────────────────────────────

$total = 0;

// user caches + logs
$total += runStep(
    'User caches & logs',
    ["$home/Library/Caches", "$home/Library/Logs"],
    function () use ($home) {
        rmContents(["$home/Library/Caches", "$home/Library/Logs"]);
    },
    $dryRun
);

// Xcode build artifacts + simulator caches (NOT the device set)
$dd        = "$home/Library/Developer/Xcode/DerivedData";
$simCaches = "$home/Library/Developer/CoreSimulator/Caches";
$total += runStep(
    'Xcode DerivedData + Simulator caches',
    [$dd, $simCaches],
    function () use ($dd, $simCaches) {
        rmContents([$dd, $simCaches]);
        if (cmdExists('xcrun')) {
            shell_exec('xcrun simctl delete unavailable 2>&1');
        }
    },
    $dryRun
);

// Homebrew — estimate covers the download cache only (see footer note)
if (cmdExists('brew')) {
    $brewCache = trim(shell_exec('brew --cache 2>/dev/null') ?? '');
    $total += runStep(
        'Homebrew cleanup',
        $brewCache !== '' ? [$brewCache] : [],
        function () {
            shell_exec('brew cleanup -s 2>&1');
            shell_exec('brew autoremove 2>&1');
        },
        $dryRun
    );
} else {
    echo "\n▶ Homebrew cleanup\n  brew not installed, skipping\n";
}

// node package managers
$total += stepCacheTool('npm',  'npm config get cache', 'npm cache clean --force', $dryRun);
$total += stepCacheTool('yarn', 'yarn cache dir',       'yarn cache clean',        $dryRun);
$total += stepCacheTool('pnpm', 'pnpm store path',      'pnpm store prune',        $dryRun);

// Docker — reclaimable not pre-estimated (see footer note)
echo "\n▶ Docker prune\n";
if (!cmdExists('docker')) {
    echo "  docker not installed, skipping\n";
} elseif ($dryRun) {
    echo "  [dry-run] reclaimable not estimated — run: docker system df\n";
} else {
    $before = freeBytes();
    shell_exec('docker system prune -a --volumes -f 2>&1');
    $freed = freeBytes() - $before;
    $total += $freed;
    echo '  freed: ' . human($freed) . "\n";
}

// ─── totals ─────────────────────────────────────────────────────────

echo "\n" . str_repeat('─', 52) . "\n";
if ($dryRun) {
    echo 'estimated reclaimable (measured targets): ~' . human($total) . "\n";
    echo "  not counted: Homebrew old kegs + autoremove, and Docker reclaimable\n";
    echo "  (neither is reliably measurable before deletion)\n";
} else {
    echo 'total freed (df delta): ' . human($total) . "\n";
    echo "  df delta can read low or negative if a background process wrote during the run\n";
}

// ─── informational (nothing deleted below) ──────────────────────────

echo "\nnode_modules directories:\n";
foreach (["$home/Sites", "$home/Documents"] as $root) {
    if (!is_dir($root)) continue;
    $found = trim(shell_exec('find ' . escapeshellarg($root) . ' -name node_modules -type d -prune 2>/dev/null') ?? '');
    if ($found === '') continue;
    foreach (explode("\n", $found) as $nm) {
        $size = trim(shell_exec('du -sh ' . escapeshellarg($nm) . ' 2>/dev/null | cut -f1') ?? '');
        echo "  $size\t$nm\n";
    }
}

echo "\nlocal Time Machine snapshots:\n";
$snaps = shell_exec('tmutil listlocalsnapshots / 2>/dev/null') ?? '';
echo $snaps !== '' ? rtrim(preg_replace('/^/m', '  ', $snaps)) . "\n" : "  (none)\n";

echo "\ndelete a snapshot:  sudo tmutil deletelocalsnapshots <date>\n";
echo "reboot to release purgeable space.\n";
