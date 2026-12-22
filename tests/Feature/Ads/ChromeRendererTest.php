<?php

declare(strict_types=1);

use Modules\Ads\Studio\Render\ChromeRenderer;

/*
| WT-ZHS4TM: on the live server Chrome sometimes ends with a crash signal (often while closing, after the picture
| is already saved; in Docker, also when its small shared-memory area runs out). A picture that was drawn is used;
| one that was not ends in a plain "could not be rendered" error, never a raw process crash.
*/

/** A stand-in "Chrome": a shell script that records its arguments, maybe saves a picture (whole or cut off), then crashes. */
function fakeChrome(bool $writesPicture, bool $whole = true): string
{
    $dir = sys_get_temp_dir().'/fake-chrome-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $script = $dir.'/chrome';
    file_put_contents($script, "#!/bin/sh\n"
        .'printf "%s\n" "$@" > '.escapeshellarg($dir.'/args')."\n"
        .($writesPicture ? "for a in \"\$@\"; do case \"\$a\" in --screenshot=*) printf '".($whole ? 'PNGDATA'.'IEND\\256\\102\\140\\202' : 'PNGDA')."' > \"\${a#--screenshot=}\";; esac; done\n" : '')
        ."kill -SEGV \$\$\n");
    chmod($script, 0700);
    config(['studio.chrome' => $script, 'studio.no_sandbox' => true, 'studio.timeout' => 20]);

    return $dir;
}

it('uses the picture Chrome saved even when Chrome then crashes', function (): void {
    $dir = fakeChrome(writesPicture: true);

    expect((new ChromeRenderer)->render('<p>Hi</p>', 1200, 630))->toBe("PNGDATAIEND\xAE\x42\x60\x82");

    // Docker gives Chrome a tiny shared-memory area; Chrome is told to use the disk instead.
    expect((string) file_get_contents($dir.'/args'))->toContain('--disable-dev-shm-usage');
});

it('reports a plain render failure when Chrome crashes before saving a picture', function (): void {
    fakeChrome(writesPicture: false);

    expect(fn () => (new ChromeRenderer)->render('<p>Hi</p>', 1200, 630))
        ->toThrow(RuntimeException::class, 'The design could not be rendered');
});

it('never uses half a picture left by a crash part-way through saving', function (): void {
    fakeChrome(writesPicture: true, whole: false);

    expect(fn () => (new ChromeRenderer)->render('<p>Hi</p>', 1200, 630))
        ->toThrow(RuntimeException::class, 'The design could not be rendered (Chrome stopped with signal 11)');
});
