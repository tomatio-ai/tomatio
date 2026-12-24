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
 * #1311: a project is a team project (everyone on the team is on it) or a
 * private one (only the people added). Changing it asks first, listing
 * who gets or loses access; projects made before it are listed for an
 * administrator to choose.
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
	public const ACTION_REPAIR  = 'tomatio_project_repair_private';
	public const ACTION_VISIBILITY = 'tomatio_project_visibility';
	public const ACTION_REVIEW     = 'tomatio_project_visibility_review';
	public const ACTION_ADMINS     = 'tomatio_project_admins';

	public static function register(): void {
		if (! function_exists('add_action')) {
			return;
		}
		add_action('admin_menu', [ self::class, 'addMenu' ]);
		foreach ([ self::ACTION_CREATE, self::ACTION_UPDATE, self::ACTION_STATUS, self::ACTION_ATTACH, self::ACTION_DETACH, self::ACTION_ACCESS, self::ACTION_UPGRADE, self::ACTION_REPAIR, self::ACTION_VISIBILITY, self::ACTION_REVIEW, self::ACTION_ADMINS ] as $action) {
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
			. '<p>' . esc_html__('A team project is read and written by everyone on the team, now and when they join; a private project only by the people you add. Giving someone access sets their grants on the project\'s scopes. Archiving keeps everything and takes the project out of briefings and pickers until you restore it.', 'tomatio') . '</p>';
		$actions = '<a class="button button-primary" href="#ab-project-new">' . esc_html__('Add a project', 'tomatio') . '</a>';

		echo '<div class="wrap ab-admin ab-admin-projects">' . Ui::head(__('Projects', 'tomatio'), $status, $actions, $about); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes what it emits.
		self::renderNotice();
		self::renderRepair();
		self::renderPending();
		self::renderUpgrade();
		// #1328: a brain with no project yet is offered one in a click.
		$first = Starter::formHtml('projects');
		if ($first !== '') {
			echo '<section class="ab-ui-card" id="ab-project-first"><h2>' . esc_html__('Make your first project', 'tomatio') . '</h2>' . $first . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- formHtml() escapes.
		}
		self::renderCreateForm($all === [] && $first === '');

		$chips = Ui::chips([
			[ 'label' => __('Active', 'tomatio'), 'url' => self::url([]), 'count' => count($active), 'current' => $view === 'active' ],
			[ 'label' => __('Archived', 'tomatio'), 'url' => self::url([ 'view' => 'archived' ]), 'count' => count($archived), 'current' => $view === 'archived' ],
		], __('Show projects', 'tomatio'));
		echo $chips; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui escapes.

		self::renderList($view === 'archived' ? $archived : $active, $view);
		self::renderTeam();
		echo '</div>';
	}

	/**
	 * #1311: the projects made before a project could be a team project.
	 * They stay private until someone chooses here; each row says what is
	 * suggested and who would get access.
	 */
	private static function renderPending(): void {
		$pending = Visibility::pending();
		if ($pending === []) {
			return;
		}
		echo '<section class="ab-ui-card ab-project-pending"><h2 class="ab-ui-kicker">' . esc_html__('Who is on your projects?', 'tomatio') . '</h2>';
		echo '<p>' . esc_html__('These projects were made before a project could be a team project. Nothing has changed: each is still read only by the people and agents added to it. Choose for each: a team project is read and written by everyone on the team (the administrators and curators, and the agents they issued), now and when they join.', 'tomatio') . '</p>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		self::nonce(self::ACTION_REVIEW . '_0');
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_REVIEW) . '" />';
		echo '<div class="ab-table-wrap"><table class="widefat striped ab-project-pending-list"><thead><tr>'
			. '<th scope="col">' . esc_html__('Project', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Who is on it', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('As a team project', 'tomatio') . '</th></tr></thead><tbody>';
		foreach ($pending as $project) {
			$id      = (int) $project['id'];
			$suggest = Visibility::suggestFor($project);
			$why     = '';
			if ($suggest['sole'] > 0) {
				/* translators: %s: a person's name */
				$why = sprintf(__('Suggested: private. Only %s and their own agents are on it.', 'tomatio'), self::userName($suggest['sole']));
			} elseif ($suggest['hint']) {
				$why = __('Suggested: private. Its name sounds private.', 'tomatio');
			}
			$gains = Visibility::gains($id, Visibility::TEAM);
			echo '<tr><td><a href="' . esc_url(self::url([ 'project' => $id ])) . '"><strong>' . esc_html((string) $project['name']) . '</strong></a></td><td>';
			/* translators: %s: project name */
			echo '<label class="screen-reader-text" for="ab_project_choice_' . esc_attr((string) $id) . '">' . esc_html(sprintf(__('Who is on %s', 'tomatio'), (string) $project['name'])) . '</label>';
			echo '<select id="ab_project_choice_' . esc_attr((string) $id) . '" name="choice[' . esc_attr((string) $id) . ']">'
				. '<option value="' . esc_attr(Visibility::TEAM) . '"' . selected($suggest['visibility'], Visibility::TEAM, false) . '>' . esc_html__('Team: everyone on the team', 'tomatio') . '</option>'
				. '<option value="' . esc_attr(Visibility::PRIVATE) . '"' . selected($suggest['visibility'], Visibility::PRIVATE, false) . '>' . esc_html__('Private: as it is now', 'tomatio') . '</option>'
				. '</select>';
			if ($why !== '') {
				echo '<br /><span class="description">' . esc_html($why) . '</span>';
			}
			echo '</td><td>' . esc_html(self::gainsText($gains)) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<p>' . esc_html__('Nobody loses access either way, and nobody\'s private scope is touched. You can change a project later on its page.', 'tomatio') . '</p>';
		submit_button(__('Save the choices', 'tomatio'), 'primary', 'submit_review', false);
		echo '</form></section>';
	}

	/**
	 * #1311: who the team is, and whether administrators are on private
	 * projects too (administrators only change it).
	 */
	private static function renderTeam(): void {
		$people = Visibility::people();
		echo '<section class="ab-ui-card ab-project-team"><h2 class="ab-ui-kicker">' . esc_html__('The team', 'tomatio') . '</h2>';
		echo '<p>' . esc_html(sprintf(
			/* translators: 1: number of people, 2: their names */
			_n('The team is this brain\'s administrators and curators: %1$s person (%2$s).', 'The team is this brain\'s administrators and curators: %1$s people (%2$s).', count($people), 'tomatio'),
			number_format_i18n(count($people)),
			implode(', ', array_map([ self::class, 'userName' ], array_slice($people, 0, 12))) . (count($people) > 12 ? ', …' : '')
		)) . ' ' . esc_html__('They are on every team project, with the agents they issued (an observer only reads). Someone with another role, and any other agent, is added to a project by hand. A guest never is.', 'tomatio') . '</p>';
		if (! current_user_can('manage_options')) {
			echo '<p>' . esc_html(Visibility::adminsOnPrivate() ? __('Administrators are on every private project too.', 'tomatio') : __('A private project is read only by the people added to it, administrators included.', 'tomatio')) . '</p></section>';

			return;
		}
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		self::nonce(self::ACTION_ADMINS . '_0');
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_ADMINS) . '" />';
		echo '<p><label><input type="checkbox" name="admins" value="1"' . checked(Visibility::adminsOnPrivate(), true, false) . ' /> ' . esc_html__('Administrators are on every private project too', 'tomatio') . '</label><br />'
			. '<span class="description">' . esc_html__('Off, a private project is read only by the people added to it, administrators included. On, every administrator and the agents they issued read and write each private project\'s shared scopes. Private scopes are never included.', 'tomatio') . '</span></p>';
		// #1334: what people added from now on get on team projects.
		echo '<p><label for="ab_project_new_level">' . esc_html__('People added to the brain from now on, on team projects:', 'tomatio') . '</label> <select id="ab_project_new_level" name="new_level">'
			. '<option value="' . esc_attr(Visibility::WRITE) . '"' . selected(Visibility::newMemberLevel(), Visibility::WRITE, false) . '>' . esc_html__('read and write', 'tomatio') . '</option>'
			. '<option value="' . esc_attr(Visibility::READ) . '"' . selected(Visibility::newMemberLevel(), Visibility::READ, false) . '>' . esc_html__('read only', 'tomatio') . '</option>'
			. '</select><br /><span class="description">' . esc_html__('People already on the brain keep what they have. Read only can be changed for each person on a project\'s page.', 'tomatio') . '</span></p>';
		submit_button(__('Save', 'tomatio'), 'secondary', 'submit_admins', false);
		echo '</form></section>';
	}

	/**
	 * "Ada, Bo and 3 more would get access", or that nobody would.
	 *
	 * @param int[] $userIds
	 */
	private static function gainsText(array $userIds): string {
		if ($userIds === []) {
			return __('Everyone on the team is on it already.', 'tomatio');
		}
		$names = array_map([ self::class, 'userName' ], array_slice($userIds, 0, 6));
		$more  = count($userIds) - count($names);

		$list  = implode(', ', $names);
		if ($more > 0) {
			/* translators: 1: a list of names, 2: how many more */
			$list = sprintf(__('%1$s and %2$s more', 'tomatio'), $list, number_format_i18n($more));
		}

		/* translators: 1: number of people and agents, 2: their names */
		return sprintf(__('%1$s would get access: %2$s', 'tomatio'), number_format_i18n(count($userIds)), $list);
	}

	/**
	 * #1283: the shared scopes in no project, as the projects the upgrade
	 * would make (its dry run), and the one button that turns it on. #1305:
	 * a scope only one person (and their own agents) can read gets a
	 * "Private" box, ticked to begin with only when its name sounds
	 * private; a ticked scope is marked private and gets no project. The
	 * scopes left alone are listed with why.
	 */
	private static function renderUpgrade(): void {
		$review = Upgrade::review();
		$plan   = $review['create'];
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
		) . '</p>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		self::nonce(self::ACTION_UPGRADE . '_0');
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_UPGRADE) . '" /><ul class="ab-project-upgrade-list">';
		$checks = false;
		foreach ($plan as $row) {
			echo '<li><strong>' . esc_html($row['name']) . '</strong> <code>' . esc_html($row['slug']) . '</code>';
			$note = Upgrade::checkNote($row);
			if ($row['check'] > 0) {
				$checks = true;
				echo ' <label><input type="checkbox" name="private[]" value="' . esc_attr((string) $row['scope_id']) . '"' . checked($row['hint'], true, false) . ' /> '
					/* translators: %s: a person's name */
					. esc_html(sprintf(__('Private to %s: no project', 'tomatio'), self::userName($row['check']))) . '</label>';
			}
			if ($note !== '') {
				echo ' <span class="description">(' . esc_html__('check:', 'tomatio') . ' ' . esc_html($note) . ')</span>';
			}
			// #1311: team unless told otherwise.
			$selectId = 'ab_project_upgrade_visibility_' . $row['scope_id'];
			echo '<br /><label for="' . esc_attr($selectId) . '">' . esc_html__('Who is on it', 'tomatio') . '</label> <select id="' . esc_attr($selectId) . '" name="visibility[' . esc_attr((string) $row['scope_id']) . ']">'
				. '<option value="' . esc_attr(Visibility::TEAM) . '"' . selected($row['visibility'], Visibility::TEAM, false) . '>' . esc_html__('Team: everyone on the team', 'tomatio') . '</option>'
				. '<option value="' . esc_attr(Visibility::PRIVATE) . '"' . selected($row['visibility'], Visibility::PRIVATE, false) . '>' . esc_html__('Private: only who holds the scope now', 'tomatio') . '</option>'
				. '</select> <span class="description">' . esc_html(self::gainsText(Visibility::gains(0, Visibility::TEAM, [ $row['scope_id'] ]))) . '</span>';
			echo '</li>';
		}
		echo '</ul>';
		if ($checks) {
			echo '<p>' . esc_html__('Tick a scope that is one person\'s own notes: it is marked private to them and gets no project. A team scope only one person reads so far stays unticked.', 'tomatio') . '</p>';
		}
		if ($review['skip'] !== []) {
			echo '<p>' . esc_html__('Left alone:', 'tomatio') . '</p><ul class="ab-project-upgrade-skipped">';
			foreach ($review['skip'] as $row) {
				echo '<li><strong>' . esc_html($row['scope']) . '</strong>: ' . esc_html(Upgrade::reason($row)) . '</li>';
			}
			echo '</ul>';
		}
		echo '<p>' . esc_html__('Nothing moves. A team project gives everyone on the team (the administrators and curators, and the agents they issued) read and write on its scope; a private project changes nobody\'s access. Nobody loses access, and private scopes stay as they are. You can rename, archive or regroup the projects afterwards.', 'tomatio') . '</p>';
		submit_button(
			$checks
				? __('Make the projects', 'tomatio')
				/* translators: %s: number of projects */
				: sprintf(_n('Make %s project', 'Make %s projects', count($plan), 'tomatio'), number_format_i18n(count($plan))),
			'primary',
			'submit_upgrade',
			false
		);
		echo '</form></section>';
	}

	/**
	 * #1305: projects holding one scope only, which could be one person's
	 * own (the upgrade made them before it knew better). Nothing is ticked
	 * unless the scope is marked private or its name sounds private; the
	 * button repairs the ticked ones (Upgrade::repair()).
	 */
	private static function renderRepair(): void {
		$candidates = Upgrade::repairCandidates();
		if ($candidates === []) {
			return;
		}
		echo '<section class="ab-ui-card ab-project-repair"><h2 class="ab-ui-kicker">' . esc_html__('Check: private scopes shown as projects?', 'tomatio') . '</h2>';
		echo '<p>' . esc_html__('Each of these projects holds one scope that only one person and their own agents can read. If it is that person\'s own notes, tick it: repairing marks it private to them and removes the project. The scope, its memories and everyone\'s access stay as they are. Leave a team project unticked.', 'tomatio') . '</p>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		self::nonce(self::ACTION_REPAIR . '_0');
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_REPAIR) . '" /><ul class="ab-project-repair-list">';
		foreach ($candidates as $row) {
			echo '<li><label><input type="checkbox" name="scopes[]" value="' . esc_attr((string) $row['scope_id']) . '"' . checked($row['hint'], true, false) . ' /> '
				/* translators: 1: project name, 2: scope name, 3: a person's name */
				. esc_html(sprintf(__('%1$s: the scope %2$s, private to %3$s', 'tomatio'), $row['project'], $row['scope'], self::userName($row['owner']))) . '</label></li>';
		}
		echo '</ul>';
		submit_button(__('Repair the ticked projects', 'tomatio'), 'primary', 'submit_repair', false);
		echo '</form></section>';
	}

	private static function renderCreateForm(bool $open): void {
		echo '<details id="ab-project-new" class="ab-ui-card ab-ui-new"' . ($open ? ' open' : '') . '><summary>' . esc_html__('Add a project', 'tomatio') . '</summary>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
		self::nonce(self::ACTION_CREATE);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_CREATE) . '" />';
		self::fields('new', '', '', '');
		echo '<p><label for="ab_project_visibility_new">' . esc_html__('Who is on it', 'tomatio') . '</label><br />'
			. '<select id="ab_project_visibility_new" name="visibility" aria-describedby="ab_project_visibility_help_new">'
			. '<option value="' . esc_attr(Visibility::TEAM) . '" selected>' . esc_html__('Team: everyone on the team', 'tomatio') . '</option>'
			. '<option value="' . esc_attr(Visibility::PRIVATE) . '">' . esc_html__('Private: only the people you add', 'tomatio') . '</option>'
			. '</select><br /><span id="ab_project_visibility_help_new" class="description">' . esc_html__('A team project is read and written by every administrator and curator, and the agents they issued, as soon as it has a shared scope. You can change this later.', 'tomatio') . '</span></p>';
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
			. '<th scope="col">' . esc_html__('Who is on it', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Scopes', 'tomatio') . '</th>'
			. '<th scope="col">' . esc_html__('Members', 'tomatio') . '</th>'
			. '</tr></thead><tbody>';
		foreach ($projects as $project) {
			$id = (int) $project['id'];
			echo '<tr><td><a href="' . esc_url(self::url([ 'project' => $id ])) . '"><strong>' . esc_html((string) $project['name']) . '</strong></a>'
				. ((string) $project['description'] !== '' ? '<br /><span class="description">' . esc_html(wp_trim_words((string) $project['description'], 20)) . '</span>' : '')
				. '</td><td><code>' . esc_html((string) $project['slug']) . '</code></td>'
				. '<td>' . Ui::tag(Visibility::label((string) $project['visibility']), $project['visibility'] === Visibility::TEAM ? 'ok' : 'info') . '</td>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui::tag escapes.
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

		self::renderVisibility($project, $archived);
		self::renderScopes($id, $archived);
		self::renderMembers($project, $archived);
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

	/**
	 * #1311: whether the project is a team project or a private one, and
	 * the way to change it. A link with `visibility=` asks first: it lists
	 * who would get or lose access, and only its button changes anything.
	 *
	 * @param array<string, mixed> $project
	 */
	private static function renderVisibility(array $project, bool $archived): void {
		$id   = (int) $project['id'];
		$team = $project['visibility'] === Visibility::TEAM;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector; the change itself is a nonce-checked post.
		$ask = isset($_GET['visibility']) ? sanitize_key(wp_unslash($_GET['visibility'])) : '';

		echo '<section class="ab-ui-card ab-project-visibility"><h2 class="ab-ui-kicker">' . esc_html__('Who is on it', 'tomatio') . '</h2>';
		echo '<p>' . Ui::tag(Visibility::label((string) $project['visibility']), $team ? 'ok' : 'info') . ' ' . esc_html( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui::tag escapes.
			$team
				? __('A team project: everyone on the team reads and writes its shared scopes, now and when they join. That is the administrators and curators, and the agents they issued.', 'tomatio')
				: (Visibility::adminsOnPrivate()
					? __('A private project: only the people and agents added below, and the administrators, are on it.', 'tomatio')
					: __('A private project: only the people and agents added below are on it.', 'tomatio'))
		) . '</p>';

		if (Visibility::valid($ask) && $ask !== $project['visibility'] && ! ($archived && $ask === Visibility::TEAM)) {
			self::renderVisibilityConfirm($project, $ask);
			echo '</section>';

			return;
		}
		if ($team) {
			echo '<p><a class="button" href="' . esc_url(self::url([ 'project' => $id, 'visibility' => Visibility::PRIVATE ])) . '">' . esc_html__('Make private…', 'tomatio') . '</a></p>';
		} elseif (! $archived) {
			echo '<p><a class="button" href="' . esc_url(self::url([ 'project' => $id, 'visibility' => Visibility::TEAM ])) . '">' . esc_html__('Open to the team…', 'tomatio') . '</a></p>';
		}
		echo '</section>';
	}

	/**
	 * The question before a project changes hands: who gets access, or who
	 * loses it (each with a box to keep them on the project).
	 *
	 * @param array<string, mixed> $project
	 */
	private static function renderVisibilityConfirm(array $project, string $to): void {
		$id = (int) $project['id'];
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ab-project-visibility-confirm">';
		self::nonce(self::ACTION_VISIBILITY . '_' . $id);
		echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_VISIBILITY) . '" /><input type="hidden" name="project" value="' . esc_attr((string) $id) . '" /><input type="hidden" name="visibility" value="' . esc_attr($to) . '" />';

		if ($to === Visibility::TEAM) {
			$gains = Visibility::gainsWithLevel($id, Visibility::TEAM);
			echo '<h3>' . esc_html__('Open this project to the team?', 'tomatio') . '</h3>';
			if (Visibility::ruleScopes($id) === []) {
				echo '<p>' . esc_html__('It has no shared scope yet, so nobody gets anything now. Once you add one, everyone on the team gets it.', 'tomatio') . '</p>';
			} elseif ($gains === []) {
				echo '<p>' . esc_html__('Everyone on the team is on it already, so nobody\'s access changes now.', 'tomatio') . '</p>';
			} else {
				echo '<p>' . esc_html__('These get access to its shared scopes now:', 'tomatio') . '</p><ul class="ab-project-visibility-gains">';
				foreach ($gains as $userId => $level) {
					// #1334: say what each gets.
					echo '<li>' . esc_html(self::memberLabel($userId)) . ' <span class="description">' . esc_html($level === Visibility::READ ? __('read only', 'tomatio') : __('read and write', 'tomatio')) . '</span></li>';
				}
				echo '</ul><p>' . esc_html__('To make someone read only, open the project to the team first, then choose Make read only next to them.', 'tomatio') . '</p>';
			}
			echo '<p>' . esc_html__('People who join the team later get it too. Reference scopes and private scopes are not part of this.', 'tomatio') . '</p>';
			submit_button(__('Open to the team', 'tomatio'), 'primary', 'submit_visibility', false);
		} else {
			$loses = Visibility::loses($id, Visibility::PRIVATE);
			$me    = (int) get_current_user_id();
			echo '<h3>' . esc_html__('Make this project private?', 'tomatio') . '</h3>';
			if ($loses === []) {
				echo '<p>' . esc_html__('Everyone on it was added by hand, so nobody loses access.', 'tomatio') . '</p>';
			} else {
				echo '<p>' . esc_html__('These are on it only because it is a team project. They lose read and write on its shared scopes, unless you tick them to keep them on it:', 'tomatio') . '</p><ul class="ab-project-visibility-loses">';
				foreach ($loses as $userId) {
					/* translators: %s: person or agent name */
					echo '<li><label><input type="checkbox" name="keep[]" value="' . esc_attr((string) $userId) . '"' . checked($userId, $me, false) . ' /> ' . esc_html(sprintf(__('Keep %s on the project', 'tomatio'), self::memberLabel($userId))) . '</label></li>';
				}
				echo '</ul>';
			}
			echo '<p>' . esc_html__('Access someone was given by hand stays. What they wrote stays in the project. New team members no longer get it.', 'tomatio') . '</p>';
			submit_button(__('Make private', 'tomatio'), 'primary', 'submit_visibility', false);
		}
		echo ' <a class="button" href="' . esc_url(self::url([ 'project' => $id ])) . '">' . esc_html__('Cancel', 'tomatio') . '</a></form>';
	}

	/** "Ada", or "ada-ai (agent of Ada)". */
	private static function memberLabel(int $userId): string {
		$person = Visibility::personBehind($userId);
		if ($person === $userId) {
			return self::userName($userId);
		}

		return $person > 0
			/* translators: 1: agent name, 2: the person who issued it */
			? sprintf(__('%1$s (agent of %2$s)', 'tomatio'), self::userName($userId), self::userName($person))
			/* translators: %s: agent name */
			: sprintf(__('%s (agent)', 'tomatio'), self::userName($userId));
	}

	/**
	 * @param array<string, mixed> $project
	 */
	private static function renderMembers(array $project, bool $archived): void {
		$projectId = (int) $project['id'];
		$members   = Projects::members($projectId);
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
					. '<td>' . esc_html($levels[ $member['level'] ] ?? $member['level']) . ($member['by_rule'] ? ' ' . Ui::tag(__('Team', 'tomatio'), 'ok') : '') . '</td><td>' . esc_html($private) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui::tag escapes.
				// #1311: the rule keeps a team member on the project; there is nothing to remove.
				$held = ! $member['agent'] && Visibility::isTeamPerson($member['user_id']) && Visibility::covers($project, $member['user_id']);
				// #1334: but they can be made read only, or let write again.
				if ($held && ! $archived && $member['level'] !== Projects::ACCESS_NONE) {
					$to = $member['read_only'] ? Projects::ACCESS_WRITE : Projects::ACCESS_READ;
					echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ab-project-level">';
					self::nonce(self::ACTION_ACCESS . '_' . $projectId);
					echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION_ACCESS) . '" /><input type="hidden" name="project" value="' . esc_attr((string) $projectId) . '" /><input type="hidden" name="user" value="' . esc_attr((string) $member['user_id']) . '" /><input type="hidden" name="level" value="' . esc_attr($to) . '" />';
					echo '<button type="submit" class="button-link" aria-label="' . esc_attr(sprintf(
						$to === Projects::ACCESS_READ
							/* translators: %s: person name */
							? __('Make %s read only on this project, with their agents', 'tomatio')
							/* translators: %s: person name */
							: __('Let %s write on this project again, with their agents', 'tomatio'),
						$name
					)) . '">' . esc_html($to === Projects::ACCESS_READ ? __('Make read only', 'tomatio') : __('Let them write', 'tomatio')) . '</button></form>';
				}
				if ($member['level'] !== Projects::ACCESS_NONE && ! $held) {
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
		echo '</p><p class="description">' . esc_html__('Reads: every shared and reference scope. Writes: also the shared scopes. Removing someone takes away the shared scopes and leaves reference scopes as they were.', 'tomatio')
			. ($project['visibility'] === Visibility::TEAM ? ' ' . esc_html__('Everyone on the team is on a team project already (marked Team); add anyone else here. Make read only keeps a team member, and their agents, from writing on this project: joining again, a new shared scope or a role change never gives them write back.', 'tomatio') : '') . '</p></form></section>';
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
			'upgraded' => [ 'success', __('Projects made from your shared scopes. Nothing moved, and nobody lost access.', 'tomatio') ],
			'repaired' => [ 'success', __('Repaired: those scopes are marked private and their projects are gone. Nothing else changed.', 'tomatio') ],
			'team'     => [ 'success', __('The project is open to the team. Every grant is in the audit log.', 'tomatio') ],
			'private'  => [ 'success', __('The project is private. Only the people and agents listed below are on it.', 'tomatio') ],
			'reviewed' => [ 'success', __('Saved. Team projects are open to the team; the others stay as they were.', 'tomatio') ],
			'admins'   => [ 'success', __('Saved.', 'tomatio') ],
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
				// The form offers team first; a post that does not say gets the closed setting.
				$result = Projects::create($actor, $text('name'), $text('slug'), $text('description'), Visibility::valid($text('visibility')) ? $text('visibility') : Visibility::PRIVATE);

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
				$choices = [];
				foreach (is_array($post['visibility'] ?? null) ? $post['visibility'] : [] as $scopeId => $choice) {
					if (is_string($choice) && Visibility::valid($choice)) {
						$choices[ absint($scopeId) ] = $choice;
					}
				}
				$result = Upgrade::run($actor, Upgrade::ids($post['private'] ?? []), $choices === [] ? null : $choices);
				if ($result['created'] === [] && $result['skipped'] !== []) {
					return self::fail([], new WP_Error('ab_project_upgrade', implode(' ', $result['skipped'])));
				}

				return self::url([ 'ab_notice' => 'upgraded' ]);

			case self::ACTION_REPAIR:
				$scopes = Upgrade::ids($post['scopes'] ?? []);
				if ($scopes === []) {
					return self::fail([], new WP_Error('ab_project_repair', __('Tick the projects to repair first.', 'tomatio')));
				}
				$result = Upgrade::repair($actor, $scopes);
				if ($result['skipped'] !== []) {
					return self::fail([], new WP_Error('ab_project_repair', implode(' ', $result['skipped'])));
				}

				return self::url([ 'ab_notice' => 'repaired' ]);

			case self::ACTION_VISIBILITY:
				$to     = $text('visibility');
				$result = Projects::setVisibility($actor, $projectId, $to, Upgrade::ids($post['keep'] ?? []));

				return $result instanceof WP_Error ? self::fail([ 'project' => $projectId ], $result) : self::url([ 'project' => $projectId, 'ab_notice' => $to === Visibility::TEAM ? 'team' : 'private' ]);

			case self::ACTION_REVIEW:
				foreach (is_array($post['choice'] ?? null) ? $post['choice'] : [] as $id => $choice) {
					$result = Projects::setVisibility($actor, absint($id), is_string($choice) ? $choice : '');
					if ($result instanceof WP_Error) {
						return self::fail([], $result);
					}
				}

				return self::url([ 'ab_notice' => 'reviewed' ]);

			case self::ACTION_ADMINS:
				if (! current_user_can('manage_options')) {
					return self::fail([], new WP_Error('ab_project_forbidden', __('Only an administrator changes who is on private projects.', 'tomatio')));
				}
				Visibility::setAdminsOnPrivate($actor, ! empty($post['admins']));
				if (isset($post['new_level'])) {
					Visibility::setNewMemberLevel($actor, $text('new_level'));
				}

				return self::url([ 'ab_notice' => 'admins' ]);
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
