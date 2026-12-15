<?php

use Maestroerror\HeicToJpg;

test('Accepts paths that cmd.exe keeps literal inside double quotes', function (string $path) {
    expect(HeicToJpg::isSafeWindowsArgument($path))->toBeTrue();
})->with([
    'plain path' => ['C:\\inetpub\\uploads\\IMG_5757.heic'],
    'spaces and ampersand' => ['C:\\uploads\\photo & copy--.heic'],
    'cmd metacharacters' => ['C:\\uploads\\a|b<c>d^e(f).heic'],
    'command separator' => ['C:\\uploads\;whoami;#.heic'],
    'unicode' => ['C:\\uploads\\fotka-žltá.heic'],
]);

test('Rejects paths that cmd.exe could interpret', function (string $path) {
    expect(HeicToJpg::isSafeWindowsArgument($path))->toBeFalse();
})->with([
    'empty' => [''],
    'double quote' => ['C:\\uploads\\a" & whoami & ".heic'],
    'percent expansion' => ['C:\\uploads\\%COMSPEC%.heic'],
    'delayed expansion' => ['C:\\uploads\\!COMSPEC!.heic'],
    'line break' => ["C:\\uploads\\a\r\nwhoami.heic"],
    'nul byte' => ["C:\\uploads\\a\0.heic"],
    'trailing backslash' => ['C:\\uploads\\'],
]);

test('Builds a quoted command line only from safe arguments', function () {
    expect(HeicToJpg::buildWindowsCommandLine(['C:\\bin\\heicToJpg.exe', 'C:\\up\\a & b.heic', 'C:\\up\\a & b.heic-1']))
        ->toBe('"C:\\bin\\heicToJpg.exe" "C:\\up\\a & b.heic" "C:\\up\\a & b.heic-1"');

    expect(HeicToJpg::buildWindowsCommandLine(['C:\\bin\\heicToJpg.exe', 'C:\\up\\100%.heic', 'out']))
        ->toBeNull();
});

function privateDirectories(): array {
    return glob(sys_get_temp_dir() . '/php-heic-to-jpg-*') ?: [];
}

test('Detects IIS impersonation only for Windows FastCGI', function () {
    // The test suite runs on the CLI SAPI, so the workaround is never active here.
    expect(HeicToJpg::isIisImpersonationActive())->toBeFalse();
});

test('Creates a private temp directory with a generated name', function () {
    $directory = HeicToJpg::createPrivateDirectory();
    try {
        expect(is_dir($directory))->toBeTrue()
            ->and(basename($directory))->toMatch('/^php-heic-to-jpg-[0-9a-f]{32}$/');
        if (PHP_OS_FAMILY !== 'Windows') {
            expect(fileperms($directory) & 0777)->toBe(0700);
        }
    } finally {
        rmdir($directory);
    }
});

describe('forced IIS impersonation workaround', function () {
    beforeEach(fn () => HeicToJpg::setImpersonationWorkaround(true));
    afterEach(fn () => HeicToJpg::setImpersonationWorkaround(null));

    test('Converts a file with special characters and removes the temp directory', function () {
        $before = privateDirectories();
        $directory = sys_get_temp_dir() . '/heic-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $image = $directory . "/a %PATH% !x! & ^(b)' čšž.heic";

        try {
            copy(__DIR__ . '/images/image1.heic', $image);
            expect(substr(HeicToJpg::convert($image)->get(), 0, 3))->toBe("\xFF\xD8\xFF");
            expect(privateDirectories())->toBe($before);
            expect(glob($directory . '/*'))->toBe([$image]);
        } finally {
            foreach (glob($directory . '/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    });

    test('Passes only generated paths to the fallback converter and cleans up on failure', function () {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The fallback fixture uses a POSIX shebang');
        }

        $before = privateDirectories();
        $directory = sys_get_temp_dir() . '/heic-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        // Sending a JPEG through the HEIC entry point forces the bundled converter to fail.
        $source = $directory . '/photo & copy.heic';
        $converter = $directory . '/fallback converter';
        $log = $directory . '/arguments.json';
        copy(__DIR__ . '/images/apple.jpg', $source);
        file_put_contents($converter, "#!/usr/bin/env php\n<?php\nfile_put_contents("
            . var_export($log, true) . ", json_encode(\$argv));\n"
            . "exit(getenv('HEIC_FAKE_FAIL') ? 1 : (copy(\$argv[2], \$argv[3]) ? 0 : 1));\n");
        chmod($converter, 0700);

        try {
            expect(HeicToJpg::convert($source, $converter)->get())->toBe(file_get_contents($source));
            $arguments = json_decode(file_get_contents($log), true);
            expect($arguments[1])->toBe('heic')
                ->and($arguments[2])->toMatch('#/php-heic-to-jpg-[0-9a-f]{32}/input\.heic$#')
                ->and($arguments[3])->toMatch('#/php-heic-to-jpg-[0-9a-f]{32}/output-libheif\.jpg$#')
                ->and(privateDirectories())->toBe($before);

            putenv('HEIC_FAKE_FAIL=1');
            expect(fn () => HeicToJpg::convert($source, $converter))
                ->toThrow(RuntimeException::class, "Couldn't convert HEIC to JPG");
            expect(privateDirectories())->toBe($before);
        } finally {
            putenv('HEIC_FAKE_FAIL');
            foreach (glob($directory . '/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    });
});
