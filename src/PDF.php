<?php

declare(strict_types=1);

namespace Tamedevelopers\Support;

use Exception;
use Dompdf\Dompdf;
use Dompdf\Options;
use Tamedevelopers\Support\Env;
use Tamedevelopers\Support\Server;
use Tamedevelopers\Support\Capsule\File;
use Tamedevelopers\Support\Capsule\Manager;
use Tamedevelopers\Support\Capsule\CustomException;
use Tamedevelopers\Support\Traits\TameTrait;

/**
 * PDF Wrapper with two engines:
 * - chrome: Chrome/Chromium/Edge installed on the server. Flexbox, grid and modern CSS.
 * - dompdf: composer require dompdf/dompdf. CSS 2.1 only (no flexbox or grid).
 * @link https://github.com/dompdf/dompdf/blob/v0.8.2/src/Adapter/CPDF.php#L45
 * @link https://github.com/dompdf/dompdf
 */ 
class PDF{

    use TameTrait;

    /**
     * options
     *
     * @var array
     */
    private static $options = [];

    /**
     * Create PDF From HTML STRING
     *
     * @param  array $options
     * - Keys [content|paper_size|paper_type|output|destination|title|delete|engine]
     *
     * - `paper_type` key value --- [portrait|landscape]
     * - `paper_size` key value --- [letter|legal|A4|array(0,0,width_pt,height_pt)]
     * - `output` key value --- [view|preview|save|download]
     * - `engine` key value --- [auto|chrome|dompdf]
     * - `chromePath` full path to chrome/msedge, if not found automatically
     * - `timeout` seconds allowed for Chrome (default 60)
     * - `isRemoteEnabled` allow http(s) images, fonts and stylesheets
     * - `verifySsl` dompdf only, set false for local self-signed certificates
     *
     * @return string|null  Path of the PDF
     */
    public static function create(array $options = [])
    {
        self::$options = array_merge([
            'content'         => '',
            'paper_size'      => 'A4',
            'paper_type'      => 'portrait',
            'destination'     => strtotime('now') . '.pdf',
            'output'          => 'preview',
            'title'           => null,
            'delete'          => true,
            'engine'          => 'auto',
            'chromePath'      => null,
            'timeout'         => 60,
            'verifySsl'       => true,
            'isRemoteEnabled' => false,
            'isFontSubsettingEnabled' => true,
            'isHtml5ParserEnabled' => true,
        ], $options);

        // Get the destination path
        $destination = self::stringReplacer(self::$options['destination']);

        $dir = dirname($destination);
        if(!File::isDirectory($dir)){
            File::makeDirectory($dir, 0755, true);
        }

        // if title is empty, then use the file name as title
        if(empty(self::$options['title'])){
            self::$options['title'] = pathinfo($destination, PATHINFO_FILENAME);
        }

        $engine = self::$options['engine'];
        $chrome = $engine === 'dompdf' ? null : self::findChrome();

        if($engine === 'chrome' && !$chrome){
            throw new CustomException('Chrome not found or proc_open is disabled. Set the `chromePath` option or CHROME_PATH.');
        }

        $pdf = $chrome
            ? self::renderWithChrome($chrome, self::$options['content'])
            : self::renderWithDompdf(self::$options['content']);

        // Render PDF output to browser
        if(in_array(self::$options['output'], ['preview', 'view']))
        {
            File::put($destination, $pdf);
            Tame::readPDFToBrowser($destination, self::$options['delete']);
        }

        // Save PDF to server only
        elseif(in_array(self::$options['output'], ['save', 'saves', 'getsave']))
        {
            File::put($destination, $pdf);
        }

        // Send PDF to browser for download
        elseif(in_array(self::$options['output'], ['download', 'downloads']))
        {
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', basename($destination)) . '"');
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
        }

        return $destination;
    }

    /**
     * READ PDF To Server
     *
     * @param  string $path
     * [Absolute path to PDF file]
     *
     * @return void
     */
    public static function read(string $path)
    {
        Tame::readPDFToBrowser($path);
    }

    /**
     * Add markup to the <head>, creating the document structure if needed
     */
    private static function prepareHtml(string $html, string $headExtra = '')
    {
        $head = '<meta charset="utf-8">' . $headExtra;

        if (!preg_match('/<title\b/i', $html)) {
            $head .= '<title>' . htmlspecialchars((string) self::$options['title']) . '</title>';
        }

        // put ours first, so the page's own styles can override them
        foreach (['/<head\b[^>]*>/i', '/<html\b[^>]*>/i'] as $index => $pattern) {
            if (preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE)) {
                $position = $match[0][1] + strlen($match[0][0]);
                $insert = $index === 0 ? $head : '<head>' . $head . '</head>';

                return substr_replace($html, $insert, $position, 0);
            }
        }

        return '<!DOCTYPE html><html><head>' . $head . '</head><body>' . $html . '</body></html>';
    }

    /**
     * Render with headless Chrome. The HTML is passed through untouched.
     */
    private static function renderWithChrome(string $chrome, string $html)
    {
        $size = self::$options['paper_size'];
        $size = is_array($size)
            ? ((float) $size[2]) . 'pt ' . ((float) $size[3]) . 'pt'
            : preg_replace('/[^a-z0-9]/i', '', $size) . ' ' . (self::$options['paper_type'] === 'landscape' ? 'landscape' : 'portrait');

        // block scripts and, unless allowed, all network requests
        $remote = self::$options['isRemoteEnabled'] ? ' http: https:' : '';
        $policy = "default-src 'none'; style-src 'unsafe-inline' file: data:{$remote}; "
                . "img-src file: data:{$remote}; font-src file: data:{$remote}; base-uri file:";

        $head = '<meta http-equiv="Content-Security-Policy" content="' . $policy . '">'
              . "<style>@page { size: {$size}; margin: 12mm; } "
              . 'html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }</style>';

        // lets relative image and css paths resolve from the public folder
        if (!preg_match('/<base\b/i', $html)) {
            $head .= '<base href="' . self::fileUrl(rtrim(Server::cleanServerPath(public_path('\\')), '/\\')) . '/">';
        }

        $work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pdf_' . bin2hex(random_bytes(8));
        mkdir($work, 0700, true);

        try {
            $input  = $work . DIRECTORY_SEPARATOR . 'page.html';
            $output = $work . DIRECTORY_SEPARATOR . 'page.pdf';
            $log    = $work . DIRECTORY_SEPARATOR . 'chrome.log';

            file_put_contents($input, self::prepareHtml($html, $head));

            $command = [
                $chrome,
                '--headless',
                '--disable-gpu',
                '--no-first-run',
                '--disable-extensions',
                '--disable-background-networking',
                '--disable-component-update',
                '--user-data-dir=' . $work . DIRECTORY_SEPARATOR . 'profile',
                '--no-pdf-header-footer',
                '--virtual-time-budget=10000',
                '--print-to-pdf=' . $output,
            ];

            // Chrome refuses to start as root with its sandbox
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                $command[] = '--no-sandbox';
            }

            $command[] = self::fileUrl($input);

            // log to a file: reading pipes can hang on Windows
            $process = proc_open($command, [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
            if (!is_resource($process)) {
                throw new CustomException('Unable to start Chrome.');
            }

            $deadline = microtime(true) + (int) self::$options['timeout'];
            while (proc_get_status($process)['running']) {
                if (microtime(true) > $deadline) {
                    proc_terminate($process);
                    proc_close($process);
                    throw new CustomException('Chrome timed out while creating the PDF.');
                }
                usleep(50000);
            }
            proc_close($process);

            if (!is_file($output) || filesize($output) === 0) {
                throw new CustomException('Chrome could not create the PDF: ' . (string) @file_get_contents($log));
            }

            return file_get_contents($output);
        } finally {
            self::removeDirectory($work);
        }
    }

    /**
     * Render with Dompdf (fallback)
     */
    private static function renderWithDompdf(string $html)
    {
        $options = self::isDOMPDFInstalled();
        $options->set('defaultMediaType', 'all');
        $options->set('chroot', Server::cleanServerPath( public_path('\\') ) );
        $options->set('isFontSubsettingEnabled', self::$options['isFontSubsettingEnabled']);
        $options->set('isHtml5ParserEnabled', self::$options['isHtml5ParserEnabled']);
        $options->set('isRemoteEnabled', self::$options['isRemoteEnabled']);

        if (!self::$options['verifySsl']) {
            $options->set('httpContext', [
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'allow_self_signed'=> true
                ]
            ]);
        }

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(self::prepareHtml(self::sanitizeHtml($html)));
        $dompdf->setPaper(self::$options['paper_size'], self::$options['paper_type']);
        $dompdf->render();

        return $dompdf->output();
    }

    /**
     * Find a Chrome, Chromium or Edge executable
     */
    private static function findChrome()
    {
        if (!function_exists('proc_open')) {
            return null;
        }

        $paths = [self::$options['chromePath'], $_ENV['CHROME_PATH'] ?? null, getenv('CHROME_PATH')];

        if (PHP_OS_FAMILY === 'Windows') {
            foreach (['PROGRAMFILES', 'PROGRAMFILES(X86)', 'LOCALAPPDATA'] as $variable) {
                if ($root = getenv($variable)) {
                    $paths[] = $root . '\\Google\\Chrome\\Application\\chrome.exe';
                    $paths[] = $root . '\\Microsoft\\Edge\\Application\\msedge.exe';
                }
            }
        } else {
            array_push($paths,
                '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
                '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'
            );
        }

        foreach ($paths as $path) {
            if ($path && @is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Convert a local path to a file:// URL
     */
    private static function fileUrl(string $path)
    {
        $path = str_replace('\\', '/', $path);
        $path = str_replace(['%2F', '%3A'], ['/', ':'], rawurlencode($path));

        return 'file:///' . ltrim($path, '/');
    }

    /**
     * Delete the temporary working folder
     */
    private static function removeDirectory(string $directory)
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }

        foreach (array_diff(scandir($directory), ['.', '..']) as $item) {
            $path = $directory . DIRECTORY_SEPARATOR . $item;
            is_dir($path) && !is_link($path) ? self::removeDirectory($path) : @unlink($path);
        }

        @rmdir($directory);
    }

    /**
     * Sanitizes HTML to prevent Dompdf layout crashes (Dompdf engine only)
     * @param string $html
     * @return string
     */
    private static function sanitizeHtml(string $html)
    {
        // 1. Remove MSO (Outlook) conditional comments
        $html = preg_replace('/<!--\[if[^\]]*\]>.*?<!\[endif\]-->/is', '', $html);

        // 2. Remove problematic responsive media queries (Min/Max width fix)
        $html = preg_replace('/@media[^{]*\{[^}]*display\s*:\s*(?:block|inline-block|table-cell)[^}]*\}/is', '', $html);

        // 3. Fix "Frame not found in cellmap" by stripping height:100% and min-height 
        // Dompdf crashes when nested tables try to inherit 100% height from a parent that isn't defined
        $html = preg_replace('/height\s*:\s*100\s*%;?/i', '', $html);
        $html = preg_replace('/min-height\s*:\s*[^;"]+;?/i', '', $html);

        // 4. Force table-layout fixed and prevent page-break crashes inside nested tables
        // "Frame not found" often happens when a nested table cell doesn't know where it starts 
        // after a page break.
        $search = [
            'display: inline-table', 
            'display:inline-table',
            '<table',
            'class="nl-container"'
        ];
        $replace = [
            'display: table', 
            'display: table',
            '<table style="table-layout:fixed; page-break-inside:auto;"',
            'class="nl-container" style="table-layout: fixed;"'
        ];
        $html = str_replace($search, $replace, $html);

        // 5. Clean up any remaining display: inline-block on tables/rows/cells
        // These are strictly illegal in Dompdf's table engine
        $html = preg_replace('/<table[^>]+style="[^"]*display\s*:\s*inline-block[^"]*"[^>]*>/i', '<table style="display:table">', $html);

        return $html;
    }

    /**
     * Check If DOM PDF has been installed
     *
     * @return mixed
     */
    private static function isDOMPDFInstalled()
    {
        try {
            if (class_exists('Dompdf\Options')) {
                // instantiate and use the \Dompdf\Options() class
                $option = '\Dompdf\Options';
                return new $option();
            } else {
                throw new CustomException(
                    "Class Dompdf\Options not found: \nRequire the package by running: `composer require dompdf/dompdf`\n" . 
                    (new Exception)->getTraceAsString()
                );
            }
        } catch (CustomException $e) {
            Manager::silentError($e);
        }
    }

}