<?php

declare(strict_types=1);

namespace Tamedevelopers\Support;

use ZipArchive;
use FilesystemIterator;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use Tamedevelopers\Support\Capsule\File;
use Tamedevelopers\Support\Traits\TameTrait;

class Zip {

    use TameTrait;

    /**
     * @var string|null The path to the current archive file
     */
    private $archivePath;

    /**
     * @var string|null The source path for compression
     */
    private $sourcePath;

    /**
     * @var bool Whether the source has been compressed into additional formats
     */
    private $compressed = false;

    /**
     * @var string|null The last created archive path (static)
     */
    private static $lastArchivePath = null;

    /**
     * Constructor
     *
     * @param string|null $sourcePath The source path
     * @param string|null $archivePath The path to the archive file
     */
    public function __construct($sourcePath = null, $archivePath = null)
    {
        $this->sourcePath = $sourcePath;
        $this->archivePath = $archivePath;
    }

    /**
     * Get the path to the current archive file.
     *
     * @return string|null
     */
    public function getArchivePath()
    {
        return $this->archivePath;
    }

    /**
     * Get the last created archive path (static).
     *
     * @return string|null
     */
    public static function getLastArchivePath()
    {
        return self::$lastArchivePath;
    }

    /**
     * Check if the source has been compressed into additional formats.
     *
     * @return bool
     */
    public function isCompressed()
    {
        return $this->compressed;
    }

    /**
     * Zip a file or folder.
     *
     * @param string $sourcePath The path to the file or folder to zip.
     * - [base path will be automatically added]
     *
     * @param string $destinationZip The path for the resulting zip file.
     * - [base path will be automatically added]
     *
     * @param int $level Compression level (0-9, default 0 for no compression).
     * @return Zip Returns a new Zip instance.
     */
    public static function zip($sourcePath, $destinationZip, $level = 0)
    {
        $sourcePath     = self::resolvePath($sourcePath);
        $destinationZip = self::resolvePath($destinationZip);

        $result = self::createZip($sourcePath, $destinationZip, (int) $level);

        return self::result($sourcePath, $result ? $destinationZip : null);
    }

    /**
     * Gzip a file.
     *
     * @param string $sourcePath The path to the file to gzip.
     * @param string $destinationGz The path for the resulting gz file.
     * @param int $level Compression level (0-9, default 9).
     * @return Zip Returns a new Zip instance.
     */
    public static function gzip($sourcePath, $destinationGz, $level = 9)
    {
        $sourcePath    = self::resolvePath($sourcePath);
        $destinationGz = self::resolvePath($destinationGz);

        // Gzip is not supported for directories
        $result = self::createGzip($sourcePath, $destinationGz, (int) $level);

        return self::result($sourcePath, $result ? $destinationGz : null);
    }

    /**
     * Compress the source into gzip format using the archive path as base.
     * A zip archive is also rebuilt with the same level.
     *
     * @param int $level Compression level (0-9, default 9).
     * @return Zip Returns $this.
     */
    public function compress($level = 9)
    {
        $this->compressed = false;

        if (!$this->sourcePath || !$this->archivePath) {
            return $this;
        }

        $info   = pathinfo($this->archivePath);
        $gzPath = $info['dirname'] . '/' . $info['filename'] . '.gz';

        if (is_file($this->sourcePath) && self::createGzip($this->sourcePath, $gzPath, (int) $level)) {
            $this->compressed = true;
        }

        if (strtolower($info['extension'] ?? '') === 'zip'
            && self::createZip($this->sourcePath, $this->archivePath, (int) $level)) {
            $this->compressed = true;
        }

        return $this;
    }

    /**
     * Unzip a file or folder.
     *
     * @param  string $sourcePath
     * - [base path will be automatically added]
     *
     * @param  string $destination
     * - [base path will be automatically added]
     *
     * @return bool
     */
    public static function unzip($sourcePath, $destination)
    {
        $sourcePath  = self::resolvePath($sourcePath);
        $destination = self::resolvePath($destination);

        if (File::isDirectory($sourcePath)) {
            return self::unzipFolder($sourcePath, $destination);
        }

        if (!is_file($sourcePath)) {
            return false;
        }

        return match (strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION))) {
            'zip'   => self::unzipFile($sourcePath, $destination),
            'gz'    => self::unzipGz($sourcePath, $destination),
            default => false,
        };
    }

    /**
     * Download Archive File (zip, gz)
     *
     * @param  bool $unlink
     * @return void
     */
    public function download($unlink = true)
    {
        if (!$this->archivePath) {
            return;
        }

        $filePath = self::resolvePath($this->archivePath);

        if (!is_file($filePath) || headers_sent()) {
            return;
        }

        $contentType = match (strtolower(pathinfo($filePath, PATHINFO_EXTENSION))) {
            'zip'   => 'application/zip',
            'gz'    => 'application/gzip',
            default => 'application/octet-stream'
        };

        // buffered output would corrupt the file
        while (ob_get_level() > 0 && @ob_end_clean()) {
        }

        header("Content-Type: {$contentType}");
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', basename($filePath)) . '"');
        header('Content-Length: ' . filesize($filePath));

        // delete only after the whole file was sent
        if (readfile($filePath) === filesize($filePath) && $unlink) {
            File::delete($filePath);
        }
    }

    /**
     * Add the base path once, even if it is already there.
     */
    private static function resolvePath(mixed $path): string
    {
        $path = (string) $path;
        $base = rtrim(str_replace('\\', '/', (string) self::getBasePath('')), '/');

        if ($base !== '' && str_starts_with(str_replace('\\', '/', $path), $base . '/')) {
            return $path;
        }

        return (string) self::getBasePath($path);
    }

    /**
     * Build the result instance and remember the last archive.
     */
    private static function result(string $sourcePath, ?string $archivePath): self
    {
        self::$lastArchivePath = $archivePath;

        return new self($sourcePath, $archivePath);
    }

    /**
     * Create the parent folder of a file.
     */
    private static function ensureDirectory(string $directory): bool
    {
        if (!File::isDirectory($directory)) {
            File::makeDirectory($directory, 0755, true);
        }

        return File::isDirectory($directory);
    }

    /**
     * True when both paths point to the same existing file.
     */
    private static function isSameFile(string $first, string $second): bool
    {
        $real = realpath($first);

        return $real !== false && $real === realpath($second);
    }

    /**
     * Build a zip in a temporary file, so a failure keeps the old archive.
     */
    private static function createZip(string $source, string $destination, int $level): bool
    {
        if (!file_exists($source) || File::isDirectory($destination)
            || self::isSameFile($source, $destination) || !self::ensureDirectory(dirname($destination))) {
            return false;
        }

        $temp = $destination . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $zip  = new ZipArchive();

        if ($zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return false;
        }

        $added = File::isDirectory($source)
            ? self::zipFolder($zip, $source, [$destination, $temp], $level)
            : self::addToZip($zip, $source, basename($source), $level);

        if ($zip->close() && $added && is_file($temp) && @rename($temp, $destination)) {
            return true;
        }

        if (is_file($temp)) {
            File::delete($temp);
        }

        return false;
    }

    /**
     * Add one file. Level 0 stores it without compression.
     */
    private static function addToZip(ZipArchive $zip, string $file, string $name, int $level): bool
    {
        $level = max(0, min(9, $level));

        return $zip->addFile($file, $name)
            && $zip->setCompressionName($name, $level === 0 ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE, $level);
    }

    /**
     * Add a folder's contents, including empty folders.
     */
    private static function zipFolder(ZipArchive $zip, string $folder, array $skip, int $level): bool
    {
        $skip  = array_map(fn($path) => self::normalize($path), $skip);

        /** @var RecursiveIteratorIterator|RecursiveDirectoryIterator $files */
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($files as $file) {
            // relative to the folder, with "/" on every system
            $name = str_replace('\\', '/', $files->getSubPathname());

            if ($file->isDir()) {
                $zip->addEmptyDir($name);
            } elseif (!in_array(self::normalize($file->getPathname()), $skip, true)
                && !self::addToZip($zip, $file->getPathname(), $name, $level)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Comparable path, also for files that do not exist yet.
     */
    private static function normalize(string $path): string
    {
        $directory = realpath(dirname($path)) ?: dirname($path);

        return str_replace('\\', '/', $directory) . '/' . basename($path);
    }

    /**
     * Stream a file into gzip without loading it into memory.
     */
    private static function createGzip(string $source, string $destination, int $level): bool
    {
        if (!is_file($source) || File::isDirectory($destination)
            || self::isSameFile($source, $destination) || !self::ensureDirectory(dirname($destination))) {
            return false;
        }

        $temp   = $destination . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $input  = fopen($source, 'rb');
        $output = $input ? gzopen($temp, 'wb' . max(0, min(9, $level))) : false;
        $done   = false;

        if ($output) {
            $done = true;
            while (!feof($input)) {
                $chunk = fread($input, 1048576);
                if ($chunk === false || ($chunk !== '' && gzwrite($output, $chunk) !== strlen($chunk))) {
                    $done = false;
                    break;
                }
            }
            $done = gzclose($output) && $done;
        }

        if ($input) {
            fclose($input);
        }

        if ($done && @rename($temp, $destination)) {
            return true;
        }

        if (is_file($temp)) {
            File::delete($temp);
        }

        return false;
    }

    /**
     * Unzip a zip file. Archives with paths outside the destination are refused.
     *
     * @param string $file The path to the zip file.
     * @param string $destination The directory to extract into.
     * @return bool
     */
    private static function unzipFile($file, $destination)
    {
        $zip = new ZipArchive();

        if ($zip->open($file) !== true) {
            return false;
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));

            if (preg_match('~^/|^[a-z]:|(^|/)\.\.(/|$)~i', $name)) {
                $zip->close();
                return false;
            }
        }

        $result = self::ensureDirectory($destination) && $zip->extractTo($destination);
        $zip->close();

        return $result;
    }

    /**
     * Copy a folder and its contents.
     *
     * @param string $sourceFolder The folder to copy.
     * @param string $destination The directory to copy into.
     * @return bool
     */
    private static function unzipFolder($sourceFolder, $destination)
    {
        if (!self::ensureDirectory($destination)) {
            return false;
        }

        // copying a folder into itself would never end
        $from = rtrim(str_replace('\\', '/', (string) realpath($sourceFolder)), '/') . '/';
        $to   = rtrim(str_replace('\\', '/', (string) realpath($destination)), '/') . '/';
        if (str_starts_with($to, $from)) {
            return false;
        }

        /** @var RecursiveIteratorIterator|RecursiveDirectoryIterator $files */
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceFolder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($files as $file) {
            $target = rtrim($destination, '/\\') . '/' . $files->getSubPathname();

            if ($file->isDir()) {
                if (!self::ensureDirectory($target)) {
                    return false;
                }
            } elseif (!copy($file->getPathname(), $target)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Unzip a gz file.
     *
     * @param string $file The path to the gz file.
     * @param string $destination A directory or a file path.
     * @return bool
     */
    private static function unzipGz($file, $destination)
    {
        $target = File::isDirectory($destination)
            ? rtrim($destination, '/\\') . '/' . pathinfo($file, PATHINFO_FILENAME)
            : $destination;

        if (self::isSameFile($file, $target) || !self::ensureDirectory(dirname($target))) {
            return false;
        }

        // gzopen would silently read a file that is not gzip
        if (file_get_contents($file, false, null, 0, 2) !== "\x1f\x8b") {
            return false;
        }

        $input  = gzopen($file, 'rb');
        $temp   = $target . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $output = $input ? fopen($temp, 'wb') : false;
        $done   = false;

        if ($output) {
            $done = true;
            while (!gzeof($input)) {
                $chunk = gzread($input, 1048576);
                if ($chunk === false || fwrite($output, $chunk) !== strlen($chunk)) {
                    $done = false;
                    break;
                }
            }
            $done = fclose($output) && $done;
        }

        if ($input) {
            gzclose($input);
        }

        if ($done && @rename($temp, $target)) {
            return true;
        }

        if (is_file($temp)) {
            File::delete($temp);
        }

        return false;
    }

}