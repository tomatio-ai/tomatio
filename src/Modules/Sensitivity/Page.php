<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Sensitivity;

use AgentBrain\Modules\Admin\DateFormat;
use AgentBrain\Modules\Admin\Menu;
use AgentBrain\Modules\Admin\MenuGroups;
use AgentBrain\Modules\Admin\Ui;
use AgentBrain\Modules\Artifacts\Cpts;
use AgentBrain\Modules\Identity\Capabilities;

/**
 * TomaTío > Agents > Sensitive items (#1551): what is marked sensitive,
 * a form to mark or unmark one item, and the check of old memories.
 *
 * Capability: ab_approve_knowledge, the curators, who already decide what
 * the brain keeps. Starting the check of old memories is for the whole
 * brain, so it needs ab_manage.
 *
 * The page never shows the text of an item: a curator does not read every
 * scope. It shows what kind of item it is, its id, who or what marked it
 * and when.
 */
final class Page {

	public const SLUG       = 'tomatio-sensitive';
	public const CAPABILITY = Capabilities::CAP_APPROVE_KNOWLEDGE;

	public const ACTION_MARK  = 'tomatio_sensitive_mark';
	public const ACTION_CHECK = 'tomatio_sensitive_check';

	private const PER_PAGE = 50;

	public static function register(): void {
		if (! function_exists('add_action')) {
			return;
		}

		add_action('admin_menu', [self::class, 'addPage']);
		add_action('admin_menu', [self::class, 'hideRow'], 1000);
		add_action('admin_post_' . self::ACTION_MARK, [self::class, 'saveMark']);
		add_action('admin_post_' . self::ACTION_CHECK, [self::class, 'startCheck']);
	}

	public static function addPage(): void {
		$label = __('Sensitive items', 'tomatio');
		$hook  = add_submenu_page(Menu::PARENT, $label, $label, self::CAPABILITY, self::SLUG, [self::class, 'render']);
		if (is_string($hook) && $hook !== '') {
			add_action('load-' . $hook, static function () use ($label): void {
				$GLOBALS['title'] = $label; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the title of our own hidden page.
			});
		}
	}

	/** The page is reached from an agent's limits, never from the menu. */
	public static function hideRow(): void {
		global $submenu;

		foreach ((array) ($submenu[Menu::PARENT] ?? []) as $i => $item) {
			if ((string) ($item[2] ?? '') === self::SLUG) {
				$submenu[Menu::PARENT][$i][4] = trim((string) ($item[4] ?? '') . ' ' . MenuGroups::HIDDEN_CLASS); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- our own row.
			}
		}
	}

	/**
	 * @param array<string, string|int> $args
	 */
	public static function url(array $args = []): string {
		return add_query_arg(['page' => self::SLUG] + $args, admin_url('admin.php'));
	}

	public static function render(): void {
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to see what is marked sensitive.', 'tomatio'), 403);
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only selection, no state change.
		$said  = isset($_GET['said']) ? sanitize_key(wp_unslash((string) $_GET['said'])) : '';
		$paged = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
		// phpcs:enable

		$total = Marks::count();
		$about = '<p>' . esc_html__('An agent with "No sensitive items" switched on never gets an item marked here, whatever scopes it holds. Use it for an assistant from another vendor.', 'tomatio') . '</p>'
			. '<p>' . esc_html__('A new memory is marked when the brain\'s memory routing calls its text sensitive (pay, contracts, health, family). You can mark and unmark any item here.', 'tomatio') . '</p>';
		/* translators: %s: number of items */
		$out  = Ui::head(__('Sensitive items', 'tomatio'), sprintf(_n('%s item is marked sensitive.', '%s items are marked sensitive.', $total, 'tomatio'), number_format_i18n($total)), '', $about);
		$out .= self::notice($said);
		$out .= Ui::callout('warn', __('A mark hides what is marked, not everything you would call sensitive.', 'tomatio'), __('The brain guesses from words. Check what matters yourself, and keep what an outside assistant must never see in a scope it does not hold.', 'tomatio'));

		$out .= Ui::card(__('Mark or unmark one item', 'tomatio'), self::markForm());
		$out .= Ui::card(__('Old memories', 'tomatio'), self::checkCard());
		$out .= Ui::card(__('Marked sensitive', 'tomatio'), self::table($paged, $total));

		echo '<div class="wrap ab-admin ab-admin-sensitive">' . $out . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every piece is escaped where it is built.
	}

	private static function markForm(): string {
		$kinds = '<select id="ab-sensitive-kind" name="kind">'
			. '<option value="memory">' . esc_html__('Memory', 'tomatio') . '</option>'
			. '<option value="post">' . esc_html__('Knowledge, procedure, page or section', 'tomatio') . '</option>'
			. '</select>';
		$id    = '<input type="number" id="ab-sensitive-id" name="item" min="1" step="1" class="small-text" required />';
		$what  = '<select id="ab-sensitive-what" name="sensitive">'
			. '<option value="1">' . esc_html__('Sensitive', 'tomatio') . '</option>'
			. '<option value="0">' . esc_html__('Not sensitive', 'tomatio') . '</option>'
			. '</select>';

		return self::form(
			self::ACTION_MARK,
			'<p><label for="ab-sensitive-kind">' . esc_html__('Kind', 'tomatio') . '</label> ' . $kinds
			. ' <label for="ab-sensitive-id">' . esc_html__('Number', 'tomatio') . '</label> ' . $id
			. ' <label for="ab-sensitive-what">' . esc_html__('Mark as', 'tomatio') . '</label> ' . $what
			. ' <button type="submit" class="button button-primary">' . esc_html__('Save', 'tomatio') . '</button></p>'
			. '<p class="description">' . esc_html__('The number is the one an agent names the item by: a memory\'s id, or the id in the address of a knowledge entry, procedure or page. A section follows its page: give the number of a section and its whole page is marked.', 'tomatio') . '</p>'
		);
	}

	private static function checkCard(): string {
		$status = Backfill::status();
		if ($status['state'] === 'running') {
			/* translators: 1: number checked, 2: number marked */
			$now = sprintf(__('Checking: %1$s memories read so far, %2$s marked.', 'tomatio'), number_format_i18n($status['checked']), number_format_i18n($status['marked']));
		} elseif ($status['state'] === 'done') {
			/* translators: 1: number checked, 2: number marked */
			$now = sprintf(__('Checked: %1$s memories read, %2$s marked.', 'tomatio'), number_format_i18n($status['checked']), number_format_i18n($status['marked']));
		} else {
			$now = __('Not checked yet: memories written before marks existed have none.', 'tomatio');
		}

		$button = '';
		if (current_user_can(Capabilities::CAP_MANAGE) && $status['state'] !== 'running') {
			$button = self::form(self::ACTION_CHECK, '<button type="submit" class="button">' . esc_html($status['state'] === 'done' ? __('Check again', 'tomatio') : __('Check old memories', 'tomatio')) . '</button>');
		}

		return Ui::setting(
			__('Check old memories', 'tomatio'),
			esc_html($now),
			$button,
			'',
			'<p>' . esc_html__('Reads every memory in the background and marks the ones the built-in word list calls sensitive. Nothing leaves the brain. An item you already decided about stays as you left it. Look through the list below when it is done.', 'tomatio') . '</p>'
		);
	}

	private static function table(int $paged, int $total): string {
		$rows = Marks::listed(self::PER_PAGE, ($paged - 1) * self::PER_PAGE);
		if ($rows === []) {
			return '<p class="ab-empty">' . esc_html__('Nothing is marked sensitive.', 'tomatio') . '</p>';
		}

		$sources = [
			Marks::BY_ROUTER => __('Memory routing, when it was written', 'tomatio'),
			Marks::BY_CHECK  => __('The check of old memories', 'tomatio'),
			Marks::BY_PERSON => __('A person', 'tomatio'),
			Marks::BY_AGENT  => __('An agent', 'tomatio'),
		];

		$body = '';
		foreach ($rows as $row) {
			$kind = (string) $row['kind'];
			$id   = (int) $row['item_id'];
			$by   = (int) $row['marked_by'];
			$user = $by > 0 ? get_userdata($by) : false;
			$who  = $sources[(string) $row['source']] ?? (string) $row['source'];
			if ($user instanceof \WP_User) {
				$who .= ': ' . $user->display_name;
			}

			$body .= '<tr><th scope="row">' . esc_html(self::itemLabel($kind, $id)) . '</th>'
				. '<td>' . esc_html($who) . '</td>'
				. '<td>' . DateFormat::html((string) $row['created']) . '</td>'
				. '<td>' . self::form(
					self::ACTION_MARK,
					'<input type="hidden" name="kind" value="' . esc_attr($kind) . '" /><input type="hidden" name="item" value="' . esc_attr((string) $id) . '" /><input type="hidden" name="sensitive" value="0" />'
					. '<button type="submit" class="button button-small">' . esc_html__('Not sensitive', 'tomatio') . '</button>'
				) . '</td></tr>';
		}

		$out = '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__('Item', 'tomatio') . '</th><th scope="col">' . esc_html__('Marked by', 'tomatio') . '</th><th scope="col">' . esc_html__('When', 'tomatio') . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__('Actions', 'tomatio') . '</span></th></tr></thead><tbody>' . $body . '</tbody></table>';

		$pages = (int) ceil($total / self::PER_PAGE);
		if ($pages > 1) {
			$links = paginate_links(['base' => add_query_arg('paged', '%#%', self::url()), 'format' => '', 'current' => $paged, 'total' => $pages]);
			$out  .= '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post((string) $links) . '</div></div>';
		}

		return $out;
	}

	/** What kind of item an id is, in words, without its title or text. */
	private static function itemLabel(string $kind, int $id): string {
		if ($kind === Marks::KIND_MEMORY) {
			/* translators: %d: memory id */
			return sprintf(__('Memory %d', 'tomatio'), $id);
		}

		$words = [
			'ab_knowledge'           => __('Knowledge %d', 'tomatio'),
			'ab_procedure'           => __('Procedure %d', 'tomatio'),
			Cpts::ARTIFACT_POST_TYPE => __('Page %d', 'tomatio'),
		];

		/* translators: %d: item id */
		return sprintf($words[(string) get_post_type($id)] ?? __('Item %d', 'tomatio'), $id);
	}

	private static function notice(string $said): string {
		$words = [
			'marked'   => ['ok', __('Marked sensitive.', 'tomatio')],
			'unmarked' => ['ok', __('Marked not sensitive.', 'tomatio')],
			'check'    => ['ok', __('The check of old memories has started. It runs in the background.', 'tomatio')],
			'bad'      => ['bad', __('Not saved: there is no such item.', 'tomatio')],
		];

		return isset($words[$said]) ? Ui::callout($words[$said][0], $words[$said][1]) : '';
	}

	private static function form(string $action, string $inner): string {
		return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
			. '<input type="hidden" name="action" value="' . esc_attr($action) . '" />'
			. wp_nonce_field($action, '_wpnonce', true, false) . $inner . '</form>';
	}

	// -----------------------------------------------------------------
	// Saving
	// -----------------------------------------------------------------

	public static function saveMark(): void {
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to mark items.', 'tomatio'), 403);
		}
		check_admin_referer(self::ACTION_MARK);

		$kind      = isset($_POST['kind']) ? sanitize_key(wp_unslash((string) $_POST['kind'])) : '';
		$id        = isset($_POST['item']) ? absint(wp_unslash($_POST['item'])) : 0;
		$sensitive = isset($_POST['sensitive']) && (string) wp_unslash($_POST['sensitive']) === '1'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared to a literal.

		// A section follows its page: reads of a page give its sections too.
		if ($kind === Marks::KIND_POST && get_post_type($id) === Cpts::SECTION_POST_TYPE) {
			$id = (int) wp_get_post_parent_id($id);
		}

		$ok = in_array($kind, [Marks::KIND_MEMORY, Marks::KIND_POST], true) && self::exists($kind, $id)
			&& Marks::set($kind, $id, $sensitive, Marks::BY_PERSON, get_current_user_id());

		wp_safe_redirect(self::url(['said' => $ok ? ($sensitive ? 'marked' : 'unmarked') : 'bad']));
		exit;
	}

	public static function startCheck(): void {
		if (! current_user_can(Capabilities::CAP_MANAGE)) {
			wp_die(esc_html__('You do not have permission to check old memories.', 'tomatio'), 403);
		}
		check_admin_referer(self::ACTION_CHECK);

		Backfill::start(get_current_user_id());

		wp_safe_redirect(self::url(['said' => 'check']));
		exit;
	}

	/** Whether there is such an item: a memory row, or one of the brain's own posts. */
	public static function exists(string $kind, int $id): bool {
		if ($id <= 0) {
			return false;
		}
		if ($kind === Marks::KIND_MEMORY) {
			return \AgentBrain\Core\Db::getResults('SELECT id FROM ' . \AgentBrain\Modules\Memory\MemoryRepository::memoryTable() . ' WHERE id = %d LIMIT 1', [$id]) !== [];
		}

		$type = (string) get_post_type($id);

		return str_starts_with($type, 'ab_');
	}
}
