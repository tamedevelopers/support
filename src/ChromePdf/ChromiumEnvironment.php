<?php

declare(strict_types=1);

namespace Tamedevelopers\Support\ChromePdf;

use HeadlessChromium\AutoDiscover;

/**
 * Detects runtime environment (Docker vs host) and resolves the Chromium/Chrome binary.
 */
final class ChromiumEnvironment
{

    /**
     * Check if the environment is running in a Docker container.
     *
     * @return bool
     */
    public function isDocker(): bool
    {
        if (@is_file(tbase_path('.dockerenv'))) {
            return true;
        }

        if (!@is_readable('/proc/self/cgroup')) {
            return false;
        }

        $cgroup = @file_get_contents('/proc/self/cgroup');

        return is_string($cgroup) && str_contains($cgroup, 'docker');
    }

    /**
     * Check if the environment is running on Windows.
     *
     * @return bool
     */
    public function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    /**
     * Check if the environment is running on Linux.
     *
     * @return bool
     */
    public function isLinux(): bool
    {
        return PHP_OS_FAMILY === 'Linux';
    }

    /**
     * Check if the environment is running on macOS.
     *
     * @return bool
     */
    public function isDarwin(): bool
    {
        return PHP_OS_FAMILY === 'Darwin';
    }

    /**
     * Check if the environment is running on Windows and not in a Docker container.
     *
     * @return bool
     */
    public function isWindowAndNotDocker(): bool
    {
        return $this->isWindows() && !$this->isDocker();
    }

    /**
     * Get the launch options for the Chromium browser.
     *
     * @return array<string, mixed>
     */
    public function getLaunchOptions(): array
    {
        $options = [
            // Use new headless mode via flag; avoid chrome-php legacy --headless.
            'headless' => false,
            // Fail fast; chrome-php default is 30s — avoid long stalls when Chrome is missing or blocked
            'startupTimeout' => 30,
            'customFlags' => [
                '--headless=new',
                '--no-first-run',
                '--disable-extensions',
                '--mute-audio',
                '--disable-background-timer-throttling',
                '--disable-renderer-backgrounding',
                '--disable-backgrounding-occluded-windows',
                // Allow file:// assets referenced by local HTML rendered via setHtml()+<base href="file://...">.
                '--allow-file-access-from-files',
            ],
        ];

        if ($this->isDocker()) {
            $options['noSandbox'] = true;
            // Shared-memory pressure in containers; headless already passes --disable-gpu
            $options['customFlags'][] = '--disable-dev-shm-usage';
        }

        return $options;
    }

    /**
     * Returns an executable path, or null to let {@see \HeadlessChromium\BrowserFactory} auto-discover.
     *
     * @return string|null
     */
    public function resolveChromeBinary(): ?string
    {
        $fromEnv = getenv('CHROME_PATH') ?: getenv('CHROMIUM_PATH');
        if (is_string($fromEnv) && $fromEnv !== '' && $this->isExecutablePath($fromEnv)) {
            return $fromEnv;
        }

        $candidates = [];

        if ($this->isDocker()) {
            $candidates = [
                '/usr/bin/chromium',
                '/usr/bin/chromium-browser',
                '/usr/bin/google-chrome',
                '/usr/bin/google-chrome-stable',
            ];
        } elseif ($this->isWindows()) {
            $candidates = [
                getenv('ProgramFiles') . '\\Google\\Chrome\\Application\\chrome.exe',
                getenv('ProgramFiles(x86)') . '\\Google\\Chrome\\Application\\chrome.exe',
                'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
                'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
            ];
        } elseif ($this->isDarwin()) {
            $candidates = [
                '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
                '/Applications/Chromium.app/Contents/MacOS/Chromium',
            ];
        } else {
            $candidates = [
                '/usr/bin/google-chrome-stable',
                '/usr/bin/google-chrome',
                '/usr/bin/chromium',
                '/usr/bin/chromium-browser',
            ];
        }

        foreach ($candidates as $path) {
            if (!is_string($path) || $path === '') {
                continue;
            }
            if ($this->isExecutablePath($path)) {
                return $path;
            }
        }

        $guessed = (new AutoDiscover())->guessChromeBinaryPath();
        if ($this->isExecutablePath($guessed)) {
            return $guessed;
        }

        return null;
    }

    /**
     * Check if the path is an executable path.
     *
     * @param string $path
     * @return bool
     */
    private function isExecutablePath(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return true;
        }

        return is_executable($path);
    }
}
