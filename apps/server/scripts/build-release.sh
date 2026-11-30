#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PROJECT_ROOT="${PROJECT_ROOT:-$(cd "$ROOT_DIR/../.." && pwd)}"
VERSION="${1:-$(date +%Y%m%d-%H%M)}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
REUSE_VENDOR_ARCHIVE="${REUSE_VENDOR_ARCHIVE:-}"
DIST_DIR="${DIST_DIR:-$ROOT_DIR/dist}"
SOURCE_REVISION="${SOURCE_REVISION:-}"
SOURCE_DATE_EPOCH="${SOURCE_DATE_EPOCH:-}"
ALLOW_UNVERSIONED_RELEASE="${ALLOW_UNVERSIONED_RELEASE:-0}"
SOURCE_DIRTY="0"
WORK_DIR="$(mktemp -d)"
PACKAGE_DIR="$WORK_DIR/asset-factory"
ARCHIVE="$DIST_DIR/asset-factory-thinkphp-$VERSION.zip"

if [[ ! "$VERSION" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]]; then
    printf 'Invalid release version: %s\n' "$VERSION" >&2
    exit 2
fi

if git -C "$PROJECT_ROOT" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    GIT_REVISION="$(git -C "$PROJECT_ROOT" rev-parse HEAD)"
    if [[ -z "$SOURCE_REVISION" ]]; then
        SOURCE_REVISION="$GIT_REVISION"
    fi
    if [[ "$SOURCE_REVISION" != "$GIT_REVISION" && "$ALLOW_UNVERSIONED_RELEASE" != "1" ]]; then
        printf 'SOURCE_REVISION must match the current Git commit: %s\n' "$GIT_REVISION" >&2
        exit 2
    fi
    if [[ -n "$(git -C "$PROJECT_ROOT" status --porcelain --untracked-files=all)" ]]; then
        SOURCE_DIRTY="1"
        if [[ "$ALLOW_UNVERSIONED_RELEASE" != "1" ]]; then
            printf 'Refusing a production release from a dirty Git worktree. Commit or explicitly set ALLOW_UNVERSIONED_RELEASE=1.\n' >&2
            exit 2
        fi
    fi
    if [[ -z "$SOURCE_DATE_EPOCH" ]]; then
        SOURCE_DATE_EPOCH="$(git -C "$PROJECT_ROOT" show -s --format=%ct "$GIT_REVISION")"
    fi
fi
if [[ ! "$SOURCE_REVISION" =~ ^[0-9a-f]{40}$ && "$ALLOW_UNVERSIONED_RELEASE" != "1" ]]; then
    printf 'SOURCE_REVISION must be a full 40-character Git commit hash.\n' >&2
    exit 2
fi
if [[ -z "$SOURCE_REVISION" ]]; then
    SOURCE_REVISION="unversioned"
fi
if [[ -z "$SOURCE_DATE_EPOCH" ]]; then
    SOURCE_DATE_EPOCH="$(date +%s)"
fi
if [[ ! "$SOURCE_DATE_EPOCH" =~ ^[0-9]+$ ]]; then
    printf 'SOURCE_DATE_EPOCH must be an integer.\n' >&2
    exit 2
fi

cleanup() {
    rm -rf "$WORK_DIR"
}
trap cleanup EXIT

mkdir -p "$DIST_DIR" "$PACKAGE_DIR"
rm -f "$ARCHIVE"
rsync -a "$ROOT_DIR/" "$PACKAGE_DIR/" \
    --exclude '.env' \
    --exclude '.git' \
    --exclude '.travis.yml' \
    --exclude 'database/*.sqlite' \
    --exclude 'database/*.sqlite-*' \
    --exclude 'dist' \
    --exclude 'node_modules' \
    --exclude '/vendor/' \
    --exclude 'artifacts' \
    --exclude 'docs' \
    --exclude 'runtime/*' \
    --exclude 'public/storage/*' \
    --exclude 'tests' \
    --exclude '.DS_Store' \
    --exclude '._*'

# Preserve the public distribution license and copyright notices in every install package.
cp "$PROJECT_ROOT/LICENSE" "$PACKAGE_DIR/LICENSE"
cp "$PROJECT_ROOT/NOTICE" "$PACKAGE_DIR/NOTICE"

mkdir -p "$PACKAGE_DIR/runtime" "$PACKAGE_DIR/public/storage" "$PACKAGE_DIR/database"
VENDOR_PROVENANCE="composer-install"
if command -v "$COMPOSER_BIN" >/dev/null 2>&1; then
    "$COMPOSER_BIN" validate --working-dir="$PACKAGE_DIR" --strict
    "$COMPOSER_BIN" install \
        --working-dir="$PACKAGE_DIR" \
        --no-dev \
        --no-progress \
        --prefer-dist \
        --optimize-autoloader \
        --classmap-authoritative \
        --no-interaction
elif [[ -n "$REUSE_VENDOR_ARCHIVE" ]]; then
    if [[ ! -f "$REUSE_VENDOR_ARCHIVE" ]]; then
        printf 'Reusable vendor archive not found: %s\n' "$REUSE_VENDOR_ARCHIVE" >&2
        exit 2
    fi
    ARCHIVE_LOCK="$WORK_DIR/archive-composer.lock"
    if ! unzip -p "$REUSE_VENDOR_ARCHIVE" composer.lock > "$ARCHIVE_LOCK"; then
        printf 'Reusable vendor archive does not contain composer.lock: %s\n' "$REUSE_VENDOR_ARCHIVE" >&2
        exit 2
    fi
    if ! cmp -s "$PACKAGE_DIR/composer.lock" "$ARCHIVE_LOCK"; then
        printf 'Refusing to reuse vendor: composer.lock differs from %s\n' "$REUSE_VENDOR_ARCHIVE" >&2
        exit 2
    fi
    if ! unzip -q "$REUSE_VENDOR_ARCHIVE" 'vendor/*' -d "$PACKAGE_DIR"; then
        printf 'Unable to extract reusable vendor from: %s\n' "$REUSE_VENDOR_ARCHIVE" >&2
        exit 2
    fi
    # A reused optimized Composer tree may contain an authoritative class map
    # produced before newer first-party classes were added. Keep the verified
    # third-party dependency set, but let the existing app\\ PSR-4 mapping load
    # first-party classes from the current release source.
    php -r '
$path = $argv[1] . "/vendor/composer/autoload_real.php";
$contents = is_file($path) ? file_get_contents($path) : false;
if (!is_string($contents)) {
    fwrite(STDERR, "Reusable vendor is missing Composer autoload_real.php.\n");
    exit(1);
}
$needle = "\$loader->setClassMapAuthoritative(true);";
$count = substr_count($contents, $needle);
$updated = str_replace($needle, "", $contents);
if ($count > 1) {
    fwrite(STDERR, "Unable to normalize the reused Composer autoloader.\n");
    exit(1);
}
if ($count === 1 && file_put_contents($path, $updated) === false) {
    fwrite(STDERR, "Unable to write the normalized Composer autoloader.\n");
    exit(1);
}
' "$PACKAGE_DIR"
    VENDOR_PROVENANCE="reused-from-$(basename "$REUSE_VENDOR_ARCHIVE" .zip)-after-identical-composer-lock-verification-with-psr4-first-party-fallback"
else
    printf 'Composer executable not found: %s. Set REUSE_VENDOR_ARCHIVE only to a previously verified release with an identical composer.lock.\n' "$COMPOSER_BIN" >&2
    exit 2
fi
php -r '
$installed = require $argv[1] . "/vendor/composer/installed.php";
$versions = $installed["versions"] ?? [];
foreach (["topthink/think-dumper", "topthink/think-trace", "symfony/var-dumper"] as $package) {
    if (isset($versions[$package])) {
        fwrite(STDERR, "Development dependency leaked into release: {$package}\n");
        exit(1);
    }
}
' "$PACKAGE_DIR"
php "$ROOT_DIR/tests/support/verify_first_party_autoload.php" "$PACKAGE_DIR"
find "$PACKAGE_DIR" -name '._*' -delete
find "$PACKAGE_DIR" -name '.DS_Store' -delete
rm -f "$PACKAGE_DIR/runtime/install.lock"

php -r '
$root = $argv[1];
$installed = require $root . "/vendor/composer/installed.php";
$dependencies = [];
foreach (($installed["versions"] ?? []) as $name => $package) {
    if ($name === "topthink/think" || !isset($package["pretty_version"])) {
        continue;
    }
    $dependencies[$name] = (string) $package["pretty_version"];
}
ksort($dependencies, SORT_STRING);
$manifest = [
    "release" => $argv[2],
    "source_revision" => $argv[3],
    "source_date_epoch" => (int) $argv[4],
    "source_dirty" => $argv[5] === "1",
    "php_platform" => "8.3.6",
    "production_dependencies" => $dependencies,
    "vendor_provenance" => $argv[6],
];
file_put_contents(
    $root . "/BUILD_MANIFEST.json",
    json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n"
);
' "$PACKAGE_DIR" "$VERSION" "$SOURCE_REVISION" "$SOURCE_DATE_EPOCH" "$SOURCE_DIRTY" "$VENDOR_PROVENANCE"

# Production dependencies occasionally ship their own development suites and
# documentation. They are not runtime consumers and should not inflate the
# application release archive.
find "$PACKAGE_DIR/vendor" -type d \( -iname test -o -iname tests -o -iname docs -o -name .github \) \
    -prune -exec rm -rf {} +

(
    cd "$PACKAGE_DIR"
    zip -qr "$ARCHIVE" .
)

php -r '
$archive = $argv[1];
$zip = new ZipArchive();
if ($zip->open($archive) !== true) {
    fwrite(STDERR, "Unable to read release archive for file manifest.\n");
    exit(1);
}
$files = [];
for ($index = 0; $index < $zip->numFiles; $index++) {
    $name = $zip->getNameIndex($index);
    if (is_string($name)) {
        $files[] = $name;
    }
}
$zip->close();
sort($files, SORT_STRING);
file_put_contents($archive . ".files.txt", implode("\n", $files) . "\n");
file_put_contents(
    $archive . ".sha256",
    hash_file("sha256", $archive) . "  " . basename($archive) . "\n"
);
' "$ARCHIVE"

printf '%s\n' "$ARCHIVE" "$ARCHIVE.sha256" "$ARCHIVE.files.txt"
