<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$buildScript = (string) file_get_contents($root . '/scripts/build-release.sh');

foreach (['drawflow', 'fabric'] as $retiredDependency) {
    if (is_dir($root . '/public/static/vendor/' . $retiredDependency)) {
        throw new RuntimeException('Retired canvas dependency remains: ' . $retiredDependency);
    }
    if (str_contains($buildScript, $retiredDependency)) {
        throw new RuntimeException('Release script still references retired canvas dependency: ' . $retiredDependency);
    }
}

if (!str_contains($buildScript, "--exclude '/vendor/'")) {
    throw new RuntimeException('Composer vendor exclusion must be anchored to the release root.');
}
echo "release_frontend_dependencies: ok\n";
