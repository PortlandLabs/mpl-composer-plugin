<?php

declare(strict_types=1);

namespace PortlandLabs\MatomoMarketplacePlugin;

use Composer\Cache;
use Composer\Config;
use Composer\IO\IOInterface;
use Composer\Package\Loader\ArrayLoader;
use Composer\Package\Package;
use Composer\Repository\ArrayRepository;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\Constraint\MultiConstraint;
use Composer\Semver\Intervals;
use Composer\Util\HttpDownloader;
use PortlandLabs\MatomoMarketplacePlugin\Model\MatomoPlugin;

final class MatomoPluginRepository extends ArrayRepository
{
    protected const API = 'https://plugins.matomo.org';
    protected const API_VERSION = '2.0';

    /**
     * A list of packages names and versions that we don't complain about
     */
    protected const KNOWN_FAILURES = [
        'SARAVANA1501/TrackerJsCdnSync' => [
            '0.0.7-2',
            '0.0.7-3',
        ],
    ];

    public function __construct(
        protected Config $config,
        protected Cache $cache,
        protected IOInterface $io,
        protected ArrayLoader $loader,
        protected HttpDownloader $downloader,
        protected ?ConstraintInterface $matomoConstraint = null,
    ) {
        parent::__construct([]);
    }

    #[\Override]
    protected function initialize(): void
    {
        $this->packages = [];
        $packages = $this->mergeVersions(array_map(MatomoPlugin::fromJsonData(...), $this->fetchPlugins()));

        /** @var MatomoPlugin $package */
        foreach ($packages as $package) {
            /**
             * @TODO Support bundles
             */
            if (!$package->isDownloadable || $package->isBundle) {
                continue;
            }

            if ($package->owner === '' || $package->name === '' || $package->versions === []) {
                continue;
            }

            $handle = $package->getMplHandle();
            foreach ($package->versions as $version) {
                $pkgName = "{$package->owner}/{$package->name}";
                $debugName = "{$pkgName}@{$version->name}";
                $knownFailures = $this::KNOWN_FAILURES[$pkgName] ?? [];
                if (in_array($version->name, $knownFailures, true)) {
                    $this->io->debug("Skipping known failure {$debugName}");
                    continue;
                }

                if ($version->download === '') {
                    continue;
                }

                $packageData = [
                    'name' => $handle,
                    'extra' => [
                        'mpl' => [
                            'name' => $package->name,
                            'owner' => $package->owner,
                        ],
                    ],
                    'description' => $package->description,
                    'version' => $version->name,
                    'keywords' => [
                        ...$package->keywords,
                        ...$package->type->keywords(),
                    ],
                    'homepage' => $package->homepage,
                    'type' => $package->type->composerType(),
                    'time' => $version->release,
                    'dist' => [
                        'url' => $this::API . $version->download,
                        'type' => 'mpl-plugin', // This is the download type, not the package type
                    ],
                    'require' => [
                        'php' => $version->requires['php'] ?? '*',
                    ],
                ];

                if ($version->license !== '') {
                    $packageData['license'] = $version->license;
                }

                $matomoRequirement = $version->requires['matomo'] ?? $version->requires['piwik'] ?? null;
                if ($matomoRequirement !== null) {
                    $packageData['require']['mpl/matomo'] = $matomoRequirement;
                }

                try {
                    $pkg = $this->loader->load($packageData);
                    if (!$pkg instanceof Package) {
                        throw new \RuntimeException('Invalid type returned from loading plugin package json.');
                    }

                    $this->addPackage($pkg);
                } catch (\Throwable $e) {
                    $this->io->debug('Unable to load ' . $debugName . ': ' . $e->getMessage());
                }
            }
        }
    }

    /**
     * The marketplace lists only the newest build of each plugin for the Matomo version it is
     * asked about, so query once per Matomo major the root package allows.
     *
     * @return list<array<string, mixed>>
     */
    protected function fetchPlugins(): array
    {
        $queries = array_map(
            static fn(int $major): array => ['piwik' => "{$major}.99.0"],
            $this->matomoMajors(),
        );

        $plugins = [];
        foreach ($this->fetchJson(array_map(fn(array $query): string => $this->apiUrl('/plugins', $query), $queries ?: [[]])) as $json) {
            array_push($plugins, ...($json['plugins'] ?? []));
        }

        return $plugins;
    }

    /**
     * @return list<int>
     */
    protected function matomoMajors(): array
    {
        if ($this->matomoConstraint === null) {
            return [];
        }

        $majors = [];
        foreach (Intervals::get($this->matomoConstraint)['numeric'] as $interval) {
            $low = (int) $interval->getStart()->getVersion();
            $end = $interval->getEnd()->getVersion();
            // An open upper bound also takes the next major
            $high = $end === PHP_INT_MAX . '.0.0.0' ? $low + 1 : (int) $end;
            for ($major = $low; $major <= $high; $major++) {
                $range = new MultiConstraint([
                    new Constraint('>=', "{$major}.0.0.0-dev"),
                    new Constraint('<', ($major + 1) . '.0.0.0-dev'),
                ]);
                if ($this->matomoConstraint->matches($range)) {
                    $majors[$major] = $major;
                }
            }
        }

        return array_values($majors);
    }

    /**
     * @param MatomoPlugin[] $plugins
     * @return MatomoPlugin[]
     */
    protected function mergeVersions(array $plugins): array
    {
        $merged = [];
        foreach ($plugins as $plugin) {
            $key = "{$plugin->owner}/{$plugin->name}";
            $merged[$key] = isset($merged[$key]) ? $merged[$key]->withVersions($plugin->versions) : $plugin;
        }

        return array_values($merged);
    }

    /**
     * Fetches the uris concurrently.
     *
     * @param list<string> $uris
     * @return list<array<array-key, mixed>>
     */
    protected function fetchJson(array $uris, int $ttl = 600): array
    {
        $results = [];
        $promises = [];
        $error = null;
        foreach ($uris as $i => $uri) {
            $cacheKey = 'mpl/' . hash('sha256', $uri) . '.json';
            $cacheAge = $this->cache->getAge($cacheKey);
            if ($cacheAge !== false && $cacheAge < $ttl) {
                $results[$i] = (string) $this->cache->read($cacheKey);
                continue;
            }

            $promises[] = $this->downloader->add($uri, Util::authOptions($this->config))->then(
                function ($response) use ($i, $cacheKey, &$results): void {
                    $body = $response->getBody();
                    if ($body === null) {
                        throw new \RuntimeException('Failed to fetch json.');
                    }

                    $this->cache->write($cacheKey, $body);
                    $results[$i] = $body;
                },
                function (\Throwable $e) use (&$error): void {
                    $error ??= $e;
                },
            );
        }

        if ($promises !== []) {
            $this->io->write('<info>Loading matomo plugins...</info>');
            $this->downloader->wait();
        }

        if ($error !== null) {
            throw $error;
        }

        ksort($results);
        return array_map(
            static fn(string $body): array => json_decode($body, true, flags: JSON_THROW_ON_ERROR),
            array_values($results),
        );
    }

    /**
     * @param string $path
     * @param array<string, string> $query
     * @return string
     */
    protected function apiUrl(string $path, array $query = []): string
    {
        $separator = str_contains((string) $this::API, '?') ? '&' : '?';
        $path = ltrim($path, '/');
        $api = rtrim((string) $this::API, '/') . '/api';
        $version = $this::API_VERSION;
        return "{$api}/{$version}/{$path}{$separator}" . http_build_query($query);
    }

    #[\Override]
    public function getRepoName(): string
    {
        return 'Matomo';
    }
}
