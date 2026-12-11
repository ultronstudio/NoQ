<?php

namespace App\Support;

/**
 * Version metadata written into build.json by scripts/build-release.sh.
 * Absent in a development checkout.
 */
class BuildInfo
{
    /**
     * @return array{version: string|null, commit: string|null, built_at: string|null}
     */
    public function get(): array
    {
        $path = base_path('build.json');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $value = fn (string $key): ?string => is_array($data) && is_string($data[$key] ?? null) ? $data[$key] : null;

        return [
            'version' => $value('version'),
            'commit' => $value('commit'),
            'built_at' => $value('built_at'),
        ];
    }
}
