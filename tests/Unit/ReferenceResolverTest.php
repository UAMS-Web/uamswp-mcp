<?php

/**
 * Reference_Resolver: turning a name, title, slug or URL into an ID, refusing to guess.
 *
 * @see includes/services/class-reference-resolver.php
 */

declare(strict_types=1);

use Brain\Monkey\Functions;
use UAMSWP\MCP\Services\Reference_Resolver;

use function Brain\Monkey\Functions\when;

require_once __DIR__.'/../Support/WpErrorStandIn.php';
require_once __DIR__.'/../Support/WpPostStandIn.php';
require_once __DIR__.'/../Support/WpTermStandIn.php';

/**
 * @param  mixed  $result
 */
function resolver_error($result, string $code): WP_Error
{
    expect($result)->toBeInstanceOf(WP_Error::class)
        ->and($result->get_error_code())->toBe($code);

    return $result;
}

describe('term()', function (): void {
    beforeEach(function (): void {
        when('taxonomy_exists')->alias(static fn (string $taxonomy): bool => $taxonomy === 'category');
        when('sanitize_title')->alias(static fn (string $title): string => 'slug:'.$title);
    });

    it('refuses a taxonomy this site does not register', function (): void {
        Functions\expect('get_term')->never();

        $error = resolver_error((new Reference_Resolver)->term('genre', 5), 'uamswp_bad_taxonomy');

        expect($error->get_error_message())->toBe('Taxonomy genre is not registered on this site.');
    });

    it('finds a term by ID, numeric string included', function (mixed $ref): void {
        Functions\expect('get_term')->once()->with(Mockery::on(static fn (mixed $id): bool => $id === 5), 'category')->andReturn(new WP_Term(['term_id' => '5']));

        expect((new Reference_Resolver)->term('category', $ref))->toBe(5);
    })->with([5, '5']);

    it('refuses an ID with no term behind it', function (mixed $found): void {
        when('get_term')->justReturn($found);

        $error = resolver_error((new Reference_Resolver)->term('category', '9'), 'uamswp_no_term');

        expect($error->get_error_message())->toBe('No term 9 in category.');
    })->with([
        'null' => [null],
        'an error' => [new WP_Error('invalid_term', 'Empty Term.')],
    ]);

    it('finds a term by its slug first, from the trimmed reference', function (): void {
        Functions\expect('get_term_by')->once()->with('slug', 'slug:Cardiology', 'category')->andReturn(new WP_Term(['term_id' => '11']));

        expect((new Reference_Resolver)->term('category', '  Cardiology '))->toBe(11);
    });

    it('then by its name', function (): void {
        when('get_term_by')->alias(
            static fn (string $field, string $value): mixed => $field === 'name' && $value === 'Cardiology' ? new WP_Term(['term_id' => '12']) : false
        );
        Functions\expect('get_terms')->never();

        expect((new Reference_Resolver)->term('category', 'Cardiology'))->toBe(12);
    });

    it('then by a search of up to ten terms, empty ones included, taking a single match', function (): void {
        when('get_term_by')->justReturn(false);
        Functions\expect('get_terms')->once()->with([
            'taxonomy' => 'category',
            'hide_empty' => false,
            'search' => 'Cardio',
            'number' => 10,
        ])->andReturn([new WP_Term(['term_id' => 13, 'name' => 'Cardiology', 'slug' => 'cardiology'])]);

        expect((new Reference_Resolver)->term('category', 'Cardio'))->toBe(13);
    });

    it('refuses a search with several matches, listing them', function (): void {
        when('get_term_by')->justReturn(false);
        when('get_terms')->justReturn([
            new WP_Term(['term_id' => 13, 'name' => 'Cardiology', 'slug' => 'cardiology']),
            new WP_Term(['term_id' => 14, 'name' => 'Pediatric Cardiology', 'slug' => 'pediatric-cardiology']),
        ]);

        $error = resolver_error((new Reference_Resolver)->term('category', 'Cardio'), 'uamswp_ambiguous_term');

        expect($error->get_error_message())->toBe('"Cardio" matches several category terms; use the id or slug.')
            ->and($error->get_error_data())->toBe([
                ['id' => 13, 'name' => 'Cardiology', 'slug' => 'cardiology'],
                ['id' => 14, 'name' => 'Pediatric Cardiology', 'slug' => 'pediatric-cardiology'],
            ]);
    });

    it('refuses a search with no match', function (): void {
        when('get_term_by')->justReturn(false);
        when('get_terms')->justReturn([]);

        $error = resolver_error((new Reference_Resolver)->term('category', 'Dermatology'), 'uamswp_ambiguous_term');

        expect($error->get_error_message())->toBe('No category term matches "Dermatology".')
            ->and($error->get_error_data())->toBe([]);
    });
});

describe('post()', function (): void {
    beforeEach(function (): void {
        when('sanitize_title')->alias(static fn (string $title): string => 'slug:'.$title);
        when('get_post_stati')->justReturn(['publish' => 'publish', 'draft' => 'draft']);
    });

    it('finds a post by ID, of an allowed type', function (array $types, mixed $ref): void {
        Functions\expect('get_post')->once()->with(Mockery::on(static fn (mixed $id): bool => $id === 21))->andReturn(new WP_Post(['ID' => '21', 'post_type' => 'page']));

        expect((new Reference_Resolver)->post($types, $ref))->toBe(21);
    })->with([
        'allowed type' => [['post', 'page'], 21],
        'any type' => [[], '21'],
        'empty entries ignored' => [['', 'page'], 21],
    ]);

    it('refuses an ID with no post, or a post of another type, naming the allowed types', function (mixed $found, array $types, string $message): void {
        when('get_post')->justReturn($found);

        $error = resolver_error((new Reference_Resolver)->post($types, 21), 'uamswp_no_post');

        expect($error->get_error_message())->toBe($message);
    })->with([
        'no post' => [null, ['page'], 'No post 21 of type page.'],
        'no post, any type' => [null, [], 'No post 21 of type .'],
        'another type' => [new WP_Post(['ID' => 21, 'post_type' => 'post']), ['page', '', 'kb'], 'No post 21 of type page|kb.'],
    ]);

    it("looks a reference up by slug, title and search, with WordPress' own search, in that order", function (): void {
        $queries = [];
        when('get_posts')->alias(static function (array $args) use (&$queries): array {
            $queries[] = $args;

            return [];
        });

        (new Reference_Resolver)->post(['page', 'kb'], '  Heart care ');

        $base = [
            'post_type' => ['page', 'kb'],
            'post_status' => ['publish', 'draft'],
            'posts_per_page' => 10,
            'no_found_rows' => true,
            'fields' => 'ids',
            'suppress_filters' => true,
            'uamswp_mcp_plain_search' => true,
        ];
        expect($queries)->toBe([
            $base + ['name' => 'slug:Heart care'],
            $base + ['title' => 'Heart care'],
            $base + ['s' => 'Heart care'],
        ]);
    });

    it('drops empty types and renumbers the rest before querying', function (): void {
        $types = [];
        when('get_posts')->alias(static function (array $args) use (&$types): array {
            $types[] = $args['post_type'];

            return [];
        });

        (new Reference_Resolver)->post(['', 'page', '', 'kb'], 'Heart care');

        expect($types)->toBe([['page', 'kb'], ['page', 'kb'], ['page', 'kb']]);
    });

    it('searches every type when none is given', function (): void {
        $types = [];
        when('get_posts')->alias(static function (array $args) use (&$types): array {
            $types[] = $args['post_type'];

            return [];
        });

        (new Reference_Resolver)->post(['', ''], 'Heart care');

        expect($types)->toBe(['any', 'any', 'any']);
    });

    it('takes a single slug match without looking further', function (): void {
        Functions\expect('get_posts')->once()->andReturn([31]);

        expect((new Reference_Resolver)->post([], 'heart-care'))->toBe(31);
    });

    it('takes a single title match when the slug matches none or several', function (array $by_slug): void {
        $answers = [$by_slug, [32]];
        when('get_posts')->alias(static function () use (&$answers): array {
            return array_shift($answers) ?? [];
        });

        expect((new Reference_Resolver)->post([], 'Heart care'))->toBe(32);
    })->with([
        'no slug match' => [[]],
        'several slug matches' => [[31, 33]],
    ]);

    it('takes a single candidate from the title and search matches together', function (array $by_title, array $search): void {
        $answers = [[], $by_title, $search];
        when('get_posts')->alias(static function () use (&$answers): array {
            return array_shift($answers) ?? [];
        });
        when('get_the_title')->justReturn('Heart care');
        when('get_post_type')->justReturn('page');
        when('get_post_status')->justReturn('publish');

        expect((new Reference_Resolver)->post([], 'Heart'))->toBe(34);
    })->with([
        'search only' => [[], [34]],
        'the same post twice' => [[34, 34], [34]],
    ]);

    it('refuses several candidates, listing each once, title matches first', function (): void {
        $answers = [[31, 33], [35, 36], [36, 37]];
        when('get_posts')->alias(static function () use (&$answers): array {
            return array_shift($answers) ?? [];
        });
        when('get_the_title')->alias(static fn (int $id): string => "Post {$id}");
        when('get_post_type')->alias(static fn (int $id): string => $id === 37 ? 'kb' : 'page');
        when('get_post_status')->alias(static fn (int $id): string => $id === 36 ? 'draft' : 'publish');

        $error = resolver_error((new Reference_Resolver)->post([], 'Heart'), 'uamswp_ambiguous_post');

        expect($error->get_error_message())->toBe('"Heart" matches several posts; use the id.')
            ->and($error->get_error_data())->toBe([
                ['id' => 35, 'title' => 'Post 35', 'type' => 'page', 'status' => 'publish'],
                ['id' => 36, 'title' => 'Post 36', 'type' => 'page', 'status' => 'draft'],
                ['id' => 37, 'title' => 'Post 37', 'type' => 'kb', 'status' => 'publish'],
            ]);
    });

    it('refuses a reference nothing matches', function (): void {
        when('get_posts')->justReturn([]);

        $error = resolver_error((new Reference_Resolver)->post([], 'Nowhere'), 'uamswp_ambiguous_post');

        expect($error->get_error_message())->toBe('No post matches "Nowhere".')
            ->and($error->get_error_data())->toBe([]);
    });
});

describe('attachment()', function (): void {
    it('takes an ID that is an attachment', function (mixed $ref): void {
        Functions\expect('get_post_type')->once()->with(Mockery::on(static fn (mixed $id): bool => $id === 41))->andReturn('attachment');

        expect((new Reference_Resolver)->attachment($ref))->toBe(41);
    })->with([41, '41']);

    it('refuses an ID that is not an attachment', function (mixed $type): void {
        when('get_post_type')->justReturn($type);

        $error = resolver_error((new Reference_Resolver)->attachment(41), 'uamswp_no_attachment');

        expect($error->get_error_message())->toBe('No attachment 41.');
    })->with(['page', false]);

    it('takes a URL already in the media library', function (): void {
        Functions\expect('attachment_url_to_postid')->once()->with('https://example.org/wp-content/uploads/photo.jpg')->andReturn('42');

        expect((new Reference_Resolver)->attachment('https://example.org/wp-content/uploads/photo.jpg'))->toBe(42);
    });

    it('refuses a URL that is not in the media library', function (): void {
        when('attachment_url_to_postid')->justReturn(0);

        $error = resolver_error((new Reference_Resolver)->attachment('https://elsewhere.example.org/photo.jpg'), 'uamswp_remote_image');

        expect($error->get_error_message())->toBe('URL is not in the media library. Use media-from-url first (alt text is required).');
    });

    it('refuses anything else', function (mixed $ref): void {
        Functions\expect('attachment_url_to_postid')->never();

        $error = resolver_error((new Reference_Resolver)->attachment($ref), 'uamswp_bad_attachment');

        expect($error->get_error_message())->toBe('Expected an attachment ID or media library URL.');
    })->with([
        'a file name' => ['photo.jpg'],
        'an array' => [['https://example.org/photo.jpg']],
        'null' => [null],
    ]);
});

describe('user()', function (): void {
    it('takes an ID with a user behind it', function (mixed $ref): void {
        Functions\expect('get_userdata')->once()->with(Mockery::on(static fn (mixed $id): bool => $id === 7))->andReturn((object) ['ID' => 7]);

        expect((new Reference_Resolver)->user($ref))->toBe(7);
    })->with([7, '7']);

    it('refuses an ID with no user', function (): void {
        when('get_userdata')->justReturn(false);

        $error = resolver_error((new Reference_Resolver)->user(8), 'uamswp_no_user');

        expect($error->get_error_message())->toBe('No user 8.');
    });

    it('finds a user by login, then by email', function (string $ref, int $id): void {
        when('get_user_by')->alias(static fn (string $field, string $value): mixed => match ([$field, $value]) {
            ['login', 'jdoe'] => (object) ['ID' => '9'],
            ['email', 'jane@example.org'] => (object) ['ID' => 10],
            default => false,
        });

        expect((new Reference_Resolver)->user($ref))->toBe($id);
    })->with([
        'login' => ['jdoe', 9],
        'email' => ['jane@example.org', 10],
    ]);

    it('refuses a login or email with no user', function (): void {
        when('get_user_by')->justReturn(false);

        $error = resolver_error((new Reference_Resolver)->user('nobody'), 'uamswp_no_user');

        expect($error->get_error_message())->toBe('No user "nobody".');
    });
});
