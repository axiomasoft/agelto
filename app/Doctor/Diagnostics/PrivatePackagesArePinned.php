<?php

declare(strict_types=1);

namespace App\Doctor\Diagnostics;

use Illuminate\Support\Facades\Process;
use JsonException;
use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\Results\DiagnosticResult;
use stdClass;

final class PrivatePackagesArePinned extends Diagnostic
{
    /**
     * The allowlist mirrors CATALOGUE in docker/scripts/vendor_manifest.py: the exact package set of each
     * repository and whether its packages are pinned to dev-main or to a semantic version.
     */
    private const array Catalogue = [
        'azguard' => [
            'packages' => [
                'packages/core' => 'axiomasoft/azguard',
                'packages/filament' => 'axiomasoft/azguard-filament',
            ],
            'semver' => false,
        ],
        'proxyma' => [
            'packages' => [
                'packages/core' => 'axiomasoft/proxyma-core',
                'packages/filament' => 'axiomasoft/proxyma-filament',
            ],
            'semver' => true,
        ],
        'controllm' => [
            'packages' => [
                'packages/core' => 'axiomasoft/controllm-core',
                'packages/filament' => 'axiomasoft/controllm-filament',
                'packages/proxyma-bridge' => 'axiomasoft/controllm-proxyma-bridge',
            ],
            'semver' => true,
        ],
        'browsehub' => [
            'packages' => [
                'packages/core' => 'axiomasoft/browsehub-core',
                'packages/filament' => 'axiomasoft/browsehub-filament',
                'packages/proxyma-bridge' => 'axiomasoft/browsehub-proxyma-bridge',
            ],
            'semver' => true,
        ],
        'packman' => [
            'packages' => [
                'packages/core' => 'axiomasoft/packman',
                'packages/schema' => 'axiomasoft/packman-schema',
                'packages/plugins' => 'axiomasoft/packman-plugins',
                'packages/panels' => 'axiomasoft/packman-panels',
                'packages/filament' => 'axiomasoft/packman-filament',
            ],
            'semver' => true,
        ],
    ];

    private const string Semver = '/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)'
        .'(?:-(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*)?'
        .'(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z/';

    public string $name = 'Private packages are pinned';

    public string $group = 'agelto-release';

    public function check(): DiagnosticResult
    {
        $path = base_path(path: 'docker/private-vendors.lock.json');
        $manifest = is_file($path) ? @file_get_contents($path) : false;

        if (! is_string($manifest) || ($repositories = $this->readClosedManifest($manifest)) === null) {
            return $this->fail('missing');
        }

        if (app()->environment('production')) {
            $attestation = @file_get_contents('/usr/share/agelto/vendor-lock.sha');

            return is_string($attestation)
                && hash_equals(hash('sha256', $manifest), trim($attestation))
                && $this->packagesAreInstalled($repositories)
                ? $this->pass('pinned')
                : $this->fail('missing');
        }

        $environment = ['GIT_CONFIG_COUNT' => (string) count($repositories)];
        foreach (array_keys($repositories) as $index => $key) {
            $environment["GIT_CONFIG_KEY_{$index}"] = 'safe.directory';
            $environment["GIT_CONFIG_VALUE_{$index}"] = base_path(path: "local/vendors/{$key}");
        }

        return Process::env($environment)
            ->run(['bash', base_path(path: 'docker/scripts/vendor-sync.sh'), '--check'])->successful()
            ? $this->pass('pinned')
            : $this->fail('missing');
    }

    /** @return array<string, list<string>>|null */
    private function readClosedManifest(string $manifest): ?array
    {
        try {
            $value = json_decode(json: $manifest, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! $value instanceof stdClass
            || count(get_object_vars($value)) !== 2
            || ($value->version ?? null) !== 2
            || ! is_array($value->repositories ?? null)
            || count($value->repositories) !== count(self::Catalogue)) {
            return null;
        }

        $repositories = [];
        foreach ($value->repositories as $row) {
            if (! $row instanceof stdClass || count(get_object_vars($row)) !== 4) {
                return null;
            }

            $key = $row->key ?? null;
            $repository = $row->repository ?? null;
            $commit = $row->commit ?? null;
            $packages = $row->packages ?? null;

            if (! is_string($key) || ! isset(self::Catalogue[$key]) || isset($repositories[$key])
                || ! $repository instanceof stdClass || count(get_object_vars($repository)) !== 2
                || ($repository->host ?? null) !== 'github.com'
                || ($repository->path ?? null) !== "axiomasoft/{$key}"
                || ! is_string($commit) || preg_match('/\A[0-9a-f]{40}\z/', $commit) !== 1
                || $commit === str_repeat('0', 40)
                || ! is_array($packages)) {
                return null;
            }

            $names = $this->packageNames(packages: $packages, key: $key);
            if ($names === null) {
                return null;
            }

            $repositories[$key] = $names;
        }

        return $repositories;
    }

    /**
     * @param  array<mixed>  $packages
     * @return list<string>|null
     */
    private function packageNames(array $packages, string $key): ?array
    {
        $catalogue = self::Catalogue[$key] ?? null;
        if ($catalogue === null) {
            return null;
        }
        $expectedNames = $catalogue['packages'];

        $names = [];
        foreach ($packages as $package) {
            if (! $package instanceof stdClass || count(get_object_vars($package)) !== 3) {
                return null;
            }

            $path = $package->path ?? null;
            if (! is_string($path) || ! isset($expectedNames[$path])
                || ($package->name ?? null) !== $expectedNames[$path]
                || ! $this->versionIsPinned($package->version ?? null, semver: $catalogue['semver'])) {
                return null;
            }

            $names[] = $expectedNames[$path];
            unset($expectedNames[$path]);
        }

        return $expectedNames === [] ? $names : null;
    }

    private function versionIsPinned(mixed $version, bool $semver): bool
    {
        return $semver
            ? is_string($version) && preg_match(self::Semver, $version) === 1
            : $version === 'dev-main';
    }

    /** @param array<string, list<string>> $repositories */
    private function packagesAreInstalled(array $repositories): bool
    {
        foreach ($repositories as $packages) {
            foreach ($packages as $name) {
                if (! is_dir(base_path(path: "vendor/{$name}"))) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function messages(): array
    {
        return [
            'pinned' => 'Private packages match the closed manifest and build attestation.',
            'missing' => 'Private package pin is invalid or unavailable. Run make vendor:sync and rebuild the release image.',
        ];
    }
}
