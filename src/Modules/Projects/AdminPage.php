<?php

declare(strict_types=1);

namespace AgentBrain\Modules\Projects;

use AgentBrain\Modules\Admin\EmptyState;
use AgentBrain\Modules\Admin\Menu;
use AgentBrain\Modules\Admin\Ui;
use AgentBrain\Modules\Guests\Enabled as GuestsEnabled;
use AgentBrain\Modules\Guests\OwnerPage as GuestOwnerPage;
use AgentBrain\Modules\Guests\Repository as GuestRepository;
use AgentBrain\Modules\Identity\Capabilities;
use AgentBrain\Modules\Identity\Scopes;
use AgentBrain\Modules\Portability\ExportFailed;
use AgentBrain\Modules\Portability\Exports;
use AgentBrain\Modules\Portability\ExportStore;
use WP_Error;

/**
 * #1280: TomaTío > Projects. Make and run projects: create, edit, archive
 * and restore; add existing scopes as shared or reference; give people and
 * agents read or write access (which sets the grants on the project's
 * scopes); see each member's private scope.
 *
 * Capability: ab_grant_scopes (curators and managers), the same the
 * Projects service and the Scopes screen check. Every change goes through
 * Projects, which audits it; grants also write their own scope_grant rows.
 */
final class AdminPage {

	public const CAPABILITY = Capabilities::CAP_GRANT_SCOPES;
	public const SLUG       = 'agent-brain-projects';

	public const ACTION_CREATE  = 'tomatio_project_create';
	public const ACTION_UPDATE  = 'tomatio_project_update';
	public const ACTION_STATUS  = 'tomatio_project_status';
	public const ACTION_ATTACH  = 'tomatio_project_attach';
	public const ACTION_DETACH  = 'tomatio_project_detach';
	public const ACTION_ACCESS  = 'tomatio_project_access';
	public const ACTION_UPGRADE = 'tomatio_project_upgrade';
	public const ACTION_EXPORT  = 'tomatio_project_export';

	public static function register(): void {
		if (! function_exists('add_action')) {
			return;
		}
		add_action('admin_menu', [ self::class, 'addMenu' ]);
		foreach ([ self::ACTION_CREATE, self::ACTION_UPDATE, self::ACTION_STATUS, self::ACTION_ATTACH, self::ACTION_DETACH, self::ACTION_ACCESS, self::ACTION_UPGRADE ] as $action) {
			add_action('admin_post_' . $action, [ self::class, 'handle' ]);
		}
		add_action('admin_post_' . self::ACTION_EXPORT, [ self::class, 'handleExport' ]);
	}

	public static function addMenu(): void {
		add_submenu_page(
			Menu::PARENT,
			__('Projects', 'tomatio'),
			__('Projects', 'tomatio'),
			self::CAPABILITY,
			self::SLUG,
			[ self::class, 'render' ]
		);
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                          */
	/* ------------------------------------------------------------------ */

	public static function render(): void {
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to manage projects.', 'tomatio'), 403);
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only selectors.
		$projectId = isset($_GET['project']) ? absint(wp_unslash($_GET['project'])) : 0;
		$view      = isset($_GET['view']) && sanitize_key(wp_unslash($_GET['view'])) === 'archived' ? 'archived' : 'active';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$project = $projectId > 0 ? Projects::get($projectId) : null;
		if ($project !== null) {
			self::renderProject($project);

			return;
		}

		$all      = Projects::all(true);
		$active   = array_values(array_filter($all, static fn (array $p): bool => $p['status'] === Projects::STATUS_ACTIVE));
		$archived = array_values(array_filter($all, static fn (array $p): bool => $p['status'] === Projects::STATUS_ARCHIVED));
		/* translators: %s: number of active projects */
		$status = esc_html(sprintf(_n('%s active project', '%s active projects', count($active), 'tomatio'), number_format_i18n(count($active))));
		$about  = '<p>' . esc_html__('A project groups the scopes for one piece of work. Its shared scopes are what the project knows; reference scopes are read but owned elsewhere; each person gets a private scope in it the first time their AI saves something there.', 'tomatio') . '</p>'
			. '<p>' . esc_html__('Giving someone access sets their grants on the project\'s scopes. Archiving keeps everything and takes the project out of briefings and pickers until you restore it.', 'tomatio') . '</p>';
		$actions = '<a class="button button-primary" href="#ab-project-new">' . esc_html__('Add a project', 'tomatio') . '</a>';

		echo '<div class="wrap ab-admin ab-admin-projects">' . Ui::head(__('Projects', 'tomatio'), $status, $actions, $about); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		self::renderNotice();
		self::renderUpgrade();
		self::renderCreateForm($all === []);

		$chips = Ui::chips([
			[ 'label' => __('Active', 'tomatio'), 'url' => self::url([]), 'count' => count($active), 'current' => $view === 'active' ],
			[ 'label' => __('Archived', 'tomatio'), 'url' => self::url([ 'view' => 'archived' ]), 'count' => count($archived), 'current' => $view === 'archived' ],
		], __('Show projects', 'tomatio'));
		echo $chips; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes.

		self::renderList($view === 'archived' ? $archived : $active, $view);
		echo '</div>';
	}

	/**
	 * #1283: the shared scopes in no project, as the projects the upgrade
	 * would make (its dry run), and the one button that turns it on.
	 */
	private static function renderUpgrade(): void {
		$plan = Upgrade::plan();
		if ($plan === []) {
			return;
		}
		$on = Upgrade::enabled();
		echo '<section class="ab-ui-card ab-project-upgrade"><h2 class="ab-ui-kicker">' . esc_html($on ? __('New shared scopes', 'tomatio') : __('Projects for your scopes', 'tomatio')) . '</h2>';
		echo '<p>' . esc_html(
			$on
				/* translators: %s: number of scopes */
				? sprintf(_n('%s shared scope is in no project yet. Make it a project of its own:', '%s shared scopes are in no project yet. Make each a project of its own:', count($plan), 'tomatio'), number_format_i18n(count($plan)))
				/* translators: %s: number of scopes */
				: sprintf(_n('This brain has %s shared scope in no project. Turning projects on makes it a project of the same name, with the scope as its shared scope:', 'This brain has %s shared scopes in no project. Turning projects on makes each a project of the same name, with that scope as its shared scope:', count($plan), 'tomatio'), number_format_i18n(count($plan)))
		) . '</p><ul class="ab-project-upgrade-list">';
		foreach ($plan as $row) {
			echo '<li><strong>' . esc_html($row['name']) . '</strong> <code>' . esc_html($row['slug']) . '</code></li>';
		}
		echo '</ul><p>' . esc_html__('Nothing moves and nobody\'s access changes: a project only groups scopes. Private scopes stay as they are. You can rename, archive or regroup the projects afterwards.', 'tomatio') . '</p>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		self::nonce(self::ACTION_UPGRADE . '_0');
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_UPGRADE) . '" />';
		/* translators: %s: number of projects */
		submit_button(sprintf(_n('Make %s project', 'Make %s projects', count($plan), 'tomatio'), number_format_i18n(count($plan))), 'primary', 'submit_upgrade', false);
		echo '</form></section>';
	}

	private static function renderCreateForm(bool $open): void {
		echo '<details id="ab-project-new" class="ab-ui-card ab-ui-new"' . ($open ? ' open' : '') . '><summary>' . esc_html__('Add a project', 'tomatio') . '</summary>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		self::nonce(self::ACTION_CREATE);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_CREATE) . '" />';
		self::fields('new', '', '', '');
		submit_button(__('Add project', 'tomatio'), 'primary', 'submit', false);
		echo '</form></details>';
	}

	private static function fields(string $id, string $name, string $slug, string $description): void {
		echo '<p><label for="ab_project_name_' . esc_attr($id) . '">' . esc_html__('Name', 'tomatio') . '</label><br />'
			. '<input type="text" id="ab_project_name_' . esc_attr($id) . '" name="name" class="regular-text" required maxlength="' . esc_attr((string) Projects::NAME_MAX) . '" value="' . esc_attr($name) . '" /></p>';
		echo '<p><label for="ab_project_slug_' . esc_attr($id) . '">' . esc_html__('Short name', 'tomatio') . '</label><br />'
			. '<input type="text" id="ab_project_slug_' . esc_attr($id) . '" name="slug" class="regular-text" maxlength="' . esc_attr((string) Projects::SLUG_MAX) . '" pattern="[a-z0-9-]*" value="' . esc_attr($slug) . '" aria-describedby="ab_project_slug_help_' . esc_attr($id) . '" />'
			. '<br /><span id="ab_project_slug_help_' . esc_attr($id) . '" class="description">' . esc_html__('Lowercase letters, digits and hyphens. An AI names the project by it. Left empty, it is made from the name.', 'tomatio') . '</span></p>';
		echo '<p><label for="ab_project_desc_' . esc_attr($id) . '">' . esc_html__('Description', 'tomatio') . '</label><br />'
			. '<textarea id="ab_project_desc_' . esc_attr($id) . '" name="description" class="large-text" rows="3">' . esc_textarea($description) . '</textarea></p>';
	}

	/**
	 * @param array<int, array<string, mixed>> $projects
	 */
	private static function renderList(array $projects, string $view): void {
		if ($projects === []) {
			$empty = EmptyState::html(
				$view === 'archived' ? __('No archived projects', 'tomatio') : __('No projects yet', 'tomatio'),
				$view === 'archived'
					? __('An archived project keeps its scopes and memories; it shows here until you restore it.', 'tomatio')
					: __('Add one, give it a shared scope, then give people and agents access to it.', 'tomatio'),
				$view === 'archived' ? null : [ 'label' => __('Add a project', 'tomatio'), 'url' => '#ab-project-new' ]
			);
			echo $empty; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- EmptyState escapes.

			return;
		}

		echo '<div class="ab-ui-card"><div class="ab-table-wrap"><table class="widefat striped ab-project-list"><thead><tr>'
			. '<th scope="col">' . esc_html__('Project', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Short name', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Scopes', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Members', 'tomatio') . '</th>'
			. '</tr></thead><tbody>';
		foreach ($projects as $project) {
			$id = (int) $project['id'];
			echo '<tr><td><a href="' . esc_url(self::url([ 'project' => $id ])) . '"><strong>' . esc_html((string) $project['name']) . '</strong></a>'
				. ((string) $project['description'] !== '' ? '<br /><span class="description">' . esc_html(wp_trim_words((string) $project['description'], 20)) . '</span>' : '')
				. '</td><td><code>' . esc_html((string) $project['slug']) . '</code></td>'
				. '<td>' . esc_html(number_format_i18n(count(Projects::scopes($id)))) . '</td>'
				. '<td>' . esc_html(number_format_i18n(count(Projects::members($id)))) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	/**
	 * @param array<string, mixed> $project
	 */
	private static function renderProject(array $project): void {
		$id       = (int) $project['id'];
		$archived = $project['status'] === Projects::STATUS_ARCHIVED;
		$status   = $archived ? Ui::tag(__('Archived', 'tomatio'), 'warn') : Ui::tag(__('Active', 'tomatio'), 'ok');
		$back     = '<a class="button" href="' . esc_url(self::url($archived ? [ 'view' => 'archived' ] : [])) . '">' . esc_html__('All projects', 'tomatio') . '</a>';

		echo '<div class="wrap ab-admin ab-admin-projects">' . Ui::head((string) $project['name'], $status . ' <code>' . esc_html((string) $project['slug']) . '</code>', $back); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes; parts escaped above.
		self::renderNotice();
		if ($archived) {
			echo Ui::callout('warn', __('This project is archived.', 'tomatio'), __('Its scopes and memories are kept. It is left out of briefings and pickers until you restore it.', 'tomatio')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes.
		}

		self::renderScopes($id, $archived);
		self::renderMembers($id, $archived);
		self::renderGuests($id, $archived);
		self::renderExport($id);

		echo '<section class="ab-ui-card"><h2 class="ab-ui-kicker">' . esc_html__('Details', 'tomatio') . '</h2>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		self::nonce(self::ACTION_UPDATE . '_' . $id);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_UPDATE) . '" /><input type="hidden" name="project" value="' . esc_attr((string) $id) . '" />';
		self::fields((string) $id, (string) $project['name'], (string) $project['slug'], (string) $project['description']);
		submit_button(__('Save details', 'tomatio'), 'primary', 'submit', false);
		echo '</form>';

		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ab-project-status">';
		self::nonce(self::ACTION_STATUS . '_' . $id);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_STATUS) . '" /><input type="hidden" name="project" value="' . esc_attr((string) $id) . '" />';
		echo '<input type="hidden" name="status" value="' . esc_attr($archived ? Projects::STATUS_ACTIVE : Projects::STATUS_ARCHIVED) . '" />';
		echo '<p>' . esc_html($archived ? __('Restoring puts the project back in briefings and pickers.', 'tomatio') : __('Archiving deletes nothing. You can restore it at any time.', 'tomatio')) . '</p>';
		submit_button($archived ? __('Restore project', 'tomatio') : __('Archive project', 'tomatio'), 'secondary', 'submit_status', false);
		echo '</form></section></div>';
	}

	/**
	 * #1293: download this project as a PCP archive, to bring into another
	 * brain with Move scopes here.
	 */
	private static function renderExport(int $projectId): void {
		echo '<section class="ab-ui-card"><h2 class="ab-ui-kicker">' . esc_html__('Export', 'tomatio') . '</h2>';
		echo '<p>' . esc_html__('Download this project as a PCP archive: its shared and reference scopes, and your own private scope. Nothing from other scopes or projects goes in the file, and nobody else\'s private scope. Bring it into another brain with Move scopes here, on its Export and import page.', 'tomatio') . '</p>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		self::nonce(self::ACTION_EXPORT . '_' . $projectId);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_EXPORT) . '" /><input type="hidden" name="project" value="' . esc_attr((string) $projectId) . '" />';
		submit_button(__('Download the project', 'tomatio'), 'secondary', 'submit_export', false);
		echo '</form></section>';
	}

	/**
	 * #1284: guests' AIs that ask this project (Share expertise), with a
	 * link to TomaTío > Guests, where they are invited and managed.
	 */
	private static function renderGuests(int $projectId, bool $archived): void {
		if (! GuestsEnabled::on()) {
			return;
		}
		$open = array_filter(GuestRepository::forProject($projectId), static fn (array $row): bool => $row['status'] !== GuestRepository::STATUS_REVOKED);
		$text = $open === []
			? __('No guest\'s AI asks this project yet. A guest reads its shared and reference scopes only, never anyone\'s private notes.', 'tomatio')
			: sprintf(
				/* translators: %d: number of guests and invites */
				_n('%d guest or invite can ask this project: its shared and reference scopes only, never anyone\'s private notes.', '%d guests or invites can ask this project: its shared and reference scopes only, never anyone\'s private notes.', count($open), 'tomatio'),
				count($open)
			);
		if ($open !== [] && $archived) {
			$text .= ' ' . __('They are paused while the project is archived.', 'tomatio');
		}

		echo '<section class="ab-ui-card ab-project-guests"><h2 class="ab-ui-kicker">' . esc_html__('Guests', 'tomatio') . '</h2>';
		echo '<p>' . esc_html($text) . ' <a href="' . esc_url(GuestOwnerPage::url()) . '">' . esc_html__('Invite or manage guests', 'tomatio') . '</a></p></section>';
	}

	private static function renderScopes(int $projectId, bool $archived): void {
		$roles = [
			Projects::ROLE_SHARED    => __('Shared', 'tomatio'),
			Projects::ROLE_REFERENCE => __('Reference', 'tomatio'),
			Projects::ROLE_PRIVATE   => __('Private', 'tomatio'),
		];
		$links = Projects::scopes($projectId);

		echo '<section class="ab-ui-card"><h2 class="ab-ui-kicker">' . esc_html__('Scopes', 'tomatio') . '</h2>';
		if ($links === []) {
			echo '<p>' . esc_html__('No scopes yet. Add a shared scope: it holds what the project knows, and access is granted on it.', 'tomatio') . '</p>';
		} else {
			echo '<div class="ab-table-wrap"><table class="widefat striped ab-project-scopes"><thead><tr>'
				. '<th scope="col">' . esc_html__('Scope', 'tomatio') . '</th>'
				. '<th scope="col">' . esc_html__('Role', 'tomatio') . '</th>'
				. '<th scope="col">' . esc_html__('Belongs to', 'tomatio') . '</th>'
				. '<th scope="col"><span class="screen-reader-text">' . esc_html__('Actions', 'tomatio') . '</span></th></tr></thead><tbody>';
			foreach ($links as $link) {
				$term  = get_term($link['scope_id'], Scopes::TAXONOMY);
				$name  = $term instanceof \WP_Term ? $term->name : '#' . $link['scope_id'];
				$owner = $link['owner_id'] > 0 ? self::userName($link['owner_id']) : __('The project', 'tomatio');
				echo '<tr><td>' . esc_html($name) . '</td><td>' . Ui::tag($roles[ $link['role'] ] ?? $link['role'], $link['role'] === Projects::ROLE_SHARED ? 'ok' : ($link['role'] === Projects::ROLE_PRIVATE ? 'info' : '')) . '</td><td>' . esc_html($owner) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui::tag escapes.
				if ($link['role'] !== Projects::ROLE_PRIVATE) {
					echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
					self::nonce(self::ACTION_DETACH . '_' . $projectId);
					echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_DETACH) . '" /><input type="hidden" name="project" value="' . esc_attr((string) $projectId) . '" /><input type="hidden" name="scope" value="' . esc_attr((string) $link['scope_id']) . '" />';
					/* translators: %s: scope name */
					echo '<button type="submit" class="button-link" aria-label="' . esc_attr(sprintf(__('Take %s out of the project', 'tomatio'), $name)) . '">' . esc_html__('Take out', 'tomatio') . '</button></form>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
			echo '<p class="description">' . esc_html__('Taking a scope out keeps the scope, its memories and its grants.', 'tomatio') . '</p>';
		}

		$candidates = self::attachableScopes($projectId);
		if (! $archived && $candidates !== []) {
			echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ab-project-attach">';
			self::nonce(self::ACTION_ATTACH . '_' . $projectId);
			echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_ATTACH) . '" /><input type="hidden" name="project" value="' . esc_attr((string) $projectId) . '" />';
			echo '<p><label for="ab_project_attach_scope">' . esc_html__('Add a scope', 'tomatio') . '</label> <select id="ab_project_attach_scope" name="scope">';
			foreach ($candidates as $scopeId => $name) {
				echo '<option value="' . esc_attr((string) $scopeId) . '">' . esc_html($name) . '</option>';
			}
			echo '</select> <label for="ab_project_attach_role">' . esc_html__('as', 'tomatio') . '</label> <select id="ab_project_attach_role" name="role">'
				. '<option value="' . esc_attr(Projects::ROLE_SHARED) . '">' . esc_html__('Shared (the project\'s own)', 'tomatio') . '</option>'
				. '<option value="' . esc_attr(Projects::ROLE_REFERENCE) . '">' . esc_html__('Reference (read only, owned elsewhere)', 'tomatio') . '</option>'
				. '</select> ';
			submit_button(__('Add scope', 'tomatio'), 'secondary', 'submit_attach', false);
			echo '</p></form>';
		}
		echo '</section>';
	}

	private static function renderMembers(int $projectId, bool $archived): void {
		$members = Projects::members($projectId);
		$levels  = [
			Projects::ACCESS_READ  => __('Reads', 'tomatio'),
			Projects::ACCESS_WRITE => __('Reads and writes', 'tomatio'),
			Projects::ACCESS_NONE  => __('Private scope only', 'tomatio'),
		];

		echo '<section class="ab-ui-card"><h2 class="ab-ui-kicker">' . esc_html__('People and agents', 'tomatio') . '</h2>';
		if ($members === []) {
			echo '<p>' . esc_html__('Nobody has access yet.', 'tomatio') . '</p>';
		} else {
			echo '<div class="ab-table-wrap"><table class="widefat striped ab-project-members"><thead><tr>'
				. '<th scope="col">' . esc_html__('Name', 'tomatio') . '</th>'
				. '<th scope="col">' . esc_html__('Kind', 'tomatio') . '</th>'
				. '<th scope="col">' . esc_html__('Access', 'tomatio') . '</th>'
				. '<th scope="col">' . esc_html__('Private scope', 'tomatio') . '</th>'
				. '<th scope="col"><span class="screen-reader-text">' . esc_html__('Actions', 'tomatio') . '</span></th></tr></thead><tbody>';
			foreach ($members as $member) {
				$name    = self::userName($member['user_id']);
				$private = '—';
				if ($member['private_scope'] > 0) {
					$term    = get_term($member['private_scope'], Scopes::TAXONOMY);
					$private = $term instanceof \WP_Term ? $term->name : '#' . $member['private_scope'];
				}
				echo '<tr><td>' . esc_html($name) . '</td><td>' . esc_html($member['agent'] ? __('Agent', 'tomatio') : __('Person', 'tomatio')) . '</td>'
					. '<td>' . esc_html($levels[ $member['level'] ] ?? $member['level']) . '</td><td>' . esc_html($private) . '</td><td>';
				if ($member['level'] !== Projects::ACCESS_NONE) {
					echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
					self::nonce(self::ACTION_ACCESS . '_' . $projectId);
					echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_ACCESS) . '" /><input type="hidden" name="project" value="' . esc_attr((string) $projectId) . '" /><input type="hidden" name="user" value="' . esc_attr((string) $member['user_id']) . '" /><input type="hidden" name="level" value="' . esc_attr(Projects::ACCESS_NONE) . '" />';
					/* translators: %s: person or agent name */
					echo '<button type="submit" class="button-link" aria-label="' . esc_attr(sprintf(__('Remove %s from the project', 'tomatio'), $name)) . '">' . esc_html__('Remove', 'tomatio') . '</button></form>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}

		if ($archived) {
			echo '</section>';

			return;
		}
		if (Projects::scopeIds($projectId, Projects::ROLE_SHARED) === []) {
			echo '<p class="description">' . esc_html__('Add a shared scope first: access is granted on the project\'s scopes.', 'tomatio') . '</p></section>';

			return;
		}

		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ab-project-access">';
		self::nonce(self::ACTION_ACCESS . '_' . $projectId);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_ACCESS) . '" /><input type="hidden" name="project" value="' . esc_attr((string) $projectId) . '" />';
		echo '<p><label for="ab_project_access_user">' . esc_html__('Give access to', 'tomatio') . '</label> <select id="ab_project_access_user" name="user">';
		foreach (self::people() as $userId => $label) {
			echo '<option value="' . esc_attr((string) $userId) . '">' . esc_html($label) . '</option>';
		}
		echo '</select> <label for="ab_project_access_level">' . esc_html__('who', 'tomatio') . '</label> <select id="ab_project_access_level" name="level">'
			. '<option value="' . esc_attr(Projects::ACCESS_WRITE) . '">' . esc_html__('reads and writes', 'tomatio') . '</option>'
			. '<option value="' . esc_attr(Projects::ACCESS_READ) . '">' . esc_html__('reads', 'tomatio') . '</option>'
			. '</select> ';
		submit_button(__('Give access', 'tomatio'), 'secondary', 'submit_access', false);
		echo '</p><p class="description">' . esc_html__('Reads: every shared and reference scope. Writes: also the shared scopes. Removing someone takes away the shared scopes and leaves reference scopes as they were.', 'tomatio') . '</p></form></section>';
	}

	/**
	 * A nonce field without an id: a page with several forms would otherwise
	 * repeat id="_wpnonce".
	 */
	private static function nonce(string $action): void {
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '" />';
	}

	private static function renderNotice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flash code.
		$code     = isset($_GET['ab_notice']) ? sanitize_key(wp_unslash($_GET['ab_notice'])) : '';
		$messages = [
			'created'  => [ 'success', __('Project added. Give it a shared scope next.', 'tomatio') ],
			'updated'  => [ 'success', __('Project saved.', 'tomatio') ],
			'archived' => [ 'success', __('Project archived. Nothing was deleted.', 'tomatio') ],
			'restored' => [ 'success', __('Project restored.', 'tomatio') ],
			'attached' => [ 'success', __('Scope added to the project.', 'tomatio') ],
			'detached' => [ 'success', __('Scope taken out of the project. The scope and its memories are kept.', 'tomatio') ],
			'access'   => [ 'success', __('Access saved.', 'tomatio') ],
			'upgraded' => [ 'success', __('Projects made from your shared scopes. Nothing moved and no access changed.', 'tomatio') ],
		];
		if (isset($messages[ $code ])) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>' . esc_html($messages[ $code ][1]) . '</p></div>';

			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flash text, escaped.
		$error = isset($_GET['ab_error']) ? sanitize_text_field(wp_unslash($_GET['ab_error'])) : '';
		if ($error !== '') {
			echo '<div class="notice notice-error is-dismissible" role="alert"><p>' . esc_html($error) . '</p></div>';
		}
	}

	/* ------------------------------------------------------------------ */
	/* Actions                                                            */
	/* ------------------------------------------------------------------ */

	public static function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- process() verifies the nonce.
		$post = (array) wp_unslash($_POST);
		wp_safe_redirect(self::process($post));
		exit;
	}

	/**
	 * #1293: builds the project's archive and sends it, or goes back to
	 * the project with the reason.
	 */
	public static function handleExport(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		$projectId = absint(wp_unslash($_POST['project'] ?? 0));
		check_admin_referer(self::ACTION_EXPORT . '_' . $projectId);
		$user = (int) get_current_user_id();
		if (! Exports::canExportProject($user)) {
			wp_die(esc_html__('You do not have permission to export projects.', 'tomatio'), 403);
		}

		$project = Repository::find($projectId);
		try {
			if ($project === null) {
				throw new ExportFailed('not_found', __('This project no longer exists.', 'tomatio'));
			}
			$file = ( new Exports() )->createProjectFile($user, ProjectsExport::scope((string) $project['slug'], $user));
		} catch (ExportFailed $e) {
			wp_safe_redirect(self::fail([ 'project' => $projectId ], new WP_Error('ab_project_export', $e->getMessage())));
			exit;
		}

		ExportStore::sendFile($file['path'], $file['name'], $file['sha256']);
		wp_delete_file($file['path']);
		exit;
	}

	/**
	 * Runs one form post and returns where to go next. Dies on a missing
	 * capability or a bad nonce.
	 *
	 * @param array<string, mixed> $post
	 */
	public static function process(array $post): string {
		if (! current_user_can(self::CAPABILITY)) {
			wp_die(esc_html__('You do not have permission to manage projects.', 'tomatio'), 403);
		}
		$action    = is_string($post['action'] ?? null) ? $post['action'] : '';
		$projectId = absint($post['project'] ?? 0);
		$nonceKey  = $action === self::ACTION_CREATE ? self::ACTION_CREATE : $action . '_' . $projectId;
		$nonce     = is_string($post['_wpnonce'] ?? null) ? $post['_wpnonce'] : '';
		if ($action === '' || wp_verify_nonce($nonce, $nonceKey) === false) {
			wp_die(esc_html__('The link you followed has expired. Please go back and try again.', 'tomatio'), 403);
		}

		$actor = (int) get_current_user_id();
		$text  = static fn (string $key): string => is_string($post[ $key ] ?? null) ? (string) $post[ $key ] : '';

		switch ($action) {
			case self::ACTION_CREATE:
				$result = Projects::create($actor, $text('name'), $text('slug'), $text('description'));

				return is_int($result) ? self::url([ 'project' => $result, 'ab_notice' => 'created' ]) : self::fail([], $result);

			case self::ACTION_UPDATE:
				$result = Projects::update($actor, $projectId, [ 'name' => $text('name'), 'slug' => $text('slug'), 'description' => $text('description') ]);

				return self::after($projectId, $result, 'updated');

			case self::ACTION_STATUS:
				$archive = $text('status') === Projects::STATUS_ARCHIVED;
				$result  = $archive ? Projects::archive($actor, $projectId) : Projects::restore($actor, $projectId);

				return self::after($projectId, $result, $archive ? 'archived' : 'restored');

			case self::ACTION_ATTACH:
				$result = Projects::attach($actor, $projectId, absint($post['scope'] ?? 0), $text('role'));

				return self::after($projectId, $result, 'attached');

			case self::ACTION_DETACH:
				$result = Projects::detach($actor, $projectId, absint($post['scope'] ?? 0));

				return self::after($projectId, $result, 'detached');

			case self::ACTION_ACCESS:
				$result = Projects::setAccess($actor, $projectId, absint($post['user'] ?? 0), $text('level'));

				return self::after($projectId, $result, 'access');

			case self::ACTION_UPGRADE:
				$result = Upgrade::run($actor);
				if ($result['created'] === [] && $result['skipped'] !== []) {
					return self::fail([], new WP_Error('ab_project_upgrade', implode(' ', $result['skipped'])));
				}

				return self::url([ 'ab_notice' => 'upgraded' ]);
		}

		return self::url([]);
	}

	/**
	 * @param true|WP_Error $result
	 */
	private static function after(int $projectId, $result, string $notice): string {
		return $result === true ? self::url([ 'project' => $projectId, 'ab_notice' => $notice ]) : self::fail([ 'project' => $projectId ], $result);
	}

	/**
	 * @param array<string, scalar> $args
	 */
	private static function fail(array $args, WP_Error $error): string {
		return self::url($args + [ 'ab_error' => rawurlencode($error->get_error_message()) ]);
	}

	/**
	 * @param array<string, scalar> $args
	 */
	public static function url(array $args): string {
		return add_query_arg(array_merge([ 'page' => self::SLUG ], $args), admin_url('admin.php'));
	}

	/* ------------------------------------------------------------------ */
	/* Lookups                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Shared scopes not yet in this project and not owned by another
	 * project: the ones Projects::attach() can take (as shared or
	 * reference; it refuses a second owner itself).
	 *
	 * @return array<int, string> scope id => name
	 */
	private static function attachableScopes(int $projectId): array {
		$in    = array_flip(Projects::scopeIds($projectId));
		$terms = get_terms([ 'taxonomy' => Scopes::TAXONOMY, 'hide_empty' => false, 'orderby' => 'name' ]);
		$out   = [];
		foreach (is_array($terms) ? $terms : [] as $term) {
			if (! $term instanceof \WP_Term || isset($in[ $term->term_id ]) || ScopeKind::of($term->term_id) !== ScopeKind::SHARED) {
				continue;
			}
			$out[ $term->term_id ] = $term->name;
		}

		return $out;
	}

	/**
	 * People and agents who can be given access, people first.
	 *
	 * @return array<int, string> user id => label
	 */
	private static function people(): array {
		$users  = get_users([ 'orderby' => 'display_name', 'number' => 500 ]);
		$people = [];
		$agents = [];
		foreach ($users as $user) {
			$id = (int) $user->ID;
			if (Capabilities::isPureAgent($id)) {
				/* translators: %s: agent name */
				$agents[ $id ] = sprintf(__('%s (agent)', 'tomatio'), $user->display_name);
			} else {
				$people[ $id ] = (string) $user->display_name;
			}
		}

		return $people + $agents;
	}

	private static function userName(int $userId): string {
		$user = get_userdata($userId);

		return $user instanceof \WP_User ? $user->display_name : '#' . $userId;
	}
}
