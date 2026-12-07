<?php

/**
 * Media::from_url(): sideloading an image with required alt text.
 *
 * The method loads three wp-admin files through ABSPATH. This suite's ABSPATH is not a WordPress
 * install, so stand-in files are written there before the first call that reaches them. The size
 * checks read real files: sparse files of the exact size, made with ftruncate().
 *
 * @see includes/services/class-media.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Media;

use function Brain\Monkey\Functions\when;

require_once __DIR__.'/../Support/WpErrorStandIn.php';

/**
 * Write empty stand-ins for the three wp-admin files from_url() loads.
 */
function media_admin_includes(): void
{
    $dir = ABSPATH.'wp-admin/includes';
    if (! is_dir($dir)) {
        mkdir($dir, 0777, true);
    }

    foreach (['file.php', 'media.php', 'image.php'] as $name) {
        if (! is_file($dir.'/'.$name)) {
            file_put_contents($dir.'/'.$name, "<?php\n");
        }
    }
}

/**
 * A temporary file of exactly $bytes bytes.
 */
function media_temp_file(int $bytes): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'uamswp-media-');
    $handle = fopen($path, 'r+');
    ftruncate($handle, $bytes);
    fclose($handle);

    return $path;
}

/**
 * Stub every WordPress function from_url() calls on its successful path, and record the writes.
 *
 * Each recorder is an ArrayObject list of argument lists. Override any stub after calling this.
 *
 * @return array<string, ArrayObject<int, array<int, mixed>>>
 */
function media_stubs(string $tmp, int $head_length = 1000): array
{
    media_admin_includes();
    $calls = [];
    foreach (['wp_safe_remote_head', 'download_url', 'media_handle_sideload', 'update_post_meta', 'wp_delete_file'] as $name) {
        $calls[$name] = new ArrayObject;
    }

    when('esc_url_raw')->alias(static fn (string $url): string => $url);
    when('current_user_can')->alias(static fn (string $cap): bool => $cap === 'upload_files');
    when('wp_safe_remote_head')->alias(static function (...$args) use ($calls): array {
        $calls['wp_safe_remote_head'][] = $args;

        return ['head'];
    });
    when('wp_remote_retrieve_header')->alias(
        static fn (array $response, string $name): string => $name === 'content-length' ? (string) $head_length : ''
    );
    when('download_url')->alias(static function (...$args) use ($calls, $tmp): string {
        $calls['download_url'][] = $args;

        return $tmp;
    });
    when('wp_parse_url')->alias(static fn (string $url, int $component = -1): mixed => parse_url($url, $component));
    when('sanitize_file_name')->alias(static fn (string $name): string => 'file:'.$name);
    when('sanitize_text_field')->alias(static fn (string $text): string => 'clean:'.$text);
    when('media_handle_sideload')->alias(static function (...$args) use ($calls): int {
        $calls['media_handle_sideload'][] = $args;

        return 41;
    });
    when('update_post_meta')->alias(static function (...$args) use ($calls): bool {
        $calls['update_post_meta'][] = $args;

        return true;
    });
    when('wp_delete_file')->alias(static function (...$args) use ($calls): void {
        $calls['wp_delete_file'][] = $args;
    });
    when('wp_get_attachment_metadata')->justReturn(['width' => '800', 'height' => '600']);
    when('wp_get_attachment_url')->justReturn('https://example.org/wp-content/uploads/photo.jpg');
    when('get_post_mime_type')->justReturn('image/jpeg');

    return $calls;
}

/**
 * @param  mixed  $result
 */
function media_error_code($result): string
{
    expect($result)->toBeInstanceOf(WP_Error::class);

    return $result->get_error_code();
}

describe('refusals before anything is fetched', function (): void {
    it('refuses a missing or invalid URL', function (array $args, string $escaped): void {
        when('esc_url_raw')->justReturn($escaped);
        Functions\expect('wp_safe_remote_head')->never();

        $error = Media::from_url($args + ['alt' => 'A photo']);

        expect(media_error_code($error))->toBe('uamswp_bad_url')
            ->and($error->get_error_message())->toBe('A valid http(s) URL is required.');
    })->with([
        'no url' => [[], ''],
        'esc_url_raw() empties it' => [['url' => 'javascript:alert(1)'], ''],
        'not a URL after escaping' => [['url' => 'photo.jpg'], 'photo.jpg'],
    ]);

    it('escapes an empty URL when none is given', function (): void {
        Functions\expect('esc_url_raw')->once()->with(Mockery::on(static fn (mixed $url): bool => $url === ''))->andReturn('');

        expect(media_error_code(Media::from_url(['alt' => 'A photo'])))->toBe('uamswp_bad_url');
    });

    it('escapes the URL before validating it', function (): void {
        Functions\expect('esc_url_raw')->once()->with('https://example.org/a b.jpg')->andReturn('');

        expect(media_error_code(Media::from_url(['url' => 'https://example.org/a b.jpg', 'alt' => 'x'])))->toBe('uamswp_bad_url');
    });

    it('requires alt text unless the image is decorative', function (array $args): void {
        when('esc_url_raw')->returnArg();
        Functions\expect('current_user_can')->never();

        $error = Media::from_url(['url' => 'https://example.org/photo.jpg'] + $args);

        expect(media_error_code($error))->toBe('uamswp_alt_required')
            ->and($error->get_error_message())->toBe('Alt text is required (or set decorative: true for a purely decorative image).');
    })->with([
        'no alt' => [[]],
        'blank alt' => [['alt' => "  \t "]],
        'decorative false' => [['alt' => '', 'decorative' => false]],
    ]);

    it('refuses a user who cannot upload files, with a 403', function (): void {
        when('esc_url_raw')->returnArg();
        Functions\expect('current_user_can')->once()->with('upload_files')->andReturn(false);
        Functions\expect('wp_safe_remote_head')->never();

        $error = Media::from_url(['url' => 'https://example.org/photo.jpg', 'alt' => 'A photo']);

        expect(media_error_code($error))->toBe('uamswp_forbidden')
            ->and($error->get_error_message())->toBe('You cannot upload files.')
            ->and($error->get_error_data())->toBe(['status' => 403]);
    });
});

describe('the 20 MB limit', function (): void {
    it('is 20 MB', function (): void {
        expect(Media::MAX_BYTES)->toBe(20 * 1024 * 1024);
    });

    it('refuses a file whose HEAD length is over the limit, without downloading it', function (): void {
        $calls = media_stubs('unused', Media::MAX_BYTES + 1);

        $error = Media::from_url(['url' => 'https://example.org/photo.jpg', 'alt' => 'A photo']);

        expect(media_error_code($error))->toBe('uamswp_too_large')
            ->and($error->get_error_message())->toBe('File exceeds 20 MB.')
            ->and($calls['wp_safe_remote_head']->getArrayCopy())->toBe([['https://example.org/photo.jpg', ['timeout' => 15]]])
            ->and($calls['download_url']->getArrayCopy())->toBe([]);
    });

    it('downloads a file whose HEAD length is exactly the limit, or whose HEAD failed', function (bool $head_fails): void {
        $tmp = media_temp_file(10);
        $calls = media_stubs($tmp, Media::MAX_BYTES);
        if ($head_fails) {
            when('wp_safe_remote_head')->alias(static fn (): WP_Error => new WP_Error('http_request_failed', 'no'));
            when('wp_remote_retrieve_header')->alias(static function (): string {
                throw new RuntimeException('a failed HEAD has no headers to read');
            });
        }

        $result = Media::from_url(['url' => 'https://example.org/photo.jpg', 'alt' => 'A photo']);
        unlink($tmp);

        expect($result)->toBeArray()
            ->and($calls['download_url']->getArrayCopy())->toBe([['https://example.org/photo.jpg', 60]]);
    })->with(['HEAD length at the limit' => [false], 'HEAD failed' => [true]]);

    it('checks the downloaded file again, and deletes one over the limit', function (): void {
        $tmp = media_temp_file(Media::MAX_BYTES + 1);
        $calls = media_stubs($tmp, 0);

        $error = Media::from_url(['url' => 'https://example.org/photo.jpg', 'alt' => 'A photo']);
        unlink($tmp);

        expect(media_error_code($error))->toBe('uamswp_too_large')
            ->and($error->get_error_message())->toBe('File exceeds 20 MB.')
            ->and($calls['wp_delete_file']->getArrayCopy())->toBe([[$tmp]])
            ->and($calls['media_handle_sideload']->getArrayCopy())->toBe([]);
    });

    it('keeps a downloaded file of exactly the limit', function (): void {
        $tmp = media_temp_file(Media::MAX_BYTES);
        $calls = media_stubs($tmp, 0);

        $result = Media::from_url(['url' => 'https://example.org/photo.jpg', 'alt' => 'A photo']);
        unlink($tmp);

        expect($result)->toBeArray()
            ->and($calls['wp_delete_file']->getArrayCopy())->toBe([]);
    });
});

describe('downloading and sideloading', function (): void {
    it('returns the download error as it is', function (): void {
        media_stubs('unused');
        $failed = new WP_Error('http_404', 'Not Found');
        when('download_url')->justReturn($failed);
        Functions\expect('media_handle_sideload')->never();

        expect(Media::from_url(['url' => 'https://example.org/photo.jpg', 'alt' => 'A photo']))->toBe($failed);
    });

    it('sideloads the file under its sanitized name, attached and titled as asked', function (): void {
        $tmp = media_temp_file(10);
        $calls = media_stubs($tmp);

        Media::from_url([
            'url' => 'https://example.org/images/photo.jpg?size=large',
            'alt' => 'A photo',
            'attach_to' => '12',
            'title' => 'Title',
            'caption' => 'Caption',
        ]);
        unlink($tmp);

        expect($calls['media_handle_sideload']->getArrayCopy())->toBe([[
            ['name' => 'file:photo.jpg', 'tmp_name' => $tmp],
            12,
            null,
            ['post_title' => 'clean:Title', 'post_excerpt' => 'clean:Caption'],
        ]]);
    });

    it('names a file "upload" when the URL has no path, and sends no title or caption it was not given', function (): void {
        $tmp = media_temp_file(10);
        $calls = media_stubs($tmp);

        Media::from_url(['url' => 'https://example.org', 'alt' => 'A photo', 'title' => '', 'caption' => '0']);
        unlink($tmp);

        expect($calls['media_handle_sideload']->getArrayCopy())->toBe([[
            ['name' => 'file:upload', 'tmp_name' => $tmp],
            0,
            null,
            [],
        ]]);
    });

    it('deletes the downloaded file and returns the error when the sideload fails', function (): void {
        $tmp = media_temp_file(10);
        $calls = media_stubs($tmp);
        $failed = new WP_Error('upload_error', 'Sorry, you are not allowed to upload this file type.');
        when('media_handle_sideload')->justReturn($failed);
        Functions\expect('update_post_meta')->never();

        $result = Media::from_url(['url' => 'https://example.org/photo.svg', 'alt' => 'A photo']);
        unlink($tmp);

        expect($result)->toBe($failed)
            ->and($calls['wp_delete_file']->getArrayCopy())->toBe([[$tmp]]);
    });
});

describe('the attachment it saves', function (): void {
    it('saves the trimmed alt text, and the credit and source only when given', function (): void {
        $tmp = media_temp_file(10);
        $calls = media_stubs($tmp);
        when('esc_url_raw')->alias(static fn (string $url): string => $url === 'https://example.org/photo.jpg' ? $url : 'esc:'.$url);

        Media::from_url([
            'url' => 'https://example.org/photo.jpg',
            'alt' => '  A photo  ',
            'credit' => 'Jane Doe',
            'source_url' => 'https://source.example.org/',
            'source_name' => 'Source',
        ]);
        unlink($tmp);

        expect($calls['update_post_meta']->getArrayCopy())->toBe([
            [41, '_wp_attachment_image_alt', 'A photo'],
            [41, '_media_credit', 'clean:Jane Doe'],
            [41, '_wp_attachment_source_url', 'esc:https://source.example.org/'],
            [41, '_wp_attachment_source_name', 'clean:Source'],
        ]);
    });

    it('saves only the alt text when nothing else is given, and an empty alt for a decorative image', function (): void {
        $tmp = media_temp_file(10);
        $calls = media_stubs($tmp);

        Media::from_url(['url' => 'https://example.org/photo.jpg', 'decorative' => true, 'credit' => '', 'source_url' => '', 'source_name' => '']);
        unlink($tmp);

        expect($calls['update_post_meta']->getArrayCopy())->toBe([[41, '_wp_attachment_image_alt', '']]);
    });

    it("returns the attachment's ID as an integer, and its URL, size, type and alt text", function (): void {
        $tmp = media_temp_file(10);
        media_stubs($tmp);
        when('media_handle_sideload')->justReturn('41');

        $result = Media::from_url(['url' => 'https://example.org/photo.jpg', 'alt' => 'A photo']);
        unlink($tmp);

        expect($result)->toBe([
            'attachment_id' => 41,
            'url' => 'https://example.org/wp-content/uploads/photo.jpg',
            'width' => 800,
            'height' => 600,
            'mime' => 'image/jpeg',
            'alt' => 'A photo',
        ]);
    });

    it('reports a size of zero when the attachment has no image metadata', function (): void {
        $tmp = media_temp_file(10);
        media_stubs($tmp);
        when('wp_get_attachment_metadata')->justReturn(false);

        $result = Media::from_url(['url' => 'https://example.org/report.pdf', 'alt' => 'A report']);
        unlink($tmp);

        expect([$result['width'], $result['height']])->toBe([0, 0]);
    });
});

// cspell:ignore sideload sideloads ftruncate
