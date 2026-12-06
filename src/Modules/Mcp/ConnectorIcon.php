<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Mcp;

use AgentBrain\Core\RestNamespaces;
use AgentBrain\Modules\Admin\BrandIcon;
use AgentBrain\Modules\Sharing\AppIcon;
use WP_Error;
use WP_REST_Request;

/**
 * #778: the brain's own icon at an address any AI app can fetch, for a
 * brain without a Site Icon: its monogram (BrandIcon) as a PNG, or as an
 * SVG without GD. MCP serverInfo icons point here, and the Connect page
 * offers it as the icon to upload where an app asks for one (ChatGPT).
 * Never TomaTío's mark: the connector is the team's brain.
 *
 *   GET /wp-json/agent-brain/v1/brand-icon/{192|512}?v={hash}
 *
 * Public and read-only, like a favicon. The hash changes with the name,
 * the accent and the plugin version, since claude.ai caches connector
 * icons by address.
 */
final class ConnectorIcon {

	public const ROUTE = 'brand-icon';
	public const SIZES = [512, 192];

	/**
	 * #1332: ChatGPT takes an app's icon only as an upload by each person
	 * who adds the app, and refuses a file over 10 KB (a 512 px Site Icon is
	 * about 24 KB). The upload icon is the largest of these renders that
	 * fits.
	 */
	public const UPLOAD_ROUTE    = 'brand-icon/upload';
	public const UPLOAD_MAX      = 10240;
	public const UPLOAD_SIZES    = [192, 128, 96, 64];

	public static function register(): void {
		add_action('rest_api_init', [self::class, 'registerRoutes']);
		add_filter('rest_pre_serve_request', [self::class, 'serve'], 10, 2);
	}

	public static function registerRoutes(): void {
		RestNamespaces::register('/' . self::ROUTE . '/(?P<size>\d+)', [
			'methods'             => 'GET',
			'callback'            => [self::class, 'respond'],
			'permission_callback' => '__return_true',
		]);
		RestNamespaces::register('/' . self::UPLOAD_ROUTE, [
			'methods'             => 'GET',
			'callback'            => [self::class, 'respondUpload'],
			'permission_callback' => '__return_true',
		]);
	}

	/** Where the Connect page's "Download icon" button points. */
	public static function uploadUrl(): string {
		return add_query_arg('v', self::version(), rest_url(RestNamespaces::CANONICAL . '/' . self::UPLOAD_ROUTE));
	}

	/**
	 * The icon to upload in ChatGPT: the Site Icon, else the monogram, as a
	 * square PNG of at most UPLOAD_MAX bytes, at the largest of
	 * UPLOAD_SIZES that fits. Without GD, the Site Icon's own file when it
	 * fits; null when nothing fits.
	 */
	public static function uploadPng(): ?string {
		$base = has_site_icon() ? AppIcon::siteIconBytes() : null;

		if (! AppIcon::canDraw()) {
			return $base !== null && str_starts_with($base, "\x89PNG") && strlen($base) <= self::UPLOAD_MAX ? $base : null;
		}

		foreach (self::UPLOAD_SIZES as $size) {
			$png = $base !== null ? self::scaled($base, $size) : BrandIcon::png($size);
			if ($png !== null && strlen($png) <= self::UPLOAD_MAX) {
				return $png;
			}
		}

		return null;
	}

	/**
	 * @return IconResponse|WP_Error
	 */
	public static function respondUpload(WP_REST_Request $request) {
		$png = self::uploadPng();

		return $png !== null
			? new IconResponse($png, 'image/png')
			: new WP_Error('rest_no_route', 'No icon small enough.', ['status' => 404]);
	}

	/** $bytes (an image) as a $size px square PNG, centre-cropped, transparency kept. */
	private static function scaled(string $bytes, int $size): ?string {
		$source = @imagecreatefromstring($bytes); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a broken image gives null.
		if ($source === false) {
			return null;
		}

		$canvas = imagecreatetruecolor($size, $size);
		imagealphablending($canvas, false);
		imagesavealpha($canvas, true);
		imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
		$w    = imagesx($source);
		$h    = imagesy($source);
		$side = min($w, $h);
		imagecopyresampled($canvas, $source, 0, 0, (int) (($w - $side) / 2), (int) (($h - $side) / 2), $size, $size, $side, $side);
		imagedestroy($source);

		ob_start();
		imagepng($canvas, null, 9);
		$png = (string) ob_get_clean();
		imagedestroy($canvas);

		return $png !== '' ? $png : null;
	}

	public static function url(int $size): string {
		return add_query_arg('v', self::version(), rest_url(RestNamespaces::CANONICAL . '/' . self::ROUTE . '/' . $size));
	}

	/**
	 * The monogram as serverInfo icons: PNG at 512 and 192 px, or one SVG.
	 *
	 * @return array<int, array{src:string, mimeType:string, sizes:string[]}>
	 */
	public static function icons(): array {
		if (! AppIcon::canDraw()) {
			return [['src' => self::url(512), 'mimeType' => 'image/svg+xml', 'sizes' => ['any']]];
		}

		$icons = [];
		foreach (self::SIZES as $size) {
			$icons[] = ['src' => self::url($size), 'mimeType' => 'image/png', 'sizes' => [$size . 'x' . $size]];
		}

		return $icons;
	}

	/**
	 * @return IconResponse|WP_Error
	 */
	public static function respond(WP_REST_Request $request) {
		$size = (int) $request['size'];
		if (! in_array($size, self::SIZES, true)) {
			return new WP_Error('rest_no_route', 'No such icon.', ['status' => 404]);
		}

		$png = BrandIcon::png($size);

		return $png !== null
			? new IconResponse($png, 'image/png')
			: new IconResponse(BrandIcon::svg(BrandIcon::name(), BrandIcon::accent()), 'image/svg+xml');
	}

	/**
	 * rest_pre_serve_request: the icon's bytes instead of JSON. Headers
	 * were already sent by the REST server.
	 *
	 * @param mixed $served
	 * @param mixed $result
	 * @return mixed
	 */
	public static function serve($served, $result) {
		if ($served || ! $result instanceof IconResponse) {
			return $served;
		}

		echo $result->bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- image bytes.

		return true;
	}

	private static function version(): string {
		return substr(md5(BrandIcon::name() . '|' . BrandIcon::accent() . '|' . (AppIcon::canDraw() ? 'png' : 'svg') . '|' . (int) get_option('site_icon') . '|' . \AGENT_BRAIN_VERSION), 0, 8);
	}
}
