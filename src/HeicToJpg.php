<?php

namespace Maestroerror;

class HeicToJpg {

    /**
     * Stores binary content of JPG file
     */
    private string $binary;

    /**
     * Stores converted JPG file location
     */
    private string $jpg;

    /**
     * Executable file name from bin folder
     */
    protected string $exeName = "heicToJpg";

    /**
     * OS of server
     */
    protected string $os = "linux";

    /**
     * Architecture of server
     */
    protected string $arch = "amd64";

    /**
     * Force arm64
     */
    protected bool $forceArm = false;

    /**
     * Location of the "heif-converter-image" package's executable
     */
    protected string $libheifConverterLocation = "";

    protected string $libheifOutput = "";

    /**
     * Takes full location of file as a string
     */
    public function convertImage(string $source): self {
        $this->checkLinuxOS();
        $this->processImage($source);
        $this->extractBinary();
        return $this;
    }

    /**
     * The same as convertImage but for MacOS users
     */
    public function convertImageMac(string $source, string $arch = "amd64"): self {
        $this->setDarwinExe($arch);
        $this->processImage($source);
        $this->extractBinary();
        return $this;
    }

    /**
     * Saves JPG file as $path (Full location is preferable)
     */
    public function saveAs(string $path): bool {
        file_put_contents($path, $this->binary);
        return $this->exit();
    }

    /**
     * Removes temporary JPG file and returns its content (binary)
     */
    public function get(): string {
        $this->exit();
        return $this->binary;
    }
    
    public function setConverterLocation(string $path): self {
        $this->libheifConverterLocation = $path;
        return $this;
    }

    /**
     * Checks is used on macOS or not
     */
    public function checkMacOS(): self {
        $os = strtolower(php_uname('s'));
        $arch = strtolower(php_uname('m'));

        if (self::stringContains($os, 'macos')
            || self::stringContains($os, 'os x')
            || self::stringContains($os, 'darwin')
            || self::stringContains($os, 'macintosh')
        ) {
            $this->os = "darwin";
        }

        if (self::stringContains($arch, "x86_64") || self::stringContains($arch, "amd64")) {
            $this->arch = "amd64";
        }

        if (self::stringContains($arch, "arm")) {
            $this->arch = "arm64";
        }

        $this->checkDarwinExe();

        return $this;
    }

    public function checkLinuxOS(): self {
        $os = strtolower(php_uname('s'));
        $arch = strtolower(php_uname('m'));

        if (self::stringContains($os, 'linux')) {
            $this->os = "linux";
        }

        if (self::stringContains($arch, "aarch64") || self::stringContains($arch, "arm64")){
            $this->arch = "arm64";
        }

        // Fix for the Debian (10/11 Versions), visit the issue for more info (https://github.com/MaestroError/php-heic-to-jpg/issues/22)
        if ($this->forceArm) {
            $this->arch = "arm64";
        }

        $this->checkLinuxExe();

        return $this;
    }

    public function checkWindowsOS(): self {
        $os = strtolower(php_uname('s'));

        if (self::stringContains($os, 'windows') || self::stringContains($os, 'win')) {
            $this->os = "windows";
        }

        $this->checkWindowsExe();
        
        return $this;
    }

    public function checkOS($forceArm = false): self {
        $this->forceArm = $forceArm;
        return $this->checkWindowsOS()->checkLinuxOS()->checkMacOS();
    }

    /**
     * Runs heicToJpg CLI tool to convert file
     */
    protected function processImage(string $source): void {
        if (strpos($source, "\0") !== false || realpath($source) === false || !is_file($source)) {
            throw new \RuntimeException('HEIC source must be an existing regular file');
        }

        if (self::useImpersonationWorkaround()) {
            $this->processImageInPrivateDirectory($source);
            return;
        }

        $newFileName = $source . "-" . uniqid(rand(), true);
        $command = [__DIR__.'/../bin/'.$this->exeName, $source, $newFileName];
        $output = $this->runConverter($command);
        if (is_file($newFileName) && strpos($output, 'JPG: --' . $newFileName . '--') !== false) {
            $this->jpg = $newFileName;
            return;
        }

        if (is_file($newFileName)) {
            unlink($newFileName);
        }

        $this->libheifOutput = "";
        if (!$this->tryToConvertWithLibheif($source, $newFileName)) {
            throw new \RuntimeException("Couldn't convert HEIC to JPG: '" . trim($output)
                . "' | Bin used: '" . $this->exeName . "' HEIC: '" . $source
                . "' Command arguments: '" . json_encode($command)
                . "' Output from heif-converter-image exe: " . trim($this->libheifOutput));
        }
    }

    protected function tryToConvertWithLibheif(string $source, string $newFile): bool {
        // ./vendor/bin/heif-converter-linux heic input.heic output.png
        $converter = $this->resolveLibheifConverter();
        if ($converter === null) {
            return false;
        }

        $newFile = $newFile . ".jpg";
        $this->libheifOutput = $this->runConverter([$converter, 'heic', $source, $newFile]);
        if (!is_file($newFile)) {
            return false;
        }

        $this->jpg = $newFile;
        return true;
    }

    private function resolveLibheifConverter(): ?string {
        if (empty($this->libheifConverterLocation)) {
            $this->libheifConverterLocation = dirname(__DIR__, 2) . '/heif-converter/bin/heif-converter-' . $this->os;
        }
        // Resolve relative executable paths before proc_open can search PATH.
        $converter = realpath($this->libheifConverterLocation);
        if ($converter === false || !is_file($converter)) {
            return null;
        }

        return $converter;
    }

    /**
     * Pass paths directly to the executable, without shell interpretation.
     */
    private function runConverter(array $command): string {
        error_clear_last();
        $process = @proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['redirect', 1],
        ], $pipes, null, null, ['bypass_shell' => true]);

        if (!is_resource($process)) {
            return 'Could not start HEIC converter' . self::lastErrorSuffix();
        }

        fclose($pipes[0]);
        try {
            $output = stream_get_contents($pipes[1]);
        } finally {
            fclose($pipes[1]);
            // The bundled Go converter exits with 1 even after success.
            // Retain the existing output-based success detection.
            proc_close($process);
        }

        return $output === false ? '' : $output;
    }

    // ---------------------------------------------------------------------------------------
    // Windows IIS FastCGI with fastcgi.impersonate=1
    //
    // proc_open() starts the child with CreateProcessW(); under an impersonating IIS FastCGI
    // worker that child cannot access its own token (the bundled Go converter crashes with
    // 0xC0000005, other setups cannot start it at all). exec()/popen() use
    // CreateProcessAsUserW() with the impersonation token and work, but run through
    // "cmd.exe /s /c". In this mode no upload-controlled path ever reaches the command line:
    // the source is copied into a private temp directory with generated names, the converter
    // only sees those paths, and the directory is removed afterwards.
    // ---------------------------------------------------------------------------------------

    /**
     * null = detect automatically, true/false = force the IIS impersonation workaround on/off.
     */
    private static ?bool $impersonationWorkaround = null;

    /**
     * Overrides the automatic detection of the IIS impersonation workaround
     * (null restores the automatic detection).
     */
    public static function setImpersonationWorkaround(?bool $enabled): void {
        self::$impersonationWorkaround = $enabled;
    }

    /**
     * True when PHP runs as Windows FastCGI (IIS) with fastcgi.impersonate enabled.
     */
    public static function isIisImpersonationActive(): bool {
        return PHP_OS_FAMILY === 'Windows'
            && PHP_SAPI === 'cgi-fcgi'
            && filter_var(ini_get('fastcgi.impersonate'), FILTER_VALIDATE_BOOLEAN);
    }

    private static function useImpersonationWorkaround(): bool {
        return self::$impersonationWorkaround ?? self::isIisImpersonationActive();
    }

    private function processImageInPrivateDirectory(string $source): void {
        $directory = self::createPrivateDirectory();
        try {
            $input = $directory . DIRECTORY_SEPARATOR . 'input.heic';
            if (!@copy($source, $input)) {
                throw new \RuntimeException('Could not copy the HEIC source to the temporary directory' . self::lastErrorSuffix());
            }

            $output = $directory . DIRECTORY_SEPARATOR . 'output.jpg';
            $command = [self::realExecutable(__DIR__ . '/../bin/' . $this->exeName), $input, $output];
            $result = $this->runConverterThroughShell($command);
            if (is_file($output) && strpos($result, 'JPG: --' . $output . '--') !== false) {
                $this->jpg = self::moveResultNextTo($source, $output);
                return;
            }

            $this->libheifOutput = "";
            $converter = $this->resolveLibheifConverter();
            if ($converter !== null) {
                $libheifOutputFile = $directory . DIRECTORY_SEPARATOR . 'output-libheif.jpg';
                $this->libheifOutput = $this->runConverterThroughShell([self::realExecutable($converter), 'heic', $input, $libheifOutputFile]);
                if (is_file($libheifOutputFile)) {
                    $this->jpg = self::moveResultNextTo($source, $libheifOutputFile);
                    return;
                }
            }

            throw new \RuntimeException("Couldn't convert HEIC to JPG: '" . trim($result)
                . "' | Bin used: '" . $this->exeName . "' HEIC: '" . $source
                . "' Command arguments: '" . json_encode($command)
                . "' Output from heif-converter-image exe: " . trim($this->libheifOutput));
        } finally {
            self::removePrivateDirectory($directory);
        }
    }

    /**
     * Runs the converter through exec() (cmd.exe on Windows). Only library-controlled
     * executable paths and generated temp paths are passed here.
     */
    private function runConverterThroughShell(array $command): string {
        $commandLine = self::buildWindowsCommandLine($command);
        if ($commandLine === null) {
            return 'Could not start HEIC converter: path contains characters unsafe for cmd.exe';
        }

        error_clear_last();
        $outputLines = [];
        $resultCode = 0;
        if (@exec($commandLine . ' 2>&1', $outputLines, $resultCode) === false) {
            return 'Could not start HEIC converter' . self::lastErrorSuffix();
        }

        return implode("\n", $outputLines);
    }

    /**
     * Builds a cmd.exe command line from arguments, or returns null when an argument
     * cannot be passed safely (it would be altered by escapeshellarg() on Windows).
     *
     * @param string[] $arguments
     */
    public static function buildWindowsCommandLine(array $arguments): ?string {
        $quoted = [];
        foreach ($arguments as $argument) {
            if (!self::isSafeWindowsArgument($argument)) {
                return null;
            }
            $quoted[] = '"' . $argument . '"';
        }

        return implode(' ', $quoted);
    }

    /**
     * True when the argument can be placed inside double quotes on a cmd.exe command line
     * without any character being interpreted: no quote, no %/! expansion, no control
     * characters (a line break ends the command) and no trailing backslash (it would escape
     * the closing quote for the program's argument parser).
     */
    public static function isSafeWindowsArgument(string $argument): bool {
        return $argument !== ''
            && strpbrk($argument, "\"%!") === false
            && preg_match('/[\x00-\x1F\x7F]/', $argument) === 0
            && substr($argument, -1) !== '\\';
    }

    /**
     * Creates a private (0700) directory with a generated name in the system temp directory.
     */
    public static function createPrivateDirectory(): string {
        $base = realpath(sys_get_temp_dir());
        if ($base === false || !is_dir($base) || !self::isSafeWindowsArgument($base)) {
            throw new \RuntimeException('The system temp directory "' . sys_get_temp_dir()
                . '" cannot be used for HEIC conversion (missing or contains characters unsafe for cmd.exe: " % ! or control characters)');
        }

        $directory = rtrim($base, '\\/') . DIRECTORY_SEPARATOR . 'php-heic-to-jpg-' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700)) {
            throw new \RuntimeException('Could not create a temporary directory for HEIC conversion' . self::lastErrorSuffix());
        }

        return $directory;
    }

    private static function removePrivateDirectory(string $directory): void {
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($directory . DIRECTORY_SEPARATOR . $entry);
            }
        }
        @rmdir($directory);
    }

    private static function realExecutable(string $path): string {
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            throw new \RuntimeException('HEIC converter executable not found: ' . $path);
        }

        return $real;
    }

    /**
     * Moves the converted file out of the private directory to the location used by
     * the regular code path, so get()/saveAs() keep working unchanged.
     */
    private static function moveResultNextTo(string $source, string $converted): string {
        $target = $source . "-" . uniqid(rand(), true);
        if (!@rename($converted, $target)) {
            if (!@copy($converted, $target)) {
                throw new \RuntimeException('Could not store the converted JPG' . self::lastErrorSuffix());
            }
        }

        return $target;
    }

    private static function lastErrorSuffix(): string {
        $error = error_get_last();
        return $error !== null ? ': ' . $error['message'] : '';
    }

    /**
     * Read the content of file
     */
    protected function extractBinary(): void {
        $this->binary = file_get_contents($this->jpg) ?: '';
    }

    /**
     * Removes converted JPG file
     *
     * @throws \Exception if JPG file does not exist
     */
    private function exit(): bool {
        if(file_exists($this->jpg)) {
            unlink($this->jpg);
            return true;
        } else {
            throw new \Exception("JPG doesn't exist");
        }
    }

    private function checkLinuxExe(): void
    {
        if ($this->os == "linux" && $this->arch == "arm64") {
            $this->exeName = "php-heic-to-jpg-linux-arm64";
        }
    }

    private function checkWindowsExe(): void
    {
        if ($this->os == "windows") {
            $this->exeName = "heicToJpg.exe";
        }
    }

    /**
     * Check os and arch properties to set executable name correctly
     */
    private function checkDarwinExe(): void {
        if ($this->os == "darwin" && $this->arch == "amd64") {
            $this->exeName = "php-heic-to-jpg-darwin-amd64";
        }
        if ($this->os == "darwin" && $this->arch == "arm64") {
            $this->exeName = "php-heic-to-jpg-darwin-arm64";
        }
    }

    /**
     * Sets macOS executable by architecture
     */
    private function setDarwinExe(string $arch): void {
        if ($arch == "arm64") {
            $this->exeName = "php-heic-to-jpg-darwin-arm64";
        } else {
            $this->exeName = "php-heic-to-jpg-darwin-amd64";
        }
    }

    public static function convert(string $source, string $converterPath = "", $forceArm = false): self
    {
        return (new self)
            ->checkOS($forceArm)
            ->setConverterLocation($converterPath)
            ->convertImage($source);
    }

    public static function convertOnMac(string $source, string $arch = "amd64", string $converterPath = ""): self
    {
        return (new self)->setConverterLocation($converterPath)->convertImageMac($source, $arch);
    }

    public static function convertFromUrl(string $url, string $converterPath = "", $forceArm = false): self {
        // Download image
        $newFileName = "HTTP" . "-" . uniqid(rand(), true);
        file_put_contents($newFileName, file_get_contents($url));
        // Convert image
        $object = (new self)
            ->checkOS($forceArm)
            ->setConverterLocation($converterPath)
            ->convertImage($newFileName);

        // Remove downloaded image
        unlink($newFileName);

        // Return converted object
        return $object;
    }

    /**
     * Check if file is in HEIC format.
     */
    public static function isHeic(string $path): bool
    {
        $h = fopen($path, 'rb');
        $f = fread($h, 12);
        fclose($h);
        $magicNumber = strtolower(trim(substr($f, 8)));

        $heicMagicNumbers = [
            'heic', // official
            'mif1', // unofficial but can be found in the wild
            'ftyp', // 10bit images, or anything that uses h265 with range extension
            'hevc', // brands for image sequences
            'hevx', // brands for image sequences
            'heim', // multiview
            'heis', // scalable
            'hevm', // multiview sequence
            'hevs', // multiview sequence
        ];

        if (in_array($magicNumber, $heicMagicNumbers)) {
            return true;
        }

        return false;
    }

    private static function stringContains(string $haystack, string $needle): bool
    {
        return strpos($haystack, $needle) !== false;
    }
}
