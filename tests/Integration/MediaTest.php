<?php

namespace UamswpMcp\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use UAMSWP\MCP\Services\Media;
use UamswpMcp\Tests\Support\IntegrationTestCase;
use WP_Error;

/**
 * Media::from_url(): the only way an image enters through the tools.
 *
 * HTTP never leaves the process: a pre_http_request filter answers the HEAD and
 * the GET, and writes the image download_url() streams to its temp file.
 *
 * Equivalent mutants, found by a Pest mutation run on #31 (79 mutants, every
 * killable one dead; Pest 3.8.7 with pest-plugin-mutate 3.0.5, PHP 8.2, WordPress
 * 7.0.6, macOS, October 7, 2026), which this suite cannot rerun:
 * - the ABSPATH guard runs once, as WordPress includes the file, before any test
 *   can observe it;
 * - the string cast and empty default of `url`: esc_url_raw() casts to string
 *   itself, and any default that is not a URL fails the same check;
 * - the int cast and default of `attach_to`: WordPress stores a string parent ID
 *   as that ID and a -1 parent as 0 (one test passes a string, another leaves it
 *   out);
 * - the int casts in the returned array: the ID and the metadata sizes are
 *   already ints.
 *
 * @see includes/services/class-media.php
 */
final class MediaTest extends IntegrationTestCase {

	/**
	 * Attachments a test created. Their rows roll back with the test; their files
	 * do not, so tear_down() deletes them, or the next run gets "name-1.png".
	 *
	 * @var list<int>
	 */
	private $attachments = array();

	public function tear_down(): void {
		foreach ( $this->attachments as $id ) {
			wp_delete_attachment( $id, true );
		}
		$this->attachments = array();
		parent::tear_down();
	}

	/**
	 * A PNG of the given size, as bytes.
	 */
	private static function png( int $width, int $height ): string {
		$image = imagecreatetruecolor( $width, $height );
		ob_start();
		imagepng( $image );

		return (string) ob_get_clean();
	}

	/**
	 * Media::from_url($args) with HTTP answered by $respond, which gets (method,
	 * args, url) and returns a response array or WP_Error. Every request is
	 * recorded, and an attachment it creates is deleted after the test.
	 *
	 * @param array<string, mixed> $args
	 * @param callable             $respond
	 * @return array{0: array<string, mixed>|WP_Error, 1: list<array{0: string, 1: string}>}
	 */
	private function from_url( array $args, callable $respond ): array {
		$requests = array();
		$filter   = static function ( $pre, $request, $url ) use ( $respond, &$requests ) {
			$requests[] = array( $request['method'], $url );

			return $respond( $request['method'], $request, $url );
		};
		add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$out = Media::from_url( $args );
		} finally {
			remove_filter( 'pre_http_request', $filter, 10 );
		}

		if ( is_array( $out ) ) {
			$this->attachments[] = $out['attachment_id'];
		}

		return array( $out, $requests );
	}

	/**
	 * A server for $bytes: HEAD reports $length (default the real size), GET
	 * writes the bytes to the file download_url() asked for. With a content type,
	 * download_url() renames its ".tmp" file to that type's extension.
	 */
	private static function serve( string $bytes, ?int $length = null, string $type = 'image/png' ): callable {
		return static function ( string $method, array $request ) use ( $bytes, $length, $type ): array {
			if ( 'GET' === $method && ! empty( $request['filename'] ) ) {
				file_put_contents( $request['filename'], $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}

			return array(
				'headers'  => array_filter(
					array(
						'content-length' => (string) ( $length ?? strlen( $bytes ) ),
						'content-type'   => $type,
					)
				),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => $request['filename'] ?? null,
			);
		};
	}

	private static function login( string $role = 'editor' ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * @return array<string, array{0: ?string}>
	 */
	public static function not_urls(): array {
		return array(
			'empty'       => array( '' ),
			'missing'     => array( null ),
			'javascript'  => array( 'javascript:alert(1)' ),
			'scheme only' => array( 'http://' ),
		);
	}

	#[DataProvider('not_urls')]
	public function test_refuses_an_address_that_is_not_a_url_before_any_request( ?string $url ): void {
		self::login();

		list( $out, $requests ) = $this->from_url(
			array(
				'url' => $url,
				'alt' => 'Alt',
			),
			self::serve( 'x' )
		);

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'uamswp_bad_url', $out->get_error_code() );
		$this->assertSame( array(), $requests );
	}

	public function test_treats_an_address_without_a_scheme_as_http(): void {
		self::login();

		list( $out, $requests ) = $this->from_url(
			array(
				'url' => 'example.com/a.png',
				'alt' => 'Alt',
			),
			self::serve( self::png( 1, 1 ) )
		);

		$this->assertIsArray( $out );
		$this->assertSame( array( array( 'HEAD', 'http://example.com/a.png' ), array( 'GET', 'http://example.com/a.png' ) ), $requests );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function missing_alt(): array {
		return array(
			'missing'          => array( array() ),
			'whitespace'       => array( array( 'alt' => "  \t " ) ),
			'decorative false' => array(
				array(
					'alt'        => '',
					'decorative' => false,
				),
			),
		);
	}

	/**
	 *
	 * @param array<string, mixed> $args
	 */
	#[DataProvider('missing_alt')]
	public function test_requires_alt_text_unless_the_image_is_marked_decorative( array $args ): void {
		self::login();

		list( $out, $requests ) = $this->from_url( array( 'url' => 'https://example.com/a.png' ) + $args, self::serve( 'x' ) );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'uamswp_alt_required', $out->get_error_code() );
		$this->assertSame( array(), $requests );
	}

	public function test_refuses_a_user_who_cannot_upload_files(): void {
		self::login( 'contributor' );

		list( $out, $requests ) = $this->from_url(
			array(
				'url' => 'https://example.com/a.png',
				'alt' => 'Alt',
			),
			self::serve( 'x' )
		);

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'uamswp_forbidden', $out->get_error_code() );
		$this->assertSame( array( 'status' => 403 ), $out->get_error_data() );
		$this->assertSame( array(), $requests );
	}

	public function test_refuses_a_file_over_20_mb_from_its_head_response_without_downloading_it(): void {
		self::login();

		list( $out, $requests ) = $this->from_url(
			array(
				'url' => 'https://example.com/big.png',
				'alt' => 'Alt',
			),
			self::serve( 'x', Media::MAX_BYTES + 1 )
		);

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'uamswp_too_large', $out->get_error_code() );
		$this->assertSame( array( array( 'HEAD', 'https://example.com/big.png' ) ), $requests );
		$this->assertSame( 20 * 1024 * 1024, Media::MAX_BYTES );
	}

	public function test_downloads_a_file_of_exactly_20_mb_by_its_head_response(): void {
		self::login();

		list( $out, $requests ) = $this->from_url(
			array(
				'url' => 'https://example.com/edge.png',
				'alt' => 'Alt',
			),
			self::serve( self::png( 3, 2 ), Media::MAX_BYTES )
		);

		$this->assertIsArray( $out );
		$this->assertSame( array( 'HEAD', 'GET' ), array_column( $requests, 0 ) );
	}

	public function test_still_downloads_when_the_head_request_fails(): void {
		self::login();
		$serve = self::serve( self::png( 3, 2 ) );

		list( $out, $requests ) = $this->from_url(
			array(
				'url' => 'https://example.com/nohead.png',
				'alt' => 'Alt',
			),
			static function ( string $method, array $request, string $url ) use ( $serve ) {
				return 'HEAD' === $method ? new WP_Error( 'http_request_failed', 'HEAD not allowed' ) : $serve( $method, $request, $url );
			}
		);

		$this->assertIsArray( $out );
		$this->assertSame( array( 'HEAD', 'GET' ), array_column( $requests, 0 ) );
	}

	public function test_returns_the_download_error_as_it_is(): void {
		self::login();

		list( $out ) = $this->from_url(
			array(
				'url' => 'https://example.com/missing.png',
				'alt' => 'Alt',
			),
			static function ( string $method ): array {
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 'HEAD' === $method ? 200 : 404,
						'message' => 'Not Found',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
		);

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'http_404', $out->get_error_code() );
	}

	/**
	 * Sizes of a download whose responses carry no content-length, and whether
	 * the downloaded file is within the limit.
	 *
	 * @return array<string, array{0: int, 1: bool}>
	 */
	public static function sizes_without_a_length(): array {
		return array(
			'at the limit'       => array( Media::MAX_BYTES, true ),
			'one byte over it'   => array( Media::MAX_BYTES + 1, false ),
		);
	}

	#[DataProvider('sizes_without_a_length')]
	public function test_checks_the_downloaded_file_when_no_content_length_is_sent( int $size, bool $within ): void {
		self::login();
		$temp  = null;
		$serve = self::serve( '', null, '' );

		list( $out ) = $this->from_url(
			array(
				'url' => 'https://example.com/big.dat',
				'alt' => 'Big',
			),
			static function ( string $method, array $request, string $url ) use ( $serve, $size, &$temp ) {
				$response = $serve( $method, $request, $url );
				unset( $response['headers']['content-length'] );

				if ( 'GET' === $method ) {
					$temp   = $request['filename'];
					$handle = fopen( $temp, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					ftruncate( $handle, $size );
					fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}

				return $response;
			}
		);

		// A .dat file is not an allowed type, so one within the limit reaches the sideload and is refused there.
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( $within ? 'upload_error' : 'uamswp_too_large', $out->get_error_code() );
		$this->assertIsString( $temp );
		$this->assertFileDoesNotExist( (string) $temp );
	}

	/**
	 * No content type, so download_url() keeps the temp file name the GET was
	 * given; WordPress leaves a refused sideload's file in place, so only
	 * Media::from_url() deletes it.
	 */
	public function test_returns_the_sideload_error_and_deletes_the_temp_file(): void {
		self::login();
		$temp  = null;
		$serve = self::serve( 'not an image', null, '' );

		list( $out ) = $this->from_url(
			array(
				'url' => 'https://example.com/fake.php',
				'alt' => 'Alt',
			),
			static function ( string $method, array $request, string $url ) use ( $serve, &$temp ) {
				if ( 'GET' === $method ) {
					$temp = $request['filename'];
				}

				return $serve( $method, $request, $url );
			}
		);

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'upload_error', $out->get_error_code() );
		$this->assertIsString( $temp );
		$this->assertFileDoesNotExist( (string) $temp );
	}

	/**
	 * The file name is the URL path's last segment through sanitize_file_name(),
	 * which is not URL-decoded first: "Clinic%20Door.png" is saved as
	 * "Clinic20Door.png". Pinned as it is. WordPress adds "-1" when the file is
	 * already there, which an interrupted run can leave behind.
	 */
	public function test_creates_the_attachment_with_alt_text_credit_source_and_its_size(): void {
		self::login();
		$parent = self::factory()->post->create();

		list( $out ) = $this->from_url(
			array(
				'url'         => 'https://example.com/photos/Clinic%20Door.png?size=large',
				'alt'         => '  Front door of the clinic  ',
				'title'       => 'Clinic <b>door</b>',
				'caption'     => 'The <i>front</i> door',
				'credit'      => 'UAMS <script>x</script>Photo',
				'source_url'  => 'https://example.com/page',
				'source_name' => 'Example <b>Site</b>',
				'attach_to'   => (string) $parent,
			),
			self::serve( self::png( 3, 2 ) )
		);

		$this->assertIsArray( $out );
		$id = $out['attachment_id'];

		$this->assertSame(
			array(
				'attachment_id' => $id,
				'url'           => wp_get_attachment_url( $id ),
				'width'         => 3,
				'height'        => 2,
				'mime'          => 'image/png',
				'alt'           => 'Front door of the clinic',
			),
			$out
		);
		$this->assertSame( 'Front door of the clinic', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'UAMS Photo', get_post_meta( $id, '_media_credit', true ) );
		$this->assertSame( 'https://example.com/page', get_post_meta( $id, '_wp_attachment_source_url', true ) );
		$this->assertSame( 'Example Site', get_post_meta( $id, '_wp_attachment_source_name', true ) );
		$this->assertSame( 'Clinic door', get_post_field( 'post_title', $id ) );
		$this->assertSame( 'The front door', get_post_field( 'post_excerpt', $id ) );
		$this->assertSame( $parent, wp_get_post_parent_id( $id ) );
		$this->assertMatchesRegularExpression( '/^Clinic20Door(-\d+)?\.png$/', basename( (string) get_attached_file( $id ) ) );
	}

	public function test_takes_a_decorative_image_with_empty_alt_text_and_no_optional_fields(): void {
		self::login();

		list( $out ) = $this->from_url(
			array(
				'url'        => 'https://example.com/spacer.png',
				'alt'        => '',
				'decorative' => true,
			),
			self::serve( self::png( 1, 1 ) )
		);

		$this->assertIsArray( $out );
		$this->assertSame( '', $out['alt'] );
		$id = $out['attachment_id'];

		$this->assertSame( '', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_media_credit' ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_wp_attachment_source_url' ) );
		$this->assertFalse( metadata_exists( 'post', $id, '_wp_attachment_source_name' ) );
		$this->assertSame( 0, wp_get_post_parent_id( $id ) );
		$this->assertMatchesRegularExpression( '/^spacer(-\d+)?$/', get_post_field( 'post_title', $id ) );
	}

	public function test_gives_the_head_request_15_seconds_and_the_download_60(): void {
		self::login();
		$timeouts = array();
		$serve    = self::serve( self::png( 1, 1 ) );

		list( $out ) = $this->from_url(
			array(
				'url' => 'https://example.com/slow.png',
				'alt' => 'Alt',
			),
			static function ( string $method, array $request, string $url ) use ( $serve, &$timeouts ) {
				$timeouts[ $method ] = $request['timeout'];

				return $serve( $method, $request, $url );
			}
		);

		$this->assertIsArray( $out );
		$this->assertSame(
			array(
				'HEAD' => 15,
				'GET'  => 60,
			),
			$timeouts
		);
	}

	public function test_stores_a_numeric_alt_text_as_a_string(): void {
		self::login();

		list( $out ) = $this->from_url(
			array(
				'url' => 'https://example.com/year.png',
				'alt' => 2024,
			),
			self::serve( self::png( 1, 1 ) )
		);

		$this->assertIsArray( $out );
		$this->assertSame( '2024', $out['alt'] );
		$this->assertSame( '2024', get_post_meta( $out['attachment_id'], '_wp_attachment_image_alt', true ) );
	}

	/**
	 * Two Content-Length headers come back from wp_remote_retrieve_header() as an
	 * array, which (int) turns into 1, so the size check passes and the file is
	 * downloaded. Pinned as it is: download_url() has no size limit of its own.
	 */
	public function test_downloads_when_the_head_response_repeats_content_length(): void {
		self::login();
		$serve = self::serve( self::png( 1, 1 ) );

		list( $out, $requests ) = $this->from_url(
			array(
				'url' => 'https://example.com/twice.png',
				'alt' => 'Alt',
			),
			static function ( string $method, array $request, string $url ) use ( $serve ) {
				$response = $serve( $method, $request, $url );
				if ( 'HEAD' === $method ) {
					$response['headers']['content-length'] = array( (string) ( Media::MAX_BYTES + 1 ), (string) ( Media::MAX_BYTES + 1 ) );
				}

				return $response;
			}
		);

		$this->assertIsArray( $out );
		$this->assertSame( array( 'HEAD', 'GET' ), array_column( $requests, 0 ) );
	}

	public function test_reports_zero_width_and_height_for_a_file_that_is_not_an_image(): void {
		self::login();

		// No preview sizes, so WordPress does not hand this two-line PDF to Ghostscript, which
		// cannot read it and prints "Couldn't initialise file" into the test output.
		add_filter( 'fallback_intermediate_image_sizes', '__return_empty_array' );
		try {
			list( $out ) = $this->from_url(
				array(
					'url' => 'https://example.com/form.pdf',
					'alt' => 'Form',
				),
				self::serve( "%PDF-1.4\n%%EOF\n", null, 'application/pdf' )
			);
		} finally {
			remove_filter( 'fallback_intermediate_image_sizes', '__return_empty_array' );
		}

		$this->assertIsArray( $out );
		$this->assertSame( 'application/pdf', $out['mime'] );
		$this->assertSame( 0, $out['width'] );
		$this->assertSame( 0, $out['height'] );
	}
}

// cspell:ignore nohead fopen ftruncate fclose sideload Ghostscript initialise killable
